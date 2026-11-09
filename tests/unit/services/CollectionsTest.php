<?php

namespace webdna\typesensesync\tests\unit\services;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\Response;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\services\Client;
use webdna\typesensesync\services\Collections;
use webdna\typesensesync\services\Semantic;
use webdna\typesensesync\tests\fixtures\formatters\BackReferencingFormatter;
use webdna\typesensesync\tests\fixtures\formatters\ConflictingFormatter;
use webdna\typesensesync\tests\fixtures\formatters\EventsFormatter;
use webdna\typesensesync\tests\fixtures\formatters\NewsFormatter;
use webdna\typesensesync\tests\fixtures\formatters\ReferencingFormatter;
use webdna\typesensesync\tests\fixtures\MockedClient;
use webdna\typesensesync\TypesenseSync;
use yii\base\InvalidConfigException;

/**
 * Collections with Typesense mocked: the desired schema, normalising, the diff, and what apply
 * decides and sends (BR-3, BR-16).
 */
class CollectionsTest extends Unit
{
    private TypesenseSync $plugin;

    private Client $originalClient;

    private MockedClient $http;

    private Semantic $originalSemantic;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->originalClient = $this->plugin->client;
        $this->originalSemantic = $this->plugin->semantic;
        $this->useSettings($this->settings());
    }

    protected function _after(): void
    {
        unset($_SERVER['TS_UNIT_EMBED_KEY']);
        $this->plugin->targets->setSettings(null);
        $this->plugin->set('client', $this->originalClient);
        $this->plugin->set('semantic', $this->originalSemantic);
    }

    // Desired schema ----------------------------------------------------------------------------

    public function testTheDesiredSchemaIsTheUnionOfTheFormattersSortedByName(): void
    {
        $this->assertSame(['startDate', 'title', 'url'], $this->names($this->collections()->getDesiredFields('content')));
    }

    public function testConfigExtrasAreAddedAndWinOverAFormatter(): void
    {
        $this->useSettings($this->settings(['schema' => [
            ['name' => 'popularity', 'type' => 'int32', 'optional' => true],
            ['name' => 'title', 'type' => 'string', 'sort' => true],
        ]]));

        $fields = $this->byName($this->collections()->getDesiredFields('content'));

        $this->assertSame(['popularity', 'startDate', 'title', 'url'], array_keys($fields));
        $this->assertSame(['name' => 'title', 'type' => 'string', 'sort' => true], $fields['title']);
    }

    public function testACollectionNothingRoutesIntoHasNoFieldsEvenWithExtras(): void
    {
        $this->useSettings($this->settings(
            ['schema' => [['name' => 'popularity', 'type' => 'int32']]],
            [['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class, 'enabled' => false]],
        ));

        $this->assertSame([], $this->collections()->getDesiredFields('content'));
    }

    public function testTwoFormattersDeclaringAFieldDifferentlyThrow(): void
    {
        $this->useSettings($this->settings(sources: [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class],
            ['handle' => 'events', 'collection' => 'content', 'formatter' => ConflictingFormatter::class],
        ]));

        $this->expectException(InvalidConfigException::class);
        $this->expectExceptionMessage('declare field "title" differently');
        $this->collections()->getDesiredFields('content');
    }

    public function testAReferenceResolvesToTheJoinedCollectionsLiveName(): void
    {
        $this->useSettings(new Settings([
            'host' => 'typesense.test',
            'apiKey' => 'admin-key',
            'collectionPrefix' => 'test_',
            'collections' => ['content' => [], 'people' => []],
            'sources' => [['handle' => 'news', 'collection' => 'content', 'formatter' => ReferencingFormatter::class]],
        ]));

        $this->assertSame('test_people.id', $this->collections()->getDesiredFields('content')[0]['reference']);
    }

    public function testAnUndeclaredCollectionThrows(): void
    {
        $this->expectException(InvalidConfigException::class);
        $this->collections()->getDesiredFields('nowhere');
    }

    // Normalising -------------------------------------------------------------------------------

    public function testASparseDeclarationAndTheRetrievedFieldCompareEqual(): void
    {
        // As Typesense 30.0 retrieves a field declared as ['name' => 'n', 'type' => 'int32'].
        $retrieved = [
            'facet' => false, 'index' => true, 'infix' => false, 'locale' => '', 'name' => 'n', 'optional' => false,
            'sort' => true, 'stem' => false, 'stem_dictionary' => '', 'store' => true, 'truncate_len' => 100, 'type' => 'int32',
        ];

        $this->assertSame(Collections::normalise(['name' => 'n', 'type' => 'int32']), Collections::normalise($retrieved));
        $this->assertFalse(Collections::normalise(['name' => 's', 'type' => 'string'])['sort'], 'a string is not sortable by default');
        $this->assertTrue(Collections::normalise(['name' => 'g', 'type' => 'geopoint'])['sort']);
    }

    public function testReferenceAttributesAreComparedOnlyOnAReference(): void
    {
        $this->assertArrayNotHasKey('cascade_delete', Collections::normalise(['name' => 's', 'type' => 'string', 'cascade_delete' => false]));

        $reference = Collections::normalise(['name' => 'a', 'type' => 'string', 'reference' => 'people.id']);
        $this->assertSame('people.id', $reference['reference']);
        $this->assertFalse($reference['async_reference']);
        $this->assertTrue($reference['cascade_delete'], 'Typesense cascades unless told not to');
    }

    // Diff --------------------------------------------------------------------------------------

    public function testNoAliasDiffsAsAbsentWithEveryFieldAdded(): void
    {
        $this->respond($this->notFound());

        $diff = $this->collections()->diff('content');

        $this->assertFalse($diff['exists']);
        $this->assertFalse($diff['upToDate']);
        $this->assertSame(['startDate', 'title', 'url'], $diff['added']);
        $this->assertSame(['GET /aliases/test_content'], $this->paths());
    }

    public function testALiveCollectionAsTypesenseReportsItIsUpToDate(): void
    {
        $this->respondLive($this->liveFields(), ['num_documents' => 7]);

        $diff = $this->collections()->diff('content');

        $this->assertTrue($diff['exists']);
        $this->assertTrue($diff['upToDate'], 'no phantom changes from Typesense filling in defaults');
        $this->assertSame('test_content_3', $diff['collection']);
        $this->assertSame(7, $diff['documents']);
        $this->assertSame(['GET /aliases/test_content', 'GET /collections/test_content_3'], $this->paths());
    }

    public function testAddedDroppedAndChangedFieldsAreListed(): void
    {
        $live = $this->liveFields();
        unset($live['startDate']);
        $live['url']['index'] = true;
        $live['legacy'] = $this->retrieved('legacy', 'string');
        $live['address.city'] = $this->retrieved('address.city', 'string');
        $this->respondLive($live);

        $diff = $this->collections()->diff('content');

        $this->assertSame(['startDate'], $diff['added']);
        $this->assertSame(['legacy'], $diff['dropped'], 'a flattened nested field is not reported');
        $this->assertSame(['url'], array_keys($diff['changed']));
        $this->assertTrue($diff['changed']['url']['from']['index']);
        $this->assertFalse($diff['changed']['url']['to']['index']);
        $this->assertFalse($diff['needsRecreate']);
        $this->assertFalse($diff['upToDate']);
    }

    public function testASortingFieldOrNestingChangeNeedsARecreate(): void
    {
        $this->useSettings($this->settings(['defaultSortingField' => 'startDate', 'enableNestedFields' => false]));
        $this->respondLive($this->liveFields());

        $diff = $this->collections()->diff('content');

        $this->assertTrue($diff['needsRecreate']);
        $this->assertCount(2, $diff['recreateReasons']);
        $this->assertStringContainsString('"(none)" and should be "startDate"', $diff['recreateReasons'][0]);
        $this->assertFalse($diff['upToDate']);
    }

    public function testAnAliasThatCannotBeReadThrowsRatherThanReadingAsAbsent(): void
    {
        $this->respond(new Response(500, [], '{"message":"Internal error"}'));

        $this->expectException(SyncException::class);
        $this->collections()->diff('content');
    }

    // Apply -------------------------------------------------------------------------------------

    public function testApplyCreatesTheNextVersionAndPointsTheAliasAtIt(): void
    {
        $this->useSettings($this->settings(['defaultSortingField' => 'startDate']));
        // A version left behind by a failed run is never reused.
        $this->respond($this->notFound(), $this->json([['name' => 'test_content_1'], ['name' => 'other_1']]));
        // The rule set exists, the synonym set does not yet.
        $this->respond($this->json(['name' => 'test_content_rules', 'items' => []]), $this->notFound(), $this->json(['items' => []]));
        $this->respond($this->json(['name' => 'test_content_2']), $this->json(['name' => 'test_content']));

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_CREATE, $result['action']);
        $this->assertSame('test_content_2', $result['collection']);
        $this->assertTrue($result['reindex']);
        $this->assertSame([
            'GET /aliases/test_content',
            'GET /collections',
            'GET /curation_sets/test_content_rules',
            'GET /synonym_sets/test_content_synonyms',
            'PUT /synonym_sets/test_content_synonyms',
            'POST /collections',
            'PUT /aliases/test_content',
        ], $this->paths(), 'a missing set is made before the version that links it');
        $this->assertSame(['items' => []], $this->sent(4));

        $created = $this->sent(5);
        $this->assertSame('test_content_2', $created['name']);
        $this->assertSame('startDate', $created['default_sorting_field']);
        $this->assertTrue($created['enable_nested_fields'], 'on unless the collection says otherwise');
        $this->assertSame(['startDate', 'title', 'url'], $this->names($created['fields']));
        $this->assertSame(['test_content_rules'], $created['curation_sets'], 'BR-2');
        $this->assertSame(['test_content_synonyms'], $created['synonym_sets']);
        $this->assertSame(['collection_name' => 'test_content_2'], $this->sent(6));
    }

    public function testADryRunCreateSendsNothing(): void
    {
        $this->respond($this->notFound(), $this->json([]));

        $result = $this->collections()->apply('content', true);

        $this->assertSame(Collections::ACTION_CREATE, $result['action']);
        $this->assertSame('test_content_1', $result['collection']);
        $this->assertStringStartsWith('Would create', $result['message']);
        $this->assertSame(['GET /aliases/test_content', 'GET /collections'], $this->paths());
    }

    public function testACreatesPayloadNeverCarriesTheProviderKeyButTheServerGetsIt(): void
    {
        $this->withoutTrial();
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'sk-unit-secret-1234';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));

        $this->respond($this->notFound(), $this->json([]));
        $dryRun = $this->collections()->apply('content', true);

        $this->assertStringNotContainsString('sk-unit-secret-1234', (string)json_encode($dryRun), 'apply --dry-run prints this payload (BR-4)');
        $this->assertSame('••••1234', $this->byName($dryRun['payload']['fields'])['embedding']['embed']['model_config']['api_key'], 'masked as the admin key is');

        $this->http->history = [];
        $this->respond($this->notFound(), $this->json([]));
        $this->respond($this->json(['name' => 'test_content_rules', 'items' => []]), $this->json(['items' => []]));
        $this->respond($this->json(['name' => 'test_content_1']), $this->json(['name' => 'test_content']));
        $created = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_CREATE, $created['action'], $created['message']);
        $this->assertStringNotContainsString('sk-unit-secret-1234', (string)json_encode($created));
        $sent = $this->byName($this->sent(4)['fields']);
        $this->assertSame('sk-unit-secret-1234', $sent['embedding']['embed']['model_config']['api_key'], 'the server needs the real key');
    }

    /**
     * TN-5: a refused create quotes the provider's message, key and all (P1); the exception, its
     * chain and the log line carry it masked.
     */
    public function testARefusedCreateThatEchoesTheProviderKeyIsScrubbed(): void
    {
        $this->withoutTrial();
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'sk-unit-secret-1234';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));

        $this->respond($this->notFound(), $this->json([]));
        $this->respond($this->json(['name' => 'test_content_rules', 'items' => []]), $this->json(['items' => []]));
        $this->respond(new Response(400, [], (string)json_encode(['message' => 'OpenAI API error: Incorrect API key provided: sk-unit-secret-1234. You can find your API key at https://platform.openai.com/account/api-keys.'])));

        try {
            $this->collections()->apply('content');
            $this->fail('A refused create throws.');
        } catch (SyncException $e) {
            $chain = '';

            for ($link = $e; $link !== null; $link = $link->getPrevious()) {
                $chain .= $link->getMessage() . "\n";
            }

            $this->assertStringNotContainsString('sk-unit-secret-1234', $chain, 'a failed queue job logs the whole chain');
            $this->assertStringContainsString('Incorrect API key provided: ••••1234.', $e->getMessage());
            $this->assertStringContainsString('Could not create', $e->getMessage());
        }
    }

    public function testAFailureWithoutTheKeyKeepsItsCause(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'sk-unit-secret-1234';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respond(new Response(500, [], '{"message":"Internal error."}'));

        try {
            $this->collections()->diff('content');
            $this->fail('An unreadable alias throws.');
        } catch (SyncException $e) {
            $this->assertNotNull($e->getPrevious(), 'nothing to hide, so the cause stays for debugging');
        }
    }

    public function testApplyRefusesWhenTheLiveNameIsARealCollection(): void
    {
        $this->respond($this->notFound(), $this->json([['name' => 'test_content']]));

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_BLOCKED, $result['action']);
        $this->assertSame(['GET /aliases/test_content', 'GET /collections'], $this->paths());
    }

    public function testApplyAltersInPlaceDroppingAndReAddingAChangedField(): void
    {
        $live = $this->liveFields();
        unset($live['startDate']);
        $live['url']['index'] = true;
        $live['legacy'] = $this->retrieved('legacy', 'string');
        $this->respondLive($live);
        $this->respond($this->json(['fields' => []]));

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_ALTER, $result['action']);
        $this->assertTrue($result['reindex']);
        $this->assertStringContainsString('+1, -1, ~1', $result['message']);
        $this->assertSame('PATCH /collections/test_content_3', $this->paths()[2]);
        $this->assertSame(['fields' => [
            ['name' => 'legacy', 'drop' => true],
            ['name' => 'url', 'drop' => true],
            ['name' => 'startDate', 'type' => 'int64'],
            ['name' => 'url', 'type' => 'string', 'index' => false],
        ]], $this->sent(2));
    }

    public function testDroppingAFieldAloneNeedsNoReindex(): void
    {
        $live = $this->liveFields();
        $live['legacy'] = $this->retrieved('legacy', 'string');
        $this->respondLive($live);
        $this->respond($this->json(['fields' => []]));

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_ALTER, $result['action']);
        $this->assertFalse($result['reindex']);
    }

    public function testADryRunAlterSendsNothing(): void
    {
        $live = $this->liveFields();
        unset($live['startDate']);
        $this->respondLive($live);

        $result = $this->collections()->apply('content', true);

        $this->assertSame(Collections::ACTION_ALTER, $result['action']);
        $this->assertSame([['name' => 'startDate', 'type' => 'int64']], $result['payload']['fields'] ?? null);
        $this->assertCount(2, $this->http->history);
    }

    public function testAnUpToDateCollectionIsLeftAlone(): void
    {
        $this->respondLive($this->liveFields());

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_NONE, $result['action']);
        $this->assertFalse($result['reindex']);
        $this->assertCount(2, $this->http->history);
    }

    // Set links (BR-2, BR-3) ----------------------------------------------------------------------

    public function testAVersionLinksTheOwnedSetsAndKeepsTheLiveVersionsOthersInOrder(): void
    {
        $fresh = $this->collections()->buildSchema('content', 1);
        $this->assertSame(['test_content_rules'], $fresh['curation_sets']);
        $this->assertSame(['test_content_synonyms'], $fresh['synonym_sets']);

        $next = $this->collections()->buildSchema('content', 4, [
            'curation_sets' => ['test_extra', 'test_content_rules', 'test_extra'],
            'synonym_sets' => ['test_words'],
        ]);
        $this->assertSame(['test_extra', 'test_content_rules'], $next['curation_sets'], 'live order kept, nothing twice');
        $this->assertSame(['test_words', 'test_content_synonyms'], $next['synonym_sets'], 'an owned set missing from the live version is added');
        $this->assertSame([], $this->http->history, 'built from what it is given');
    }

    public function testASetListIsNormalisedToNamesEachOnce(): void
    {
        $this->assertSame(['a', 'b'], Collections::normaliseSets(['a', '', 'b', 'a', null, 3, ['c']]));
        $this->assertSame([], Collections::normaliseSets(null));
        $this->assertSame([], Collections::normaliseSets('a'));
    }

    public function testAMissingOwnedLinkIsADifferenceAndAForeignOneIsListed(): void
    {
        // As 30.0 retrieves a collection made before 1.1: both lists present and empty.
        $this->respondLive($this->liveFields(), ['curation_sets' => ['test_extra'], 'synonym_sets' => []]);

        $diff = $this->collections()->diff('content');

        $this->assertSame(['test_content_rules', 'test_content_synonyms'], $diff['missingLinks']);
        $this->assertSame(['test_extra'], $diff['foreignLinks']);
        $this->assertSame(['curation_sets' => ['test_extra'], 'synonym_sets' => []], $diff['linked']);
        $this->assertSame([], $diff['added']);
        $this->assertFalse($diff['needsRecreate']);
        $this->assertFalse($diff['upToDate']);
    }

    public function testApplyRestoresAMissingLinkWithThePatchOfTheSetListsAlone(): void
    {
        $this->respondLive($this->liveFields(), ['curation_sets' => ['test_extra'], 'synonym_sets' => []]);
        // ensureSets: both exist. link(): reads the live version again, then patches.
        $this->respond($this->json(['items' => []]), $this->json(['items' => []]));
        $this->respondLive($this->liveFields(), ['curation_sets' => ['test_extra'], 'synonym_sets' => []]);
        $this->respond($this->json([]));

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_ALTER, $result['action']);
        $this->assertFalse($result['reindex'], 'no reindex advised (BR-3)');
        $this->assertSame('Linked test_content_rules, test_content_synonyms to test_content_3.', $result['message']);
        $this->assertSame('PATCH /collections/test_content_3', $this->paths()[6]);
        $patch = ['curation_sets' => ['test_extra', 'test_content_rules'], 'synonym_sets' => ['test_content_synonyms']];
        $this->assertSame($patch, $this->sent(6), 'the foreign link is kept');
        $this->assertSame($patch, $result['payload']);
        $this->assertCount(7, $this->http->history);
    }

    public function testADryRunLinkSendsNothing(): void
    {
        $this->respondLive($this->liveFields(), ['synonym_sets' => []]);

        $result = $this->collections()->apply('content', true);

        $this->assertSame(Collections::ACTION_ALTER, $result['action']);
        $this->assertSame(['synonym_sets' => ['test_content_synonyms']], $result['payload'], 'only the list that changes');
        $this->assertSame('Would link test_content_synonyms to test_content_3.', $result['message']);
        $this->assertCount(2, $this->http->history);
    }

    public function testAFieldChangeAndAMissingLinkAreAppliedTogether(): void
    {
        $live = $this->liveFields();
        $live['legacy'] = $this->retrieved('legacy', 'string');
        $this->respondLive($live, ['curation_sets' => []]);
        $this->respond($this->json(['fields' => []]), $this->json(['items' => []]), $this->json(['items' => []]));
        $this->respondLive($this->liveFields(), ['curation_sets' => []]);
        $this->respond($this->json([]));

        $result = $this->collections()->apply('content');

        $this->assertSame(['fields' => [['name' => 'legacy', 'drop' => true]], 'curation_sets' => ['test_content_rules']], $result['payload']);
        $this->assertSame(['fields' => [['name' => 'legacy', 'drop' => true]]], $this->sent(2), 'the field alter carries no set list');
        $this->assertSame(['curation_sets' => ['test_content_rules']], $this->sent(7));
        $this->assertStringContainsString('Altered test_content_3: +0, -1, ~0.', $result['message']);
        $this->assertStringContainsString('Linked test_content_rules to test_content_3.', $result['message']);
        $this->assertFalse($result['reindex']);
    }

    public function testADifferenceAnAlterCannotMakeIsRefusedWithTheReason(): void
    {
        $this->useSettings($this->settings(['defaultSortingField' => 'startDate']));
        $this->respondLive($this->liveFields());

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_NEEDS_RECREATE, $result['action']);
        $this->assertStringContainsString('default_sorting_field', $result['message']);
        $this->assertCount(2, $this->http->history, 'nothing altered');
    }

    public function testACollectionNothingRoutesIntoIsSkippedWithoutAsking(): void
    {
        $this->useSettings($this->settings(sources: [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class, 'enabled' => false],
        ]));

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_SKIP, $result['action']);
        $this->assertSame([], $this->http->history);
    }

    // Recreate order (BR-15) --------------------------------------------------------------------

    public function testDependantsAreEveryCollectionJoiningInDirectlyOrNotInReferenceOrder(): void
    {
        // digest → posts → people: a rebuild of people must rebuild posts, then digest.
        $this->useSettings($this->joinedSettings([
            ['handle' => 'digest', 'collection' => 'digest', 'formatter' => BackReferencingFormatter::class],
            ['handle' => 'posts', 'collection' => 'posts', 'formatter' => ReferencingFormatter::class],
            ['handle' => 'staff', 'collection' => 'people', 'formatter' => NewsFormatter::class],
        ]));

        $this->assertSame(['posts'], $this->collections()->referencingCollections('people'));
        $this->assertSame(['posts', 'digest'], $this->collections()->getDependants('people'));
        $this->assertSame(['digest'], $this->collections()->getDependants('posts'));
        $this->assertSame([], $this->collections()->getDependants('digest'));
        $this->assertSame([], $this->http->history, 'worked out from the config alone');
    }

    public function testRecreateRefusesAReferenceCycleBeforeTouchingTheServer(): void
    {
        // TS-7 step 3: people joins back into posts.
        $this->useSettings($this->joinedSettings([
            ['handle' => 'posts', 'collection' => 'posts', 'formatter' => ReferencingFormatter::class],
            ['handle' => 'staff', 'collection' => 'people', 'formatter' => BackReferencingFormatter::class],
        ]));

        try {
            $this->collections()->recreate('people');
            $this->fail('a cycle was recreated');
        } catch (InvalidConfigException $e) {
            $this->assertStringContainsString('cycle', $e->getMessage());
        }

        $this->assertSame([], $this->http->history);
    }

    // Meaning (semantic search BR-2, BR-5, BR-6) ---------------------------------------------------

    public function testASemanticCollectionGetsTheMeaningFieldLastAsTheServerTakesIt(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'sk-unit-secret-1234';
        $this->useSettings($this->settings(['semantic' => [
            'from' => ['title', 'url'],
            'model' => 'openai/text-embedding-3-small',
            'apiKey' => '$TS_UNIT_EMBED_KEY',
            'url' => 'http://embedder:8000',
            'indexingPrefix' => 'passage: ',
            'queryPrefix' => '',
        ]]));

        $fields = $this->collections()->getDesiredFields('content');

        $this->assertSame(['startDate', 'title', 'url', 'embedding'], $this->names($fields), 'after the fields it reads');
        $this->assertSame([
            'name' => 'embedding',
            'type' => 'float[]',
            'embed' => [
                'from' => ['title', 'url'],
                'model_config' => [
                    'model_name' => 'openai/text-embedding-3-small',
                    'api_key' => 'sk-unit-secret-1234',
                    'url' => 'http://embedder:8000',
                    'indexing_prefix' => 'passage: ',
                ],
            ],
        ], $fields[3], 'the key resolved for the server; no num_dim; an empty prefix not sent');
    }

    public function testABuiltInModelSendsNoKeyOrAddress(): void
    {
        $this->useSettings($this->settings(['semantic' => ['from' => ['title'], 'model' => 'ts/all-MiniLM-L12-v2']]));

        $fields = $this->byName($this->collections()->getDesiredFields('content'));

        $this->assertSame(['model_name' => 'ts/all-MiniLM-L12-v2'], $fields['embedding']['embed']['model_config']);
    }

    public function testACollectionNothingRoutesIntoHasNoMeaningFieldEither(): void
    {
        $this->useSettings($this->settings(['semantic' => ['from' => ['title'], 'model' => 'ts/all-MiniLM-L12-v2']], []));

        $this->assertSame([], $this->collections()->getDesiredFields('content'));
    }

    public function testALiveMeaningFieldAsTypesenseReportsItIsUpToDate(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'stub-key';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);

        $diff = $this->collections()->diff('content');

        $this->assertTrue($diff['upToDate'], 'masked key, num_dim, hnsw_params, vec_dist and "" prefix are not differences: ' . json_encode($diff));
        $this->assertFalse($diff['needsRecreate']);
    }

    public function testARotatedKeyAloneIsNotASchemaChange(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'sk-a-completely-different-key';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);

        $this->assertTrue($this->collections()->diff('content')['upToDate'], 'BR-7 handles rotation; BR-5 cannot see it');
    }

    // Key rotation (semantic search BR-7) ----------------------------------------------------------

    public function testARotationIsOnePatchDroppingAndReAddingTheWholeDeclaration(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'sk-rotated-secret-5678';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);
        $this->respond($this->json(['fields' => []]));

        $result = $this->collections()->rotateKey('content');

        $this->assertSame(Collections::ACTION_ROTATE, $result['action'], $result['message']);
        $this->assertSame(['GET /aliases/test_content', 'GET /collections/test_content_3', 'PATCH /collections/test_content_3'], $this->paths());
        $this->assertSame(['fields' => [
            ['name' => 'embedding', 'drop' => true],
            ['name' => 'embedding', 'type' => 'float[]', 'embed' => ['from' => ['title'], 'model_config' => [
                'model_name' => 'openai/text-embedding-3-small', 'api_key' => 'sk-rotated-secret-5678', 'url' => 'http://embedder:8000',
            ]]],
        ]], $this->sent(2), 'never the plain PATCH of the declaration: drop first, in the same request');
        $this->assertSame('••••5678', $result['payload']['fields'][1]['embed']['model_config']['api_key'], 'the result masks the key');
        $this->assertFalse($result['reindex']);
    }

    public function testARotationDryRunSendsNothing(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'sk-rotated-secret-5678';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);

        $result = $this->collections()->rotateKey('content', true);

        $this->assertSame(Collections::ACTION_ROTATE, $result['action']);
        $this->assertStringStartsWith('Would send', $result['message']);
        $this->assertSame(['GET /aliases/test_content', 'GET /collections/test_content_3'], $this->paths());
        $this->assertStringNotContainsString('sk-rotated-secret-5678', (string)json_encode($result));
    }

    /**
     * TS-4 step 6 by its parts: the swap reuses every vector, so any other difference refuses it.
     */
    public function testARotationIsRefusedWhenAnythingButTheKeyChanged(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'stub-key';

        foreach ([
            'from' => ['from' => ['title', 'url']] + $this->providerSemantic(),
            'model' => ['model' => 'openai/text-embedding-3-large'] + $this->providerSemantic(),
            'url' => ['url' => 'https://api.openai.com'] + $this->providerSemantic(),
            'queryPrefix' => ['queryPrefix' => 'query: '] + $this->providerSemantic(),
        ] as $changed => $semantic) {
            $this->useSettings($this->settings(['semantic' => $semantic]));
            $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);

            $result = $this->collections()->rotateKey('content');

            $this->assertSame(Collections::ACTION_BLOCKED, $result['action'], $changed);
            $this->assertStringContainsString('Meaning settings changed: rebuild instead', $result['message'], $changed);
            $this->assertStringContainsString("($changed)", $result['message'], 'names what changed');
            $this->assertNotContains('PATCH /collections/test_content_3', $this->paths(), "$changed: nothing sent");
        }

        // No meaning field live yet is a rebuild too.
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respondLive($this->liveFields());
        $result = $this->collections()->rotateKey('content');
        $this->assertSame(Collections::ACTION_BLOCKED, $result['action']);
        $this->assertStringContainsString('(meaning field added)', $result['message']);
        $this->assertCount(2, $this->paths());
    }

    public function testARefusedKeyIsClassifiedAndScrubbedAndTheOldKeyIsKept(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'sk-wrong-secret-9999';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);
        $this->respond(new Response(400, [], (string)json_encode(['message' => 'OpenAI API error: Incorrect API key provided: sk-wrong-secret-9999. You can find your API key at https://platform.openai.com/account/api-keys.'])));

        try {
            $this->collections()->rotateKey('content');
            $this->fail('A refused key throws.');
        } catch (SyncException $e) {
            $chain = '';

            for ($link = $e; $link !== null; $link = $link->getPrevious()) {
                $chain .= $link->getMessage() . "\n";
            }

            $this->assertStringStartsWith('The provider refused the key. test_content_3 keeps its current key. Typesense said:', $e->getMessage());
            $this->assertStringContainsString('••••9999', $e->getMessage());
            $this->assertStringNotContainsString('sk-wrong-secret-9999', $chain);
        }
    }

    public function testAnUnclassifiedRefusalIsPassedThrough(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'stub-key';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);
        $this->respond(new Response(400, [], '{"message":"Something new."}'));

        $this->expectException(SyncException::class);
        $this->expectExceptionMessage('Typesense refused the new key: Something new. test_content_3 keeps its current key.');
        $this->collections()->rotateKey('content');
    }

    public function testRotationSkipsACollectionWithoutAProviderKeyAndRefusesOneNotLive(): void
    {
        $this->useSettings($this->settings());
        $this->assertSame(Collections::ACTION_SKIP, $this->collections()->rotateKey('content')['action']);

        $this->useSettings($this->settings(['semantic' => ['from' => ['title'], 'model' => 'ts/all-MiniLM-L12-v2']]));
        $this->assertSame(Collections::ACTION_SKIP, $this->collections()->rotateKey('content')['action']);
        $this->assertSame([], $this->paths(), 'neither asks the server');

        $_SERVER['TS_UNIT_EMBED_KEY'] = 'stub-key';
        $this->useSettings($this->settings(['semantic' => $this->providerSemantic()]));
        $this->respond($this->notFound());
        $this->assertSame(Collections::ACTION_BLOCKED, $this->collections()->rotateKey('content')['action']);
    }

    public function testAddingMeaningToALiveCollectionNeedsARecreateAndIsNeverAltered(): void
    {
        $this->useSettings($this->settings(['semantic' => ['from' => ['title'], 'model' => 'ts/all-MiniLM-L12-v2']]));
        $this->respondLive($this->liveFields());

        $diff = $this->collections()->diff('content');

        $this->assertTrue($diff['needsRecreate']);
        $this->assertSame(['meaning field added'], $diff['recreateReasons']);
        $this->assertSame(['embedding'], $diff['added']);

        $this->respondLive($this->liveFields());
        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_NEEDS_RECREATE, $result['action']);
        $this->assertStringContainsString('meaning field added', $result['message']);
        $this->assertNull($result['payload']);
        $this->assertCount(4, $this->http->history, 'two reads per diff, nothing altered');
    }

    public function testALiveEmbeddingFieldWithoutEmbedIsAMeaningFieldAdded(): void
    {
        $this->useSettings($this->settings(['semantic' => ['from' => ['title'], 'model' => 'ts/all-MiniLM-L12-v2']]));
        $this->respondLive($this->liveFields() + ['embedding' => ['num_dim' => 3] + $this->retrieved('embedding', 'float[]')]);

        $diff = $this->collections()->diff('content');

        $this->assertSame(['meaning field added'], $diff['recreateReasons'], 'a vector the site filled itself is not one the server computes');
    }

    public function testAChangedModelSourceOrPrefixNeedsARecreateNamingWhatChanged(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'stub-key';
        $this->useSettings($this->settings(['semantic' => [
            'from' => ['url', 'title'],
            'model' => 'openai/other-model',
            'queryPrefix' => 'query: ',
        ] + $this->providerSemantic()]));
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);

        $diff = $this->collections()->diff('content');

        $this->assertTrue($diff['needsRecreate']);
        $this->assertSame(['meaning settings changed (from, model, queryPrefix)'], $diff['recreateReasons'], 'from order counts: Typesense joins them in it');
    }

    public function testAChangedAddressNeedsARecreate(): void
    {
        $_SERVER['TS_UNIT_EMBED_KEY'] = 'stub-key';
        $this->useSettings($this->settings(['semantic' => ['url' => 'https://api.openai.com'] + $this->providerSemantic()]));
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);

        $this->assertSame(['meaning settings changed (url)'], $this->collections()->diff('content')['recreateReasons']);
    }

    public function testRemovingMeaningIsAnAlterThatDropsTheField(): void
    {
        $this->respondLive($this->liveFields() + ['embedding' => $this->retrievedEmbedding()]);
        $this->respond($this->json(['fields' => []]));

        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_ALTER, $result['action'], $result['message']);
        $this->assertSame(['fields' => [['name' => 'embedding', 'drop' => true]]], $this->sent(2));
        $this->assertFalse($result['reindex']);
    }

    public function testADeclaredAndARetrievedMeaningFieldCompareEqual(): void
    {
        $declared = ['name' => 'embedding', 'type' => 'float[]', 'embed' => ['from' => ['title'], 'model_config' => [
            'model_name' => 'openai/text-embedding-3-small', 'api_key' => 'stub-key', 'url' => 'http://embedder:8000',
        ]]];

        // comparableField() is for two declarations (formatters), so only its embed handling is
        // held against a retrieved field; normalise() compares the whole field.
        $retrieved = Settings::comparableField($this->retrievedEmbedding());
        $this->assertSame(Settings::comparableField($declared)['embed'], $retrieved['embed']);
        $this->assertArrayNotHasKey('num_dim', $retrieved);
        $this->assertArrayNotHasKey('hnsw_params', $retrieved);
        $this->assertArrayNotHasKey('vec_dist', $retrieved);
        $this->assertSame(Collections::normalise($declared), Collections::normalise($this->retrievedEmbedding()));
        $this->assertArrayNotHasKey('api_key', Collections::normalise($declared)['embed']['model_config']);
        $this->assertArrayNotHasKey('embed', Collections::normalise(['name' => 's', 'type' => 'string']), 'a word field compares as before');
    }

    // Helpers -----------------------------------------------------------------------------------

    /**
     * The trial (BR-8) has its own tests; here the create itself is under test, and the trial's
     * source-element query has no database to run against.
     */
    private function withoutTrial(): void
    {
        $this->plugin->set('semantic', new class() extends Semantic {
            public function trial(string $collection): void
            {
            }
        });
    }

    /**
     * The provider declaration retrievedEmbedding() was read back from.
     *
     * @return array<string, mixed>
     */
    private function providerSemantic(): array
    {
        return [
            'from' => ['title'],
            'model' => 'openai/text-embedding-3-small',
            'apiKey' => '$TS_UNIT_EMBED_KEY',
            'url' => 'http://embedder:8000',
            'queryPrefix' => '',
        ];
    }

    /**
     * A meaning field exactly as Typesense 30.0 retrieved it (6 Nov 2026), model renamed:
     * key masked, `num_dim`, `hnsw_params` and `vec_dist` filled in, `query_prefix` "" as sent.
     *
     * @return array<string, mixed>
     */
    private function retrievedEmbedding(): array
    {
        return [
            'embed' => ['from' => ['title'], 'model_config' => [
                'api_key' => 'stub-***', 'model_name' => 'openai/text-embedding-3-small', 'query_prefix' => '', 'url' => 'http://embedder:8000',
            ]],
            'hnsw_params' => ['M' => 16, 'ef_construction' => 200],
            'num_dim' => 32,
            'vec_dist' => 'cosine',
        ] + $this->retrieved('embedding', 'float[]');
    }

    /**
     * @param list<array<string, mixed>> $sources
     */
    private function joinedSettings(array $sources): Settings
    {
        return new Settings([
            'host' => 'typesense.test',
            'port' => '8108',
            'protocol' => 'http',
            'apiKey' => 'admin-key',
            'collectionPrefix' => 'test_',
            'collections' => ['people' => [], 'posts' => [], 'digest' => []],
            'sources' => $sources,
        ]);
    }

    /**
     * @param array<string, mixed> $collection
     * @param list<array<string, mixed>>|null $sources
     */
    private function settings(array $collection = [], ?array $sources = null): Settings
    {
        return new Settings([
            'host' => 'typesense.test',
            'port' => '8108',
            'protocol' => 'http',
            'apiKey' => 'admin-key',
            'collectionPrefix' => 'test_',
            'collections' => ['content' => $collection],
            'sources' => $sources ?? [
                ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class],
                ['handle' => 'events', 'collection' => 'content', 'formatter' => EventsFormatter::class],
            ],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->http = new MockedClient();
        $this->http->setClient($this->http->createClient($settings, 0));
        $this->plugin->set('client', $this->http);
    }

    private function collections(): Collections
    {
        return $this->plugin->collections;
    }

    /**
     * The desired fields as Typesense 30.0 retrieves them, by name.
     *
     * @return array<string, array<string, mixed>>
     */
    private function liveFields(): array
    {
        return [
            'startDate' => $this->retrieved('startDate', 'int64'),
            'title' => $this->retrieved('title', 'string'),
            'url' => ['index' => false] + $this->retrieved('url', 'string'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function retrieved(string $name, string $type): array
    {
        return [
            'facet' => false, 'index' => true, 'infix' => false, 'locale' => '', 'name' => $name, 'optional' => false,
            'sort' => in_array($type, ['int32', 'int64', 'float', 'bool', 'geopoint'], true),
            'stem' => false, 'stem_dictionary' => '', 'store' => true, 'truncate_len' => 100, 'type' => $type,
        ];
    }

    /**
     * Answer the alias and the live collection it points at.
     *
     * @param array<string, array<string, mixed>> $fields
     * @param array<string, mixed> $extra
     */
    private function respondLive(array $fields, array $extra = []): void
    {
        $this->respond(
            $this->json(['name' => 'test_content', 'collection_name' => 'test_content_3']),
            $this->json($extra + [
                'name' => 'test_content_3',
                'default_sorting_field' => '',
                'enable_nested_fields' => true,
                'fields' => array_values($fields),
                'num_documents' => 0,
                'curation_sets' => ['test_content_rules'],
                'synonym_sets' => ['test_content_synonyms'],
            ]),
        );
    }

    private function respond(Response ...$responses): void
    {
        foreach ($responses as $response) {
            $this->http->handler->append($response);
        }
    }

    private function json(mixed $body): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string)json_encode($body));
    }

    private function notFound(): Response
    {
        return new Response(404, [], '{"message":"Not found."}');
    }

    /**
     * The JSON body of the nth request.
     *
     * @return array<string, mixed>
     */
    private function sent(int $index): array
    {
        return json_decode((string)$this->http->history[$index]['request']->getBody(), true);
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        return array_map(
            fn(array $entry) => $entry['request']->getMethod() . ' ' . $entry['request']->getUri()->getPath(),
            $this->http->history,
        );
    }

    /**
     * @param array<int, array<string, mixed>> $fields
     * @return list<string>
     */
    private function names(array $fields): array
    {
        return array_values(array_map(static fn(array $field) => (string)$field['name'], $fields));
    }

    /**
     * @param array<int, array<string, mixed>> $fields
     * @return array<string, array<string, mixed>>
     */
    private function byName(array $fields): array
    {
        return array_column($fields, null, 'name');
    }
}
