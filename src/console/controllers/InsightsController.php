<?php

namespace webdna\typesensesync\console\controllers;

use Craft;
use craft\helpers\Console;
use webdna\typesensesync\console\Controller;
use yii\console\ExitCode;

/**
 * Search insights: the daily update the Insights tab's figures are built from.
 *
 * @since 1.2.0
 */
class InsightsController extends Controller
{
    public $defaultAction = 'update';

    /**
     * Copy today's search counts from Typesense into Craft, for one collection or every collection
     * with insights on. Schedule it once a day; running it again the same day changes nothing.
     *
     * @param string|null $handle A collection handle; every collection with insights on when left out.
     */
    public function actionUpdate(?string $handle = null): int
    {
        if (!$this->checkConfig()) {
            return ExitCode::CONFIG;
        }

        $insights = self::plugin()->insights;

        if ($handle !== null) {
            if (!$this->checkDeclared($handle)) {
                return ExitCode::USAGE;
            }

            if (!in_array($handle, $insights->getCollections(), true)) {
                $this->stderr(Craft::t('typesense-sync', 'Insights are off for “{collection}”; nothing to update.', ['collection' => $handle]) . "\n", Console::FG_RED);

                return ExitCode::USAGE;
            }
        } elseif ($insights->getCollections() === []) {
            $this->stdout(Craft::t('typesense-sync', 'No collection has insights switched on; nothing to update.') . "\n");

            return ExitCode::OK;
        }

        if (!$this->checkServer()) {
            return ExitCode::UNSPECIFIED_ERROR;
        }

        $ok = true;

        foreach ($insights->update($handle) as $result) {
            if ($result['repaired'] !== []) {
                $this->stdout("{$result['collection']}: " . Craft::t('typesense-sync', 'created the missing {names}.', ['names' => implode(', ', $result['repaired'])]) . "\n", Console::FG_YELLOW);
            }

            if ($result['error'] !== null) {
                $this->stderr("{$result['collection']}: " . Craft::t('typesense-sync', 'Nothing was updated: {error}', ['error' => $result['error']]) . "\n", Console::FG_RED);
                $ok = false;
                continue;
            }

            $counts = [
                'day' => $result['day'],
                'popular' => $result['popular'],
                'nohits' => $result['nohits'],
            ];

            $this->stdout("{$result['collection']}: " . ($result['first']
                ? Craft::t('typesense-sync', 'first update, a starting point for {day}: {popular, plural, =1{1 popular search} other{# popular searches}} and {nohits, plural, =1{1 search} other{# searches}} with no results. Figures start from the next update.', $counts)
                : Craft::t('typesense-sync', 'updated for {day}: {popular, plural, =1{1 popular search} other{# popular searches}} and {nohits, plural, =1{1 search} other{# searches}} with no results.', $counts)) . "\n", Console::FG_GREEN);
        }

        return self::exit($ok);
    }
}
