<?php

namespace webdna\typesensesync\console;

use Craft;
use craft\console\Controller as CraftController;
use craft\helpers\Console;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\services\Analytics;
use webdna\typesensesync\services\Stopwords;
use webdna\typesensesync\TypesenseSync;
use yii\console\ExitCode;

/**
 * What the plugin's console commands share: the settings, the checks every command makes before
 * it touches the server, and the typed-handle confirmation (BR-22).
 *
 * Every refusal is printed to stderr and answered with a non-zero exit code, so a deploy script
 * stops on it: `ExitCode::CONFIG` for a config problem (BR-4), `ExitCode::USAGE` for an
 * undeclared collection, `ExitCode::UNSPECIFIED_ERROR` for the server or a failed run.
 *
 * Lives outside `console/controllers/` so Craft does not offer it as a command.
 *
 * @since 1.0.0
 */
abstract class Controller extends CraftController
{
    /**
     * @var string|null The collection handle, typed to confirm a destructive command without the
     * prompt — for a script, or with `--interactive=0`.
     */
    public ?string $confirm = null;

    protected static function plugin(): TypesenseSync
    {
        $plugin = TypesenseSync::getInstance();
        assert($plugin !== null);

        return $plugin;
    }

    protected static function settings(): Settings
    {
        return self::plugin()->targets->getSettings();
    }

    /**
     * Print the config's problems (BR-4) and warnings (BR-5). False when there is a problem.
     */
    protected function checkConfig(): bool
    {
        $settings = self::settings();

        foreach ($settings->getWarnings() as $warning) {
            $this->stdout('  ! ' . $warning . "\n", Console::FG_YELLOW);
        }

        $problems = $settings->getProblems();

        if ($problems === []) {
            return true;
        }

        $this->stderr(Craft::t('typesense-sync', 'The configuration has problems; nothing was changed:') . "\n", Console::FG_RED);

        foreach ($problems as $problem) {
            $this->stderr('  - ' . $problem . "\n", Console::FG_RED);
        }

        return false;
    }

    /**
     * Refuse an unconfigured, unreachable or pre-30.0 server (BR-24). False when refused.
     */
    protected function checkServer(): bool
    {
        $problem = self::plugin()->client->serverProblem();

        if ($problem === null) {
            return true;
        }

        $this->stderr($problem . "\n", Console::FG_RED);

        return false;
    }

    /**
     * Whether a collection handle is declared; says which are when it is not.
     */
    protected function checkDeclared(string $handle): bool
    {
        if (self::settings()->getCollectionConfig($handle) !== null) {
            return true;
        }

        $declared = array_keys(self::settings()->getCollectionConfigs());

        $this->stderr(Craft::t('typesense-sync', 'No collection “{collection}” is declared in config/typesense-sync.php. Declared: {declared}.', [
            'collection' => $handle,
            'declared' => $declared === [] ? Craft::t('typesense-sync', '(none)') : implode(', ', $declared),
        ]) . "\n", Console::FG_RED);

        return false;
    }

    /**
     * The handles a command runs over: the one asked for, or every declared collection. Null,
     * with the reason printed, when the one asked for is not declared.
     *
     * @return string[]|null
     */
    protected function handles(?string $only): ?array
    {
        if ($only !== null) {
            return $this->checkDeclared($only) ? [$only] : null;
        }

        return array_keys(self::settings()->getCollectionConfigs());
    }

    /**
     * Confirm a destructive command by having the collection handle typed (BR-22), from
     * `--confirm` or the prompt. Anything else refuses; nothing has changed when it does.
     */
    protected function confirmByHandle(string $handle, string $question): bool
    {
        $typed = $this->confirm ?? $this->prompt($question . ' ' . Craft::t('typesense-sync', 'Type “{collection}” to confirm:', [
            'collection' => $handle,
        ]));

        if ($typed === $handle) {
            return true;
        }

        $this->stderr(Craft::t('typesense-sync', 'Confirmation did not match “{collection}”. Nothing was changed.', [
            'collection' => $handle,
        ]) . "\n", Console::FG_RED);

        return false;
    }

    /**
     * Print what a reindex did not write. False when anything was rejected or failed, which is a
     * failed run: the documents are missing from search.
     *
     * @param array{indexed: int, rejected: int, failed: int} $run
     */
    protected function reportRun(array $run): bool
    {
        if ($run['rejected'] > 0) {
            $this->stderr('  ' . Craft::t('typesense-sync', '{count} documents were rejected by Typesense; the typesense-sync log names them.', [
                'count' => $run['rejected'],
            ]) . "\n", Console::FG_RED);
        }

        if ($run['failed'] > 0) {
            $this->stderr('  ' . Craft::t('typesense-sync', '{count} documents could not be written; the typesense-sync log says why.', [
                'count' => $run['failed'],
            ]) . "\n", Console::FG_RED);
        }

        return $run['rejected'] === 0 && $run['failed'] === 0;
    }

    /**
     * Apply the declared analytics rules, printing one line per rule. False when any rule is
     * blocked or the server fails, which is a failed run.
     *
     * @param string|null $collection Only this collection's rules; every rule when null.
     * @param string|null $heading Printed first, and only when there is a line to print under it.
     */
    protected function applyRules(bool $dryRun = false, ?string $collection = null, ?string $heading = null): bool
    {
        try {
            $results = self::plugin()->analytics->apply($dryRun, $collection);
        } catch (SyncException $e) {
            if ($heading !== null) {
                $this->stdout($heading . "\n", Console::BOLD);
            }

            $this->stderr('  ' . $e->getMessage() . "\n", Console::FG_RED);

            return false;
        }

        if ($heading !== null && $results !== []) {
            $this->stdout($heading . "\n", Console::BOLD);
        }

        $ok = true;

        foreach ($results as $result) {
            if ($result['action'] === Analytics::ACTION_BLOCKED) {
                $this->stderr("  {$result['handle']}: {$result['message']}\n", Console::FG_RED);
                $ok = false;
            } else {
                $this->stdout("  {$result['handle']}: {$result['message']}\n", $result['action'] === Analytics::ACTION_NONE ? Console::FG_GREY : Console::FG_GREEN);
            }
        }

        return $ok;
    }

    /**
     * The stopwords step of apply and setup, run first (insights BR-4, BR-5): create the shipped
     * `common_en` when the server has none, then name each collection whose picked set the server
     * does not hold, since every search on it fails. A collection picking nothing, or a set that
     * exists, prints nothing. In a dry run a `common_en` that would be created counts as there.
     *
     * @param string[]|null $handles Only these collections' picks; every declared one when null.
     * @param string|null $heading Printed first, and only when there is a line to print under it.
     * @return bool False when the shipped set could not be created or any pick is missing: the
     * run exits 1, so a deploy fails loudly.
     * @since 1.2.0
     */
    protected function applyStopwords(bool $dryRun = false, ?array $handles = null, ?string $heading = null): bool
    {
        $stopwords = self::plugin()->stopwords;
        $lines = [];

        try {
            $created = $stopwords->ensureShipped($dryRun);
            $sets = $stopwords->getSets();
            $states = $stopwords->states($sets + ($created ? [Stopwords::COMMON_EN => Stopwords::shippedSet()] : []));
        } catch (SyncException $e) {
            $this->printLines($heading, [[$e->getMessage(), false]]);

            return false;
        }

        if ($created) {
            $lines[] = [Craft::t('typesense-sync', $dryRun ? 'Would create {name} with its {count} shipped words.' : 'Created {name} with its {count} shipped words.', [
                'name' => Stopwords::COMMON_EN,
                'count' => count(Stopwords::COMMON_EN_WORDS),
            ]), true];
        }

        $ok = true;

        foreach ($states as $handle => $row) {
            if ($row['state'] === Stopwords::STATE_MISSING && ($handles === null || in_array($handle, $handles, true))) {
                $lines[] = ["$handle: " . Craft::t('typesense-sync', 'stopwords: {pick}', ['pick' => Stopwords::describeState($row)]), false];
                $ok = false;
            }
        }

        $this->printLines($heading, $lines);

        return $ok;
    }

    /**
     * Print a heading (when there is a line under it) and each line, indented: a good line to
     * stdout in green, a failure to stderr in red.
     *
     * @param list<array{0: string, 1: bool}> $lines Each line's text and whether it is good news.
     */
    private function printLines(?string $heading, array $lines): void
    {
        if ($lines === []) {
            return;
        }

        if ($heading !== null) {
            $this->stdout($heading . "\n", Console::BOLD);
        }

        foreach ($lines as [$text, $good]) {
            $good ? $this->stdout("  $text\n", Console::FG_GREEN) : $this->stderr("  $text\n", Console::FG_RED);
        }
    }

    /**
     * @return int An `ExitCode` constant.
     */
    protected static function exit(bool $ok): int
    {
        return $ok ? ExitCode::OK : ExitCode::UNSPECIFIED_ERROR;
    }
}
