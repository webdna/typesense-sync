<?php

namespace webdna\typesensesync\console\controllers;

use Craft;
use craft\helpers\Console;
use Throwable;
use webdna\typesensesync\console\Controller;
use webdna\typesensesync\services\Collections;
use webdna\typesensesync\services\Presets;
use yii\console\ExitCode;

/**
 * Sets up a Typesense server for this site from nothing.
 *
 * Checks the config and the connection, creates the shipped `common_en` stopword set when the
 * server has none, creates or alters every declared collection, pushes its rules, synonyms and
 * presets, applies any analytics rules, and indexes their content. A collection whose picked
 * stopword set is missing fails the run. Safe to run again: apply changes only what differs, and
 * indexing upserts.
 *
 * @since 1.0.0
 */
class SetupController extends Controller
{
    public $defaultAction = 'run';

    /**
     * @var bool Create and alter the collections, but index no documents.
     */
    public bool $skipSync = false;

    public function options($actionID): array
    {
        return array_merge(parent::options($actionID), ['skipSync']);
    }

    /**
     * Check the config and connection, apply every collection with its rules, synonyms and presets, and any
     * analytics rules, then index their content.
     *
     * Refuses, changing nothing, on a config problem, an unreachable server or one older than
     * 30.0, or a search-only key that allows more than search.
     */
    public function actionRun(): int
    {
        // BR-4, BR-24, BR-19, in that order.
        $this->stdout(Craft::t('typesense-sync', 'Configuration') . "\n", Console::BOLD);

        if (!$this->checkConfig()) {
            return ExitCode::CONFIG;
        }

        $handles = array_keys(self::settings()->getCollectionConfigs());

        if ($handles === []) {
            $this->stderr(Craft::t('typesense-sync', 'No collections are declared. Copy one of the configs in examples/config to config/typesense-sync.php.') . "\n", Console::FG_RED);

            return ExitCode::CONFIG;
        }

        $this->stdout('  ' . Craft::t('typesense-sync', 'no problems') . "\n", Console::FG_GREEN);

        if (!$this->checkConnection()) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        // Insights BR-4, BR-5: before the collections, as apply does.
        $ok = $this->applyStopwords(false, null, "\n" . Craft::t('typesense-sync', 'Stopwords'));

        $this->stdout("\n" . Craft::t('typesense-sync', 'Collections') . "\n", Console::BOLD);
        $live = [];
        $searchable = [];

        foreach ($handles as $handle) {
            try {
                $result = self::plugin()->collections->apply($handle);
            } catch (Throwable $e) {
                $this->stderr("  $handle: " . $e->getMessage() . "\n", Console::FG_RED);
                $ok = false;
                continue;
            }

            $failed = in_array($result['action'], [Collections::ACTION_NEEDS_RECREATE, Collections::ACTION_BLOCKED], true);
            $failed
                ? $this->stderr("  $handle: " . $result['message'] . "\n", Console::FG_RED)
                : $this->stdout("  $handle: " . $result['message'] . "\n", $result['action'] === Collections::ACTION_SKIP ? Console::FG_GREY : Console::FG_GREEN);

            if ($failed) {
                $ok = false;
            } elseif ($result['action'] !== Collections::ACTION_SKIP) {
                $live[] = $handle;
            }

            if (!in_array($result['action'], [Collections::ACTION_SKIP, Collections::ACTION_BLOCKED], true)) {
                $searchable[] = $handle;
            }
        }

        // Every searchable collection gets its sets, empty ones too (BR-1, BR-15).
        if ($searchable !== []) {
            $this->stdout("\n" . Craft::t('typesense-sync', 'Rules and synonyms') . "\n", Console::BOLD);

            foreach ($searchable as $handle) {
                try {
                    $result = self::plugin()->rules->apply($handle);
                    $this->stdout("  $handle: " . $result['message'] . "\n", $result['pushed'] ? Console::FG_GREEN : Console::FG_GREY);
                } catch (Throwable $e) {
                    $this->stderr("  $handle: " . $e->getMessage() . "\n", Console::FG_RED);
                    $ok = false;
                }
            }
        }

        // BR-8: the presets every scoped key names.
        $withPresets = array_values(array_filter($searchable, fn(string $handle) => (self::settings()->getCollectionConfig($handle)->presets ?? []) !== []));

        if ($withPresets !== []) {
            $this->stdout("\n" . Craft::t('typesense-sync', 'Presets') . "\n", Console::BOLD);

            foreach ($withPresets as $handle) {
                try {
                    foreach (self::plugin()->presets->apply($handle) as $result) {
                        $this->stdout("  $handle: " . $result['message'] . "\n", $result['action'] === Presets::ACTION_NONE ? Console::FG_GREY : Console::FG_GREEN);
                    }
                } catch (Throwable $e) {
                    $this->stderr("  $handle: " . $e->getMessage() . "\n", Console::FG_RED);
                    $ok = false;
                }
            }
        }

        // After the collections, which a counter rule needs its field in (BR-21). Also when only
        // an insights rule of a collection with insights off is left to delete (TN-6).
        if (self::plugin()->analytics->isEnabled() || self::plugin()->analytics->hasRetired()) {
            $this->stdout("\n" . Craft::t('typesense-sync', 'Analytics') . "\n", Console::BOLD);
            $ok = $this->applyRules() && $ok;

            if (self::settings()->getAnalyticsEventsKey() === '' && array_filter(self::plugin()->analytics->getRules(), fn($rule) => $rule->isCounter()) !== []) {
                $this->stdout('  ! ' . Craft::t('typesense-sync', 'No analytics events key is set, so pages cannot count views. Create one with `craft typesense-sync/analytics/create-events-key`.') . "\n", Console::FG_YELLOW);
            }
        }

        if (!$this->skipSync) {
            $this->stdout("\n" . Craft::t('typesense-sync', 'Indexing') . "\n", Console::BOLD);

            foreach ($live as $handle) {
                $ok = $this->index($handle) && $ok;
            }

            if ($live === []) {
                $this->stdout('  ' . Craft::t('typesense-sync', 'nothing to index') . "\n", Console::FG_GREY);
            }
        }

        $this->stdout("\n");

        if (!$ok) {
            $this->stderr(Craft::t('typesense-sync', 'Setup did not finish cleanly; see above.') . "\n", Console::FG_RED);

            return ExitCode::UNSPECIFIED_ERROR;
        }

        $this->stdout(Craft::t('typesense-sync', 'Done. `craft typesense-sync/collections/status` shows each collection.') . "\n", Console::FG_GREEN);

        return ExitCode::OK;
    }

    /**
     * The server must answer, be 30.0 or later, and any search-only key must allow search and
     * nothing else. Without a search-only key setup carries on: indexing needs only the admin
     * key, but the front end cannot search, so it is said.
     */
    private function checkConnection(): bool
    {
        $this->stdout("\n" . Craft::t('typesense-sync', 'Server') . "\n", Console::BOLD);

        // Covers what serverProblem() does — unconfigured, unreachable, a refused key, < 30.0 —
        // and the search-only key's actions too.
        $test = self::plugin()->client->testConnection();

        if (!$test['ok']) {
            foreach ($test['problems'] as $problem) {
                $this->stderr('  ' . $problem . "\n", Console::FG_RED);
            }

            return false;
        }

        $this->stdout('  ' . Craft::t('typesense-sync', 'Typesense {version}', ['version' => (string)$test['version']]) . "\n", Console::FG_GREEN);

        if (self::settings()->getSearchApiKey() === '') {
            $this->stdout('  ! ' . Craft::t('typesense-sync', 'No search-only API key is set, so pages cannot search. Create one allowing only `documents:search` and enter it in the plugin settings.') . "\n", Console::FG_YELLOW);
        }

        return true;
    }

    private function index(string $handle): bool
    {
        $run = self::plugin()->sync->reindex($handle, null, function(int $indexed) use ($handle): void {
            $this->stdout("\r  $handle: " . Craft::t('typesense-sync', '{count} indexed', ['count' => $indexed]) . '    ');
        });

        $this->stdout("\r  $handle: " . Craft::t('typesense-sync', '{count} documents indexed', ['count' => $run['indexed']]) . "    \n", Console::FG_GREEN);

        return $this->reportRun($run);
    }
}
