<?php

namespace webdna\typesensesync\services;

use Craft;
use craft\base\Component;
use Throwable;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\TypesenseClientError;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\helpers\Secrets;
use webdna\typesensesync\models\SemanticConfig;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\TypesenseSync;
use yii\base\InvalidConfigException;

/**
 * Search by meaning (semantic search spec, 1.3.0).
 *
 * @phpstan-type Refusal 'key'|'model'|'memory'|'unreachable'|'stopped'|'slow'
 * @since 1.3.0
 */
class Semantic extends Component
{
    /**
     * The plugin's tuned distance threshold per built-in model, model name → distance (BR-12).
     * A built-in model not listed here, and every provider model, has no default. Public because
     * the real-model tests read it.
     *
     * Tuned on the craft5 replay (task 6.1, 2 Dec 2026: tests/_data/semantic/replay.json on 37
     * documents, cosine distance). L12 at 0.7: every nonsense search finds nothing (the closest
     * scored 0.714), and every meaning match judged useful but one stays (0.45 to 0.69; "directions"
     * → the studio visit, 0.704, is lost). 0.8, the P1 probe's value, let off-topic searches through.
     *
     * @var array<string, float>
     */
    public const THRESHOLDS = [
        'ts/all-MiniLM-L12-v2' => 0.7,
    ];

    /**
     * What every trial collection's name starts with, after the collection prefix (BR-8, TN-6).
     */
    public const TRIAL_NAME = 'semantic_trial_';

    /**
     * The most documents one import into a collection with a meaning field carries (BR-13). P1
     * measured 2.5-6 s per batch of 50 documents of about 200 words on a built-in model on CPU.
     */
    public const IMPORT_BATCH = 50;

    /**
     * Seconds one import into a collection with a meaning field may take (BR-13): a twentyfold
     * margin over P1's slowest batch. Set on the Guzzle request, never `connection_timeout_seconds`,
     * which typesense-php 6 ignores.
     */
    public const IMPORT_TIMEOUT = 120;

    /**
     * Seconds the trial waits, after its create outlasted the client, for the server to finish
     * that create so its collection can be deleted (BR-8). Public for the tests.
     */
    public int $trialCleanupWait = self::IMPORT_TIMEOUT;

    /**
     * BR-8's five refusals, as sentence() takes them.
     */
    public const REFUSED_KEY = 'key';
    public const UNKNOWN_MODEL = 'model';
    public const NO_MEMORY = 'memory';
    public const UNREACHABLE = 'unreachable';
    public const STOPPED = 'stopped';
    public const SLOW = 'slow';

    /**
     * The trial (BR-8): build the collection's meaning field once, small, before a real create
     * or recreate builds it. A throwaway collection holding the fields the meaning is read from
     * and the meaning field is created under a fresh random name (TN-6), one document built from
     * the collection's first source element is imported into it, and it is deleted, always, even
     * on failure. Does nothing for a collection that does not declare `semantic`.
     *
     * Creating the field costs the server one provider call (it checks the key and the model) or
     * loads a built-in model, which is where a refused key, an unknown model and too little memory
     * show; the document proves an embedding is really made.
     *
     * @throws SyncException with BR-8's sentence and the scrubbed refusal, when the trial fails.
     * @throws InvalidConfigException for an undeclared collection.
     */
    public function trial(string $collection): void
    {
        $settings = $this->settings();
        $config = $settings->getCollectionConfig($collection)
            ?? throw new InvalidConfigException(Craft::t('typesense-sync', 'No collection "{collection}" is declared in config/typesense-sync.php.', ['collection' => $collection]));

        if ($config->semantic === null) {
            return;
        }

        $schema = self::trialSchema(
            $settings->getCollectionPrefix() . self::TRIAL_NAME . bin2hex(random_bytes(6)),
            $config->semantic,
            TypesenseSync::getInstance()->collections->getDesiredFields($collection),
        );

        if ($schema === null) {
            return;
        }

        $name = $schema['name'];

        try {
            // On the import client: as long as an import may take, since the first create loads
            // the model, and never retried, since a retry sends the same name again and is
            // answered "already exists" while the first create is still running (6.2).
            $this->importClient()->collections->create($schema);
        } catch (Throwable $e) {
            if (self::classifyFailure($e) === self::SLOW) {
                // The server goes on creating it after the client gave up.
                $this->awaitAndDelete($name);
            } else {
                // A refused create leaves nothing behind (profile, "Embedding fields"); make sure.
                $this->delete($name);
            }

            throw $this->refusal($collection, $e);
        }

        try {
            $document = TypesenseSync::getInstance()->sync->firstDocument($collection);

            if ($document === null) {
                return;
            }

            try {
                // An import into a meaning field waits as long as any other (BR-13).
                $results = $this->importClient()->collections[$name]->documents->import([self::trialDocument($document, $config->semantic)], ['action' => 'create']);
            } catch (Throwable $e) {
                throw $this->refusal($collection, $e);
            }

            foreach ((array)$results as $result) {
                if (is_array($result) && ($result['success'] ?? true) === false) {
                    throw $this->refused($collection, self::importError($result));
                }
            }
        } finally {
            $this->delete($name);
        }
    }

    /**
     * Trial collections on the server under this site's prefix (TN-6): left by a run killed
     * mid-trial, never reused or touched, for the utility to name. Empty when the server cannot
     * be read. A trial running right now is listed too, until it deletes itself.
     *
     * @return string[]
     */
    public function leftoverTrials(): array
    {
        $start = $this->settings()->getCollectionPrefix() . self::TRIAL_NAME;

        try {
            $names = array_map(static fn(array $c) => (string)$c['name'], (array)$this->client()->collections->retrieve());
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not list semantic trial collections: %s', $e->getMessage()), TypesenseSync::HANDLE);

            return [];
        }

        $trials = array_values(array_filter($names, static fn(string $name) => str_starts_with($name, $start)));
        sort($trials);

        return $trials;
    }

    /**
     * The trial's collection: the fields the meaning is read from, as declared but optional and
     * without a reference (a join is not what the trial tests, and its target may not exist yet),
     * then the meaning field itself. Null when the fields hold no meaning field.
     *
     * @param array<int, array<string, mixed>> $fields The collection's desired fields.
     * @return array{name: string, fields: list<array<string, mixed>>}|null
     */
    public static function trialSchema(string $name, SemanticConfig $semantic, array $fields): ?array
    {
        $byName = [];

        foreach ($fields as $field) {
            $byName[(string)($field['name'] ?? '')] = $field;
        }

        if (!isset($byName[SemanticConfig::FIELD]['embed'])) {
            return null;
        }

        $trial = [];

        foreach ($semantic->from as $source) {
            if (isset($byName[$source])) {
                $field = $byName[$source];
                unset($field['reference'], $field['async_reference']);
                $field['optional'] = true;
                $trial[] = $field;
            }
        }

        $trial[] = $byName[SemanticConfig::FIELD];

        return ['name' => $name, 'fields' => $trial];
    }

    /**
     * The trial's document: the id and the fields the meaning is read from, nothing else.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public static function trialDocument(array $document, SemanticConfig $semantic): array
    {
        $trial = ['id' => (string)($document['id'] ?? '1')];

        foreach ($semantic->from as $source) {
            if (array_key_exists($source, $document)) {
                $trial[$source] = $document[$source];
            }
        }

        return $trial;
    }

    /**
     * Which of BR-8's refusals a Typesense message is, by the texts 30.0 answers with (profile,
     * "Embedding fields"), or null for any other. Works on a scrubbed message too.
     *
     * @return Refusal|null
     */
    public static function classify(string $message): ?string
    {
        $provider = preg_match('/OpenAI API error:(.*)$/s', $message, $match) === 1 ? trim($match[1]) : null;

        if ($provider !== null && preg_match('/api[ _-]?key/i', $provider) === 1) {
            return self::REFUSED_KEY;
        }

        if (str_contains($message, 'Model not found') || str_contains($message, 'Model file not found')) {
            return self::UNKNOWN_MODEL;
        }

        if ($provider !== null && preg_match('/model/i', $provider) === 1 && preg_match('/does not exist|not found/i', $provider) === 1) {
            return self::UNKNOWN_MODEL;
        }

        if (str_contains($message, 'Memory required to load the model exceeds free memory available')) {
            return self::NO_MEMORY;
        }

        if ($provider !== null && ($provider === '' || json_decode($provider, true) === ['message' => 'Bad request.'])) {
            return self::UNREACHABLE;
        }

        return null;
    }

    /**
     * Which of BR-8's refusals a failed call is. A call that got no answer in time (cURL's
     * timeout) is a server still working, as on a model's first load; any other call that got no
     * answer means the server stopped answering, as when it is OOM-killed loading a model (TN-15).
     *
     * @return Refusal|null
     */
    public static function classifyFailure(Throwable $e): ?string
    {
        if ($e instanceof TypesenseClientError) {
            return self::classify($e->getMessage());
        }

        return preg_match('/cURL error 28\b|timed out/i', $e->getMessage()) === 1 ? self::SLOW : self::STOPPED;
    }

    /**
     * BR-8's sentence for a refusal.
     *
     * @param Refusal $kind
     */
    public static function sentence(string $kind): string
    {
        return match ($kind) {
            self::REFUSED_KEY => Craft::t('typesense-sync', 'The provider refused the key'),
            self::UNKNOWN_MODEL => Craft::t('typesense-sync', 'The model is not known to the server'),
            self::NO_MEMORY => Craft::t('typesense-sync', 'The server does not have enough memory for this model'),
            self::UNREACHABLE => Craft::t('typesense-sync', 'The provider could not be reached'),
            self::STOPPED => Craft::t('typesense-sync', 'Typesense stopped answering while loading the model; it may have run out of memory'),
            self::SLOW => Craft::t('typesense-sync', 'Typesense is still loading the model; try again in a minute'),
        };
    }

    /**
     * The whole message for a failed trial: BR-8's sentence and what Typesense said, or, for a
     * refusal BR-8 does not name, "Typesense refused the meaning field:" and what it said. The
     * text must already be scrubbed (BR-4).
     *
     * @param Refusal|null $kind
     */
    public static function describe(string $collection, ?string $kind, string $scrubbed): string
    {
        if ($kind === null) {
            return Craft::t('typesense-sync', 'Typesense refused the meaning field: {message}. Nothing was built for "{collection}".', [
                'message' => rtrim($scrubbed, '. '),
                'collection' => $collection,
            ]);
        }

        $message = Craft::t('typesense-sync', '{sentence}. Nothing was built for "{collection}".', [
            'sentence' => self::sentence($kind),
            'collection' => $collection,
        ]);

        return $scrubbed === '' ? $message : $message . ' ' . Craft::t('typesense-sync', 'Typesense said: {message}', ['message' => $scrubbed]);
    }

    /**
     * The whole message for a refused key rotation (BR-7), classified like a trial's (BR-8): the
     * sentence, that the live key was kept, and what Typesense said. The text must already be
     * scrubbed (BR-4).
     *
     * @param Refusal|null $kind
     */
    public static function describeRotation(string $name, ?string $kind, string $scrubbed): string
    {
        $kept = Craft::t('typesense-sync', '{name} keeps its current key.', ['name' => $name]);

        if ($kind === null) {
            return Craft::t('typesense-sync', 'Typesense refused the new key: {message}.', ['message' => rtrim($scrubbed, '. ')]) . ' ' . $kept;
        }

        $message = self::sentence($kind) . '. ' . $kept;

        return $scrubbed === '' ? $message : $message . ' ' . Craft::t('typesense-sync', 'Typesense said: {message}', ['message' => $scrubbed]);
    }

    /**
     * A failed import line as one message: its error and, when the embedding failed, the
     * provider's answer (which may quote the key and the input: scrub it).
     *
     * @param array<string, mixed> $result
     */
    public static function importError(array $result): string
    {
        $message = (string)($result['error'] ?? 'unknown error');
        $embedding = $result['embedding_error'] ?? null;

        if ($embedding !== null) {
            $message .= ' ' . (is_string($embedding) ? $embedding : (string)json_encode($embedding, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        return $message;
    }

    // Internals ---------------------------------------------------------------------------------

    private function refusal(string $collection, Throwable $e): SyncException
    {
        $keys = Secrets::keys($this->settings());
        $message = self::describe($collection, self::classifyFailure($e), Secrets::scrubWith($e->getMessage(), $keys));
        Craft::error($message, TypesenseSync::HANDLE);

        return new SyncException($message, 0, Secrets::causeWith($e, $keys));
    }

    private function refused(string $collection, string $error): SyncException
    {
        $scrubbed = Secrets::scrubWith($error, Secrets::keys($this->settings()));
        $message = self::describe($collection, self::classify($scrubbed), $scrubbed);
        Craft::error($message, TypesenseSync::HANDLE);

        return new SyncException($message);
    }

    /**
     * Delete the trial collection, logging rather than throwing: a server that stopped answering
     * cannot be asked, and the next trial takes a fresh name (TN-6).
     */
    private function delete(string $name): void
    {
        try {
            $this->client()->collections[$name]->delete();
        } catch (ObjectNotFound) {
            // Nothing was made.
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not delete the semantic trial collection %s: %s', $name, Secrets::scrub($e->getMessage(), $this->settings())), TypesenseSync::HANDLE);
        }
    }

    /**
     * Delete a trial collection whose create the client gave up on: the server finishes that
     * create in its own time, so look for the collection once a second, for up to
     * $trialCleanupWait seconds, and delete it when it appears (BR-8). A server that stops
     * answering ends the wait; the utility's orphans line shows anything left (TN-6).
     */
    private function awaitAndDelete(string $name): void
    {
        $deadline = time() + $this->trialCleanupWait;

        do {
            try {
                $this->client()->collections[$name]->retrieve();
                $this->delete($name);

                return;
            } catch (ObjectNotFound) {
                sleep(1);
            } catch (Throwable) {
                break;
            }
        } while (time() < $deadline);

        Craft::warning(sprintf('The semantic trial collection %s was not there to delete after %d s; delete it by hand if it appears.', $name, $this->trialCleanupWait), TypesenseSync::HANDLE);
    }

    /**
     * @throws SyncException when the plugin has no connection.
     */
    private function client(): TypesenseClient
    {
        return TypesenseSync::getInstance()->client->getClient()
            ?? throw new SyncException(Craft::t('typesense-sync', 'Typesense is not configured: set a host and an admin API key.'));
    }

    /**
     * @throws SyncException when the plugin has no connection.
     */
    private function importClient(): TypesenseClient
    {
        return TypesenseSync::getInstance()->client->getImportClient()
            ?? throw new SyncException(Craft::t('typesense-sync', 'Typesense is not configured: set a host and an admin API key.'));
    }

    private function settings(): Settings
    {
        return TypesenseSync::getInstance()->targets->getSettings();
    }
}
