<?php

namespace webdna\typesensesync\tests\unit\services;

use Codeception\Test\Unit;
use Craft;
use GuzzleHttp\Psr7\Response;
use RuntimeException;
use webdna\typesensesync\events\DefineScopedKeyEvent;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\records\StopwordPickRecord;
use webdna\typesensesync\services\Client;
use webdna\typesensesync\services\Search;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\fixtures\MockedClient;
use webdna\typesensesync\TypesenseSync;
use yii\base\Event;

/**
 * Scoped keys with the clock injected and Typesense never reached (signing is local): what a
 * key embeds (BR-18), what it is signed with (BR-17), and the null answers behind `craft.typesense`
 * (BR-20, TN-11).
 */
class SearchTest extends Unit
{
    private const NOW = 1_800_000_000;

    private TypesenseSync $plugin;

    private Client $originalClient;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->originalClient = $this->plugin->client;
        $this->useSettings($this->settings());
        $this->search()->setNow(self::NOW);
        Search::forgetLiveMeaning();
    }

    protected function _after(): void
    {
        $this->search()->setNow(null);
        $this->plugin->targets->setSettings(null);
        $this->plugin->set('client', $this->originalClient);
        Event::off(Search::class, Search::EVENT_DEFINE_SCOPED_KEY);
    }

    // What a key embeds (BR-18) --------------------------------------------------------------

    public function testAKeyEmbedsThePublicationWindowAndExpiresAfterTheDefaultTtl(): void
    {
        $this->assertSame([
            'filter_by' => 'postDate:<=' . self::NOW . ' && expiryDate:>' . self::NOW,
            'preset' => '',
            'expires_at' => self::NOW + 3600,
        ], $this->search()->scopedKeyParams('content'));
    }

    public function testEveryKeyNamesThePresetItUsesAndNeitherCallerNorHandlerCanGoAroundIt(): void
    {
        // BR-10: the collection's preset by default; a declared one on request; '' for none.
        $this->useSettings($this->settings([
            'presets' => ['default' => ['per_page' => 5], 'wide' => ['per_page' => 20], 'bad' => ['filter_by' => 'id:*']],
            'search' => ['preset' => 'default'],
        ]));
        Event::on(Search::class, Search::EVENT_DEFINE_SCOPED_KEY, function(DefineScopedKeyEvent $event) {
            $event->params['preset'] = 'other_collection_default';
        });

        $this->assertSame('t_content_default', $this->search()->scopedKeyParams('content')['preset'] ?? null);
        $this->assertSame('t_content_default', $this->search()->scopedKeyParams('content', ['preset' => null])['preset'] ?? null);
        $this->assertSame('t_content_wide', $this->search()->scopedKeyParams('content', ['preset' => 'wide'])['preset'] ?? null);
        $this->assertSame('', $this->search()->scopedKeyParams('content', ['preset' => ''])['preset'] ?? null);

        // An undeclared preset, another collection's name, or one breaking BR-9: no key at all.
        $this->assertNull($this->search()->scopedKeyParams('content', ['preset' => 'nowhere']));
        $this->assertNull($this->search()->scopedKeyParams('content', ['preset' => 't_other_default']));
        $this->assertNull($this->search()->scopedKeyParams('content', ['preset' => 'bad']));
        $this->assertNull($this->search()->scopedKeyParams('content', ['preset' => ['wide']]));
        $this->assertNull($this->search()->searchConfig('content', ['preset' => 'nowhere']));
    }

    public function testNeitherCallerNorHandlerCanSetStopwords(): void
    {
        // BR-3, TN-2: a handler can only add filters and exclusions; a caller's own value is ignored.
        Event::on(Search::class, Search::EVENT_DEFINE_SCOPED_KEY, function(DefineScopedKeyEvent $event) {
            $event->params['stopwords'] = 'other_stopwords';
        });

        // No pick: nothing embedded, whatever is asked ('' would name a set called ``).
        $this->assertArrayNotHasKey('stopwords', (array)$this->search()->scopedKeyParams('content', ['stopwords' => '']));
        $this->assertArrayNotHasKey('stopwords', (array)$this->search()->scopedKeyParams('content', ['stopwords' => 'other_stopwords']));

        // Another collection's pick is not this one's.
        $this->pick('elsewhere', 'other_stopwords');
        $this->assertArrayNotHasKey('stopwords', (array)$this->search()->scopedKeyParams('content'));

        // A pick: its name, as typed, and the caller's and the handler's values change nothing.
        $this->pick('content', 'Shared Words');
        $this->assertSame('Shared Words', $this->search()->scopedKeyParams('content')['stopwords'] ?? null);
        $this->assertSame('Shared Words', $this->search()->scopedKeyParams('content', ['stopwords' => ''])['stopwords'] ?? null);
        $this->assertSame('Shared Words', $this->search()->scopedKeyParams('content', ['stopwords' => 'other_stopwords'])['stopwords'] ?? null);
    }

    private function pick(string $collection, string $set): void
    {
        Craft::$app->getDb()->createCommand()->insert(StopwordPickRecord::TABLE, ['collection' => $collection, 'stopwordSet' => $set])->execute();
    }

    public function testTheCallersFilterIsAndedInParenthesesSoItCannotWidenTheWindow(): void
    {
        $params = $this->search()->scopedKeyParams('content', ['filter' => 'type:=News || type:=Page']);

        $this->assertSame(
            '(postDate:<=' . self::NOW . ' && expiryDate:>' . self::NOW . ') && (type:=News || type:=Page)',
            $params['filter_by'] ?? null,
        );
    }

    public function testAWindowSwitchedOffLeavesOnlyTheCallersFilterAndNoFilterAtAllEmbedsNone(): void
    {
        $this->useSettings($this->settings(['search' => ['publicationWindow' => false]]));

        $this->assertSame('type:=News', $this->search()->scopedKeyParams('content', ['filter' => 'type:=News'])['filter_by'] ?? null);
        $this->assertArrayNotHasKey('filter_by', (array)$this->search()->scopedKeyParams('content'));
    }

    public function testExcludedFieldsComeFromConfigThenTheCallerThenHandlersOnceEach(): void
    {
        $this->useSettings($this->settings(['search' => ['excludeFields' => ['email', 'internalId']]]));
        Event::on(Search::class, Search::EVENT_DEFINE_SCOPED_KEY, function(DefineScopedKeyEvent $event) {
            $event->excludeFields[] = 'notes';
            $event->excludeFields[] = 'email';
        });

        $params = $this->search()->scopedKeyParams('content', ['excludeFields' => ['phone']]);

        $this->assertSame('email,internalId,phone,notes', $params['exclude_fields'] ?? null);
    }

    public function testAHandlerAddsAFilterButCannotTakeTheWindowOrTheCallersFilterAway(): void
    {
        Event::on(Search::class, Search::EVENT_DEFINE_SCOPED_KEY, function(DefineScopedKeyEvent $event) {
            $this->assertSame('content', $event->collection->handle);
            $this->assertSame(self::NOW, $event->now);
            $this->assertSame(['filter' => 'type:=News'], $event->params);
            $event->filters = ['status:=active'];
        });

        $params = $this->search()->scopedKeyParams('content', ['filter' => 'type:=News']);

        $this->assertSame(
            '(postDate:<=' . self::NOW . ' && expiryDate:>' . self::NOW . ') && (type:=News) && (status:=active)',
            $params['filter_by'] ?? null,
        );
    }

    public function testAHandlerThatRefusesTheKeyLeavesNothingToSearchWith(): void
    {
        Event::on(Search::class, Search::EVENT_DEFINE_SCOPED_KEY, function(DefineScopedKeyEvent $event) {
            $event->filters[] = 'status:=active';
            $event->isValid = false;
        });

        $this->assertNull($this->search()->scopedKeyParams('content'));
        $this->assertNull($this->search()->scopedKey('content'));
        $this->assertNull($this->search()->searchConfig('content'));
        $this->assertSame('t_content', $this->search()->collectionName('content'), 'the name is still known');

        $html = Craft::$app->getView()->renderString("{{ craft.typesense.searchConfig('content') is null ? 'unavailable' }}");
        $this->assertSame('unavailable', $html);
    }

    public function testOtherSearchParametersAreEmbeddedButThePluginsOwnCannotBeSet(): void
    {
        $params = $this->search()->scopedKeyParams('content', [
            'limit_hits' => 20,
            'filter_by' => 'id:*',
            'exclude_fields' => '',
            'expires_at' => PHP_INT_MAX,
        ]);

        $this->assertSame(20, $params['limit_hits'] ?? null);
        $this->assertSame('postDate:<=' . self::NOW . ' && expiryDate:>' . self::NOW, $params['filter_by'] ?? null);
        $this->assertArrayNotHasKey('exclude_fields', (array)$params);
        $this->assertSame(self::NOW + 3600, $params['expires_at'] ?? null);
    }

    public function testATtlIsHonouredAndAnUnusableOneFallsBackToTheDefault(): void
    {
        $this->assertSame(self::NOW + 300, $this->search()->scopedKeyParams('content', ['ttl' => 300])['expires_at'] ?? null);
        $this->assertSame(self::NOW + 3600, $this->search()->scopedKeyParams('content', ['ttl' => 0])['expires_at'] ?? null);
        $this->assertSame(self::NOW + 3600, $this->search()->scopedKeyParams('content', ['ttl' => 'soon'])['expires_at'] ?? null);
    }

    // What a key is signed with (BR-17) ------------------------------------------------------

    public function testTheKeyIsSignedWithTheSearchOnlyKeyAndCarriesItsParameters(): void
    {
        $key = (string)$this->search()->scopedKey('content', ['filter' => 'type:=News']);
        $raw = (string)base64_decode($key, true);
        $digest = substr($raw, 0, 44);
        $json = substr($raw, 48);

        $this->assertSame('sear', substr($raw, 44, 4), 'prefixed with the search key');
        $this->assertSame(base64_encode(hash_hmac('sha256', $json, 'search-key', true)), $digest);
        $this->assertNotSame(base64_encode(hash_hmac('sha256', $json, 'admin-key', true)), $digest);
        $this->assertSame($this->search()->scopedKeyParams('content', ['filter' => 'type:=News']), json_decode($json, true));
    }

    public function testSearchConfigHandsOverTheServerTheAliasAndAScopedKeyButNeverTheAdminKey(): void
    {
        $config = (array)$this->search()->searchConfig('content');

        $this->assertSame(['host', 'port', 'protocol', 'collection', 'apiKey', 'expiresAt'], array_keys($config));
        $this->assertSame('typesense.test', $config['host']);
        $this->assertSame(8108, $config['port']);
        $this->assertSame('http', $config['protocol']);
        $this->assertSame('t_content', $config['collection']);
        $this->assertSame(self::NOW + 3600, $config['expiresAt']);
        $this->assertStringNotContainsString('admin-key', (string)json_encode($config));
        $this->assertNotSame('search-key', $config['apiKey']);
    }

    public function testAnExplicitNameIsTheCollectionName(): void
    {
        $this->useSettings($this->settings(['name' => 'site_search']));

        $this->assertSame('site_search', $this->search()->collectionName('content'));
    }

    // Null, never an exception (BR-17, BR-20, TN-11) -----------------------------------------

    public function testNothingIsMadeForAnUndeclaredCollection(): void
    {
        $this->assertNull($this->search()->scopedKeyParams('nope'));
        $this->assertNull($this->search()->scopedKey('nope'));
        $this->assertNull($this->search()->searchConfig('nope'));
        $this->assertNull($this->search()->collectionName('nope'));
    }

    public function testNothingIsMadeWithoutASearchKey(): void
    {
        $this->useSettings($this->settings(values: ['searchApiKey' => '']));

        $this->assertNull($this->search()->scopedKey('content'));
        $this->assertNull($this->search()->searchConfig('content'));
        $this->assertSame('t_content', $this->search()->collectionName('content'), 'the name needs no key');
    }

    public function testNothingIsSignedWithTheAdminKey(): void
    {
        $this->useSettings($this->settings(values: ['searchApiKey' => 'admin-key']));

        $this->assertNull($this->search()->scopedKey('content'));
        $this->assertNull($this->search()->searchConfig('content'));
    }

    public function testNothingIsMadeForAnExplicitNameThatResolvesToNothing(): void
    {
        $this->useSettings($this->settings(['name' => '$TYPESENSE_SYNC_UNSET_NAME']));

        $this->assertNull($this->search()->collectionName('content'));
        $this->assertNull($this->search()->scopedKey('content'), 'no live name to search');
        $this->assertNull($this->search()->searchConfig('content'));
    }

    public function testTheTemplateHelperReturnsNullWithNoSettingsAndThePageRenders(): void
    {
        $this->useSettings(new Settings());

        $html = Craft::$app->getView()->renderString(
            "{% set search = craft.typesense.searchConfig('content') %}"
            . "{{ search ? 'available' : 'unavailable' }}"
            . "|{{ craft.typesense.scopedKey('content') is null ? 'no key' }}"
            . "|{{ craft.typesense.collectionName('content') is null ? 'no name' }}",
        );

        $this->assertSame('unavailable|no key|no name', $html);
    }

    public function testTheTemplateHelperTurnsAFailureIntoNull(): void
    {
        Event::on(Search::class, Search::EVENT_DEFINE_SCOPED_KEY, function() {
            throw new RuntimeException('a handler broke');
        });

        $html = Craft::$app->getView()->renderString("{{ craft.typesense.searchConfig('content') is null ? 'unavailable' }}");

        $this->assertSame('unavailable', $html);
    }

    // The blend in the key (semantic search BR-9 to BR-12) --------------------------------------

    /**
     * BR-9 to BR-12 for a built-in model: the preset's fields and weights plus the meaning field at
     * their lowest weight, the weight as alpha, the threshold, no `prefix`, the vectors excluded;
     * the live schema is read once and the next key reuses it. TN-8: the caller's own values for
     * the blend's parameters are ignored.
     */
    public function testABuiltInMeaningKeyBlendsIntoThePresetsFields(): void
    {
        $this->useMeaning(['model' => 'ts/all-MiniLM-L12-v2', 'weight' => 0.4, 'distanceThreshold' => 0.65], ['query_by' => 'title,body', 'query_by_weights' => '3,2']);
        $this->liveField('ts/all-MiniLM-L12-v2');

        $params = $this->search()->scopedKeyParams('content', [
            'query_by' => 'title', 'vector_query' => 'embedding:([], alpha: 1)', 'prefix' => 'true', 'query_by_weights' => '9',
            'excludeFields' => ['body'],
        ]);

        $this->assertSame([
            'filter_by' => 'postDate:<=' . self::NOW . ' && expiryDate:>' . self::NOW,
            'exclude_fields' => 'body,embedding',
            'query_by' => 'title,body,embedding',
            'query_by_weights' => '3,2,2',
            'vector_query' => 'embedding:([], alpha: 0.4, distance_threshold: 0.65)',
            'preset' => 't_content_default',
            'expires_at' => self::NOW + 3600,
        ], $params);

        $this->assertSame($params, $this->search()->scopedKeyParams('content', ['excludeFields' => ['body']]), 'the caller\'s blend values change nothing');
        $this->assertSame(['GET /aliases/t_content [admin-key]', 'GET /collections/t_content_1 [admin-key]'], $this->http()->requests(), 'read once, then cached');
    }

    /**
     * BR-9 for a provider model: `prefix` per field, the preset's for the word fields (true where it
     * sets none) and false for the meaning field; 1 per field when the preset has no weights; no
     * threshold for a provider unless declared (BR-12). TN-14's server half is the integration test.
     */
    public function testARemoteMeaningKeyTurnsPrefixOffForTheMeaningFieldOnly(): void
    {
        $this->useMeaning(['model' => 'openai/text-embedding-3-small', 'apiKey' => '$TS_UNIT_EMBED_KEY'], ['query_by' => 'title, body']);
        $this->liveField('openai/text-embedding-3-small');

        $params = $this->search()->scopedKeyParams('content');

        $this->assertSame('title,body,embedding', $params['query_by'] ?? null);
        $this->assertSame('1,1,1', $params['query_by_weights'] ?? null);
        $this->assertSame('true,true,false', $params['prefix'] ?? null);
        $this->assertSame('embedding:([], alpha: 0.3)', $params['vector_query'] ?? null, 'the default weight, no threshold');

        // A preset's single prefix applies to each word field; a list is kept as it is.
        foreach (['false' => 'false,false,false', 'true,false' => 'true,false,false'] as $prefix => $expected) {
            Search::forgetLiveMeaning();
            $this->useMeaning(['model' => 'openai/text-embedding-3-small', 'apiKey' => '$TS_UNIT_EMBED_KEY'], ['query_by' => 'title,body', 'prefix' => $prefix]);
            $this->liveField('openai/text-embedding-3-small');
            $this->assertSame($expected, $this->search()->scopedKeyParams('content')['prefix'] ?? null);
        }
    }

    /**
     * The state table and the B3 guardrail: declared but not yet rebuilt, the live collection has
     * no meaning field, so the key does not blend (it would fail every search); it still excludes
     * the field. Forgetting (as apply and recreate do) makes the next key read the server again.
     */
    public function testNoBlendUntilTheMeaningFieldIsLive(): void
    {
        $this->useMeaning(['model' => 'ts/e5-small', 'distanceThreshold' => null], ['query_by' => 'title']);
        $this->respond(['name' => 't_content', 'collection_name' => 't_content_1'], ['name' => 't_content_1', 'fields' => [['name' => 'title', 'type' => 'string']]]);

        $params = $this->search()->scopedKeyParams('content');
        $this->assertSame('embedding', $params['exclude_fields'] ?? null, 'BR-10 holds before the rebuild too');
        $this->assertArrayNotHasKey('vector_query', $params);
        $this->assertArrayNotHasKey('query_by', $params);

        Search::forgetLiveMeaning();
        $this->liveField('ts/e5-small', 't_content_2');
        $this->assertSame('embedding:([], alpha: 0.3)', $this->search()->scopedKeyParams('content')['vector_query'] ?? null);
        $this->assertCount(4, $this->http()->requests());
    }

    /**
     * A live state that cannot be read gives a word search, not no search.
     */
    public function testAnUnreadableLiveStateGivesAWordKey(): void
    {
        $this->useMeaning(['model' => 'ts/e5-small', 'distanceThreshold' => null], ['query_by' => 'title']);
        $this->http()->handler->append(new Response(503, [], '{"message":"Not ready"}'));

        $params = $this->search()->scopedKeyParams('content');

        $this->assertNotNull($params);
        $this->assertArrayNotHasKey('vector_query', $params);
        $this->assertSame('embedding', $params['exclude_fields'] ?? null);
    }

    /**
     * TS-4 step 2 (BR-11): a changed weight is in the next key signed, with nothing rebuilt or read.
     * The weight is never read from a preset.
     */
    public function testAChangedWeightIsInTheNextKey(): void
    {
        $this->useMeaning(['model' => 'ts/e5-small', 'distanceThreshold' => 0.8], ['query_by' => 'title']);
        $this->liveField('ts/e5-small');
        $this->search()->scopedKeyParams('content');

        $this->useMeaning(['model' => 'ts/e5-small', 'distanceThreshold' => 0.8, 'weight' => 0.75], ['query_by' => 'title', 'alpha' => 0.1]);

        $this->assertSame('embedding:([], alpha: 0.75, distance_threshold: 0.8)', $this->search()->scopedKeyParams('content')['vector_query'] ?? null);
    }

    /**
     * Regression row 3: a word-only collection reads no live state and blends nothing, and a
     * caller may still embed its own `query_by` (MEANING_PARAMS are reserved for meaning only).
     */
    public function testAWordOnlyKeyIsUnchanged(): void
    {
        $this->useSettings($this->settings(['presets' => ['default' => ['query_by' => 'title']], 'search' => ['preset' => 'default']]));

        $params = $this->search()->scopedKeyParams('content', ['query_by' => 'title,body', 'prefix' => 'false']);

        $this->assertSame('title,body', $params['query_by'] ?? null);
        $this->assertSame('false', $params['prefix'] ?? null);
        $this->assertArrayNotHasKey('vector_query', $params);
        $this->assertArrayNotHasKey('exclude_fields', $params);
        $this->assertSame([], $this->http()->requests());
    }

    /**
     * TN-13 at signing time: with no preset `query_by` (a config problem) the key searches by words.
     */
    public function testAMeaningKeyWithoutAPresetQueryByDoesNotBlend(): void
    {
        $this->useSettings($this->settings(['semantic' => ['from' => ['title'], 'model' => 'ts/e5-small']]));
        $this->liveField('ts/e5-small');

        $params = $this->search()->scopedKeyParams('content');

        $this->assertArrayNotHasKey('vector_query', $params);
        $this->assertArrayNotHasKey('query_by', $params);
        $this->assertSame('', $params['preset']);
    }

    /**
     * @param array<string, mixed> $semantic
     * @param array<string, scalar> $preset
     */
    private function useMeaning(array $semantic, array $preset): void
    {
        $this->useSettings($this->settings([
            'semantic' => $semantic + ['from' => ['title']],
            'presets' => ['default' => $preset],
            'search' => ['preset' => 'default'],
        ]));
    }

    /**
     * Queue the live alias and a version holding a meaning field filled by the model.
     */
    private function liveField(string $model, string $version = 't_content_1'): void
    {
        $this->respond(['name' => 't_content', 'collection_name' => $version], ['name' => $version, 'fields' => [
            ['name' => 'title', 'type' => 'string'],
            ['name' => 'embedding', 'type' => 'float[]', 'num_dim' => 384, 'embed' => ['from' => ['title'], 'model_config' => ['model_name' => $model]]],
        ]]);
    }

    /**
     * @param array<string, mixed> ...$bodies
     */
    private function respond(array ...$bodies): void
    {
        foreach ($bodies as $body) {
            $this->http()->handler->append(new Response(200, ['Content-Type' => 'application/json'], (string)json_encode($body)));
        }
    }

    private function http(): MockedClient
    {
        $http = $this->plugin->client;
        assert($http instanceof MockedClient);

        return $http;
    }

    /**
     * @param array<string, mixed> $collection
     * @param array<string, mixed> $values
     */
    private function settings(array $collection = [], array $values = []): Settings
    {
        return new Settings($values + [
            'host' => 'typesense.test',
            'port' => '8108',
            'protocol' => 'http',
            'apiKey' => 'admin-key',
            'searchApiKey' => 'search-key',
            'collectionPrefix' => 't_',
            'collections' => ['content' => $collection],
            'sources' => [['handle' => 'news', 'collection' => 'content', 'formatter' => DocumentFormatter::class]],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $http = new MockedClient();
        $http->setClient($settings->isConfigured() ? $http->createClient($settings, 0) : null);
        $this->plugin->set('client', $http);
    }

    private function search(): Search
    {
        return $this->plugin->search;
    }
}
