<?php

namespace webdna\typesensesync\services;

use Craft;
use craft\base\Component;
use InvalidArgumentException;
use Throwable;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\ObjectNotFound;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\models\StopwordSet;
use webdna\typesensesync\records\StopwordPickRecord;
use webdna\typesensesync\TypesenseSync;

/**
 * Stopword sets and each collection's pick (insights spec 1.1).
 *
 * **A set belongs to the Typesense server, not to the site** (BR-1): every site and environment
 * using the server shares it, so the plugin keeps no copy of any words. This service reads and
 * writes sets on the server directly, made by the plugin or not, and Craft stores only which set
 * each collection uses (`typesensesync_stopwordpicks`, BR-3). Nothing is queued: with no copy in
 * Craft there is nothing to retry from.
 *
 * The plugin ships one set, {@see COMMON_EN}. {@see ensureShipped()} creates it when the server has
 * none of that name and never changes one that exists (BR-4).
 *
 * A picked set missing from the server fails every search on that collection (30.0: "Could not find
 * the stopword set named x"), so deleting a set this site picks is refused, and {@see states()}
 * reports a missing pick for status, apply, setup, the utility and the section banner (BR-5).
 *
 * @since 1.2.0
 */
class Stopwords extends Component
{
    /**
     * The set the plugin ships (BR-4).
     */
    public const COMMON_EN = 'common_en';

    public const COMMON_EN_LOCALE = 'en';

    /**
     * The 54 common English words of Typesense Cloud's own `common_en` set (Appendix A #4).
     */
    public const COMMON_EN_WORDS = [
        'than', 'a', 'this', 'had', 'have', 'there', 'from', 'of', 'so', 'then', 'which', 'they',
        'can', 'i', 'were', 'has', 'with', 'do', 'you', 'that', 'the', 'as', 'an', 'was', 'who', 'be',
        'what', 'by', 'in', 'we', 'is', 'your', 'been', 'will', 'where', 'are', 'on', 'these', 'if',
        'but', 'and', 'into', 'at', 'our', 'or', 'to', 'them', 'it', 'when', 'its', 'for', 'out',
        'their', 'how',
    ];

    /**
     * The collection picks no set, so its keys embed none (BR-3).
     */
    public const STATE_NONE = 'none';

    /**
     * The collection picks a set the server holds.
     */
    public const STATE_SET = 'set';

    /**
     * The collection picks a set the server does not hold: every search on it fails (BR-5).
     */
    public const STATE_MISSING = 'missing';

    // Sets ---------------------------------------------------------------------------------------

    /**
     * Every set on the server, whoever made it, by name, alphabetical: one `GET /stopwords`.
     *
     * @return array<string, StopwordSet>
     * @throws SyncException when the server cannot be asked.
     */
    public function getSets(): array
    {
        try {
            $response = $this->client()->stopwords->getAll();
        } catch (Throwable $e) {
            throw $this->failure('Could not list the stopword sets', $e);
        }

        $sets = [];

        foreach ((array)($response['stopwords'] ?? []) as $set) {
            if (is_array($set) && ($set['id'] ?? '') !== '') {
                $model = StopwordSet::fromServer($set);
                $sets[$model->name] = $model;
            }
        }

        ksort($sets, SORT_STRING);

        return $sets;
    }

    /**
     * One set as the server holds it, or null when there is none of that name.
     *
     * @throws SyncException when the server cannot be asked.
     */
    public function getSet(string $name): ?StopwordSet
    {
        if ($name === '') {
            return null;
        }

        try {
            return StopwordSet::fromServer((array)$this->client()->stopwords->get($name));
        } catch (ObjectNotFound) {
            return null;
        } catch (Throwable $e) {
            throw $this->failure(Craft::t('typesense-sync', 'Could not read set "{name}"', ['name' => $name]), $e);
        }
    }

    /**
     * Validate the set (BR-2) and PUT it whole, then load what the server reads back into it, so
     * the caller shows the words lower case and folded as they now are (BR-1). A new set's name
     * is checked against the server unless the caller injected its own check.
     *
     * Typesense has no create-only call, so two editors creating one name at once both pass the
     * check and the later PUT wins whole (TN-15).
     *
     * @return bool False when the set is refused; its errors say why and nothing was sent.
     * @throws SyncException when the server cannot be reached or refuses the set; nothing is saved.
     */
    public function saveSet(StopwordSet $set): bool
    {
        if ($set->isNew && $set->nameTaken === null) {
            $set->nameTaken = fn(string $name): bool => $this->getSet($name) !== null;
        }

        if (!$set->validate()) {
            return false;
        }

        try {
            $this->client()->stopwords->put(['name' => $set->name] + $set->toServer());
        } catch (Throwable $e) {
            throw $this->failure(Craft::t('typesense-sync', 'Could not write set "{name}"', ['name' => $set->name]), $e);
        }

        $saved = $this->getSet($set->name);

        if ($saved !== null) {
            $set->locale = $saved->locale;
            $set->words = $saved->words;
        }

        $set->isNew = false;

        return true;
    }

    /**
     * Delete a set from the server. Refused while a collection this site declares picks it, since
     * every search on that collection would then fail (BR-5). Other sites using the server may pick
     * it too; this site cannot know, and the screen's confirmation says so. A set already gone is
     * not an error.
     *
     * @throws InvalidArgumentException when a declared collection picks it, naming each.
     * @throws SyncException when the server cannot be reached or refuses.
     */
    public function deleteSet(string $name): void
    {
        $pickedBy = $this->pickedBy($name);

        if ($pickedBy !== []) {
            throw new InvalidArgumentException(Craft::t('typesense-sync', '{name} is used by {collections}. Pick another set for {count, plural, =1{it} other{each}} on the Stopwords screen first.', [
                'name' => $name,
                'collections' => implode(', ', $pickedBy),
                'count' => count($pickedBy),
            ]));
        }

        try {
            $this->client()->stopwords->delete($name);
        } catch (ObjectNotFound) {
            // Already gone: the outcome wanted.
        } catch (Throwable $e) {
            throw $this->failure(Craft::t('typesense-sync', 'Could not delete set "{name}"', ['name' => $name]), $e);
        }
    }

    /**
     * Create {@see COMMON_EN} when the server has no set of that name (BR-4). One that exists is
     * never changed, whatever its words, so an editor's edits stand.
     *
     * @return bool Whether it was created (in a dry run, whether it would be).
     * @throws SyncException when the server cannot be asked or refuses the write.
     */
    public function ensureShipped(bool $dryRun = false): bool
    {
        if ($this->getSet(self::COMMON_EN) !== null) {
            return false;
        }

        if ($dryRun) {
            return true;
        }

        try {
            $this->client()->stopwords->put(self::shippedSet()->toServer() + ['name' => self::COMMON_EN]);
        } catch (Throwable $e) {
            throw $this->failure(Craft::t('typesense-sync', 'Could not write set "{name}"', ['name' => self::COMMON_EN]), $e);
        }

        return true;
    }

    /**
     * The set the plugin ships, as it is created.
     */
    public static function shippedSet(): StopwordSet
    {
        return new StopwordSet([
            'name' => self::COMMON_EN,
            'locale' => self::COMMON_EN_LOCALE,
            'words' => self::COMMON_EN_WORDS,
            'isNew' => false,
        ]);
    }

    // Picks --------------------------------------------------------------------------------------

    /**
     * Each collection's pick, by collection handle, alphabetical. Undeclared collections' picks
     * are included: they stay until `rules/prune` (BR-6).
     *
     * @return array<string, string>
     */
    public function getPicks(): array
    {
        /** @var array<string, string> $picks */
        $picks = StopwordPickRecord::find()->select(['stopwordSet', 'collection'])->indexBy('collection')->column();
        ksort($picks, SORT_STRING);

        return array_map('strval', $picks);
    }

    /**
     * The set a collection uses, or null for none (BR-3). Read from Craft only, never the server,
     * so a key can be signed without asking Typesense.
     */
    public function getPick(string $collection): ?string
    {
        $set = StopwordPickRecord::find()->select(['stopwordSet'])->where(['collection' => $collection])->scalar();

        return is_string($set) && $set !== '' ? $set : null;
    }

    /**
     * Save each collection's pick: a set name, or null or '' for none (BR-3). Every collection must
     * be declared and every set must be on the server, since a pick naming a missing set fails
     * every search; anything refused saves nothing. Collections not given keep their pick. A pick
     * takes effect on the next key signed; nothing is pushed.
     *
     * Without `$checkSets` the sets are not asked for: the Stopwords screen saves picks so while the
     * server cannot be reached, since picks are Craft's, and says they went unchecked (TS-3 step 3).
     * A pick naming a missing set is then reported as missing (BR-5).
     *
     * @param array<string, string|null> $picks By collection handle.
     * @throws InvalidArgumentException when a collection is undeclared or a set is not on the server.
     * @throws SyncException when the server cannot be asked whether the sets exist.
     */
    public function savePicks(array $picks, bool $checkSets = true): void
    {
        $collections = $this->settings()->getCollectionConfigs();
        $wanted = array_filter(array_map(static fn($set) => trim((string)$set), $picks), static fn(string $set) => $set !== '');

        foreach ($picks as $collection => $set) {
            if (!isset($collections[$collection])) {
                throw new InvalidArgumentException(Craft::t('typesense-sync', 'No collection "{collection}" is declared in config/typesense-sync.php.', ['collection' => $collection]));
            }
        }

        $sets = $wanted !== [] && $checkSets ? $this->getSets() : [];

        foreach ($checkSets ? $wanted : [] as $set) {
            if (!isset($sets[$set])) {
                throw new InvalidArgumentException(Craft::t('typesense-sync', 'There is no stopword set named {name} on the server.', ['name' => $set]));
            }
        }

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            foreach (array_keys($picks) as $collection) {
                $collection = (string)$collection;
                $record = StopwordPickRecord::findOne(['collection' => $collection]);

                if (!isset($wanted[$collection])) {
                    $record?->delete();
                    continue;
                }

                $record ??= new StopwordPickRecord(['collection' => $collection]);
                $record->stopwordSet = $wanted[$collection];
                $record->save(false);
            }

            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }
    }

    /**
     * The declared collections that pick the set, alphabetical.
     *
     * @return string[]
     */
    public function pickedBy(string $name): array
    {
        $declared = array_keys($this->settings()->getCollectionConfigs());

        return array_keys(array_filter(
            $this->getPicks(),
            static fn(string $set, string $collection) => $set === $name && in_array($collection, $declared, true),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    // State --------------------------------------------------------------------------------------

    /**
     * Each declared collection's pick against the server: none, a set the server holds, or a set
     * it does not hold (BR-5). One `GET /stopwords` for them all, or none when given the sets.
     *
     * @param array<string, StopwordSet>|null $sets What getSets() returned, to save asking again.
     * @return array<string, array{state: string, set: ?string, message: ?string}> By collection handle.
     * @throws SyncException when the server cannot be asked.
     */
    public function states(?array $sets = null): array
    {
        $picks = $this->getPicks();
        $states = [];

        foreach (array_keys($this->settings()->getCollectionConfigs()) as $collection) {
            $collection = (string)$collection;
            $set = $picks[$collection] ?? null;

            if ($set !== null) {
                $sets ??= $this->getSets();
            }

            $states[$collection] = self::stateRow($collection, $set, $sets);
        }

        return $states;
    }

    /**
     * One collection's pick against the server ({@see states()}).
     *
     * @param array<string, StopwordSet>|null $sets
     * @return array{state: string, set: ?string, message: ?string}
     * @throws SyncException when the server cannot be asked.
     */
    public function state(string $collection, ?array $sets = null): array
    {
        $set = $this->getPick($collection);

        if ($set !== null && $sets === null) {
            return self::stateRow($collection, $set, $this->getSet($set) !== null ? [$set => true] : []);
        }

        return self::stateRow($collection, $set, $sets);
    }

    /**
     * The words for a missing pick, as status, apply, setup, the utility and the banner all say it.
     */
    public static function missingMessage(string $collection): string
    {
        return Craft::t('typesense-sync', 'missing: every search on {collection} fails until it is recreated or another set is picked', ['collection' => $collection]);
    }

    /**
     * A pick in a few words: the set's name, *None*, or the name and BR-5's message.
     *
     * @param array{state: string, set: ?string, message: ?string} $row
     */
    public static function describeState(array $row): string
    {
        return match ($row['state']) {
            self::STATE_NONE => Craft::t('typesense-sync', 'None'),
            self::STATE_MISSING => $row['set'] . ' ' . $row['message'],
            default => (string)$row['set'],
        };
    }

    // Internals ----------------------------------------------------------------------------------

    /**
     * @param array<string, mixed>|null $sets Keyed by set name.
     * @return array{state: string, set: ?string, message: ?string}
     */
    private static function stateRow(string $collection, ?string $set, ?array $sets): array
    {
        return match (true) {
            $set === null => ['state' => self::STATE_NONE, 'set' => null, 'message' => null],
            isset($sets[$set]) => ['state' => self::STATE_SET, 'set' => $set, 'message' => null],
            default => ['state' => self::STATE_MISSING, 'set' => $set, 'message' => self::missingMessage($collection)],
        };
    }

    private function failure(string $what, Throwable $e): SyncException
    {
        $message = sprintf('%s: %s', $what, $e->getMessage());
        Craft::error($message, TypesenseSync::HANDLE);

        return new SyncException($message, 0, $e);
    }

    /**
     * @throws SyncException
     */
    private function client(): TypesenseClient
    {
        return TypesenseSync::getInstance()->client->getClient()
            ?? throw new SyncException(Craft::t('typesense-sync', 'Typesense is not configured: set a host and an admin API key.'));
    }

    private function settings(): Settings
    {
        return TypesenseSync::getInstance()->targets->getSettings();
    }
}
