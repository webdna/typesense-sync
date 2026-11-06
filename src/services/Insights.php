<?php

namespace webdna\typesensesync\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Throwable;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\ObjectNotFound;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\jobs\UpdateInsights;
use webdna\typesensesync\models\AnalyticsRule;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\records\InsightsUpdateRecord;
use webdna\typesensesync\records\SearchCountRecord;
use webdna\typesensesync\TypesenseSync;

/**
 * Search insights: the daily copy of Typesense's search counts into Craft, and the period figures
 * the Insights tab shows.
 *
 * Typesense keeps one running all-time count per search, with no dates. So once a day the update
 * reads each insights collection's two lists (popular searches and searches with no results) and
 * stores, per search, the count it read (`total`) and the growth since the previous update
 * (`added`). A period's figure is the sum of `added` over its days, never anything from `total`:
 * Typesense restarts a search's count when it drops off its list (BR-14).
 *
 * The update only ever runs in the console or the queue: reading a large list would hang a CP
 * request. The lists hold every visitor's search terms, so they are read here with the admin key
 * and never from the browser.
 *
 * @since 1.2.0
 */
class Insights extends Component
{
    /**
     * Days of counts kept; older rows are deleted by each update (BR-17).
     */
    public const RETENTION_DAYS = 400;

    /**
     * The periods the Insights tab offers, in days (BR-18).
     */
    public const PERIODS = [7, 30, 90];

    /**
     * Searches listed per table (BR-18).
     */
    public const LIST_LIMIT = 50;

    /**
     * How old the latest update may be before opening Insights queues another (BR-13).
     */
    public const STALE_AFTER = '24 hours';

    /**
     * Rows read from a list per request: Typesense's largest page.
     */
    private const PAGE_SIZE = 250;

    /**
     * Which kind of count each insights rule's list holds.
     */
    private const KINDS = [
        AnalyticsRule::INSIGHTS_POPULAR => SearchCountRecord::KIND_POPULAR,
        AnalyticsRule::INSIGHTS_NO_HITS => SearchCountRecord::KIND_NOHITS,
    ];

    /**
     * The collections with insights on, by handle.
     *
     * @return string[]
     */
    public function getCollections(): array
    {
        $collections = [];

        foreach ($this->settings()->getInsightsRules() as $rule) {
            $collections[$rule->collection] = true;
        }

        return array_keys($collections);
    }

    /**
     * Copy today's counts for one collection with insights on, or for each of them (BR-12).
     *
     * A collection's first update is a starting point, every `added` 0 (BR-15). A later one
     * compares each search with the collection's previous update day (BR-14). A second run on
     * the same day rewrites that day against the same previous day, so the result is the same
     * however often it runs (BR-16). Both lists are read before anything is written, so a
     * collection Typesense cannot serve keeps the figures it had (TN-14). Rows older than
     * RETENTION_DAYS are deleted (BR-17).
     *
     * Before reading, a missing insights rule or list is created, and one that exists is left as
     * it is (BR-25), so a rule deleted in the dashboard, or never applied, does not stop the
     * figures. Nothing is repaired with analytics switched off: no collection has insights then.
     *
     * @param DateTimeInterface|null $today The day to record, in UTC; now when null. A test hook.
     * @return list<array{collection: string, day: string, first: bool, popular: int, nohits: int, repaired: string[], error: string|null}>
     *         One per collection: the searches written of each kind, the server names created
     *         first, or why nothing was written.
     */
    public function update(?string $handle = null, ?DateTimeInterface $today = null): array
    {
        $day = self::day($today);
        $results = [];

        foreach ($this->rulesByCollection($handle) as $collection => $rules) {
            $result = ['collection' => $collection, 'day' => $day, 'first' => false, 'popular' => 0, 'nohits' => 0, 'repaired' => [], 'error' => null];

            try {
                $result['repaired'] = TypesenseSync::getInstance()->analytics->ensureInsights($collection);
                $read = [];

                foreach ($rules as $ruleHandle => $rule) {
                    $read[self::KINDS[$ruleHandle]] = $this->readList($rule);
                }

                $result['first'] = $this->write($collection, $day, $read);

                foreach ($read as $kind => $totals) {
                    $result[$kind] = count($totals);
                }
            } catch (SyncException $e) {
                $result['error'] = $e->getMessage();
            }

            $results[] = $result;
        }

        $this->deleteExpired($day);

        return $results;
    }

    /**
     * A collection's searches of one kind over the `$days` ending today, most searched first, ties
     * alphabetical, with the same figure for the period before (BR-18). A search not made in the
     * period is not listed. `change` is the percentage on the period before, or null for a search
     * that period did not have (*New*).
     *
     * @param string $kind SearchCountRecord::KIND_POPULAR or KIND_NOHITS.
     * @param DateTimeInterface|null $today The period's last day, in UTC; now when null.
     * @return list<array{query: string, searches: int, previous: int, change: int|null}>
     */
    public function periodCounts(string $handle, string $kind, int $days, ?DateTimeInterface $today = null, int $limit = self::LIST_LIMIT): array
    {
        $end = self::date($today);
        $days = max(1, $days);
        $from = $end->modify(sprintf('-%d days', $days - 1))->format('Y-m-d');
        $before = [$end->modify(sprintf('-%d days', 2 * $days - 1))->format('Y-m-d'), $end->modify(sprintf('-%d days', $days))->format('Y-m-d')];

        $rows = (new Query())
            ->select(['query', 'searches' => 'SUM([[added]])'])
            ->from(SearchCountRecord::TABLE)
            ->where(['collection' => $handle, 'kind' => $kind])
            ->andWhere(['between', 'day', $from, $end->format('Y-m-d')])
            ->groupBy(['query'])
            ->having('SUM([[added]]) > 0')
            ->orderBy(['searches' => SORT_DESC, 'query' => SORT_ASC])
            ->limit($limit)
            ->all();

        if ($rows === []) {
            return [];
        }

        $previous = (new Query())
            ->select(['searches' => 'SUM([[added]])', 'query'])
            ->from(SearchCountRecord::TABLE)
            ->where(['collection' => $handle, 'kind' => $kind, 'query' => array_column($rows, 'query')])
            ->andWhere(['between', 'day', $before[0], $before[1]])
            ->groupBy(['query'])
            ->indexBy('query')
            ->column();

        $counts = [];

        foreach ($rows as $row) {
            $query = (string)$row['query'];
            $searches = (int)$row['searches'];
            $earlier = (int)($previous[$query] ?? 0);

            $counts[] = [
                'query' => $query,
                'searches' => $searches,
                'previous' => $earlier,
                'change' => $earlier > 0 ? (int)round(($searches - $earlier) / $earlier * 100) : null,
            ];
        }

        return $counts;
    }

    /**
     * When the collection's figures were last updated, or null before its first update. Read
     * from Craft, never Typesense.
     */
    public function lastUpdated(string $handle): ?DateTime
    {
        $value = (new Query())
            ->from(InsightsUpdateRecord::TABLE)
            ->where(['collection' => $handle])
            ->max('[[dateUpdated]]');

        return $value ? (DateTimeHelper::toDateTime($value) ?: null) : null;
    }

    /**
     * What a collection's updates so far add up to, for the Insights tab's empty states (BR-23):
     * the first day an update ran (null before any), on how many days one ran, and whether any
     * has ever found a search. Read from Craft, never Typesense.
     *
     * @return array{first: string|null, days: int, searches: bool}
     */
    public function history(string $handle): array
    {
        $updates = (new Query())
            ->select(['first' => 'MIN([[day]])', 'days' => 'COUNT(*)'])
            ->from(InsightsUpdateRecord::TABLE)
            ->where(['collection' => $handle])
            ->one();

        return [
            'first' => is_array($updates) && $updates['first'] !== null ? (string)$updates['first'] : null,
            'days' => is_array($updates) ? (int)$updates['days'] : 0,
            'searches' => (new Query())->from(SearchCountRecord::TABLE)->where(['collection' => $handle])->exists(),
        ];
    }

    /**
     * Queue one update of the collection when its latest is older than a day, or it has never
     * had one (BR-13). Opening Insights calls this; the page renders from Craft either way. Only
     * one job is queued per collection however often the page is opened: a cache lock held for
     * the job's TTR, by which time the job has run or is retrying on its own.
     *
     * @param DateTimeInterface|null $now A test hook; now when null.
     * @return bool Whether this call queued a job.
     */
    public function queueIfStale(string $handle, ?DateTimeInterface $now = null): bool
    {
        $now = $now === null ? new DateTimeImmutable('now') : DateTimeImmutable::createFromInterface($now);
        $last = $this->lastUpdated($handle);

        if ($last !== null && $last > $now->modify('-' . self::STALE_AFTER)) {
            return false;
        }

        if (!Craft::$app->getCache()->add(self::lockKey($handle), true, UpdateInsights::TTR)) {
            return false;
        }

        Craft::$app->getQueue()->push(new UpdateInsights(['collection' => $handle]));

        return true;
    }

    /**
     * The cache key of the lock that keeps opening Insights from queueing a second update.
     */
    public static function lockKey(string $handle): string
    {
        return TypesenseSync::HANDLE . ':insights-update:' . $handle;
    }

    /**
     * Store one collection's lists for a day, all or nothing. True when this is the collection's
     * first update.
     *
     * @param array<string, array<string, int>> $read Kind => query => total.
     */
    private function write(string $collection, string $day, array $read): bool
    {
        $previousDay = (new Query())
            ->from(InsightsUpdateRecord::TABLE)
            ->where(['collection' => $collection])
            ->andWhere(['<', 'day', $day])
            ->max('[[day]]');
        $first = $previousDay === null;

        $transaction = Craft::$app->getDb()->beginTransaction();

        try {
            foreach ($read as $kind => $totals) {
                $before = $first ? [] : (new Query())
                    ->select(['total', 'query'])
                    ->from(SearchCountRecord::TABLE)
                    ->where(['collection' => $collection, 'kind' => $kind, 'day' => $previousDay])
                    ->indexBy('query')
                    ->column();

                // A search gone from the list since an earlier run today is gone from today.
                $stale = ['collection' => $collection, 'kind' => $kind, 'day' => $day];
                Db::delete(SearchCountRecord::TABLE, $totals === [] ? $stale : ['and', $stale, ['not in', 'query', array_map('strval', array_keys($totals))]]);

                foreach ($totals as $query => $total) {
                    $counts = [
                        'total' => $total,
                        'added' => $first ? 0 : self::added($total, isset($before[$query]) ? (int)$before[$query] : null),
                    ];

                    Db::upsert(SearchCountRecord::TABLE, [
                        'collection' => $collection,
                        'kind' => $kind,
                        'query' => (string)$query,
                        'day' => $day,
                    ] + $counts, $counts, [], false);
                }
            }

            Db::upsert(InsightsUpdateRecord::TABLE, ['collection' => $collection, 'day' => $day], []);
            $transaction->commit();
        } catch (Throwable $e) {
            $transaction->rollBack();

            throw $e;
        }

        return $first;
    }

    /**
     * Searches since the previous update (BR-14): the growth on its total, or the whole total for a
     * search that previous update did not list (new, or back on the list) or whose total fell
     * (dropped and restarted). Never negative.
     */
    public static function added(int $total, ?int $previous): int
    {
        if ($previous === null || $total < $previous) {
            return max(0, $total);
        }

        return $total - $previous;
    }

    /**
     * One insights list, whole up to its rule's limit, ignored queries left out (BR-12, TN-12).
     * A list not made yet reads as empty.
     *
     * @return array<string, int> Query => all-time count.
     * @throws SyncException when Typesense cannot be asked.
     */
    private function readList(AnalyticsRule $rule): array
    {
        $config = $this->settings()->getCollectionConfig($rule->collection);

        if ($config === null || !$config->hasName()) {
            throw new SyncException(Craft::t('typesense-sync', 'Collection “{collection}” has no name to read its insights from.', ['collection' => $rule->collection]));
        }

        $destination = $rule->getDestination($config->getName());
        $ignored = $this->settings()->getIgnoredQueries();
        $totals = [];
        $documents = $this->client()->collections[$destination]->documents;

        for ($page = 1; ($page - 1) * self::PAGE_SIZE < $rule->limit; $page++) {
            try {
                $result = $documents->search([
                    'q' => '*',
                    'query_by' => 'q',
                    'sort_by' => 'count:desc',
                    'per_page' => self::PAGE_SIZE,
                    'page' => $page,
                ]);
            } catch (ObjectNotFound) {
                return [];
            } catch (Throwable $e) {
                $message = Craft::t('typesense-sync', 'Could not read the analytics collection "{name}"', ['name' => $destination]) . ': ' . $e->getMessage();
                Craft::error($message, TypesenseSync::HANDLE);

                throw new SyncException($message, 0, $e);
            }

            $hits = (array)($result['hits'] ?? []);

            foreach ($hits as $hit) {
                $raw = (string)($hit['document']['q'] ?? '');
                // The column holds 255 characters; a longer search keeps its highest count.
                $query = mb_substr(trim($raw), 0, 255);

                if (in_array($raw, $ignored, true) || in_array($query, $ignored, true) || isset($totals[$query])) {
                    continue;
                }

                $totals[$query] = max(0, (int)($hit['document']['count'] ?? 0));
            }

            if (count($hits) < self::PAGE_SIZE) {
                break;
            }
        }

        return $totals;
    }

    /**
     * Each collection's two insights rules, by rule handle, for the one asked for or every one.
     *
     * @return array<string, array<string, AnalyticsRule>>
     */
    private function rulesByCollection(?string $handle): array
    {
        $byCollection = [];

        foreach ($this->settings()->getInsightsRules($handle) as $rule) {
            $byCollection[$rule->collection][$rule->handle] = $rule;
        }

        return $byCollection;
    }

    private function deleteExpired(string $day): void
    {
        $cutoff = (new DateTimeImmutable($day, new DateTimeZone('UTC')))->modify(sprintf('-%d days', self::RETENTION_DAYS))->format('Y-m-d');

        Db::delete(SearchCountRecord::TABLE, ['<', 'day', $cutoff]);
        Db::delete(InsightsUpdateRecord::TABLE, ['<', 'day', $cutoff]);
    }

    /**
     * The UTC day as the counts table stores it.
     */
    private static function day(?DateTimeInterface $today): string
    {
        return self::date($today)->format('Y-m-d');
    }

    private static function date(?DateTimeInterface $today): DateTimeImmutable
    {
        $date = $today === null ? new DateTimeImmutable('now') : DateTimeImmutable::createFromInterface($today);
        $utc = $date->setTimezone(new DateTimeZone('UTC'));

        return $utc->setTime(0, 0);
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
