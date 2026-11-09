<?php

namespace webdna\typesensesync\console\controllers;

use Craft;
use craft\helpers\Console;
use craft\helpers\Json;
use Throwable;
use webdna\typesensesync\console\Controller;
use webdna\typesensesync\helpers\Secrets;
use webdna\typesensesync\services\Collections;
use webdna\typesensesync\services\Presets;
use webdna\typesensesync\services\Rules;
use webdna\typesensesync\services\Stopwords;
use webdna\typesensesync\TypesenseSync;
use yii\console\ExitCode;

/**
 * Shows, creates, alters and rebuilds the declared collections.
 *
 * @since 1.0.0
 */
class CollectionsController extends Controller
{
    public $defaultAction = 'status';

    /**
     * @var string|null One collection handle. Defaults to every declared collection; required by
     * recreate.
     */
    public ?string $collection = null;

    /**
     * @var bool Say what apply would send, and send nothing.
     */
    public bool $dryRun = false;

    /**
     * @var bool Send a rotated provider key to the live meaning field, and do nothing else.
     * Refused when anything but the key has changed: rebuild instead.
     */
    public bool $semanticKey = false;

    /**
     * @var array<string, array{state: string, set: ?string, message: ?string}> Each collection's
     * stopword pick, read once for status.
     */
    private array $stopwordStates = [];

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), match ($actionID) {
            'apply' => ['collection', 'dryRun', 'semanticKey'],
            'recreate' => ['collection', 'confirm'],
            default => ['collection'],
        });
    }

    /**
     * Compare each declared schema with the live collection. Changes nothing.
     */
    public function actionStatus(): int
    {
        $configOk = $this->checkConfig();
        $handles = $this->handles($this->collection);

        if ($handles === null) {
            return ExitCode::USAGE;
        }

        if (!$this->checkServer()) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $ok = true;

        try {
            $this->stopwordStates = self::plugin()->stopwords->states();
        } catch (Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);
            $this->stopwordStates = [];
            $ok = false;
        }

        foreach ($handles as $handle) {
            $ok = $this->status($handle) && $ok;
        }

        $this->stdout("\n");

        return $configOk ? self::exit($ok) : ExitCode::CONFIG;
    }

    /**
     * Create missing collections, or alter live ones in place to match the config, then push their
     * sets, presets and analytics rules. Creates the shipped `common_en` stopword set when the
     * server has none, and fails when a collection's picked stopword set is missing. Run it on
     * every deploy, after `craft up`.
     *
     * Never reindexes; says when one is needed. --dry-run prints what would be sent.
     *
     * --semantic-key does only one thing: sends each meaning field's rotated provider key to the
     * live collection, re-embedding nothing (with --collection, that collection's alone).
     */
    public function actionApply(): int
    {
        // BR-16.
        if (!$this->checkConfig()) {
            return ExitCode::CONFIG;
        }

        $handles = $this->handles($this->collection);

        if ($handles === null) {
            return ExitCode::USAGE;
        }

        if (!$this->checkServer()) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        // Semantic BR-7: a key rotation is not a schema change, so nothing else runs with it.
        if ($this->semanticKey) {
            $ok = true;

            foreach ($handles as $handle) {
                $ok = $this->rotateKey($handle) && $ok;
            }

            return self::exit($ok);
        }

        // Insights BR-4, BR-5: first, so a missing common_en pick heals itself before anything
        // else, and a run with any other missing pick exits 1.
        $ok = $this->applyStopwords($this->dryRun, $handles, Craft::t('typesense-sync', 'Stopwords'));

        foreach ($handles as $handle) {
            $ok = $this->apply($handle) && $ok;
        }

        // BR-24: this is the deploy step, so it applies the analytics rules too (declared and
        // insights), after the collections and presets, since a counter needs its field in the
        // live collection. With --collection, only that collection's.
        $analytics = self::plugin()->analytics;

        if ($analytics->isEnabled() || $analytics->hasRetired()) {
            $ok = $this->applyRules($this->dryRun, $this->collection, Craft::t('typesense-sync', 'Analytics')) && $ok;
        }

        return self::exit($ok);
    }

    /**
     * Rebuild a collection and every collection joining into it, then swap their aliases.
     *
     * Each is built into a new version while search keeps answering from the current one. The
     * handle must be typed to confirm, or given with --confirm.
     */
    public function actionRecreate(): int
    {
        // BR-15; the typed handle is BR-22.
        if ($this->collection === null) {
            $this->stderr(Craft::t('typesense-sync', 'Name the collection to recreate with --collection.') . "\n", Console::FG_RED);

            return ExitCode::USAGE;
        }

        $handle = $this->collection;

        if (!$this->checkDeclared($handle)) {
            return ExitCode::USAGE;
        }

        if (!$this->checkConfig()) {
            return ExitCode::CONFIG;
        }

        if (!$this->checkServer()) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $collections = self::plugin()->collections;

        try {
            $current = $collections->getActiveCollectionName($handle);
            $dependants = $collections->getDependants($handle);
        } catch (Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout(Craft::t('typesense-sync', 'Recreating “{collection}” (live: {current}).', [
            'collection' => $handle,
            'current' => $current ?? Craft::t('typesense-sync', 'not created yet'),
        ]) . "\n");

        if ($dependants !== []) {
            $this->stdout(Craft::t('typesense-sync', 'Joined into by {dependants}, rebuilt in the same run so their joins keep answering.', [
                'dependants' => implode(', ', $dependants),
            ]) . "\n", Console::FG_YELLOW);
        }

        $question = Craft::t('typesense-sync', 'Each is built into a new version and reindexed, then the aliases move and the old versions are dropped.');

        if (!$this->confirmByHandle($handle, $question)) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $building = null;

        try {
            $rows = $collections->recreate($handle, function(string $collection, int $indexed, string $target) use (&$building): void {
                if ($collection !== $building) {
                    $this->stdout(($building === null ? '' : "\n") . "  $collection\n", Console::BOLD);
                    $building = $collection;
                }

                $this->stdout("\r    " . Craft::t('typesense-sync', '{count} indexed ({target})', ['count' => $indexed, 'target' => $target]) . '    ');
            });
        } catch (Throwable $e) {
            $this->stderr("\n" . $e->getMessage() . "\n", Console::FG_RED);
            $this->stderr(Craft::t('typesense-sync', 'No alias was moved; search still answers from the current versions.') . "\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout("\n");
        $ok = true;

        foreach ($rows as $row) {
            $this->stdout(Craft::t('typesense-sync', '{collection}: {from} → {to}, {indexed} documents, {resynced} re-synced after the swap', [
                'collection' => $row['collection'],
                'from' => $row['from'] ?? '-',
                'to' => $row['to'],
                'indexed' => $row['indexed'],
                'resynced' => $row['resynced'],
            ]) . "\n", Console::FG_GREEN);

            if ($row['rejected'] > 0) {
                $this->stderr('  ' . Craft::t('typesense-sync', '{count} documents were rejected by Typesense; the typesense-sync log names them.', [
                    'count' => $row['rejected'],
                ]) . "\n", Console::FG_RED);
                $ok = false;
            }
        }

        return self::exit($ok);
    }

    private function status(string $handle): bool
    {
        $semantic = null;

        try {
            $config = self::settings()->getCollectionConfig($handle);
            $alias = $config?->getName() ?? $handle;
            $semantic = $config?->semantic?->describe();
        } catch (Throwable $e) {
            $alias = $e->getMessage();
        }

        $this->stdout("\n$handle ", Console::BOLD);
        $this->stdout("($alias)\n");

        // Semantic BR-15; a rebuild it needs shows with the schema's reasons (BR-6).
        if ($semantic !== null) {
            $this->stdout("  $semantic\n");
        }

        try {
            $diff = self::plugin()->collections->diff($handle);
        } catch (Throwable $e) {
            $this->stderr('  ' . $e->getMessage() . "\n", Console::FG_RED);

            return false;
        }

        if (!$diff['exists']) {
            $this->stdout('  ' . Craft::t('typesense-sync', 'not created yet; apply would create {count} fields', ['count' => count($diff['added'])]) . "\n", Console::FG_YELLOW);
        } else {
            $this->stdout('  ' . Craft::t('typesense-sync', 'alias → {collection}, {count} documents', [
                'collection' => (string)$diff['collection'],
                'count' => $diff['documents'],
            ]) . "\n");
            $this->schemaStatus($handle, $diff);
        }

        $setsOk = $this->setsStatus($handle, $diff);
        $presetsOk = $this->presetsStatus($handle);

        return $this->stopwordsStatus($handle) && $presetsOk && $setsOk;
    }

    /**
     * The collection's stopword pick: none, the set, or BR-5's missing message, which fails the
     * status (insights BR-5).
     */
    private function stopwordsStatus(string $handle): bool
    {
        $row = $this->stopwordStates[$handle] ?? null;

        if ($row === null) {
            return true;
        }

        $line = '  ' . Craft::t('typesense-sync', 'stopwords: {pick}', ['pick' => Stopwords::describeState($row)]) . "\n";

        if ($row['state'] === Stopwords::STATE_MISSING) {
            $this->stderr($line, Console::FG_RED);

            return false;
        }

        $this->stdout($line, $row['state'] === Stopwords::STATE_SET ? Console::FG_GREEN : Console::FG_GREY);

        return true;
    }

    /**
     * Each declared preset against the server, and those under the collection's name it does not
     * declare (BR-8).
     */
    private function presetsStatus(string $handle): bool
    {
        try {
            $state = self::plugin()->presets->state($handle);
        } catch (Throwable $e) {
            $this->stderr('  ' . $e->getMessage() . "\n", Console::FG_RED);

            return false;
        }

        foreach ($state['presets'] as $preset) {
            $this->stdout('  ' . $preset['name'] . ': ' . Presets::describeState($preset['state']) . "\n", match ($preset['state']) {
                Presets::STATE_IN_STEP => Console::FG_GREEN,
                Presets::STATE_REFUSED => Console::FG_RED,
                default => Console::FG_YELLOW,
            });
        }

        if ($state['unmanaged'] !== []) {
            $this->stdout('  ' . Craft::t('typesense-sync', 'presets not in config: {names}', ['names' => implode(', ', $state['unmanaged'])]) . "\n", Console::FG_GREY);
        }

        return true;
    }

    /**
     * @param array<string, mixed> $diff
     */
    private function schemaStatus(string $handle, array $diff): void
    {
        if ($diff['upToDate']) {
            $this->stdout('  ' . Craft::t('typesense-sync', 'up to date') . "\n", Console::FG_GREEN);

            return;
        }

        foreach ($diff['added'] as $name) {
            $this->stdout("  + $name\n", Console::FG_GREEN);
        }

        foreach ($diff['dropped'] as $name) {
            $this->stdout("  - $name\n", Console::FG_RED);
        }

        foreach ($diff['changed'] as $name => $change) {
            $this->stdout(sprintf("  ~ %s  %s → %s\n", $name, Json::encode($change['from']), Json::encode($change['to'])), Console::FG_YELLOW);
        }

        foreach ($diff['missingLinks'] as $set) {
            $this->stdout('  + ' . Craft::t('typesense-sync', 'Link {set}', ['set' => $set]) . "\n", Console::FG_GREEN);
        }

        if ($diff['needsRecreate']) {
            foreach ($diff['recreateReasons'] as $reason) {
                $this->stdout("  ! $reason\n", Console::FG_RED);
            }

            $this->stdout('  ' . Craft::t('typesense-sync', 'Needs `craft typesense-sync/collections/recreate --collection={collection}`; apply cannot make this change.', [
                'collection' => $handle,
            ]) . "\n", Console::FG_RED);
        }
    }

    /**
     * Each owned set's state against Craft's rows, and any set linked that the plugin does not own
     * (BR-3, BR-14).
     *
     * @param array<string, mixed> $diff
     */
    private function setsStatus(string $handle, array $diff): bool
    {
        try {
            $states = self::plugin()->rules->state($handle);
        } catch (Throwable $e) {
            $this->stderr('  ' . $e->getMessage() . "\n", Console::FG_RED);

            return false;
        }

        foreach ($states as $kind => $row) {
            $this->stdout('  ' . $row['name'] . ': ' . Rules::describeState($row) . "\n", match ($row['state']) {
                Rules::STATE_IN_STEP => Console::FG_GREEN,
                Rules::STATE_UNKNOWN => Console::FG_RED,
                default => Console::FG_YELLOW,
            });
        }

        if ($diff['foreignLinks'] !== []) {
            $this->stdout('  ' . Craft::t('typesense-sync', 'also linked: {sets}', ['sets' => implode(', ', $diff['foreignLinks'])]) . "\n", Console::FG_GREY);
        }

        return true;
    }

    private function apply(string $handle): bool
    {
        $this->stdout("$handle: ", Console::BOLD);

        try {
            $result = self::plugin()->collections->apply($handle, $this->dryRun);
        } catch (Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);

            return false;
        }

        $failed = in_array($result['action'], [Collections::ACTION_NEEDS_RECREATE, Collections::ACTION_BLOCKED], true);

        if ($failed) {
            $this->stderr($result['message'] . "\n", Console::FG_RED);

            // The rules and presets do not depend on the schema, so they still go live.
            $this->applySets($handle, $result['action']);
            $this->applyPresets($handle, $result['action']);

            return false;
        }

        $quiet = in_array($result['action'], [Collections::ACTION_NONE, Collections::ACTION_SKIP], true);
        $this->stdout($result['message'] . "\n", $quiet ? Console::FG_GREY : Console::FG_GREEN);

        if ($this->dryRun && $result['payload'] !== null) {
            // The result's payload already masks the provider key; the scrubber is the second
            // lock, since this lands in deploy logs (BR-4).
            $this->stdout(Secrets::scrub(Json::encode($result['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), TypesenseSync::getInstance()->targets->getSettings()) . "\n", Console::FG_GREY);
        }

        if (!$this->dryRun && $result['reindex']) {
            $this->stdout('  ' . Craft::t('typesense-sync', 'Run `craft typesense-sync/sync --collection={collection}` so every document has the new fields.', [
                'collection' => $handle,
            ]) . "\n", Console::FG_YELLOW);
        }

        $setsOk = $this->applySets($handle, $result['action']);

        return $this->applyPresets($handle, $result['action']) && $setsOk;
    }

    /**
     * Send one collection's rotated provider key (semantic BR-7). A collection without a provider
     * key is skipped quietly; a changed meaning field or a refused key fails the run.
     */
    private function rotateKey(string $handle): bool
    {
        $this->stdout("$handle: ", Console::BOLD);

        try {
            $result = self::plugin()->collections->rotateKey($handle, $this->dryRun);
        } catch (Throwable $e) {
            $this->stderr($e->getMessage() . "\n", Console::FG_RED);

            return false;
        }

        if ($result['action'] === Collections::ACTION_BLOCKED) {
            $this->stderr($result['message'] . "\n", Console::FG_RED);

            return false;
        }

        $this->stdout($result['message'] . "\n", $result['action'] === Collections::ACTION_SKIP ? Console::FG_GREY : Console::FG_GREEN);

        if ($this->dryRun && $result['payload'] !== null) {
            // Masked in the result; scrubbed again since this lands in deploy logs (BR-4).
            $this->stdout(Secrets::scrub(Json::encode($result['payload'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), TypesenseSync::getInstance()->targets->getSettings()) . "\n", Console::FG_GREY);
        }

        return true;
    }

    /**
     * Push each declared preset that is missing or differs (BR-8). A preset breaking BR-9 is never
     * sent; checkConfig() has already refused the run for it, so that line is only ever a dry run's.
     */
    private function applyPresets(string $handle, string $action): bool
    {
        if (in_array($action, [Collections::ACTION_SKIP, Collections::ACTION_BLOCKED], true)) {
            return true;
        }

        try {
            $results = self::plugin()->presets->apply($handle, $this->dryRun);
        } catch (Throwable $e) {
            $this->stderr('  ' . $e->getMessage() . "\n", Console::FG_RED);

            return false;
        }

        $ok = true;

        foreach ($results as $result) {
            if ($result['action'] === Presets::ACTION_REFUSED) {
                $this->stderr('  ' . $result['message'] . "\n", Console::FG_RED);
                $ok = false;
            } else {
                $this->stdout('  ' . $result['message'] . "\n", $result['action'] === Presets::ACTION_NONE ? Console::FG_GREY : Console::FG_GREEN);
            }
        }

        return $ok;
    }

    /**
     * Push the collection's rule and synonym sets when Typesense's differ from Craft's (BR-15).
     * Nothing to do where apply left no live collection to search.
     */
    private function applySets(string $handle, string $action): bool
    {
        if (in_array($action, [Collections::ACTION_SKIP, Collections::ACTION_BLOCKED], true)) {
            return true;
        }

        try {
            $result = self::plugin()->rules->apply($handle, $this->dryRun);
        } catch (Throwable $e) {
            $this->stderr('  ' . $e->getMessage() . "\n", Console::FG_RED);

            return false;
        }

        $this->stdout('  ' . $result['message'] . "\n", $result['pushed'] ? Console::FG_GREEN : Console::FG_GREY);

        return true;
    }
}
