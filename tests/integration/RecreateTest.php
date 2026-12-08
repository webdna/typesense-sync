<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Stub;
use Codeception\Test\Unit;
use Craft;
use craft\elements\Entry;
use craft\fieldlayoutelements\entries\EntryTitleField;
use craft\helpers\ElementHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\FieldLayoutTab;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\web\View;
use RuntimeException;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\TypesenseClientError;
use webdna\typesensesync\console\Controller;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\events\IndexDocumentEvent;
use webdna\typesensesync\helpers\Secrets;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\services\Collections;
use webdna\typesensesync\services\Semantic;
use webdna\typesensesync\services\Sync;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\fixtures\formatters\JoiningFormatter;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;
use webdna\typesensesync\utilities\Utility;
use yii\base\Event;
use yii\log\Logger;

/**
 * Recreate against the real server and real entries (BR-15): search answers throughout, a save
 * made mid-build reaches the new version (TS-4 steps 2–4), a join survives the joined-to
 * collection being rebuilt (TS-7 steps 1–2), and a failed build — of the collection or of a
 * dependant — changes nothing (TN-12).
 *
 * "While a loop searches the alias" is the progress callback: it runs inside the build, between
 * the reindex writing to the new version and the alias moving.
 */
class RecreateTest extends Unit
{
    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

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

        foreach (['people', 'posts'] as $name) {
            $this->sections[$name] = $this->createSection($name);
        }

        $this->useSettings($this->settings());
        $this->admin = $this->plugin->client->createClient($this->settings(), 0);

        foreach (['people', 'posts'] as $collection) {
            $applied = $this->plugin->collections->apply($collection);
            $this->assertSame(Collections::ACTION_CREATE, $applied['action'], $applied['message']);
        }
    }

    protected function _after(): void
    {
        Event::off(Sync::class, Sync::EVENT_BEFORE_INDEX_DOCUMENT);
        JoiningFormatter::$authorId = '';

        if ($this->stubTouched) {
            $this->stub('DELETE', '/_stub/config');
        }

        $this->plugin->client->importTimeout = Semantic::IMPORT_TIMEOUT;
        $this->plugin->semantic->trialCleanupWait = Semantic::IMPORT_TIMEOUT;
        TestCollections::deleteAll($this->admin, $this->prefix);

        if ($this->searchKeyId !== null) {
            $this->admin->keys[$this->searchKeyId]->delete();
        }
        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
    }

    // Semantic search 3.2: TS-1, TS-4 steps 1-3, TN-7, TN-9, TN-11 (stub embedder) ---------------

    /**
     * TS-1 steps 1-3 and 6, TN-9, TN-11: switching meaning on for a collection another joins into
     * is reported as a rebuild and never altered; the rebuild takes the dependant with it, keeps
     * the join, the linked sets and the counters, embeds every document, and leaves the
     * declaration up to date.
     */
    public function testSwitchingMeaningOnRebuildsAndKeepsJoinsSetsAndCounters(): void
    {
        $counted = ['schema' => [['name' => 'popularity', 'type' => 'int32', 'optional' => true]], 'counters' => ['popularity']];
        $this->useSettings($this->settings($counted));
        $this->assertSame(Collections::ACTION_ALTER, $this->plugin->collections->apply('people')['action']);

        $author = $this->indexedEntry('people', 'Ada');
        JoiningFormatter::$authorId = (string)$author->id;
        $this->indexedEntry('posts', 'On engines');
        $this->admin->collections[$this->prefix . 'people']->documents[(string)$author->id]->update(['popularity' => 5]);
        $this->assertSame('Ada', $this->joinedAuthor(), 'step 1: the join works');
        $sets = $this->admin->collections[$this->prefix . 'people_1']->retrieve()['synonym_sets'] ?? null;
        $this->assertNotEmpty($sets, 'the collection links its own synonym set');
        $rules = $this->admin->collections[$this->prefix . 'people_1']->retrieve()['curation_sets'] ?? null;
        $this->assertNotEmpty($rules, 'and its own rule set (AC-4)');

        // Step 2: switched on, it is a rebuild, and a dry run alters nothing.
        $this->useSettings($this->settings($counted + ['semantic' => self::STUB_SEMANTIC]));
        $diff = $this->plugin->collections->diff('people');
        $this->assertTrue($diff['needsRecreate']);
        $this->assertContains('meaning field added', $diff['recreateReasons']);
        $this->assertSame(Collections::ACTION_NEEDS_RECREATE, $this->plugin->collections->apply('people', true)['action']);
        $this->assertSame(Collections::ACTION_NEEDS_RECREATE, $this->plugin->collections->apply('people')['action'], 'never an alter (BR-6)');
        $this->assertNull($this->embeddingField('people_1'), 'nothing altered');

        // Step 3: the rebuild (BR-14, TN-9).
        $this->stub('DELETE', '/_stub/calls');
        $result = $this->plugin->collections->recreate('people');

        $this->assertSame(['people', 'posts'], array_column($result, 'collection'), 'the dependant is rebuilt in the same run');
        $this->assertSame([$this->prefix . 'people_2'], $this->physical('people'));
        $this->assertSame([$this->prefix . 'posts_2'], $this->physical('posts'));
        $this->assertSame('Ada', $this->joinedAuthor(), 'the join still resolves');
        $this->assertNotNull($this->embeddingField('people_2'));
        $this->assertSame($sets, $this->admin->collections[$this->prefix . 'people_2']->retrieve()['synonym_sets'] ?? null, 'sets still linked');
        $this->assertSame($rules, $this->admin->collections[$this->prefix . 'people_2']->retrieve()['curation_sets'] ?? null, 'the rule set still linked (AC-4)');

        $stored = $this->admin->collections[$this->prefix . 'people_2']->documents[(string)$author->id]->retrieve();
        $this->assertSame(5, $stored['popularity'] ?? null, 'the counter survives (TN-11)');
        $this->assertNotEmpty($stored['embedding'] ?? null, 'the document was embedded');
        $this->assertNotEmpty(json_decode($this->stub('GET', '/_stub/calls'), true)['calls'], 'through the provider');

        // Step 5 (BR-15, BR-4): status and the utility show the line and the key's name, never
        // its value; the word-only collection shows nothing new.
        $line = 'Searches by meaning: openai/stub-model, from title (weight 0.3, threshold none), key $TYPESENSE_TEST_EMBED_KEY';
        $key = (string)getenv('TYPESENSE_TEST_EMBED_KEY');
        $this->assertNotSame('', $key);

        $status = $this->statusOutput();
        $this->assertSame(1, substr_count($status, $line), $status);
        $this->assertSame(1, substr_count($status, 'Searches by meaning'), 'posts shows nothing new');
        $this->assertStringNotContainsString($key, $status);

        Craft::$app->getView()->setTemplateMode(View::TEMPLATE_MODE_CP);
        $html = Utility::contentHtml();
        $this->assertSame(1, preg_match('/<p data-semantic="people">([^<]*)<\/p>/', $html, $match), 'the test hook');
        $this->assertSame($line, html_entity_decode($match[1], ENT_QUOTES));
        $this->assertStringNotContainsString('data-semantic="posts"', $html);
        $this->assertStringNotContainsString($key, $html);

        // Step 6: nothing left to do.
        $this->assertTrue($this->plugin->collections->diff('people')['upToDate']);
        $this->assertTrue($this->plugin->collections->diff('posts')['upToDate']);
        $this->assertSame(Collections::ACTION_NONE, $this->plugin->collections->apply('people')['action']);
    }

    /**
     * TS-4 steps 1-3: a changed `from` order is a rebuild, a changed weight is nothing, and
     * switching meaning off drops the field in place.
     */
    public function testChangingAndSwitchingMeaningOff(): void
    {
        $this->indexedEntry('people', 'Ada');
        $semantic = ['from' => ['title', 'keywords']] + self::STUB_SEMANTIC;
        $this->useSettings($this->settings(['semantic' => $semantic]));
        $this->plugin->collections->recreate('people');
        $this->assertTrue($this->plugin->collections->diff('people')['upToDate']);

        // Step 1.
        $this->useSettings($this->settings(['semantic' => ['from' => ['keywords', 'title']] + $semantic]));
        $diff = $this->plugin->collections->diff('people');
        $this->assertTrue($diff['needsRecreate']);
        $this->assertSame(['meaning settings changed (from)'], $diff['recreateReasons']);
        $this->assertSame(Collections::ACTION_NEEDS_RECREATE, $this->plugin->collections->apply('people')['action']);
        $this->assertSame('embedding:([], alpha: 0.3)', $this->plugin->search->scopedKeyParams('people')['vector_query'] ?? null, 'keys still blend on the live field');

        // Step 2 (BR-11): the next key carries the new weight, with nothing rebuilt.
        $this->useSettings($this->settings(['semantic' => ['weight' => 0.7] + $semantic]));
        $this->assertTrue($this->plugin->collections->diff('people')['upToDate'], 'weight never touches the schema');
        $this->assertSame(Collections::ACTION_NONE, $this->plugin->collections->apply('people')['action']);
        $this->assertSame('embedding:([], alpha: 0.7)', $this->plugin->search->scopedKeyParams('people')['vector_query'] ?? null);

        // Step 3.
        $this->useSettings($this->settings());
        $this->assertFalse($this->plugin->collections->diff('people')['needsRecreate']);
        $applied = $this->plugin->collections->apply('people');
        $this->assertSame(Collections::ACTION_ALTER, $applied['action'], $applied['message']);
        $this->assertSame([$this->prefix . 'people_2'], $this->physical('people'), 'dropped in place, no new version');
        $this->assertNull($this->embeddingField('people_2'));
        $this->assertSame(1, $this->search('people', ['q' => 'Ada'])['found'], 'word search answers');
        $this->assertTrue($this->plugin->collections->diff('people')['upToDate']);

        $params = (array)$this->plugin->search->scopedKeyParams('people');
        $this->assertArrayNotHasKey('vector_query', $params, 'the next key carries no blend');
        $this->assertStringNotContainsString('embedding', implode(' ', array_map('strval', $params)));
    }

    /**
     * Semantic search 4.1: TS-1 step 4, TN-8, TN-14 and regression rows 3-4 against 30.0 and the
     * stub. Before the rebuild a key searches by words; after it, a page asking for its own fields,
     * its own `vector_query`, the vectors and `prefix=true` still gets the key's blend, no vector,
     * an answer from a remote model, and prefix matching on the word field; the preset's other
     * settings still apply, in a single search and in each search of a multi-search.
     */
    public function testAKeyBlendsMeaningWhateverThePageAsks(): void
    {
        $people = ['presets' => ['default' => ['query_by' => 'title', 'per_page' => 1]], 'search' => ['preset' => 'default']];
        $this->useRealSearchKey($people);
        $this->plugin->collections->apply('people');
        $this->plugin->presets->apply('people');
        $this->indexedEntry('people', 'Ada Lovelace');
        $this->indexedEntry('people', 'Grace Hopper');

        // Regression row 3: word-only, the page's own field list and the preset both still work.
        $words = $this->searchWithKey('people', ['q' => 'Lovelace', 'query_by' => 'title']);
        $this->assertSame(1, $words['found']);
        $this->assertArrayNotHasKey('vector_distance', $words['hits'][0]);

        // Declared, not yet rebuilt: search is unchanged (state table, B3 guardrail).
        $people += ['semantic' => self::STUB_SEMANTIC];
        $this->useSettings($this->settings($people));
        $this->assertSame(1, $this->searchWithKey('people', ['q' => 'Lovelace', 'query_by' => 'title'])['found']);

        $this->plugin->collections->recreate('people');

        // TS-1 step 4: the page sends only `q` and its own `query_by`.
        $nonsense = bin2hex(random_bytes(6));
        $found = $this->searchWithKey('people', ['q' => $nonsense, 'query_by' => 'title']);
        $this->assertSame(2, $found['found'], 'meaning finds what the words cannot (no threshold for a provider)');
        $this->assertCount(1, $found['hits'], 'the preset\'s per_page still applies (regression row 4)');
        $this->assertArrayHasKey('vector_distance', $found['hits'][0]);
        $this->assertArrayNotHasKey('embedding', $found['hits'][0]['document']);

        // TN-8: the page's own vector_query (a threshold nothing passes) and its own field lists lose.
        $asked = $this->searchWithKey('people', [
            'q' => bin2hex(random_bytes(6)), 'query_by' => 'title',
            'vector_query' => 'embedding:([], alpha: 0.3, distance_threshold: 0.000001)',
            'exclude_fields' => '', 'include_fields' => 'id,title,embedding',
        ]);
        $this->assertSame(2, $asked['found'], 'the key\'s vector_query wins');
        $this->assertArrayNotHasKey('embedding', $asked['hits'][0]['document'], 'BR-10');

        // TN-14: a remote model with the page's prefix=true answers, prefix-matching the title.
        $prefixed = $this->searchWithKey('people', ['q' => 'Lovel', 'query_by' => 'title', 'prefix' => 'true', 'per_page' => 2]);
        $this->assertSame('Ada Lovelace', $prefixed['hits'][0]['document']['title'] ?? null);
        $this->assertGreaterThan(0, $prefixed['hits'][0]['text_match'] ?? 0, 'the word field still matches by prefix');

        // Each search of a multi-search.
        $key = (string)$this->plugin->search->scopedKey('people');
        $multi = $this->plugin->client->createClient($this->settings(), 0, $key)->multiSearch->perform(['searches' => [
            ['collection' => $this->prefix . 'people', 'q' => bin2hex(random_bytes(6)), 'query_by' => 'title', 'prefix' => 'true'],
        ]]);
        $this->assertSame(2, $multi['results'][0]['found'] ?? null, json_encode($multi['results'][0] ?? []) ?: '');
        $this->assertArrayHasKey('vector_distance', $multi['results'][0]['hits'][0]);
    }

    /**
     * TN-10 (BR-17): with the provider down at search time, a search of the collection searched by
     * meaning fails with Typesense's error, and a word-only collection on the same server still
     * answers. Random queries, so the server's embedding cache cannot answer for the provider.
     */
    public function testAProviderDownAtSearchTimeFailsOnlyThatCollectionsSearch(): void
    {
        $this->useRealSearchKey(self::WORD_PRESET);
        $this->plugin->collections->apply('people');
        $this->plugin->presets->apply('people');
        JoiningFormatter::$authorId = (string)$this->indexedEntry('people', $this->unseen('Ada'))->id;
        $post = $this->unseen('Engines');
        $this->indexedEntry('posts', $post);
        $this->useSettings($this->settings(['semantic' => self::STUB_SEMANTIC] + self::WORD_PRESET));
        $this->plugin->collections->recreate('people');

        $this->assertSame(1, $this->searchWithKey('people', ['q' => bin2hex(random_bytes(6)), 'query_by' => 'title'])['found'], 'meaning answers while the provider is up');

        $this->stubConfig(['down' => true]);

        try {
            $this->searchWithKey('people', ['q' => bin2hex(random_bytes(6)), 'query_by' => 'title']);
            $this->fail('a search needing the provider answered while it was down');
        } catch (TypesenseClientError $e) {
            $this->assertNotSame('', $e->getMessage(), 'Typesense says why');
        }

        $this->assertSame(1, $this->searchWithKey('posts', ['q' => $post, 'query_by' => 'title'])['found'], 'the word-only collection is unaffected');
    }

    /**
     * TS-4 steps 4-6 (BR-7): a rotated key is one drop-and-add PATCH the server checks with one
     * call and no re-embedding, and the next write and the next meaning search use it; a refused
     * key keeps the old one and search working; a changed `from` refuses the rotation unsent.
     */
    public function testARotatedKeyIsSwappedInPlaceAndARefusedOneChangesNothing(): void
    {
        $this->indexedEntry('people', 'Ada');
        $this->indexedEntry('people', 'Grace');
        $this->useSettings($this->settings(['semantic' => self::STUB_SEMANTIC]));
        $this->plugin->collections->recreate('people');
        $version = $this->aliasTarget('people');
        $rotated = ['apiKey' => '$TYPESENSE_TEST_EMBED_KEY_ROTATED'] + self::STUB_SEMANTIC;
        $newKey = (string)getenv('TYPESENSE_TEST_EMBED_KEY_ROTATED');

        // Step 4.
        $this->useSettings($this->settings(['semantic' => $rotated]));
        $this->assertTrue($this->plugin->collections->diff('people')['upToDate'], 'a rotation is not a schema change');
        $this->stub('DELETE', '/_stub/calls');

        $result = $this->plugin->collections->rotateKey('people');

        $this->assertSame(Collections::ACTION_ROTATE, $result['action'], $result['message']);
        // The server checks the key by embedding its own text, "typesense", and no stored
        // document's: no re-embedding. How many checks varies on 30.0 (0 to 2 seen, 9 Nov 2026;
        // profile, "Provider calls on 30.0 are not a fixed count"), so the texts are what is asserted.
        $calls = $this->stubCalls();
        $this->assertSame(
            array_fill(0, count($calls), [$newKey, 1, 'typesense']),
            array_map(static fn(array $c) => [$c['key'], $c['n'], $c['first']], $calls),
            'only the server\'s own check, with the new key: ' . json_encode($calls),
        );
        $this->assertSame([$version], $this->physical('people'), 'the same version, nothing rebuilt');
        $this->assertSame(2, $this->search('people')['found']);

        // Texts this server has never embedded: a repeated one may reach the provider not at all.
        $written = 'Hopper ' . bin2hex(random_bytes(4));
        $this->stub('DELETE', '/_stub/calls');
        $this->indexedEntry('people', $written);
        $this->assertGreaterThan(0, $this->meaningSearch('compiler ' . bin2hex(random_bytes(4)))['found'], 'a meaning search answers (no "Text embedder was not found.")');
        $this->assertCount(2, $this->stubCalls(), 'one write, one search');
        $keys = array_unique(array_column($this->stubCalls(), 'key'));
        $this->assertSame([$newKey], array_values($keys), 'the next write and the next search reach the provider with the new key');

        // Step 5.
        $wrong = 'sk-wrong-rotation-' . bin2hex(random_bytes(4));
        $_SERVER['TS_IT_ROTATION_KEY'] = $wrong;
        $this->useSettings($this->settings(['semantic' => ['apiKey' => '$TS_IT_ROTATION_KEY'] + self::STUB_SEMANTIC]));

        try {
            $this->plugin->collections->rotateKey('people');
            $this->fail('a refused key was accepted');
        } catch (SyncException $e) {
            $chain = '';

            for ($link = $e; $link !== null; $link = $link->getPrevious()) {
                $chain .= $link->getMessage() . "\n";
            }

            $this->assertStringStartsWith('The provider refused the key.', $e->getMessage());
            $this->assertStringContainsString(Secrets::mask($wrong), $e->getMessage());
            $this->assertStringNotContainsString($wrong, $chain);
        } finally {
            unset($_SERVER['TS_IT_ROTATION_KEY']);
        }

        $this->stub('DELETE', '/_stub/calls');
        $this->assertGreaterThan(0, $this->meaningSearch('lovelace ' . bin2hex(random_bytes(4)))['found'], 'search works');
        $this->assertCount(1, $this->stubCalls());
        $this->assertSame([$newKey], array_values(array_unique(array_column($this->stubCalls(), 'key'))), 'the live field still uses the old key');

        // Step 6.
        $this->useSettings($this->settings(['semantic' => ['from' => ['title', 'keywords']] + $rotated]));
        $this->stub('DELETE', '/_stub/calls');

        $result = $this->plugin->collections->rotateKey('people');

        $this->assertSame(Collections::ACTION_BLOCKED, $result['action']);
        $this->assertStringContainsString('Meaning settings changed: rebuild instead', $result['message']);
        $this->assertSame([], $this->stubCalls(), 'nothing sent');
        $this->assertSame(['title'], $this->embeddingField(substr($version, strlen($this->prefix)))['embed']['from'], 'the live field is unchanged');
    }

    /**
     * A search through the meaning field, as a blended key will send it.
     *
     * @return array<string, mixed>
     */
    private function meaningSearch(string $q): array
    {
        // A remote embedder refuses prefix search (BR-9).
        return $this->search('people', ['q' => $q, 'query_by' => 'title,embedding', 'prefix' => 'false']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function stubCalls(): array
    {
        return json_decode($this->stub('GET', '/_stub/calls'), true)['calls'];
    }

    /**
     * TN-7: a slow embedder is waited for past the request timeout, in batches of at most the
     * batch size.
     */
    public function testASlowEmbedderIsWaitedFor(): void
    {
        foreach (['Ada', 'Grace', 'Edsger'] as $title) {
            $this->indexedEntry('people', $this->unseen($title));
        }

        // A 2 s request timeout the 3 s embedder would fail, were imports not given longer.
        $this->useSettings($this->settings(['semantic' => self::STUB_SEMANTIC], ['timeout' => 2, 'batchSize' => 1]));

        $result = $this->plugin->collections->recreate('people', $this->slowAfterFirstBatch(3.0));

        $this->assertSame(3, $result[0]['indexed'], 'every slow batch was written');
        $this->assertSame($this->prefix . 'people_2', $this->aliasTarget('people'));
    }

    /**
     * TN-7: a batch slower than the import timeout fails the build, and the recreate deletes its
     * new version and leaves the alias alone. The server is still embedding the batch the client
     * gave up on, so the delete waits behind it: here about 2 s, past the 1 s request timeout.
     */
    public function testATimedOutBatchFailsTheBuildAndItsVersionIsDeleted(): void
    {
        $this->indexedEntry('people', $this->unseen('Ada'));
        $this->indexedEntry('people', $this->unseen('Grace'));
        $this->plugin->client->importTimeout = 3;
        $this->useSettings($this->settings(['semantic' => self::STUB_SEMANTIC], ['timeout' => 1, 'batchSize' => 1]));

        try {
            $this->plugin->collections->recreate('people', $this->slowAfterFirstBatch(5.0));
            $this->fail('a timed-out batch was swapped in');
        } catch (SyncException $e) {
            $this->assertStringContainsString($this->prefix . 'people_2 was deleted', $e->getMessage());
        }

        $this->assertSame([$this->prefix . 'people_1'], $this->physical('people'), 'the new version is deleted');
        $this->assertSame($this->prefix . 'people_1', $this->aliasTarget('people'), 'the alias is unchanged');
        $this->assertSame(2, $this->search('people')['found']);
    }

    /**
     * A progress callback that slows the stub embedder once the first batch is written, so the
     * trial and the create are not slowed.
     */
    private function slowAfterFirstBatch(float $delay): callable
    {
        $set = false;

        return function() use (&$set, $delay): void {
            if (!$set) {
                $set = true;
                $this->stubConfig(['delay' => $delay]);
            }
        };
    }

    /**
     * The stub's model and key, from the test environment.
     */
    private const STUB_SEMANTIC = [
        'from' => ['title'], 'model' => 'openai/stub-model', 'apiKey' => '$TYPESENSE_TEST_EMBED_KEY', 'url' => '$TYPESENSE_TEST_EMBEDDER_URL',
    ];

    /**
     * The preset settings() gives a meaning collection that declares no `search` of its own.
     */
    private const WORD_PRESET = ['presets' => ['default' => ['query_by' => 'title']], 'search' => ['preset' => 'default']];

    /**
     * The search-only key the settings carry: a placeholder until a test makes a real one with
     * useRealSearchKey(), since signing never reaches the server.
     */
    private string $searchKey = 'unused-search-key';

    private ?int $searchKeyId = null;

    /**
     * Make a real search-only key and put it in the settings, so a signed key can search.
     *
     * @param array<string, mixed> $people
     */
    private function useRealSearchKey(array $people): void
    {
        $key = $this->admin->keys->create(['description' => $this->prefix . 'search', 'actions' => ['documents:search'], 'collections' => ['*']]);
        $this->searchKey = (string)$key['value'];
        $this->searchKeyId = (int)$key['id'];
        $this->useSettings($this->settings($people));
    }

    /**
     * Search through a key the plugin signed, as a page's script would.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function searchWithKey(string $collection, array $params): array
    {
        $key = (string)$this->plugin->search->scopedKey($collection);
        $client = $this->plugin->client->createClient($this->settings(), 0, $key);

        return $client->collections[$this->prefix . $collection]->documents->search($params);
    }

    private bool $stubTouched = false;

    /**
     * The live `embedding` field of a physical collection, or null.
     *
     * @return array<string, mixed>|null
     */
    private function embeddingField(string $version): ?array
    {
        foreach ($this->admin->collections[$this->prefix . $version]->retrieve()['fields'] ?? [] as $field) {
            if (($field['name'] ?? null) === 'embedding') {
                return $field;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $config
     */
    private function stubConfig(array $config): void
    {
        $this->stubTouched = true;
        $url = rtrim((string)getenv('TYPESENSE_TEST_EMBEDDER_URL'), '/') . '/_stub/config';
        $body = file_get_contents($url, false, stream_context_create(['http' => [
            'method' => 'PUT', 'header' => 'Content-Type: application/json', 'content' => (string)json_encode($config),
        ]]));
        $this->assertNotFalse($body, "PUT $url");
    }

    // TS-4 steps 2–4 ----------------------------------------------------------------------------

    public function testSearchAnswersThroughoutAndAMidBuildSaveReachesTheNewVersion(): void
    {
        $entries = [];
        foreach (['Ada', 'Grace', 'Edsger'] as $title) {
            $entries[] = $this->indexedEntry('people', $title);
        }

        // A change only a recreate can make.
        $this->useSettings($this->settings(['defaultSortingField' => 'priority']));
        $this->assertSame(Collections::ACTION_NEEDS_RECREATE, $this->plugin->collections->apply('people')['action']);

        $searches = [];
        $edited = false;

        $result = $this->plugin->collections->recreate('people', function(string $collection, int $indexed) use (&$searches, &$edited, $entries): void {
            $searches[] = $this->search('people')['found'];

            // An editor saves mid-build, and its queued sync runs, writing to the old version.
            if (!$edited) {
                $edited = true;
                $entries[0]->title = 'Ada Lovelace';
                $this->save($entries[0]);
                $this->runQueue();
            }
        });

        $this->assertNotEmpty($searches, 'the build was observed');
        $this->assertSame(array_fill(0, count($searches), 3), $searches, 'every search during the build answered in full');

        $this->assertSame(['people', 'posts'], array_column($result, 'collection'), 'posts joins into people');
        $this->assertSame($this->prefix . 'people_1', $result[0]['from']);
        $this->assertSame($this->prefix . 'people_2', $result[0]['to']);
        $this->assertSame(3, $result[0]['indexed']);
        $this->assertGreaterThanOrEqual(1, $result[0]['resynced']);
        $this->assertSame($this->prefix . 'people_1', $result[0]['dropped']);

        $this->assertSame('Ada Lovelace', $this->document('people', $entries[0])['title'] ?? null, 'no lost update (BR-15)');
        $this->assertSame(3, $this->search('people')['found']);
        $this->assertSame([$this->prefix . 'people_2'], $this->physical('people'), 'only the new version is left');
        $this->assertSame($this->prefix . 'people_2', $this->aliasTarget('people'));
        $this->assertTrue($this->plugin->collections->diff('people')['upToDate']);
    }

    // TN-12 -------------------------------------------------------------------------------------

    public function testAFailedBuildDeletesTheNewVersionAndLeavesTheAliasAlone(): void
    {
        $this->indexedEntry('people', 'Ada');
        $this->indexedEntry('people', 'Grace');

        Event::on(Sync::class, Sync::EVENT_BEFORE_INDEX_DOCUMENT, static function(IndexDocumentEvent $event): void {
            throw new RuntimeException('formatter blew up');
        });

        try {
            $this->plugin->collections->recreate('people');
            $this->fail('the failed build was swapped in');
        } catch (SyncException $e) {
            $this->assertStringContainsString('formatter blew up', $e->getMessage(), 'the error is shown');
            $this->assertStringContainsString($this->prefix . 'people_2 was deleted', $e->getMessage());
        }

        $this->assertSame([$this->prefix . 'people_1'], $this->physical('people'), 'the new version is deleted');
        $this->assertSame($this->prefix . 'people_1', $this->aliasTarget('people'), 'the alias is unchanged');
        $this->assertSame(2, $this->search('people')['found']);
        $this->assertSame($this->prefix . 'posts_1', $this->aliasTarget('posts'), 'no dependant was touched');
    }

    // Semantic search TS-3, TN-6 (stub embedder) -------------------------------------------------

    /**
     * TS-3 steps 1-4: a refused provider key stops the recreate before anything is built, in BR-8's
     * words, with the key masked everywhere, and live search is untouched.
     */
    public function testATrialRefusedKeyStopsTheRecreateBeforeAnythingChanges(): void
    {
        $this->indexedEntry('people', 'Ada');
        $wrong = 'sk-wrong-trial-key-' . bin2hex(random_bytes(4));
        $_SERVER['TS_IT_TRIAL_KEY'] = $wrong;
        $this->useSettings($this->settings(['semantic' => [
            'from' => ['title'], 'model' => 'openai/stub-model', 'apiKey' => '$TS_IT_TRIAL_KEY', 'url' => '$TYPESENSE_TEST_EMBEDDER_URL',
        ]]));

        try {
            [$e, $chain, $logged] = $this->recreateRefused('people');
        } finally {
            unset($_SERVER['TS_IT_TRIAL_KEY']);
        }

        $this->assertStringStartsWith('The provider refused the key.', $e->getMessage());
        $this->assertStringContainsString(Secrets::mask($wrong), $e->getMessage(), 'the key is shown masked');
        $this->assertStringNotContainsString($wrong, $chain);
        $this->assertStringNotContainsString($wrong, $logged);
        $this->assertSame([$this->prefix . 'people_1'], $this->physical('people'), 'no new version');
        $this->assertSame([], $this->trials(), 'no trial collection left');
        $this->assertSame($this->prefix . 'people_1', $this->aliasTarget('people'), 'the alias is unchanged');
        $this->assertSame(1, $this->search('people', ['q' => 'Ada'])['found'], 'word search answers as before');
        $this->assertSame($this->prefix . 'posts_1', $this->aliasTarget('posts'), 'no dependant was touched');
    }

    /**
     * TS-3 step 5: an unknown built-in model is named, and nothing changes.
     */
    public function testATrialWithAnUnknownModelNamesIt(): void
    {
        $this->indexedEntry('people', 'Ada');
        $this->useSettings($this->settings(['semantic' => ['from' => ['title'], 'model' => 'ts/does-not-exist']]));

        [$e] = $this->recreateRefused('people');

        $this->assertStringStartsWith('The model is not known to the server.', $e->getMessage());
        $this->assertSame([$this->prefix . 'people_1'], $this->physical('people'));
        $this->assertSame([], $this->trials());
    }

    /**
     * TN-6 and the passing trial: a fresh name each run, a leftover from a killed run never reused
     * or touched, one embedded document, and nothing of its own left. The server's own key check
     * (it embeds "typesense") may be served from its cache, so only the document's call is counted.
     */
    public function testAPassingTrialEmbedsOneDocumentAndLeavesNothingOfItsOwn(): void
    {
        $titles = [$this->unseen('Ada'), $this->unseen('Grace')];
        $this->indexedEntry('people', $titles[0]);
        $this->indexedEntry('people', $titles[1]);
        $leftover = $this->prefix . Semantic::TRIAL_NAME . 'killedrun';
        $this->admin->collections->create(['name' => $leftover, 'fields' => [['name' => 'title', 'type' => 'string']]]);
        $this->useSettings($this->settings(['semantic' => [
            'from' => ['title'], 'model' => 'openai/stub-model', 'apiKey' => '$TYPESENSE_TEST_EMBED_KEY', 'url' => '$TYPESENSE_TEST_EMBEDDER_URL',
        ]]));
        $this->stub('DELETE', '/_stub/calls');

        $this->plugin->semantic->trial('people');

        $calls = json_decode($this->stub('GET', '/_stub/calls'), true)['calls'];
        // Typesense joins the `from` fields with a space after each, so a title arrives as "<title> ".
        $documents = array_values(array_filter($calls, static fn(array $call) => in_array(trim((string)$call['first']), $titles, true)));
        $this->assertCount(1, $documents, 'the trial embeds one document: ' . json_encode($calls));
        $this->assertSame(1, $documents[0]['n'], 'and only that one');
        $this->assertSame([], array_values(array_filter($calls, static fn(array $call) => !in_array(trim((string)$call['first']), ['typesense', ...$titles], true))), 'nothing else is sent but the key check');
        $this->assertSame([$leftover], $this->trials(), 'the leftover is neither reused nor deleted');
        $this->assertSame(2, $this->search('people')['found'], 'the live collection is untouched');
    }

    /**
     * BR-8, found in the 6.2 browser pass: a trial whose create outlasts the client (a first model
     * load) is sent once, never retried under the same name, reported as still loading rather than
     * refused, and its collection, which the server goes on to create, is deleted once it appears.
     * A fresh model name each run, or the server's text cache could skip the slow check.
     */
    public function testATrialThatOutlastsTheClientIsReportedAndItsCollectionDeleted(): void
    {
        $this->indexedEntry('people', 'Ada');
        $this->plugin->client->importTimeout = 1;
        $this->plugin->semantic->trialCleanupWait = 15;
        $this->useSettings($this->settings(['semantic' => [
            'from' => ['title'], 'model' => 'openai/stub-' . bin2hex(random_bytes(4)), 'apiKey' => '$TYPESENSE_TEST_EMBED_KEY', 'url' => '$TYPESENSE_TEST_EMBEDDER_URL',
        ]], ['timeout' => 1]));
        $this->stub('DELETE', '/_stub/calls');
        $this->stubConfig(['delay' => 3.0]);

        [$e] = $this->recreateRefused('people');

        $this->assertStringStartsWith('Typesense is still loading the model; try again in a minute.', $e->getMessage());
        // Past the embedder's delay, so a create the server was still finishing has finished.
        sleep(4);
        $this->assertCount(1, json_decode($this->stub('GET', '/_stub/calls'), true)['calls'], 'the create was sent once, never retried');
        $this->assertSame([], $this->trials(), 'the trial the server went on to create is deleted');
        $this->assertSame([$this->prefix . 'people_1'], $this->physical('people'), 'no new version');
        $this->assertSame($this->prefix . 'people_1', $this->aliasTarget('people'), 'the alias is unchanged');
    }

    /**
     * @return array{0: SyncException, 1: string, 2: string} The refusal, its whole chain, the log.
     */
    private function recreateRefused(string $collection): array
    {
        $logger = Craft::getLogger();
        $capture = new Logger(['flushInterval' => 0]);
        Craft::setLogger($capture);

        try {
            $this->plugin->collections->recreate($collection);
            $this->fail('the trial let a refused meaning field through');
        } catch (SyncException $e) {
            $chain = '';

            for ($link = $e; $link !== null; $link = $link->getPrevious()) {
                $chain .= $link->getMessage() . "\n";
            }
        } finally {
            Craft::setLogger($logger);
        }

        return [$e, $chain, implode("\n", array_map(static fn(array $m) => (string)$m[0], $capture->messages))];
    }

    /**
     * Trial collections on the server under this test's prefix.
     *
     * @return string[]
     */
    private function trials(): array
    {
        return array_values(array_filter(
            array_map(static fn($c) => (string)$c['name'], (array)$this->admin->collections->retrieve()),
            fn(string $name) => str_starts_with($name, $this->prefix . Semantic::TRIAL_NAME),
        ));
    }

    /**
     * `collections/status`'s output, stdout and stderr together.
     */
    private function statusOutput(): string
    {
        $created = $this->plugin->createController('collections/status');
        $this->assertIsArray($created);
        [$controller, $action] = $created;
        $this->assertInstanceOf(Controller::class, $controller);
        $out = '';
        $write = function(string $string) use (&$out): int {
            $out .= $string;

            return strlen($string);
        };

        /** @var Controller $stub */
        $stub = Stub::construct($controller::class, [$controller->id, $this->plugin], ['stdout' => $write, 'stderr' => $write]);
        $stub->runAction($action);

        return $out;
    }

    /**
     * Call the stub embedder's test switches.
     */
    private function stub(string $method, string $path): string
    {
        $url = rtrim((string)getenv('TYPESENSE_TEST_EMBEDDER_URL'), '/') . $path;
        $body = file_get_contents($url, false, stream_context_create(['http' => ['method' => $method]]));
        $this->assertNotFalse($body, "$method $url");

        return $body;
    }

    public function testABuildThatMakesNothingIsNotSwappedOverALiveVersion(): void
    {
        $this->indexedEntry('people', 'Ada');

        Event::on(Sync::class, Sync::EVENT_BEFORE_INDEX_DOCUMENT, static function(IndexDocumentEvent $event): void {
            $event->isValid = false;
        });

        $this->expectException(SyncException::class);
        $this->expectExceptionMessageMatches('/made no documents/');

        try {
            $this->plugin->collections->recreate('people');
        } finally {
            $this->assertSame($this->prefix . 'people_1', $this->aliasTarget('people'));
            $this->assertSame(1, $this->search('people')['found']);
        }
    }

    // TS-7 steps 1–2 ----------------------------------------------------------------------------

    public function testAJoinKeepsAnsweringWhileAndAfterTheJoinedCollectionIsRecreated(): void
    {
        $author = $this->indexedEntry('people', 'Ada');
        JoiningFormatter::$authorId = (string)$author->id;
        $this->indexedEntry('posts', 'On engines');

        $this->assertSame('Ada', $this->joinedAuthor(), 'step 1: the join works');

        $order = [];
        $joins = [];

        $result = $this->plugin->collections->recreate('people', function(string $collection) use (&$order, &$joins): void {
            $order[] = $collection;
            $joins[] = $this->joinedAuthor();
        });

        $this->assertSame(['people', 'posts'], array_values(array_unique($order)), 'posts rebuilt after people');
        $this->assertSame(array_fill(0, count($joins), 'Ada'), $joins, 'the join answered during both builds');
        $this->assertSame(['people', 'posts'], array_column($result, 'collection'));
        $this->assertSame('Ada', $this->joinedAuthor(), 'step 2: the join works after the run');
        $this->assertSame([$this->prefix . 'people_2'], $this->physical('people'));
        $this->assertSame([$this->prefix . 'posts_2'], $this->physical('posts'));
        $this->assertTrue($this->plugin->collections->diff('posts')['upToDate'], 'a reference to the new version reads as the declared alias');
        // BR-2: the dependant's new version links its own sets too.
        $this->assertTrue($this->plugin->collections->diff('people')['upToDate']);
        $this->assertSame([], $this->plugin->collections->diff('posts')['missingLinks']);
    }

    public function testADependantThatFailsToBuildLeavesEverythingAsItWas(): void
    {
        $author = $this->indexedEntry('people', 'Ada');
        JoiningFormatter::$authorId = (string)$author->id;
        $this->indexedEntry('posts', 'On engines');

        Event::on(Sync::class, Sync::EVENT_BEFORE_INDEX_DOCUMENT, static function(IndexDocumentEvent $event): void {
            if ($event->target->collection === 'posts') {
                throw new RuntimeException('posts formatter blew up');
            }
        });

        try {
            $this->plugin->collections->recreate('people');
            $this->fail('a failed dependant went unreported');
        } catch (SyncException $e) {
            $this->assertStringContainsString('Nothing was recreated', $e->getMessage());
            $this->assertStringContainsString('posts formatter blew up', $e->getMessage());
        }

        Event::off(Sync::class, Sync::EVENT_BEFORE_INDEX_DOCUMENT);

        $this->assertSame([$this->prefix . 'people_1'], $this->physical('people'), 'the people version already built is deleted too');
        $this->assertSame([$this->prefix . 'posts_1'], $this->physical('posts'));
        $this->assertSame($this->prefix . 'people_1', $this->aliasTarget('people'));
        $this->assertSame('Ada', $this->joinedAuthor());

        // Once the problem is gone, the same command finishes the job.
        $this->plugin->collections->recreate('people');
        $this->assertSame([$this->prefix . 'people_2'], $this->physical('people'));
        $this->assertSame([$this->prefix . 'posts_2'], $this->physical('posts'));
        $this->assertSame('Ada', $this->joinedAuthor());
    }

    // Helpers -----------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $people
     * @param array<string, mixed> $values Other settings.
     */
    private function settings(array $people = [], array $values = []): Settings
    {
        // A meaning collection needs a preset whose `query_by` its keys blend into (TN-13).
        if (isset($people['semantic']) && !isset($people['search'])) {
            $people += self::WORD_PRESET;
        }

        return new Settings($values + [
            'host' => (string)getenv('TYPESENSE_TEST_HOST'),
            'port' => (string)getenv('TYPESENSE_TEST_PORT'),
            'protocol' => (string)getenv('TYPESENSE_TEST_PROTOCOL'),
            'apiKey' => (string)getenv('TYPESENSE_TEST_API_KEY'),
            'searchApiKey' => $this->searchKey,
            'collectionPrefix' => $this->prefix,
            'collections' => ['people' => $people, 'posts' => []],
            'sources' => [
                ['handle' => $this->sections['people']->handle, 'collection' => 'people', 'formatter' => DocumentFormatter::class],
                ['handle' => $this->sections['posts']->handle, 'collection' => 'posts', 'formatter' => JoiningFormatter::class],
            ],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($this->plugin->client->createClient($settings, 0));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function search(string $collection, array $params = []): array
    {
        return $this->admin->collections[$this->prefix . $collection]->documents->search($params + ['q' => '*', 'query_by' => 'title']);
    }

    /**
     * The author title the first post's join brings back, or null.
     */
    private function joinedAuthor(): ?string
    {
        $people = $this->prefix . 'people';
        $hit = $this->search('posts', ['include_fields' => sprintf('title,$%s(title)', $people)])['hits'][0]['document'] ?? [];

        return $hit[$people]['title'] ?? null;
    }

    /**
     * The versions of a collection on the server, sorted.
     *
     * @return string[]
     */
    private function physical(string $collection): array
    {
        $names = array_values(array_filter(
            array_map(static fn($c) => (string)$c['name'], (array)$this->admin->collections->retrieve()),
            fn(string $name) => preg_match('/^' . preg_quote($this->prefix . $collection, '/') . '_\d+$/', $name) === 1,
        ));
        sort($names);

        return $names;
    }

    private function aliasTarget(string $collection): string
    {
        return (string)$this->admin->aliases[$this->prefix . $collection]->retrieve()['collection_name'];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function document(string $collection, Entry $entry): ?array
    {
        $hits = $this->search($collection, ['filter_by' => 'id:=' . $entry->id])['hits'] ?? [];

        return $hits[0]['document'] ?? null;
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

    /**
     * A title the server has never embedded. Typesense 30.0 caches remote embeddings by text across
     * the server, so a fixed title an earlier test or run embedded may never reach the stub (see the
     * profile's "Provider calls on 30.0 are not a fixed count").
     */
    private function unseen(string $name): string
    {
        return $name . ' ' . bin2hex(random_bytes(4));
    }

    /**
     * A saved entry whose document is in its collection, with the queue empty.
     */
    private function indexedEntry(string $section, string $title): Entry
    {
        $entry = new Entry([
            'sectionId' => $this->sections[$section]->id,
            'typeId' => $this->sections[$section]->getEntryTypes()[0]->id,
            'title' => $title,
            'slug' => ElementHelper::generateSlug($title),
        ]);
        $this->save($entry);
        $this->runQueue();
        $this->assertNotNull($this->document($section, $entry), sprintf('"%s" was indexed', $title));

        return $entry;
    }

    private function runQueue(): void
    {
        $queue = Craft::$app->getQueue();
        $this->assertInstanceOf(\craft\queue\Queue::class, $queue);
        $queue->run();
    }

    private function save(Entry $entry): void
    {
        $this->assertTrue(Craft::$app->getElements()->saveElement($entry), implode(' ', $entry->getFirstErrors()));
    }
}
