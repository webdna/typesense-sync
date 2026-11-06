<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Test\Unit;
use Craft;
use craft\helpers\Db;
use Typesense\Client as TypesenseClient;
use Typesense\Exceptions\TypesenseClientError;
use webdna\typesensesync\formatters\BaseFormatter;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\models\StopwordSet;
use webdna\typesensesync\records\StopwordPickRecord;
use webdna\typesensesync\services\Presets;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;

/**
 * TS-5 against the real server: a page rendered with `craft.typesense.searchConfig()` gets a key
 * that finds published content, never content outside its window whatever the browser asks, never
 * the admin key, and stops working once it expires (BR-17, BR-18, BR-20).
 */
class SearchTest extends Unit
{
    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

    private string $searchKey = '';

    private ?int $searchKeyId = null;

    private int $now;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->prefix = 'it' . bin2hex(random_bytes(4)) . '_';
        $this->now = time();

        $this->admin = $this->plugin->client->createClient($this->settings(), 0);
        $key = $this->admin->keys->create([
            'description' => $this->prefix . 'search',
            'actions' => ['documents:search'],
            'collections' => ['*'],
        ]);
        $this->searchKey = (string)$key['value'];
        $this->searchKeyId = (int)$key['id'];

        $this->useSettings($this->settings());
        $this->plugin->collections->apply('content');
        $this->plugin->sync->import('content', [
            $this->document('live', 'Published', $this->now - 3600, BaseFormatter::FAR_FUTURE),
            $this->document('future', 'Scheduled', $this->now + 86400, BaseFormatter::FAR_FUTURE),
            $this->document('expired', 'Withdrawn', $this->now - 86400, $this->now - 60),
        ]);
    }

    protected function _after(): void
    {
        $this->plugin->search->setNow(null);
        Db::delete(StopwordPickRecord::TABLE);
        TestCollections::deleteAll($this->admin, $this->prefix);

        if ($this->searchKeyId !== null) {
            $this->admin->keys[$this->searchKeyId]->delete();
        }

        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
    }

    public function testAPageKeyFindsOnlyPublishedContentAndNeverCarriesTheAdminKey(): void
    {
        // Step 1: a template asks for the configuration, as a search page would.
        $html = Craft::$app->getView()->renderString(
            "{% set search = craft.typesense.searchConfig('content') %}"
            . "<div data-search=\"{{ search|json_encode|e('html_attr') }}\"></div>",
        );
        preg_match('/data-search="([^"]*)"/', $html, $matches);
        $config = json_decode(html_entity_decode($matches[1] ?? '', ENT_QUOTES), true);

        $this->assertIsArray($config, $html);
        $this->assertSame((string)getenv('TYPESENSE_TEST_HOST'), $config['host']);
        $this->assertSame($this->prefix . 'content', $config['collection'], 'the alias, not a version');

        // Step 3: the admin key is nowhere in the page, and neither is the search key itself.
        $this->assertStringNotContainsString((string)getenv('TYPESENSE_TEST_API_KEY'), $html);
        $this->assertStringNotContainsString($this->searchKey, $html);

        // Step 2: the key searches.
        $this->assertSame(['live'], $this->ids($config['apiKey'], []));

        // Step 4: outside the window, whatever the browser asks for.
        $this->assertSame([], $this->ids($config['apiKey'], ['filter_by' => 'id:[future,expired]']));
        $this->assertSame([], $this->ids($config['apiKey'], ['filter_by' => 'postDate:>' . $this->now . ' || expiryDate:<' . $this->now]));
    }

    public function testACallersFilterNarrowsButNeverReachesOutsideTheWindow(): void
    {
        $key = (string)$this->plugin->search->scopedKey('content', ['filter' => 'title:=[Published,Scheduled,Withdrawn] || id:*']);

        $this->assertSame(['live'], $this->ids($key, []));
        $this->assertSame([], $this->ids((string)$this->plugin->search->scopedKey('content', ['filter' => 'id:=future']), []));
    }

    public function testExcludedFieldsAreNeverReturned(): void
    {
        $this->useSettings($this->settings(['search' => ['excludeFields' => ['keywords']]]));
        $key = (string)$this->plugin->search->scopedKey('content');

        $hit = $this->search($key, ['exclude_fields' => '', 'include_fields' => 'id,title,keywords'])['hits'][0]['document'] ?? [];

        $this->assertSame('live', $hit['id'] ?? null);
        $this->assertArrayNotHasKey('keywords', $hit);
    }

    public function testAKeyPastItsTtlIsRefused(): void
    {
        // Step 5: made 3601 s ago, so it expired a second ago.
        $this->plugin->search->setNow($this->now - 3601);
        $key = (string)$this->plugin->search->scopedKey('content');

        $refused = null;
        try {
            $this->search($key, []);
        } catch (TypesenseClientError $e) {
            $refused = $e;
        }

        $this->assertNotNull($refused, 'an expired scoped key still searched');

        $this->plugin->search->setNow(null);
        $this->assertSame(['live'], $this->ids((string)$this->plugin->search->scopedKey('content'), []));
    }

    public function testStopwordsApplyThroughTheKeyOnlyWhenPickedAndARequestCannotSwitchThemOff(): void
    {
        // TS-1 step 1 (BR-1, BR-3): "garden shed" has no "the", so it matches "the garden" only
        // when *the* is dropped; with every token required, nothing else could tell them apart.
        // No pick, so no key names a set, and this one searches before any stopwords apply ran.
        $this->plugin->sync->import('content', [
            $this->document('garden', 'the garden room', $this->now - 3600, BaseFormatter::FAR_FUTURE),
            $this->document('shed', 'garden shed', $this->now - 3600, BaseFormatter::FAR_FUTURE),
            $this->document('theatre', 'the theatre', $this->now - 3600, BaseFormatter::FAR_FUTURE),
        ]);
        $query = ['q' => 'the garden', 'drop_tokens_threshold' => 0];
        $this->assertArrayNotHasKey('stopwords', (array)$this->plugin->search->scopedKeyParams('content'));

        // Step 2: *the* is searched; a request naming a set changes its own search alone.
        $words = $this->prefix . 'words';
        $set = new StopwordSet(['name' => $words, 'locale' => 'en', 'words' => ['the']]);
        $this->assertTrue($this->plugin->stopwords->saveSet($set), implode(' ', $set->getFirstErrors()));
        $key = (string)($this->plugin->search->searchConfig('content')['apiKey'] ?? '');
        $this->assertSame(['garden'], $this->ids($key, $query));
        $this->assertSame(['garden', 'shed'], $this->ids($key, $query + ['stopwords' => $words]));
        $this->assertSame(['garden'], $this->ids($key, $query), 'a request named a set for later searches');

        // Step 3: picked, a new key ignores *the*, so "the garden" is a search for "garden".
        $this->plugin->stopwords->savePicks(['content' => $words]);
        $key = (string)$this->plugin->search->scopedKey('content');
        $this->assertSame(['garden', 'shed'], $this->ids($key, $query));

        // Step 4: the request can neither remove the picked set nor swap it; the embedded value wins.
        $this->assertSame(['garden', 'shed'], $this->ids($key, $query + ['stopwords' => '']));
        $this->assertSame(['garden', 'shed'], $this->ids($key, $query + ['stopwords' => 'other']));

        // Step 5: picked none, a new key searches *the* again.
        $this->plugin->stopwords->savePicks(['content' => null]);
        $key = (string)$this->plugin->search->scopedKey('content');
        $this->assertSame(['garden'], $this->ids($key, $query));
        $this->assertSame(['garden', 'theatre'], $this->ids($key, ['q' => 'the', 'drop_tokens_threshold' => 0]));
    }

    public function testAPresetGovernsThePageSearchAndOnlyAnExplicitParameterOverridesIt(): void
    {
        // TS-4 steps 1-3 (BR-8, BR-10), and the 30.0 precedence probed for 2.1.
        $this->useSettings($this->settings([
            'presets' => [
                'default' => ['per_page' => 2, 'query_by' => 'title', 'sort_by' => 'priority:desc'],
                'wide' => ['per_page' => 3, 'query_by' => 'title'],
            ],
            'search' => ['preset' => 'default'],
        ]));
        $this->plugin->sync->import('content', array_map(
            fn(int $i) => ['priority' => 10 + $i] + $this->document("p$i", "Published $i", $this->now - 3600, BaseFormatter::FAR_FUTURE),
            range(1, 5),
        ));

        // Step 1: apply pushes both, and they read as in step.
        $applied = $this->plugin->presets->apply('content');
        $this->assertSame([Presets::ACTION_CREATE, Presets::ACTION_CREATE], array_column($applied, 'action'));
        $this->assertSame(['per_page' => 2, 'query_by' => 'title', 'sort_by' => 'priority:desc'], $this->admin->presets[$this->prefix . 'content_default']->retrieve()['value']);
        $this->assertSame([Presets::STATE_IN_STEP, Presets::STATE_IN_STEP], array_column($this->plugin->presets->state('content')['presets'], 'state'));

        // Step 2: a page key and no other parameter. The preset supplies query_by too.
        $key = (string)($this->plugin->search->searchConfig('content')['apiKey'] ?? '');
        $result = $this->rawSearch($key, ['q' => 'Published']);
        $this->assertSame(6, $result['found']);
        $this->assertSame(['p5', 'p4'], array_map(fn(array $hit) => $hit['document']['id'], $result['hits']), 'the preset\'s per_page and sort');

        // Step 3: a parameter the browser sends overrides the preset's value for it ...
        $this->assertCount(6, $this->rawSearch($key, ['q' => '*', 'per_page' => 10])['hits']);
        $this->assertSame(['live', 'p1'], array_map(fn(array $hit) => $hit['document']['id'], $this->rawSearch($key, ['q' => '*', 'sort_by' => 'priority:asc'])['hits']));

        // ... but it cannot name another preset, declared or not, or none.
        $this->assertCount(2, $this->rawSearch($key, ['q' => '*', 'preset' => $this->prefix . 'content_wide'])['hits']);
        $this->assertCount(2, $this->rawSearch($key, ['q' => '*', 'preset' => ''])['hits']);

        // A caller can choose another declared preset, or none; an undeclared one gives no key (TN-4's runtime half).
        $wide = (string)$this->plugin->search->scopedKey('content', ['preset' => 'wide']);
        $this->assertCount(3, $this->rawSearch($wide, ['q' => '*'])['hits']);
        $none = (string)$this->plugin->search->scopedKey('content', ['preset' => '']);
        $this->assertCount(6, $this->rawSearch($none, ['q' => '*', 'query_by' => 'title'])['hits']);
        $this->assertCount(6, $this->rawSearch($none, ['q' => '*', 'query_by' => 'title', 'preset' => $this->prefix . 'content_wide'])['hits'], 'an empty embedded preset still shuts the request out');
        $this->assertNull($this->plugin->search->searchConfig('content', ['preset' => 'nowhere']));
    }

    /**
     * A search with exactly the parameters given: no query_by is added, so a preset's can apply.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function rawSearch(string $key, array $params): array
    {
        $client = $this->plugin->client->createClient($this->settings(), 0, $key);

        return $client->collections[$this->prefix . 'content']->documents->search($params);
    }

    /**
     * @param array<string, mixed> $params
     * @return list<string>
     */
    private function ids(string $key, array $params): array
    {
        $ids = array_map(fn(array $hit) => (string)$hit['document']['id'], (array)($this->search($key, $params)['hits'] ?? []));
        sort($ids);

        return $ids;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function search(string $key, array $params): array
    {
        $client = $this->plugin->client->createClient($this->settings(), 0, $key);

        return $client->collections[$this->prefix . 'content']->documents->search($params + ['q' => '*', 'query_by' => 'title']);
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $id, string $title, int $postDate, int $expiryDate): array
    {
        return ['id' => $id, 'title' => $title, 'type' => 'Doc', 'priority' => 1, 'postDate' => $postDate, 'expiryDate' => $expiryDate, 'keywords' => 'secret words'];
    }

    /**
     * @param array<string, mixed> $content
     */
    private function settings(array $content = []): Settings
    {
        return new Settings([
            'host' => (string)getenv('TYPESENSE_TEST_HOST'),
            'port' => (string)getenv('TYPESENSE_TEST_PORT'),
            'protocol' => (string)getenv('TYPESENSE_TEST_PROTOCOL'),
            'apiKey' => (string)getenv('TYPESENSE_TEST_API_KEY'),
            'searchApiKey' => $this->searchKey,
            'collectionPrefix' => $this->prefix,
            'collections' => ['content' => $content],
            'sources' => [['handle' => 'news', 'collection' => 'content', 'formatter' => DocumentFormatter::class]],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($this->plugin->client->createClient($settings, 0));
    }
}
