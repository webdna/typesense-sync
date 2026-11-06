<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Stub;
use Codeception\Test\Unit;
use Craft;
use craft\console\controllers\UpController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\helpers\Db;
use craft\helpers\ElementHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use DateTimeImmutable;
use DateTimeZone;
use Typesense\Client as TypesenseClient;
use webdna\typesensesync\console\Controller;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\jobs\UpdateInsights;
use webdna\typesensesync\migrations\m261105_000000_insights;
use webdna\typesensesync\migrations\m261105_000001_insights_updates;
use webdna\typesensesync\migrations\m261106_000000_stopword_picks;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\records\InsightsUpdateRecord;
use webdna\typesensesync\records\SearchCountRecord;
use webdna\typesensesync\records\StopwordPickRecord;
use webdna\typesensesync\services\Insights;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;
use yii\base\Controller as YiiController;
use yii\base\Event;
use yii\console\ExitCode;

/**
 * The daily update against the real server (TS-5, BR-12 to BR-17). The period maths drives the
 * two insights lists directly, writing `{q, count}` documents as Typesense's own aggregation
 * would: the server merges one client's repeated searches, so real searches from one container
 * cannot be made to grow a count on cue. One test runs real searches end to end.
 */
class InsightsTest extends Unit
{
    private const D = '2026-11-01';

    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->prefix = 'it' . bin2hex(random_bytes(4)) . '_';
        Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
        putenv('CRAFT_ALLOW_SUPERUSER=1');

        $this->useSettings($this->settings());
        $this->admin = $this->plugin->client->createClient($this->settings(), 0);
        Db::delete(SearchCountRecord::TABLE);
        Db::delete(InsightsUpdateRecord::TABLE);
        Db::delete(Table::QUEUE);
    }

    protected function _after(): void
    {
        foreach ($this->admin->analytics->rules()->retrieve() as $rule) {
            if (str_starts_with((string)($rule['name'] ?? ''), $this->prefix)) {
                $this->admin->analytics->rules()[(string)$rule['name']]->delete();
            }
        }

        TestCollections::deleteAll($this->admin, $this->prefix);
        Db::delete(SearchCountRecord::TABLE);
        Db::delete(InsightsUpdateRecord::TABLE);
        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
        putenv('CRAFT_ALLOW_SUPERUSER');
    }

    // TS-5 ---------------------------------------------------------------------------------------

    public function testTheFirstUpdateIsAStartingPointAndEachLaterOneCountsTheGrowth(): void
    {
        $this->makeLists();
        $this->assertNull($this->insights()->lastUpdated('content'));

        // Step 2: day D, the first ever - all history is a starting point (BR-15).
        $this->setList('popular', ['garden' => 30, 'harbour' => 10]);
        $this->setList('nohits', ['nursing hom' => 41]);
        $this->assertSame([['collection' => 'content', 'day' => self::D, 'first' => true, 'popular' => 2, 'nohits' => 1, 'repaired' => [], 'error' => null]], $this->update(0));
        $this->assertSame(['garden' => [30, 0], 'harbour' => [10, 0]], $this->rows('popular', 0));
        $this->assertSame(['nursing hom' => [41, 0]], $this->rows('nohits', 0));
        $this->assertNotNull($this->insights()->lastUpdated('content'));

        // Step 3: D+1, D+3, D+8 - each day's growth, a newcomer counted whole (BR-14).
        $this->setList('popular', ['garden' => 34, 'harbour' => 10, 'pool' => 2]);
        $this->setList('nohits', ['nursing hom' => 45]);
        $this->assertFalse($this->update(1)[0]['first']);
        $this->assertSame(['garden' => [34, 4], 'harbour' => [10, 0], 'pool' => [2, 2]], $this->rows('popular', 1));

        $this->setList('popular', ['garden' => 40, 'harbour' => 13, 'pool' => 2]);
        $this->update(3);
        $this->assertSame(['garden' => [40, 6], 'harbour' => [13, 3], 'pool' => [2, 0]], $this->rows('popular', 3));

        $this->setList('popular', ['garden' => 41, 'harbour' => 20, 'pool' => 7]);
        $this->setList('nohits', ['nursing hom' => 50, 'zzqxv' => 1]);
        $this->update(8);
        $this->assertSame(['garden' => [41, 1], 'harbour' => [20, 7], 'pool' => [7, 5]], $this->rows('popular', 8));

        // Step 4: 7 days at D+8 are D+2 to D+8 (D+3 and D+8), against D-5 to D+1 (D and D+1).
        $this->assertSame([
            ['query' => 'harbour', 'searches' => 10, 'previous' => 0, 'change' => null],
            ['query' => 'garden', 'searches' => 7, 'previous' => 4, 'change' => 75],
            ['query' => 'pool', 'searches' => 5, 'previous' => 2, 'change' => 150],
        ], $this->insights()->periodCounts('content', SearchCountRecord::KIND_POPULAR, 7, $this->day(8)));
        // D+3's 0 for nursing hom is not listed as a search made; D+8's 5 and zzqxv's first 1 are.
        $this->assertSame([['nursing hom', 5], ['zzqxv', 1]], array_map(
            fn(array $row) => [$row['query'], $row['searches']],
            $this->insights()->periodCounts('content', SearchCountRecord::KIND_NOHITS, 7, $this->day(8)),
        ));

        // Step 5: 30 days are D-21 to D+8 - everything since the starting point.
        $this->assertSame([['garden', 11], ['harbour', 10], ['pool', 7]], array_map(
            fn(array $row) => [$row['query'], $row['searches']],
            $this->insights()->periodCounts('content', SearchCountRecord::KIND_POPULAR, 30, $this->day(8)),
        ));
    }

    public function testRealSearchesReachTheCountsTable(): void
    {
        // TS-5 steps 1-2 end to end: setup makes the rules, Typesense records, the update copies.
        $section = $this->createSection();
        $this->useSettings($this->settings(section: $section));
        $this->saveEntry($section, 'Harbour opens');
        $setup = $this->command('setup');
        $this->assertSame(ExitCode::OK, $setup['exit'], $setup['err']);

        foreach (['harbour', 'zzqxv'] as $query) {
            $this->admin->collections[$this->prefix . 'content']->documents->search(['q' => $query, 'query_by' => 'title']);
        }

        $analytics = $this->plugin->analytics;
        $this->waitFor(fn() => $analytics->report('content.insights_popular') !== [] && $analytics->report('content.insights_nohits') !== []);

        $run = $this->command('insights/update');
        $this->assertSame(ExitCode::OK, $run['exit'], $run['err']);
        $this->assertStringContainsString('content: first update, a starting point for ', $run['out']);
        $this->assertArrayHasKey('harbour', $this->rows('popular', null));
        $this->assertSame(['zzqxv'], array_keys($this->rows('nohits', null)));
    }

    // Edge cases -----------------------------------------------------------------------------------

    public function testASearchThatFellOffTheListAndCameBackIsCountedFromItsNewTotal(): void
    {
        // TN-7: gone on D+1, back on D+2 with a lower total than on D; a total that fell outright.
        $this->makeLists();
        $this->setList('popular', ['garden' => 30, 'harbour' => 50]);
        $this->update(0);
        $this->setList('popular', ['harbour' => 52]);
        $this->update(1);
        $this->setList('popular', ['garden' => 3, 'harbour' => 4]);
        $this->update(2);

        $this->assertSame(['garden' => [3, 3], 'harbour' => [4, 4]], $this->rows('popular', 2));
        $this->assertSame(0, (int)(new Query())->from(SearchCountRecord::TABLE)->where(['<', 'added', 0])->count(), 'never negative');
    }

    public function testRunningTwiceOnOneDayRewritesTheDayAgainstThePreviousOne(): void
    {
        // TN-8 (BR-16): one row per search per day, the same values; a later run that day still
        // compares with the previous day, and a search gone from the list is gone from the day.
        $this->makeLists();
        $this->setList('popular', ['garden' => 10, 'pool' => 1]);
        $this->update(0);
        $this->setList('popular', ['garden' => 12, 'pool' => 2]);
        $this->update(1);
        $once = $this->rows('popular', 1);
        $this->update(1);
        $this->assertSame($once, $this->rows('popular', 1));

        $this->setList('popular', ['garden' => 15]);
        $this->update(1);
        $this->assertSame(['garden' => [15, 5]], $this->rows('popular', 1));
        $this->assertSame(2, (int)(new Query())->from(InsightsUpdateRecord::TABLE)->count(), 'one update record per day');

        // A first update run twice is still a starting point.
        Db::delete(SearchCountRecord::TABLE);
        Db::delete(InsightsUpdateRecord::TABLE);
        $this->update(5);
        $this->assertTrue($this->update(5)[0]['first']);
        $this->assertSame(['garden' => [15, 0]], $this->rows('popular', 5));
    }

    public function testTenDaysWithoutAnUpdateLandOnTheDayOfTheNextOne(): void
    {
        // TN-9: the period total is right; the daily spread is lost.
        $this->makeLists();
        $this->setList('popular', ['garden' => 10]);
        $this->update(0);
        $this->setList('popular', ['garden' => 35]);
        $this->update(10);

        $this->assertSame(['garden' => [35, 25]], $this->rows('popular', 10));
        $this->assertSame(25, $this->insights()->periodCounts('content', SearchCountRecord::KIND_POPULAR, 30, $this->day(10))[0]['searches']);
        $this->assertSame([], $this->insights()->periodCounts('content', SearchCountRecord::KIND_POPULAR, 7, $this->day(20)));
    }

    public function testIgnoredSearchesAreNeverWritten(): void
    {
        // TN-12: the defaults `*` and empty, and one the site adds.
        $this->makeLists();
        $this->setList('popular', ['*' => 90, 'garden' => 4]);
        $this->setList('nohits', ['' => 3, 'asdf' => 2, 'zzqxv' => 1]);
        $this->update(0);
        $this->assertSame(['garden'], array_keys($this->rows('popular', 0)));
        $this->assertSame(['asdf', 'zzqxv'], array_keys($this->rows('nohits', 0)));

        $this->useSettings($this->settings(ignore: ['*', '', 'asdf']));
        $this->update(1);
        $this->assertSame(['zzqxv'], array_keys($this->rows('nohits', 1)));
    }

    public function testAListIsReadInPagesUpToItsLimit(): void
    {
        // BR-12: whole up to the limit, in pages of 250.
        $this->makeLists();
        $list = [];

        for ($i = 1; $i <= 260; $i++) {
            $list[sprintf('search %03d', $i)] = 1000 - $i;
        }

        $this->setList('popular', $list);
        $this->assertSame(260, $this->update(0)[0]['popular'], 'past the first page');

        $this->useSettings($this->settings(limit: 250));
        $this->assertSame(250, $this->update(1)[0]['popular'], 'stops at the limit');
        $this->assertArrayNotHasKey('search 251', $this->rows('popular', 1), 'the most searched are the ones kept');
    }

    public function testAListNotMadeYetIsMadeAndReadsAsNoSearches(): void
    {
        // BR-25 with the collection not live: the lists are made, the rules wait for it.
        $lists = [$this->prefix . 'content_insights_popular', $this->prefix . 'content_insights_nohits'];
        $this->assertSame([['collection' => 'content', 'day' => self::D, 'first' => true, 'popular' => 0, 'nohits' => 0, 'repaired' => $lists, 'error' => null]], $this->update(0));
        $this->assertSame([], $this->liveRules());
        $this->assertSame([], $this->update(1)[0]['repaired']);
    }

    public function testAnUnreachableServerWritesNothingAndKeepsTheFiguresItHad(): void
    {
        // TN-14: exit 1 from the command, a retry from the job, and yesterday's rows untouched.
        $this->makeLists();
        $this->setList('popular', ['garden' => 10]);
        $this->update(0);
        $before = (new Query())->from(SearchCountRecord::TABLE)->all();

        $this->useSettings($this->settings(port: '1'));
        $result = $this->update(1)[0];
        $this->assertNotNull($result['error']);
        $this->assertSame($before, (new Query())->from(SearchCountRecord::TABLE)->all());
        $this->assertSame(1, (int)(new Query())->from(InsightsUpdateRecord::TABLE)->count(), 'no update recorded for the day');

        $run = $this->command('insights/update');
        $this->assertSame(ExitCode::UNSPECIFIED_ERROR, $run['exit']);

        $this->expectException(SyncException::class);
        (new UpdateInsights())->execute(Craft::$app->getQueue());
    }

    public function testCountsOlderThan400DaysAreDeleted(): void
    {
        // TN-17 (BR-17).
        foreach ([-401, -400, -399] as $offset) {
            Db::insert(SearchCountRecord::TABLE, ['collection' => 'content', 'kind' => 'popular', 'query' => "q$offset", 'day' => $this->day($offset)->format('Y-m-d'), 'total' => 1, 'added' => 1]);
            Db::upsert(InsightsUpdateRecord::TABLE, ['collection' => 'content', 'day' => $this->day($offset)->format('Y-m-d')]);
        }

        $this->makeLists();
        $this->update(0);

        $this->assertSame(['q-399', 'q-400'], (new Query())->select('query')->from(SearchCountRecord::TABLE)->orderBy('query')->column());
        $this->assertSame(3, (int)(new Query())->from(InsightsUpdateRecord::TABLE)->count(), '-400, -399 and today');
    }

    public function testThePeriodListsTheTopFiftyWithTiesAlphabetical(): void
    {
        // BR-18, from fixture rows.
        foreach (range(1, 60) as $i) {
            Db::insert(SearchCountRecord::TABLE, ['collection' => 'content', 'kind' => 'popular', 'query' => sprintf('q%02d', $i), 'day' => self::D, 'total' => 100, 'added' => $i <= 3 ? 9 : 1]);
        }

        Db::insert(SearchCountRecord::TABLE, ['collection' => 'other', 'kind' => 'popular', 'query' => 'elsewhere', 'day' => self::D, 'total' => 900, 'added' => 900]);
        $rows = $this->insights()->periodCounts('content', SearchCountRecord::KIND_POPULAR, 7, $this->day(0));

        $this->assertCount(Insights::LIST_LIMIT, $rows);
        $this->assertSame(['q01', 'q02', 'q03', 'q04', 'q05'], array_slice(array_column($rows, 'query'), 0, 5));
        $this->assertSame('q50', $rows[49]['query']);
    }

    // The command --------------------------------------------------------------------------------

    public function testTheCommandSaysWhenThereIsNothingToUpdate(): void
    {
        $this->useSettings($this->settings(insights: false));
        $none = $this->command('insights/update');
        $this->assertSame(ExitCode::OK, $none['exit']);
        $this->assertStringContainsString('No collection has insights switched on', $none['out']);

        $off = $this->command('insights/update', ['content']);
        $this->assertSame(ExitCode::USAGE, $off['exit']);
        $this->assertStringContainsString('Insights are off for “content”', $off['err']);

        $this->assertSame(ExitCode::USAGE, $this->command('insights/update', ['nope'])['exit']);
    }

    public function testTheCommandAndTheJobUpdateEveryCollection(): void
    {
        $this->makeLists();
        $this->setList('popular', ['garden' => 3]);
        $first = $this->command('insights/update', ['content']);
        $this->assertSame(ExitCode::OK, $first['exit'], $first['err']);
        $this->assertStringContainsString('1 popular search and 0 searches with no results. Figures start from the next update.', $first['out']);

        $this->setList('popular', ['garden' => 5]);
        (new UpdateInsights())->execute(Craft::$app->getQueue());
        $this->assertSame(1, (int)(new Query())->from(InsightsUpdateRecord::TABLE)->count(), 'same day as the command');
        $this->assertSame([5], array_map('intval', (new Query())->select('total')->from(SearchCountRecord::TABLE)->column()));
    }

    // TS-10 ---------------------------------------------------------------------------------------

    public function testUpWritesNothingAndCollectionsApplyIsTheDeployStep(): void
    {
        // TS-10 step 1, TN-19 (BR-24): the collection is live, insights are declared, no rule exists.
        $section = $this->createSection();
        $this->useSettings($this->settings(insights: false, section: $section));
        $apply = $this->command('collections/apply');
        $this->assertSame(ExitCode::OK, $apply['exit'], $apply['err']);
        $this->useSettings($this->settings(section: $section));
        $collections = $this->liveCollections();

        // What `craft up` runs for this plugin: its pending migrations (here the upgrade from 1.1.0)
        // and project config. The test app is a web app, so the `up` route itself cannot be run;
        // a handler on its actions is the only other way in, and there is none.
        $db = Craft::$app->getDb();
        $db->createCommand()->dropTable(SearchCountRecord::TABLE)->execute();
        $db->createCommand()->dropTable(StopwordPickRecord::TABLE)->execute();
        $db->createCommand()->dropTable(InsightsUpdateRecord::TABLE)->execute();
        $this->assertTrue((new m261105_000000_insights())->safeUp());
        $this->assertTrue((new m261105_000001_insights_updates())->safeUp());
        $this->assertTrue((new m261106_000000_stopword_picks())->safeUp());
        Craft::$app->getProjectConfig()->applyExternalChanges();

        foreach ([YiiController::EVENT_BEFORE_ACTION, YiiController::EVENT_AFTER_ACTION] as $event) {
            $this->assertFalse(Event::hasHandlers(UpController::class, $event), "a handler on up's $event");
        }

        $this->assertSame([], $this->liveRules(), 'craft up wrote an analytics rule');
        $this->assertSame($collections, $this->liveCollections(), 'craft up made a collection');

        $dry = $this->command('collections/apply', ['dryRun' => true]);
        $this->assertSame(ExitCode::OK, $dry['exit'], $dry['err']);
        $this->assertStringContainsString('Would create ' . $this->prefix . 'content_insights_popular', $dry['out']);
        $this->assertSame([], $this->liveRules());

        $run = $this->command('collections/apply');
        $this->assertSame(ExitCode::OK, $run['exit'], $run['err']);
        $this->assertStringContainsString("Analytics\n", $run['out']);
        $this->assertSame([$this->prefix . 'content_insights_nohits', $this->prefix . 'content_insights_popular'], $this->liveRules());

        $again = $this->command('collections/apply');
        $this->assertStringContainsString($this->prefix . 'content_insights_popular is up to date.', $again['out']);
    }

    public function testTheDailyUpdateCreatesAMissingRuleAndNeverChangesOne(): void
    {
        // TS-10 steps 2-3, TN-21 (BR-25).
        $section = $this->createSection();
        $this->useSettings($this->settings(insights: false, section: $section));
        $this->assertSame(ExitCode::OK, $this->command('collections/apply')['exit']);
        $this->useSettings($this->settings(section: $section));

        $popular = $this->prefix . 'content_insights_popular';
        $nohits = $this->prefix . 'content_insights_nohits';
        $result = $this->update(0)[0];
        $this->assertNull($result['error']);
        $this->assertSame([$popular, $popular, $nohits, $nohits], $result['repaired'], 'each list, then its rule');
        $this->assertSame([$nohits, $popular], $this->liveRules());
        $this->assertTrue($result['first']);

        // A rule changed in the dashboard stays changed; one deleted there comes back.
        $rules = $this->admin->analytics->rules();
        $changed = $rules[$popular]->retrieve();
        $changed['params']['limit'] = 7;
        $rules[$popular]->update(array_intersect_key($changed, array_flip(['name', 'type', 'collection', 'event_type', 'params'])));
        $rules[$nohits]->delete();

        $run = $this->command('insights/update', ['content']);
        $this->assertSame(ExitCode::OK, $run['exit'], $run['err']);
        $this->assertStringContainsString("content: created the missing $nohits.", $run['out']);
        $this->assertSame([$nohits, $popular], $this->liveRules());
        $this->assertSame(7, (int)$rules[$popular]->retrieve()['params']['limit']);
    }

    public function testNothingIsRepairedWithAnalyticsSwitchedOff(): void
    {
        // BR-25: skipped when analytics.enabled is off.
        $this->useSettings($this->settings(analytics: false));
        $this->assertSame([], $this->insights()->update('content', $this->day(0)));
        $this->assertSame([], $this->plugin->analytics->ensureInsights('content'));
        $this->assertSame([], $this->liveRules());
        $this->assertSame([], $this->liveCollections());
    }

    public function testApplyWithACollectionTouchesOnlyThatCollectionsRules(): void
    {
        $settings = $this->settings();
        $settings->collections['other'] = ['insights' => true];
        $this->useSettings($settings);

        $handles = array_column($this->plugin->analytics->apply(true, 'content'), 'handle');
        $this->assertSame(['content.insights_popular', 'content.insights_nohits'], $handles);
        $this->assertCount(4, $this->plugin->analytics->apply(true));
    }

    // Helpers --------------------------------------------------------------------------------------

    /**
     * This test's analytics rules on the server, by name, sorted.
     *
     * @return string[]
     */
    private function liveRules(): array
    {
        $names = array_values(array_filter(
            array_map(fn(array $rule) => (string)($rule['name'] ?? ''), $this->admin->analytics->rules()->retrieve()),
            fn(string $name) => str_starts_with($name, $this->prefix),
        ));
        sort($names);

        return $names;
    }

    /**
     * This test's collections on the server, sorted.
     *
     * @return string[]
     */
    private function liveCollections(): array
    {
        $names = array_values(array_filter(
            array_map(fn(array $collection) => (string)$collection['name'], $this->admin->collections->retrieve()),
            fn(string $name) => str_starts_with($name, $this->prefix),
        ));
        sort($names);

        return $names;
    }

    private function insights(): Insights
    {
        return $this->plugin->insights;
    }

    /**
     * @return list<array{collection: string, day: string, first: bool, popular: int, nohits: int, repaired: string[], error: string|null}>
     */
    private function update(int $offset): array
    {
        return $this->insights()->update('content', $this->day($offset));
    }

    private function day(int $offset): DateTimeImmutable
    {
        return (new DateTimeImmutable(self::D, new DateTimeZone('UTC')))->modify(sprintf('%+d days', $offset));
    }

    /**
     * The counts table for one kind and day (any day when null): query => [total, added].
     *
     * @return array<string, array{int, int}>
     */
    private function rows(string $kind, ?int $offset): array
    {
        $query = (new Query())->from(SearchCountRecord::TABLE)->where(['collection' => 'content', 'kind' => $kind])->orderBy(['query' => SORT_ASC]);

        if ($offset !== null) {
            $query->andWhere(['day' => $this->day($offset)->format('Y-m-d')]);
        }

        $rows = [];

        foreach ($query->all() as $row) {
            $rows[(string)$row['query']] = [(int)$row['total'], (int)$row['added']];
        }

        return $rows;
    }

    /**
     * The two insights lists, made as analytics apply makes them, with no rule writing into them.
     */
    private function makeLists(): void
    {
        foreach (['popular', 'nohits'] as $kind) {
            $this->admin->collections->create([
                'name' => $this->prefix . 'content_insights_' . $kind,
                'fields' => [['name' => 'q', 'type' => 'string'], ['name' => 'count', 'type' => 'int32']],
            ]);
        }
    }

    /**
     * Replace one insights list with these all-time counts, as Typesense's aggregation would.
     *
     * @param array<string, int> $counts
     */
    private function setList(string $kind, array $counts): void
    {
        $documents = $this->admin->collections[$this->prefix . 'content_insights_' . $kind]->documents;
        $documents->delete(['filter_by' => 'count:>=0']);
        $i = 0;

        $lines = array_map(function(string $q, int $count) use (&$i): string {
            return (string)json_encode(['id' => (string)$i++, 'q' => $q, 'count' => $count]);
        }, array_map('strval', array_keys($counts)), $counts);

        if ($lines !== []) {
            $documents->import(implode("\n", $lines), ['action' => 'create']);
        }
    }

    /**
     * @param string[] $ignore
     */
    private function settings(bool $insights = true, int $limit = 1000, array $ignore = ['*', ''], string $port = '', ?Section $section = null, bool $analytics = true): Settings
    {
        return new Settings([
            'host' => (string)getenv('TYPESENSE_TEST_HOST'),
            'port' => $port !== '' ? $port : (string)getenv('TYPESENSE_TEST_PORT'),
            'protocol' => (string)getenv('TYPESENSE_TEST_PROTOCOL'),
            'apiKey' => (string)getenv('TYPESENSE_TEST_API_KEY'),
            'connectTimeout' => 1,
            'timeout' => 2,
            'collectionPrefix' => $this->prefix,
            'collections' => ['content' => ['insights' => $insights]],
            'sources' => $section === null ? [] : [['handle' => $section->handle, 'collection' => 'content', 'formatter' => DocumentFormatter::class]],
            'analytics' => ['enabled' => $analytics, 'insightsLimit' => $limit, 'ignoreQueries' => $ignore],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($this->plugin->client->createClient($settings, 0));
    }

    /**
     * Poll until the analytics have landed, forcing the server's flush each time.
     */
    private function waitFor(callable $done, float $seconds = 15): void
    {
        $until = microtime(true) + $seconds;
        $flush = sprintf('%s://%s:%s/analytics/flush', getenv('TYPESENSE_TEST_PROTOCOL'), getenv('TYPESENSE_TEST_HOST'), getenv('TYPESENSE_TEST_PORT'));

        while (!$done()) {
            $this->assertLessThan($until, microtime(true), 'analytics never flushed');
            Craft::createGuzzleClient()->post($flush, ['headers' => ['X-TYPESENSE-API-KEY' => (string)getenv('TYPESENSE_TEST_API_KEY')]]);
            usleep(250_000);
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array{exit: int, out: string, err: string}
     */
    private function command(string $route, array $params = []): array
    {
        $created = $this->plugin->createController($route);
        $this->assertIsArray($created, "no command $route");
        [$controller, $action] = $created;
        $this->assertInstanceOf(Controller::class, $controller);

        $out = '';
        $err = '';

        /** @var Controller $stub */
        $stub = Stub::construct($controller::class, [$controller->id, $this->plugin], [
            'stdout' => function(string $string) use (&$out): int {
                $out .= $string;

                return strlen($string);
            },
            'stderr' => function(string $string) use (&$err): int {
                $err .= $string;

                return strlen($string);
            },
        ]);
        $stub->interactive = false;
        $exit = $stub->runAction($action, $params);

        return ['exit' => (int)$exit, 'out' => $out, 'err' => $err];
    }

    private function createSection(): Section
    {
        $handle = 'news' . substr($this->prefix, 2, 8);
        $entryType = new EntryType(['name' => 'News', 'handle' => $handle . 'Type']);
        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [new EntryTitleField()]])]);
        $entryType->setFieldLayout($layout);
        $this->assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), implode(' ', $entryType->getFirstErrors()));

        $section = new Section([
            'name' => 'News',
            'handle' => $handle,
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => 'news/{slug}',
                'template' => '_entry',
            ])],
        ]);
        $section->setEntryTypes([$entryType]);
        $this->assertTrue(Craft::$app->getEntries()->saveSection($section), implode(' ', $section->getFirstErrors()));

        return $section;
    }

    private function saveEntry(Section $section, string $title): void
    {
        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $section->getEntryTypes()[0]->id,
            'title' => $title,
            'slug' => ElementHelper::generateSlug($title),
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), implode(' ', $entry->getFirstErrors()));
    }
}
