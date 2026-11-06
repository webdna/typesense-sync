<?php

namespace webdna\typesensesync\controllers;

use Craft;
use craft\helpers\UrlHelper;
use DateTimeImmutable;
use DateTimeZone;
use webdna\typesensesync\records\SearchCountRecord;
use webdna\typesensesync\services\Insights;
use webdna\typesensesync\services\Rules;
use webdna\typesensesync\TypesenseSync;
use webdna\typesensesync\web\SectionController;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * A collection's Insights tab (insights spec BR-13, BR-18, BR-19, BR-23): what visitors searched
 * for over 7, 30 or 90 days, and what found nothing, with Add synonym and Add rule beside each
 * search that found nothing.
 *
 * Everything on it is read from Craft: the counts the daily update copied, and when it last ran.
 * Opening it queues an update when the latest is a day old (BR-13), and never waits for one.
 *
 * @since 1.2.0
 */
class InsightsController extends SectionController
{
    /**
     * What the tab shows in place of figures, or STATE_FIGURES.
     */
    public const STATE_OFF = 'off';
    public const STATE_ANALYTICS_OFF = 'analytics-off';
    public const STATE_WAITING = 'waiting';
    public const STATE_STARTED = 'started';
    public const STATE_UNRECORDED = 'unrecorded';
    public const STATE_FIGURES = 'figures';

    protected function kind(): string
    {
        return self::TAB_INSIGHTS;
    }

    /**
     * Insights open for either permission (BR-20); the Add buttons on it show only to someone who
     * manages rules, and their screens check that again.
     */
    protected function permissions(string $actionId): array
    {
        return $actionId === 'index' ? TypesenseSync::SECTION_PERMISSIONS : parent::permissions($actionId);
    }

    /**
     * `admin/typesense/<collection>/insights?days=7|30|90`. A period not offered is the default, 7.
     */
    public function actionIndex(string $collection): Response
    {
        $settings = self::plugin()->targets->getSettings();

        if (!$settings->isConfigured()) {
            return $this->renderUnconfigured();
        }

        $collection = $this->requireCollection($collection);
        $config = $settings->getCollectionConfig($collection);
        $days = (int)$this->request->getQueryParam('days', Insights::PERIODS[0]);
        $days = in_array($days, Insights::PERIODS, true) ? $days : Insights::PERIODS[0];
        $insights = self::plugin()->insights;
        $variables = [
            'days' => $days,
            'periods' => Insights::PERIODS,
            'queued' => false,
            'first' => null,
            'lastUpdated' => null,
            'popular' => [],
            'nohits' => [],
        ];

        if ($config === null || !$config->insights) {
            $state = self::STATE_OFF;
        } elseif (!$settings->isAnalyticsSwitchedOn()) {
            $state = self::STATE_ANALYTICS_OFF;
        } else {
            $variables['queued'] = $insights->queueIfStale($collection);
            $history = $insights->history($collection);
            $variables['first'] = $history['first'] !== null ? new DateTimeImmutable($history['first'], new DateTimeZone('UTC')) : null;
            $variables['lastUpdated'] = $insights->lastUpdated($collection);

            $state = match (true) {
                $history['days'] === 0 => self::STATE_WAITING,
                // The first update is only a starting point (BR-15).
                $history['days'] === 1 => self::STATE_STARTED,
                // Typesense cannot be asked whether it records searches (BR-23).
                !$history['searches'] => self::STATE_UNRECORDED,
                default => self::STATE_FIGURES,
            };

            if ($state === self::STATE_FIGURES) {
                $variables['popular'] = $insights->periodCounts($collection, SearchCountRecord::KIND_POPULAR, $days);
                $variables['nohits'] = $this->withFixes($collection, $insights->periodCounts($collection, SearchCountRecord::KIND_NOHITS, $days));
            }
        }

        return $this->renderTemplate('typesense-sync/insights/_index.twig', [
            'insightsState' => $state,
        ] + $variables + $this->tabVariables($collection, false));
    }

    /**
     * Insights have no rows to delete.
     */
    public function actionDelete(): ?Response
    {
        throw new NotFoundHttpException();
    }

    /**
     * Insights have no order.
     */
    public function actionReorder(): ?Response
    {
        throw new NotFoundHttpException();
    }

    /**
     * Insights cannot be switched on or off here: that is config.
     */
    public function actionToggle(): ?Response
    {
        throw new NotFoundHttpException();
    }

    /**
     * Each search that found nothing, with whether an enabled synonym group or rule already covers
     * it (BR-19), and for someone who manages rules, the addresses of the two prefilled forms.
     *
     * @param list<array{query: string, searches: int, previous: int, change: int|null}> $rows
     * @return list<array<string, mixed>>
     */
    private function withFixes(string $collection, array $rows): array
    {
        $rules = self::plugin()->rules;
        $synonyms = [];
        $ruled = [];

        foreach ($rules->getSynonymGroups($collection) as $group) {
            if ($group->enabled) {
                foreach (array_merge($group->words, $group->isOneWay() ? [(string)$group->root] : []) as $word) {
                    $synonyms[self::fold($word)] = true;
                }
            }
        }

        foreach ($rules->getRules($collection) as $rule) {
            if ($rule->enabled) {
                $ruled[self::fold($rule->query)] = true;
            }
        }

        $manage = self::canManageRules();

        return array_map(fn(array $row) => $row + [
            'hasSynonym' => isset($synonyms[self::fold($row['query'])]),
            'hasRule' => isset($ruled[self::fold($row['query'])]),
            'addSynonymUrl' => $manage ? self::prefillUrl($collection, Rules::KIND_SYNONYMS, ['word' => $row['query']]) : null,
            'addRuleUrl' => $manage ? self::prefillUrl($collection, Rules::KIND_RULES, ['query' => $row['query']]) : null,
        ], $rows);
    }

    /**
     * A new-row form's address with its prefill. cpUrl() takes the query string itself, since
     * nothing may be appended to what it returns.
     *
     * @param array<string, string> $params
     */
    private static function prefillUrl(string $collection, string $kind, array $params): string
    {
        return UrlHelper::cpUrl(sprintf('%s/%s/%s/new', TypesenseSync::SECTION_URI, $collection, $kind), $params);
    }

    /**
     * Searches compare case-insensitively (BR-19): Typesense stores them in lower case, editors
     * type them as they like.
     */
    private static function fold(string $text): string
    {
        return mb_strtolower(trim($text));
    }
}
