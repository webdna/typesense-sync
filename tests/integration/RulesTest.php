<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Test\Unit;
use Craft;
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
use DateTime;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\ObjectNotFound;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\jobs\PushRules;
use webdna\typesensesync\migrations\Install;
use webdna\typesensesync\models\Rule;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\models\Stopword;
use webdna\typesensesync\models\SynonymGroup;
use webdna\typesensesync\records\InsightsUpdateRecord;
use webdna\typesensesync\records\RuleRecord;
use webdna\typesensesync\records\SearchCountRecord;
use webdna\typesensesync\records\StopwordRecord;
use webdna\typesensesync\records\SynonymRecord;
use webdna\typesensesync\services\Collections;
use webdna\typesensesync\services\Rules;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\fixtures\formatters\PrefixedIdFormatter;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;
use yii\log\Logger;

/**
 * The rules service against the real server: the sets it pushes, what search then does with them,
 * the state it reports, a set deleted without breaking search, and links that survive a rebuild
 * (TS-1, TS-3, TS-4, TS-5, TS-11, TN-5, TN-8, TN-9, TN-15; BR-1, 2, 3, 4, 5, 8, 9, 11, 12, 14, 20).
 * Stopwords, the third kind, are the insights spec's (TS-3, TN-3; its BR-1, BR-4, BR-6).
 */
class RulesTest extends Unit
{
    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

    private string $searchKey = '';

    private ?int $searchKeyId = null;

    /**
     * @var array<string, Section>
     */
    private array $sections = [];

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->prefix = 'it' . bin2hex(random_bytes(4)) . '_';
        Craft::$app->getProjectConfig()->writeYamlAutomatically = false;
        Craft::$app->getCache()->flush();
        Db::delete(RuleRecord::TABLE);
        Db::delete(SynonymRecord::TABLE);
        Db::delete(StopwordRecord::TABLE);
        Db::delete(SearchCountRecord::TABLE);
        Db::delete(InsightsUpdateRecord::TABLE);

        $this->admin = $this->plugin->client->createClient($this->settings(), 0);
        $key = $this->admin->keys->create(['description' => $this->prefix . 'search', 'actions' => ['documents:search'], 'collections' => ['*']]);
        $this->searchKey = (string)$key['value'];
        $this->searchKeyId = (int)$key['id'];

        $this->sections['news'] = $this->createSection('news');
        // Feeds nothing: its entries may not be pinned (BR-8).
        $this->sections['other'] = $this->createSection('other');
        $this->useSettings($this->settings());
        $applied = $this->plugin->collections->apply('content');
        $this->assertSame(Collections::ACTION_CREATE, $applied['action'], $applied['message']);
    }

    protected function _after(): void
    {
        Db::delete(RuleRecord::TABLE);
        Db::delete(SynonymRecord::TABLE);
        Db::delete(StopwordRecord::TABLE);
        Db::delete(SearchCountRecord::TABLE);
        Db::delete(InsightsUpdateRecord::TABLE);
        Db::delete(Table::QUEUE);
        TestCollections::deleteAll($this->admin, $this->prefix);

        if ($this->searchKeyId !== null) {
            $this->admin->keys[$this->searchKeyId]->delete();
        }

        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
    }

    public function testPinnedEntriesLeadAndAHiddenOneIsGone(): void
    {
        // TS-1 step 1.
        $a = $this->indexedEntry('Garden A');
        $b = $this->indexedEntry('Garden B');
        $c = $this->indexedEntry('Garden C');
        $this->assertEqualsCanonicalizing([(string)$a->id, (string)$b->id, (string)$c->id], $this->search('garden'));

        // Step 2.
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$b->id, $a->id], hides: [$c->id]);
        $this->assertNull($this->rules()->pushOrQueue('content'));

        $expected = [
            'id' => 'rule-0001',
            'rule' => ['query' => 'garden', 'match' => 'exact'],
            'includes' => [['id' => (string)$b->id, 'position' => 1], ['id' => (string)$a->id, 'position' => 2]],
            'excludes' => [['id' => (string)$c->id]],
            'filter_curated_hits' => true,
            'stop_processing' => true,
        ];
        $this->assertSame(['items' => [$expected]], $this->rules()->desiredSet('content', Rules::KIND_RULES));
        $this->assertSame([Rules::normaliseItem($expected)], array_map([Rules::class, 'normaliseItem'], $this->liveItems(Rules::KIND_RULES)));

        // BR-1: named after the live alias, and the synonym set exists though empty.
        $this->assertSame($this->prefix . 'content_rules', $this->rules()->setName('content', Rules::KIND_RULES));
        $this->assertSame([], $this->liveItems(Rules::KIND_SYNONYMS));

        // Step 3.
        $this->assertSame([(string)$b->id, (string)$a->id], $this->search('garden'));
    }

    public function testOnlyTheHighestEnabledRuleApplies(): void
    {
        $a = $this->indexedEntry('Garden A');
        $b = $this->indexedEntry('Garden B');

        // TS-3 step 1.
        $first = $this->saveRule('garden', Rule::MATCH_CONTAINS, pins: [$a->id]);
        $second = $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$b->id]);
        $this->rules()->push('content');
        $this->assertSame([['rule-0001', (string)$a->id], ['rule-0002', (string)$b->id]], $this->pushedPins());

        // Step 2.
        $this->assertSame((string)$a->id, $this->search('garden')[0]);

        // Step 3.
        $this->rules()->reorder(Rules::KIND_RULES, 'content', [(int)$second->id, (int)$first->id]);
        $this->rules()->push('content');
        $this->assertSame([['rule-0001', (string)$b->id], ['rule-0002', (string)$a->id]], $this->pushedPins());
        $this->assertSame((string)$b->id, $this->search('garden')[0]);

        // Step 4.
        $second = $this->rules()->getRuleById((int)$second->id);
        $this->assertNotNull($second);
        $second->enabled = false;
        $this->assertTrue($this->rules()->saveRule($second));
        $this->rules()->push('content');
        $this->assertSame([['rule-0001', (string)$a->id]], $this->pushedPins());
        $this->assertSame((string)$a->id, $this->search('garden')[0]);
    }

    public function testASynonymGroupFindsTheOtherWords(): void
    {
        // TS-4 step 1.
        $d = $this->indexedEntry('Nursing home');
        $e = $this->indexedEntry('Care home');
        $this->assertSame([(string)$e->id], $this->search('care home'));

        // Step 2.
        $group = new SynonymGroup(['collection' => 'content', 'words' => ['care home', 'nursing home']]);
        $this->assertTrue($this->rules()->saveSynonymGroup($group), implode(' ', $group->getFirstErrors()));
        $this->rules()->push('content');
        $this->assertSame([['id' => 'synonym-0001', 'synonyms' => ['care home', 'nursing home']]], $this->rules()->desiredSet('content', Rules::KIND_SYNONYMS)['items']);

        // Step 3.
        $this->assertContains((string)$d->id, $this->search('care home'));

        // Step 4: one way, as Typesense means it — the main term finds the words, not the reverse.
        $group->root = 'care home';
        $group->words = ['nursing home'];
        $this->assertTrue($this->rules()->saveSynonymGroup($group), implode(' ', $group->getFirstErrors()));
        $this->rules()->push('content');
        $this->assertSame([['id' => 'synonym-0001', 'root' => 'care home', 'synonyms' => ['nursing home']]], $this->liveItems(Rules::KIND_SYNONYMS));
        $this->assertContains((string)$d->id, $this->search('care home'));
        $this->assertSame([(string)$d->id], $this->search('nursing home'));

        // A switched-off group is not pushed (BR-5).
        $group->enabled = false;
        $this->assertTrue($this->rules()->saveSynonymGroup($group));
        $this->rules()->push('content');
        $this->assertSame([], $this->liveItems(Rules::KIND_SYNONYMS));
    }

    public function testAlsoMatchSynonymsFiresTheRuleForASynonym(): void
    {
        // TS-12 step 1 (BR-23): off, the key is not sent and a synonym does not fire the rule.
        $a = $this->indexedEntry('Garden A');
        $b = $this->indexedEntry('Nursing home guide');
        $group = new SynonymGroup(['collection' => 'content', 'words' => ['care home', 'nursing home']]);
        $this->assertTrue($this->rules()->saveSynonymGroup($group), implode(' ', $group->getFirstErrors()));
        $rule = $this->saveRule('care home', Rule::MATCH_EXACT, pins: [$a->id]);
        $this->assertNull($this->rules()->pushOrQueue('content'));
        $this->assertEquals(['query' => 'care home', 'match' => 'exact'], $this->liveItems(Rules::KIND_RULES)[0]['rule'], 'no synonyms key');
        $this->assertSame((string)$a->id, $this->search('care home')[0]);
        $this->assertSame([(string)$b->id], $this->search('nursing home'));

        // Step 2.
        $rule->matchSynonyms = true;
        $this->assertTrue($this->rules()->saveRule($rule));
        $this->assertNull($this->rules()->pushOrQueue('content'));
        $this->assertSame(['query' => 'care home', 'match' => 'exact', 'synonyms' => true], $this->rules()->desiredSet('content', Rules::KIND_RULES)['items'][0]['rule']);
        $this->assertSame([(string)$a->id, (string)$b->id], $this->search('nursing home'));

        // Step 3: 30.0 leaves the option out of its read, and the set is still in step.
        $this->assertArrayNotHasKey('synonyms', $this->liveItems(Rules::KIND_RULES)[0]['rule']);
        $this->assertSame(Rules::STATE_IN_STEP, $this->rules()->state('content')[Rules::KIND_RULES]['state']);
        $this->assertFalse($this->rules()->apply('content')['pushed']);
        $this->assertFalse($this->rules()->apply('content')['pushed']);
    }

    public function testAPinnedEntryOutsideTheKeysWindowIsNeverShown(): void
    {
        // TS-11: indexed, but not yet published.
        $live = $this->indexedEntry('Garden live');
        $future = $this->indexedEntry('Garden future', new DateTime('+1 day'));
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$future->id, $live->id]);
        $this->rules()->push('content');

        $this->assertSame([(string)$live->id], $this->search('garden'));
    }

    public function testDatesArePushedAsUtcTimestamps(): void
    {
        $a = $this->indexedEntry('Hall A');
        $from = new DateTime('tomorrow 09:00', new \DateTimeZone('Europe/London'));
        $to = new DateTime('+1 week');
        $this->saveRule('hall', Rule::MATCH_EXACT, pins: [$a->id], from: $from, to: $to);

        $item = $this->rules()->desiredSet('content', Rules::KIND_RULES)['items'][0];
        $this->assertSame($from->getTimestamp(), $item['effective_from_ts']);
        $this->assertSame($to->getTimestamp(), $item['effective_to_ts']);
    }

    public function testOnlyEntriesFeedingTheCollectionCanBePinned(): void
    {
        $outside = $this->saveEntry('other', 'Garden elsewhere');
        $rule = new Rule(['collection' => 'content', 'query' => 'garden', 'pins' => [$outside->id]]);

        $this->assertFalse($this->rules()->saveRule($rule));
        $this->assertArrayHasKey('pins', $rule->getErrors());
        $this->assertSame(0, (int)RuleRecord::find()->count());
    }

    public function testADeletedPinIsSkippedWithOneLogLine(): void
    {
        // TN-5.
        $a = $this->indexedEntry('Garden A');
        $gone = $this->indexedEntry('Garden gone');
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$gone->id, $a->id]);
        $this->assertTrue(Craft::$app->getElements()->deleteElement($gone));

        $lines = $this->logged(function() use ($a) {
            $this->saveRule('hall', Rule::MATCH_EXACT, pins: [$a->id]);
            $this->assertNull($this->rules()->pushOrQueue('content'));
        });

        $this->assertSame([['rule-0001', (string)$a->id], ['rule-0002', (string)$a->id]], $this->pushedPins());
        $this->assertCount(1, $lines, implode("\n", $lines));
        $this->assertStringContainsString((string)$gone->id, $lines[0]);
    }

    public function testAnOverriddenDocumentIdIsWhatIsPinned(): void
    {
        // TN-9.
        $this->useSettings($this->settings(PrefixedIdFormatter::class));
        $a = $this->indexedEntry('Garden A');
        $b = $this->indexedEntry('Garden B');
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$b->id]);
        $this->rules()->push('content');

        $this->assertSame([['rule-0001', 'doc-' . $b->id]], $this->pushedPins());
        $this->assertSame(['doc-' . $b->id, 'doc-' . $a->id], $this->search('garden'));
    }

    public function testStateReportsMissingDriftedAndInStep(): void
    {
        // Apply made both sets, empty, and linked them (BR-1, BR-2): in step before any rule.
        $state = $this->rules()->state('content');
        $this->assertSame(Rules::STATE_IN_STEP, $state[Rules::KIND_RULES]['state']);
        $this->assertSame(Rules::STATE_IN_STEP, $state[Rules::KIND_SYNONYMS]['state']);

        $a = $this->indexedEntry('Garden A');
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$a->id]);
        $this->rules()->push('content');
        $state = $this->rules()->state('content');
        $this->assertSame(Rules::STATE_IN_STEP, $state[Rules::KIND_RULES]['state']);
        $this->assertSame(Rules::STATE_IN_STEP, $state[Rules::KIND_SYNONYMS]['state']);

        // Changed in the dashboard (BR-14).
        $this->admin->curationSets->upsert($this->prefix . 'content_rules', ['items' => [
            ['id' => 'rule-0001', 'rule' => ['query' => 'garden', 'match' => 'contains'], 'includes' => [['id' => (string)$a->id, 'position' => 1]]],
        ]]);
        $state = $this->rules()->state('content')[Rules::KIND_RULES];
        $this->assertSame(Rules::STATE_OUT_OF_STEP, $state['state']);
        $this->assertSame(1, $state['differs']);

        $this->rules()->push('content');
        $this->assertSame(Rules::STATE_IN_STEP, $this->rules()->state('content')[Rules::KIND_RULES]['state']);

        // Unlinked from the live version.
        $this->admin->collections[$this->prefix . 'content_1']->update(['curation_sets' => []]);
        $state = $this->rules()->state('content')[Rules::KIND_RULES];
        $this->assertSame(Rules::STATE_NOT_LIVE, $state['state']);
        $this->assertFalse($state['linked']);
    }

    public function testApplyAndTheNextSavePutCraftsVersionBackOverADashboardEdit(): void
    {
        // TS-6, the integration half (BR-14, BR-15); the banner is task 3.2's.
        $a = $this->indexedEntry('Garden A');
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$a->id]);
        $this->rules()->push('content');
        $this->assertFalse($this->rules()->apply('content')['pushed'], 'in step: nothing to push');

        $drifted = ['items' => [['id' => 'rule-0001', 'rule' => ['query' => 'garden', 'match' => 'contains'], 'includes' => [['id' => (string)$a->id, 'position' => 1]]]]];
        $this->admin->curationSets->upsert($this->prefix . 'content_rules', $drifted);

        $dry = $this->rules()->apply('content', true);
        $this->assertTrue($dry['pushed']);
        $this->assertSame(Rules::STATE_OUT_OF_STEP, $dry['sets'][Rules::KIND_RULES]['state']);
        $this->assertSame(Rules::STATE_IN_STEP, $dry['sets'][Rules::KIND_SYNONYMS]['state']);
        $this->assertStringContainsString($this->prefix . 'content_rules (1 item differs)', $dry['message']);
        $this->assertSame('contains', $this->liveItems(Rules::KIND_RULES)[0]['rule']['match'], 'a dry run writes nothing');

        $applied = $this->rules()->apply('content');
        $this->assertTrue($applied['pushed']);
        $this->assertSame('exact', $this->liveItems(Rules::KIND_RULES)[0]['rule']['match'], 'Craft wins');
        $this->assertFalse($this->rules()->apply('content')['pushed'], 'a second apply finds nothing');

        // Step 3: the next save does the same.
        $this->admin->curationSets->upsert($this->prefix . 'content_rules', $drifted);
        $this->saveRule('hall', Rule::MATCH_EXACT, pins: [$a->id]);
        $this->assertNull($this->rules()->pushOrQueue('content'));
        $this->assertSame(Rules::STATE_IN_STEP, $this->rules()->state('content')[Rules::KIND_RULES]['state']);
        $this->assertSame('exact', $this->liveItems(Rules::KIND_RULES)[0]['rule']['match']);
    }

    public function testApplyRefusesWhenTypesenseCannotBeAsked(): void
    {
        $this->useSettings($this->settings(values: ['port' => '1', 'connectTimeout' => 1, 'timeout' => 1]));

        $this->expectException(SyncException::class);
        $this->rules()->apply('content');
    }

    public function testAFailedPushKeepsTheEditAndARetryMakesItLive(): void
    {
        // BR-4 (the integration half of TS-10).
        $a = $this->indexedEntry('Garden A');
        $this->useSettings($this->settings(values: ['port' => '1', 'connectTimeout' => 1, 'timeout' => 1]));
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$a->id]);

        $this->assertNotNull($this->rules()->pushOrQueue('content'));
        $this->assertSame(1, (int)RuleRecord::find()->count(), 'the row is kept');
        $this->assertTrue($this->rules()->isPending('content'));
        $this->assertSame(Rules::STATE_UNKNOWN, $this->rules()->state('content')[Rules::KIND_RULES]['state']);
        $this->assertSame(1, $this->countJobs(PushRules::class));

        $this->useSettings($this->settings());
        $this->runQueue();

        $this->assertFalse($this->rules()->isPending('content'));
        $this->assertSame(Rules::STATE_IN_STEP, $this->rules()->state('content')[Rules::KIND_RULES]['state']);
    }

    public function testDeletingALinkedSetUnlinksItFirstAndSearchStillAnswers(): void
    {
        // TN-8.
        $d = $this->indexedEntry('Nursing home');
        $group = new SynonymGroup(['collection' => 'content', 'words' => ['care home', 'nursing home']]);
        $this->assertTrue($this->rules()->saveSynonymGroup($group));
        $this->rules()->push('content');
        $name = $this->prefix . 'content_synonyms';

        $this->assertSame([$this->prefix . 'content_1'], $this->rules()->deleteSet(Rules::KIND_SYNONYMS, $name));

        $this->assertSame([(string)$d->id], $this->search('nursing home'), 'search still answers');
        $this->assertNull($this->rules()->liveSet(Rules::KIND_SYNONYMS, $name));
        $this->assertSame([], $this->admin->collections[$this->prefix . 'content_1']->retrieve()['synonym_sets']);
        $this->assertSame([], $this->rules()->deleteSet(Rules::KIND_SYNONYMS, $name), 'a set already gone is not an error');
    }

    // Stopwords (insights spec) -------------------------------------------------------------------

    public function testTheStopwordsSetIsMadeAtApplyAndPushedWhole(): void
    {
        // Insights BR-1: apply made it before any word, holding the placeholder (30.0 refuses an
        // empty list), and no collection links it (its BR-3).
        $name = $this->prefix . 'content_stopwords';
        $this->assertSame([Rules::EMPTY_STOPWORD], $this->liveStopwords());
        $state = $this->rules()->state('content')[Rules::KIND_STOPWORDS];
        $this->assertSame(Rules::STATE_IN_STEP, $state['state']);
        $this->assertSame($name, $state['name']);
        $this->assertTrue($state['linked']);
        $schema = $this->admin->collections[$this->prefix . 'content_1']->retrieve();
        $this->assertArrayNotHasKey('stopword_sets', $schema);
        $this->assertNotContains($name, [...$schema['curation_sets'], ...$schema['synonym_sets']]);

        foreach (['the', 'near', 'please'] as $word) {
            $this->assertTrue($this->rules()->saveStopword(new Stopword(['collection' => 'content', 'word' => $word])));
        }

        $this->assertSame(['stopwords' => ['near', 'please', 'the']], $this->rules()->desiredSet('content', Rules::KIND_STOPWORDS));
        $this->assertNull($this->rules()->pushOrQueue('content'));
        $this->assertSame(['near', 'please', 'the'], $this->liveStopwords());

        // A delete pushes the whole list again, and the last one leaves the placeholder.
        foreach ($this->rules()->getStopwords('content') as $stopword) {
            $this->assertTrue($this->rules()->deleteRow(Rules::KIND_STOPWORDS, (int)$stopword->id));
            $this->assertNull($this->rules()->pushOrQueue('content'));
        }

        $this->assertSame([Rules::EMPTY_STOPWORD], $this->liveStopwords());
        $this->assertSame(Rules::STATE_IN_STEP, $this->rules()->state('content')[Rules::KIND_STOPWORDS]['state']);
    }

    public function testAMissingOrEditedStopwordsSetIsReportedAndApplyPutsItBack(): void
    {
        // Insights BR-4 and TN-3.
        $name = $this->prefix . 'content_stopwords';
        $this->assertTrue($this->rules()->saveStopword(new Stopword(['collection' => 'content', 'word' => 'the'])));
        $this->rules()->push('content');

        // Edited in the dashboard: one word added.
        $this->admin->stopwords->put(['name' => $name, 'stopwords' => ['the', 'near']]);
        $state = $this->rules()->state('content')[Rules::KIND_STOPWORDS];
        $this->assertSame(Rules::STATE_OUT_OF_STEP, $state['state']);
        $this->assertSame(1, $state['differs']);
        $this->assertTrue($this->rules()->apply('content')['pushed']);
        $this->assertSame(['the'], $this->liveStopwords(), 'Craft wins');

        // Deleted by hand: missing, and every search naming it fails until it is back (TN-3).
        $this->admin->stopwords->delete($name);
        $state = $this->rules()->state('content')[Rules::KIND_STOPWORDS];
        $this->assertSame(Rules::STATE_NOT_LIVE, $state['state']);
        $this->assertFalse($state['exists']);
        $this->assertSame('missing', Rules::describeState($state));
        $this->assertSame('Could not find the stopword set named `' . $name . '`.', $this->searchNamingStopwords($name));

        $applied = $this->rules()->apply('content');
        $this->assertTrue($applied['pushed']);
        $this->assertStringContainsString($name . ' (missing)', $applied['message']);
        $this->assertSame(['the'], $this->liveStopwords());
        $this->assertNull($this->searchNamingStopwords($name), 'search answers again');
        $this->assertFalse($this->rules()->apply('content')['pushed'], 'a second apply finds nothing');
    }

    public function testAFailedStopwordPushKeepsTheWordAndARetryMakesItLive(): void
    {
        // Insights TS-3, the service half (the flash is the tab's, task 1.4).
        $this->useSettings($this->settings(values: ['port' => '1', 'connectTimeout' => 1, 'timeout' => 1]));
        $this->assertTrue($this->rules()->saveStopword(new Stopword(['collection' => 'content', 'word' => 'the'])));

        $this->assertNotNull($this->rules()->pushOrQueue('content'));
        $this->assertSame(1, (int)StopwordRecord::find()->count(), 'the word is kept');
        $this->assertSame(1, $this->countJobs(PushRules::class));

        $this->useSettings($this->settings());
        $this->assertSame(Rules::STATE_NOT_LIVE, $this->rules()->state('content')[Rules::KIND_STOPWORDS]['state'], 'not live while the retry waits');
        $this->runQueue();

        $this->assertSame(Rules::STATE_IN_STEP, $this->rules()->state('content')[Rules::KIND_STOPWORDS]['state']);
        $this->assertSame(['the'], $this->liveStopwords());
    }

    public function testDeletingTheStopwordsSet(): void
    {
        $name = $this->prefix . 'content_stopwords';

        $this->assertSame([], $this->rules()->deleteSet(Rules::KIND_STOPWORDS, $name), 'nothing to unlink');
        $this->assertNull($this->rules()->liveSet(Rules::KIND_STOPWORDS, $name));
        $this->assertSame([], $this->rules()->deleteSet(Rules::KIND_STOPWORDS, $name), 'a set already gone is not an error');
    }

    public function testAnUndeclaredCollectionsStopwordsAndCountsAreOrphanedAndPruned(): void
    {
        // Insights BR-6.
        $this->assertTrue($this->rules()->saveStopword(new Stopword(['collection' => 'content', 'word' => 'the'])));
        Db::insert(StopwordRecord::TABLE, ['collection' => 'gone', 'word' => 'the']);
        Db::insert(StopwordRecord::TABLE, ['collection' => 'gone', 'word' => 'near']);
        Db::insert(SearchCountRecord::TABLE, ['collection' => 'gone', 'kind' => SearchCountRecord::KIND_POPULAR, 'query' => 'garden', 'day' => '2026-11-05', 'total' => 3, 'added' => 3]);
        Db::upsert(InsightsUpdateRecord::TABLE, ['collection' => 'gone', 'day' => '2026-11-05']);
        Db::upsert(InsightsUpdateRecord::TABLE, ['collection' => 'content', 'day' => '2026-11-05']);

        $expected = ['rules' => 0, 'synonyms' => 0, 'stopwords' => 2, 'searchCounts' => 1];
        $this->assertSame(['gone' => $expected], $this->rules()->orphans());
        $this->assertSame($expected, $this->rules()->prune('gone'));
        $this->assertSame([], $this->rules()->orphans());
        $this->assertSame(['the'], array_map(fn(Stopword $s) => $s->word, $this->rules()->getStopwords('content')), 'a declared collection keeps its words');
        $this->assertSame(['content'], (new Query())->select('collection')->from(InsightsUpdateRecord::TABLE)->column(), 'the record of its updates goes too, so a collection declared again starts afresh (BR-15)');
    }

    public function testUninstallDropsTheTablesAndLeavesTheSetsLinked(): void
    {
        // TN-15 (BR-20): the tables go; Typesense keeps both sets, linked, and search is unchanged.
        $a = $this->indexedEntry('Garden A');
        $b = $this->indexedEntry('Garden B');
        $d = $this->indexedEntry('Nursing home');
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$b->id, $a->id]);
        $this->assertTrue($this->rules()->saveSynonymGroup(new SynonymGroup(['collection' => 'content', 'words' => ['care home', 'nursing home']])));
        $this->assertNull($this->rules()->pushOrQueue('content'));
        $rules = $this->liveItems(Rules::KIND_RULES);
        $synonyms = $this->liveItems(Rules::KIND_SYNONYMS);

        $db = Craft::$app->getDb();
        try {
            $this->assertTrue((new Install())->safeDown());
            $db->getSchema()->refresh();
            $this->assertFalse($db->tableExists(RuleRecord::TABLE));
            $this->assertFalse($db->tableExists(SynonymRecord::TABLE));

            $this->assertSame($rules, $this->liveItems(Rules::KIND_RULES));
            $this->assertSame($synonyms, $this->liveItems(Rules::KIND_SYNONYMS));
            $live = $this->admin->collections[$this->prefix . 'content_1']->retrieve();
            $this->assertSame([$this->prefix . 'content_rules'], $live['curation_sets']);
            $this->assertSame([$this->prefix . 'content_synonyms'], $live['synonym_sets']);
            $this->assertSame([(string)$b->id, (string)$a->id], $this->search('garden'));
            $this->assertSame([(string)$d->id], $this->search('care home'));
        } finally {
            (new Install())->createTables();
            $db->getSchema()->refresh();
        }
    }

    public function testRulesSynonymsAndAForeignLinkSurviveARebuild(): void
    {
        // TS-5 step 1.
        $a = $this->indexedEntry('Garden A');
        $b = $this->indexedEntry('Garden B');
        $d = $this->indexedEntry('Nursing home');
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$b->id, $a->id]);
        $this->assertTrue($this->rules()->saveSynonymGroup(new SynonymGroup(['collection' => 'content', 'words' => ['care home', 'nursing home']])));
        $this->rules()->push('content');
        $extra = $this->prefix . 'extra';
        $this->admin->curationSets->upsert($extra, ['items' => []]);
        $this->admin->collections[$this->prefix . 'content_1']->update(['curation_sets' => [$this->prefix . 'content_rules', $extra]]);

        // Step 2.
        $result = $this->plugin->collections->recreate('content');
        $this->assertSame($this->prefix . 'content_2', $result[0]['to']);
        $schema = $this->admin->collections[$this->prefix . 'content_2']->retrieve();
        $this->assertSame([$this->prefix . 'content_rules', $extra], $schema['curation_sets'], 'BR-2: the foreign link is carried over');
        $this->assertSame([$this->prefix . 'content_synonyms'], $schema['synonym_sets']);

        // Step 3.
        $this->assertSame([(string)$b->id, (string)$a->id], $this->search('garden'));
        $this->assertContains((string)$d->id, $this->search('care home'));
        $this->assertTrue($this->plugin->collections->diff('content')['upToDate']);
        $this->assertSame([$extra], $this->plugin->collections->diff('content')['foreignLinks']);
    }

    public function testApplyRestoresAMissingLinkAloneWithNoReindex(): void
    {
        // TS-5 step 4 (the console's report of it is in ConsoleTest).
        $a = $this->indexedEntry('Garden A');
        $b = $this->indexedEntry('Garden B');
        $this->saveRule('garden', Rule::MATCH_EXACT, pins: [$b->id]);
        $this->rules()->push('content');
        $physical = $this->prefix . 'content_1';
        $this->admin->collections[$physical]->update(['curation_sets' => []]);

        $diff = $this->plugin->collections->diff('content');
        $this->assertSame([$this->prefix . 'content_rules'], $diff['missingLinks']);
        $this->assertFalse($diff['upToDate']);

        $applied = $this->plugin->collections->apply('content');
        $this->assertSame(Collections::ACTION_ALTER, $applied['action']);
        $this->assertFalse($applied['reindex']);
        $this->assertSame(['curation_sets' => [$this->prefix . 'content_rules']], $applied['payload']);
        $this->assertSame([$this->prefix . 'content_rules'], $this->admin->collections[$physical]->retrieve()['curation_sets']);
        $this->assertSame([(string)$b->id, (string)$a->id], $this->search('garden'));
        $this->assertSame(Collections::ACTION_NONE, $this->plugin->collections->apply('content')['action'], 'regression row 1: no phantom difference');
    }

    /**
     * @param int[] $pins
     * @param int[] $hides
     */
    private function saveRule(string $query, string $match, array $pins = [], array $hides = [], ?DateTime $from = null, ?DateTime $to = null): Rule
    {
        $rule = new Rule([
            'collection' => 'content',
            'query' => $query,
            'matchType' => $match,
            'pins' => $pins,
            'hides' => $hides,
            'effectiveFrom' => $from,
            'effectiveTo' => $to,
        ]);
        $this->assertTrue($this->rules()->saveRule($rule), implode(' ', $rule->getFirstErrors()));

        return $rule;
    }

    /**
     * Each pushed rule's id and first pinned document.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function pushedPins(): array
    {
        return array_map(
            fn(array $item) => [(string)$item['id'], (string)($item['includes'][0]['id'] ?? '')],
            $this->liveItems(Rules::KIND_RULES),
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function liveItems(string $kind): array
    {
        $set = $this->rules()->liveSet($kind, $this->prefix . 'content_' . $kind);
        $this->assertNotNull($set, 'the set exists');

        return array_values((array)$set['items']);
    }

    /**
     * @return list<string> The stopwords set's words as Typesense holds them, sorted.
     */
    private function liveStopwords(): array
    {
        $set = $this->rules()->liveSet(Rules::KIND_STOPWORDS, $this->prefix . 'content_stopwords');
        $this->assertNotNull($set, 'the set exists');
        $words = array_map('strval', (array)$set['stopwords']);
        sort($words);

        return $words;
    }

    /**
     * A search naming a stopwords set: null when it answers, else Typesense's message.
     */
    private function searchNamingStopwords(string $name): ?string
    {
        try {
            $this->admin->collections[$this->prefix . 'content']->documents->search(['q' => 'the', 'query_by' => 'title', 'stopwords' => $name]);
        } catch (\Throwable $e) {
            return $e->getMessage();
        }

        return null;
    }

    /**
     * Document ids, in order, for a search with a scoped key, as a visitor would search.
     *
     * @return list<string>
     */
    private function search(string $q): array
    {
        $key = (string)$this->plugin->search->scopedKey('content');
        $client = $this->plugin->client->createClient($this->settings(), 0, $key);

        try {
            $result = $client->collections[$this->prefix . 'content']->documents->search([
                'q' => $q,
                'query_by' => 'title',
                'drop_tokens_threshold' => 0,
                'typo_tokens_threshold' => 0,
            ]);
        } catch (ObjectNotFound $e) {
            $this->fail('search failed: ' . $e->getMessage());
        }

        return array_map(fn(array $hit) => (string)$hit['document']['id'], (array)$result['hits']);
    }

    private function rules(): Rules
    {
        return $this->plugin->rules;
    }

    /**
     * @param array<string, mixed> $values
     */
    private function settings(string $formatter = DocumentFormatter::class, array $values = []): Settings
    {
        return new Settings($values + [
            'host' => (string)getenv('TYPESENSE_TEST_HOST'),
            'port' => (string)getenv('TYPESENSE_TEST_PORT'),
            'protocol' => (string)getenv('TYPESENSE_TEST_PROTOCOL'),
            'apiKey' => (string)getenv('TYPESENSE_TEST_API_KEY'),
            'searchApiKey' => $this->searchKey,
            'collectionPrefix' => $this->prefix,
            'collections' => ['content' => []],
            'sources' => isset($this->sections['news'])
                ? [['handle' => $this->sections['news']->handle, 'collection' => 'content', 'formatter' => $formatter]]
                : [],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($this->plugin->client->createClient($settings, 0));
    }

    private function createSection(string $name): Section
    {
        $handle = $name . substr($this->prefix, 2, 8);
        $entryType = new EntryType(['name' => ucfirst($name), 'handle' => $handle . 'Type']);
        // Without a title field in its layout, an entry's title is not saved.
        $layout = new FieldLayout(['type' => Entry::class]);
        $layout->setTabs([new FieldLayoutTab(['name' => 'Content', 'layout' => $layout, 'elements' => [new EntryTitleField()]])]);
        $entryType->setFieldLayout($layout);
        $this->assertTrue(Craft::$app->getEntries()->saveEntryType($entryType), implode(' ', $entryType->getFirstErrors()));

        $section = new Section([
            'name' => ucfirst($name),
            'handle' => $handle,
            'type' => Section::TYPE_CHANNEL,
            'siteSettings' => [new Section_SiteSettings([
                'siteId' => Craft::$app->getSites()->getPrimarySite()->id,
                'enabledByDefault' => true,
                'hasUrls' => true,
                'uriFormat' => $name . '/{slug}',
                'template' => '_entry',
            ])],
        ]);
        $section->setEntryTypes([$entryType]);
        $this->assertTrue(Craft::$app->getEntries()->saveSection($section), implode(' ', $section->getFirstErrors()));

        return $section;
    }

    private function saveEntry(string $section, string $title, ?DateTime $postDate = null): Entry
    {
        $entry = new Entry([
            'sectionId' => $this->sections[$section]->id,
            'typeId' => $this->sections[$section]->getEntryTypes()[0]->id,
            'title' => $title,
            'slug' => ElementHelper::generateSlug($title),
            'postDate' => $postDate,
        ]);
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), implode(' ', $entry->getFirstErrors()));

        return $entry;
    }

    /**
     * A news entry whose document is in the collection, with the queue empty.
     */
    private function indexedEntry(string $title, ?DateTime $postDate = null): Entry
    {
        $entry = $this->saveEntry('news', $title, $postDate);
        $this->runQueue();

        return $entry;
    }

    private function runQueue(): void
    {
        $queue = Craft::$app->getQueue();
        $this->assertInstanceOf(\craft\queue\Queue::class, $queue);
        $queue->run();
    }

    /**
     * Jobs of a class waiting in the queue, failed ones excluded.
     */
    private function countJobs(string $class): int
    {
        $rows = (new Query())->select(['job'])->from(Table::QUEUE)->where(['fail' => false])->column();

        return count(array_filter(
            $rows,
            fn($job) => Craft::$app->getQueue()->serializer->unserialize(is_resource($job) ? stream_get_contents($job) : $job) instanceof $class,
        ));
    }

    /**
     * The plugin's log lines written while running a callable.
     *
     * @return list<string>
     */
    private function logged(callable $run): array
    {
        // The harness's logger keeps only its last few lines, as text; this one keeps them all.
        $original = Craft::getLogger();
        $capture = new Logger(['flushInterval' => 0]);
        Craft::setLogger($capture);

        try {
            $run();
        } finally {
            Craft::setLogger($original);
        }

        return array_values(array_map(
            fn(array $message) => (string)$message[0],
            array_filter($capture->messages, fn(array $message) => $message[2] === TypesenseSync::HANDLE),
        ));
    }
}
