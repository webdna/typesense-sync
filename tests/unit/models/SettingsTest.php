<?php

namespace webdna\typesensesync\tests\unit\models;

use Codeception\Test\Unit;
use webdna\typesensesync\models\CollectionConfig;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\models\SourceConfig;
use webdna\typesensesync\tests\fixtures\formatters\BackReferencingFormatter;
use webdna\typesensesync\tests\fixtures\formatters\ConflictingFormatter;
use webdna\typesensesync\tests\fixtures\formatters\EmbeddingFormatter;
use webdna\typesensesync\tests\fixtures\formatters\EventsFormatter;
use webdna\typesensesync\tests\fixtures\formatters\KindsFormatter;
use webdna\typesensesync\tests\fixtures\formatters\NewsFormatter;
use webdna\typesensesync\tests\fixtures\formatters\NotAFormatter;
use webdna\typesensesync\tests\fixtures\formatters\ReferencingFormatter;
use webdna\typesensesync\tests\fixtures\formatters\SelfReferencingFormatter;
use webdna\typesensesync\tests\fixtures\formatters\ThrowingFormatter;

/**
 * Settings: the connection (BR-2), config parsing and target resolution (BR-1), and the one
 * validation routine (BR-4, BR-5, TN-3, TN-4, TN-14).
 */
class SettingsTest extends Unit
{
    /**
     * The preset a meaning collection needs, for the key to blend into (semantic BR-9, TN-13).
     */
    private const WORD_PRESET = ['presets' => ['default' => ['query_by' => 'title']], 'search' => ['preset' => 'default']];

    protected function _after(): void
    {
        unset($_SERVER['TS_TEST_HOST'], $_SERVER['TS_TEST_KEY'], $_SERVER['TS_TEST_EMPTY'], $_SERVER['TS_TEST_EMBED_KEY']);
    }

    // Connection ------------------------------------------------------------------------------

    public function testDefaultsMatchTheSpec(): void
    {
        $settings = new Settings();

        $this->assertSame(2, $settings->connectTimeout);
        $this->assertSame(5, $settings->timeout);
        $this->assertSame(3, $settings->numRetries);
        $this->assertSame(1024, $settings->queuePriority);
        $this->assertSame(100, $settings->batchSize);
        $this->assertSame(443, $settings->getPort());
        $this->assertFalse($settings->isConfigured());
    }

    public function testEnvReferencesAreStoredUnresolvedAndReadResolved(): void
    {
        $_SERVER['TS_TEST_HOST'] = 'search.example.com';
        $_SERVER['TS_TEST_KEY'] = 'admin-secret-1234';
        $settings = new Settings(['host' => '$TS_TEST_HOST', 'apiKey' => '$TS_TEST_KEY']);

        $this->assertSame('$TS_TEST_HOST', $settings->toArray()['host']);
        $this->assertSame('search.example.com', $settings->getHost());
        $this->assertSame('admin-secret-1234', $settings->getApiKey());
        $this->assertTrue($settings->isConfigured());
    }

    public function testAdminKeyIsMaskedToItsLastFour(): void
    {
        $this->assertSame('••••1234', (new Settings(['apiKey' => 'admin-secret-1234']))->getMaskedApiKey());
        $this->assertSame('', (new Settings())->getMaskedApiKey());
    }

    public function testFileOnlyDeclarationsNeverSerialise(): void
    {
        $settings = new Settings(['collections' => ['content' => []], 'sources' => [[]], 'analytics' => ['x' => 1]]);
        $saved = $settings->toArray(['host', 'collections', 'sources', 'analytics']);

        $this->assertArrayHasKey('host', $saved);
        foreach (Settings::FILE_ONLY as $key) {
            $this->assertArrayNotHasKey($key, $saved);
        }
    }

    public function testConnectionRulesRejectABadProtocolAndPort(): void
    {
        $settings = new Settings(['protocol' => 'ftp', 'port' => '0', 'batchSize' => 0]);

        $this->assertFalse($settings->validate());
        $this->assertArrayHasKey('protocol', $settings->getErrors());
        $this->assertArrayHasKey('port', $settings->getErrors());
        $this->assertArrayHasKey('batchSize', $settings->getErrors());
        $this->assertTrue((new Settings(['host' => '', 'apiKey' => '']))->validate(), 'unconfigured settings still save');
    }

    public function testAReferenceToAnEmptyVariableValidatesAsEmpty(): void
    {
        // Craft's env parser resolves an empty variable to null while validating; a string-typed
        // property threw a TypeError there and the settings could not be saved at all.
        $_SERVER['TS_TEST_EMPTY'] = '';
        $attributes = ['host', 'port', 'protocol', 'apiKey', 'searchApiKey', 'collectionPrefix'];
        $settings = new Settings(array_fill_keys($attributes, '$TS_TEST_EMPTY'));

        $this->assertTrue($settings->validate());
        foreach ($attributes as $attribute) {
            $this->assertSame('$TS_TEST_EMPTY', $settings->$attribute, "$attribute keeps its reference");
        }
        $this->assertSame('', $settings->getHost());
        $this->assertSame('', $settings->getSearchApiKey());
        $this->assertSame('', $settings->getCollectionPrefix());
        $this->assertFalse($settings->isConfigured());
    }

    // Parsing and resolution ------------------------------------------------------------------

    public function testAValidConfigHasNoProblems(): void
    {
        $settings = $this->settings();

        $this->assertSame([], $settings->getProblems([]));
        $this->assertSame([], $settings->getWarnings());
    }

    public function testCollectionsTakeThePrefixAndTheirSearchOptions(): void
    {
        $settings = $this->settings(['collectionPrefix' => 'dev_'], [
            'content' => ['counters' => ['views'], 'search' => ['publicationWindow' => false, 'excludeFields' => ['email']]],
        ]);
        $content = $settings->getCollectionConfig('content');

        $this->assertNotNull($content);
        $this->assertSame('dev_content', $content->getName());
        $this->assertSame(['views'], $content->counters);
        $this->assertFalse($content->publicationWindow);
        $this->assertSame(['email'], $content->excludeFields);
    }

    public function testACollectionNamesItsTypeFieldAndItsTargetsCarryIt(): void
    {
        $settings = $this->settings([], ['content' => [], 'people' => ['typeField' => ' marketplace ']], [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class],
            ['kind' => 'users', 'collection' => 'people', 'formatter' => KindsFormatter::class],
        ]);

        $this->assertSame('type', $settings->getCollectionConfig('content')?->typeField);
        $this->assertSame('marketplace', $settings->getCollectionConfig('people')?->typeField);
        $this->assertSame('type', $settings->resolveTarget(SourceConfig::KIND_SECTION, 'news')?->typeField);
        $this->assertSame('marketplace', $settings->resolveTarget(SourceConfig::KIND_USERS)?->typeField);
        $this->assertSame([], $settings->getProblems([]), 'a formatter keeping its own type list is no conflict');
    }

    public function testAnUnusableTypeFieldIsAProblemAndFallsBackToType(): void
    {
        foreach ([[''], ['  '], [['marketplace']], [7]] as [$value]) {
            $settings = $this->settings([], ['content' => ['typeField' => $value]]);

            $this->assertProblem('Collection "content" sets "typeField" to something other than a field name', $settings);
            $this->assertSame('type', $settings->getCollectionConfig('content')?->typeField);
        }

        foreach (['id', 'title', 'url', 'priority', 'postDate', 'expiryDate', 'keywords'] as $base) {
            $settings = $this->settings([], ['content' => ['typeField' => $base]]);

            $this->assertProblem('names its type field "' . $base . '", which every document already uses', $settings);
            $this->assertSame('type', $settings->getCollectionConfig('content')?->typeField, $base);
        }
    }

    public function testAFormatterUsingTypeForItsOwnListConflictsUnlessTheTypeFieldMoves(): void
    {
        $settings = $this->settings([], ['people' => []], [
            ['kind' => 'users', 'collection' => 'people', 'formatter' => KindsFormatter::class],
        ]);

        $this->assertProblem('declare field "type" differently', $settings);
    }

    public function testOnlyDeclaredEnabledSourcesResolve(): void
    {
        $settings = $this->settings([], null, [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class,
                'entryTypes' => ['draft' => ['enabled' => false]], ],
            ['handle' => 'archive', 'enabled' => false, 'collection' => 'content', 'formatter' => NewsFormatter::class],
        ]);

        $this->assertTrue($settings->resolveTarget(SourceConfig::KIND_SECTION, 'news', 'article')?->isIndexable());
        $this->assertFalse($settings->resolveTarget(SourceConfig::KIND_SECTION, 'news', 'draft')?->isIndexable());
        $this->assertFalse($settings->resolveTarget(SourceConfig::KIND_SECTION, 'archive')?->isIndexable());
        $this->assertNull($settings->resolveTarget(SourceConfig::KIND_SECTION, 'private'));
        $this->assertNull($settings->resolveTarget(SourceConfig::KIND_CATEGORY_GROUP, 'news'));
        $this->assertCount(1, $settings->getIndexableTargets());
        $this->assertCount(1, $settings->getTargetsForCollection('content'));
    }

    public function testATargetWithABrokenFormatterOrCollectionIndexesNothing(): void
    {
        // TN-3: listed as a problem, and saves queue nothing for that source.
        $settings = $this->settings([], null, [
            ['handle' => 'a', 'collection' => 'content', 'formatter' => 'No\\Such\\Formatter'],
            ['handle' => 'b', 'collection' => 'content', 'formatter' => NotAFormatter::class],
            ['handle' => 'c', 'collection' => 'nowhere', 'formatter' => NewsFormatter::class],
        ]);

        foreach (['a', 'b', 'c'] as $handle) {
            $target = $settings->resolveTarget(SourceConfig::KIND_SECTION, $handle);
            $this->assertNotNull($target);
            $this->assertFalse($target->isIndexable(), $handle);
        }
        $this->assertSame([], $settings->getIndexableTargets());
    }

    public function testUsersResolveWithoutAHandle(): void
    {
        $settings = $this->settings([], ['people' => []], [
            ['kind' => 'users', 'collection' => 'people', 'formatter' => NewsFormatter::class],
        ]);

        $this->assertTrue($settings->resolveTarget(SourceConfig::KIND_USERS)?->isIndexable());
    }

    // Problems (BR-4) -------------------------------------------------------------------------

    public function testSourceNamingAnUndeclaredCollection(): void
    {
        $this->assertProblem('routes to undeclared collection "nowhere"', $this->settings([], null, [
            ['handle' => 'news', 'collection' => 'nowhere', 'formatter' => NewsFormatter::class],
        ]));
    }

    public function testFormatterMissingOrNotAFormatter(): void
    {
        $settings = $this->settings([], null, [
            ['handle' => 'a', 'collection' => 'content', 'formatter' => 'No\\Such\\Formatter'],
            ['handle' => 'b', 'collection' => 'content', 'formatter' => NotAFormatter::class],
            ['handle' => 'c', 'collection' => 'content'],
        ]);

        $this->assertProblem('section:a declares formatter No\\Such\\Formatter, which does not exist', $settings);
        $this->assertProblem('section:b declares formatter ' . NotAFormatter::class . ', which does not implement', $settings);
        $this->assertProblem('section:c declares no formatter', $settings);
    }

    public function testAnOverrideIsValidatedAsItsOwnTarget(): void
    {
        $this->assertProblem('section:news/event routes to undeclared collection "events"', $this->settings([], null, [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class,
                'entryTypes' => ['event' => ['collection' => 'events']], ],
        ]));
    }

    public function testACollectionHandledStopwordsIsAProblem(): void
    {
        // Insights BR-26, TN-23: admin/typesense/stopwords is the Stopwords screen.
        $this->assertProblem('Collection "stopwords" uses a handle the Typesense section keeps for its own screen', $this->settings([], ['stopwords' => []], [
            ['handle' => 'news', 'collection' => 'stopwords', 'formatter' => NewsFormatter::class],
        ]));
        $this->assertSame([], $this->settings([], ['stopwords_en' => []], [
            ['handle' => 'news', 'collection' => 'stopwords_en', 'formatter' => NewsFormatter::class],
        ])->getProblems([]), 'only the screen’s own segment');
    }

    public function testADisabledSourceIsNotAProblem(): void
    {
        $this->assertSame([], $this->settings([], null, [
            ['handle' => 'news', 'enabled' => false, 'collection' => 'nowhere'],
        ])->getProblems([]));
    }

    public function testTwoFormattersDeclaringOneFieldDifferently(): void
    {
        $settings = $this->settings([], null, [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class],
            ['handle' => 'blog', 'collection' => 'content', 'formatter' => ConflictingFormatter::class],
        ]);

        $this->assertProblem('declare field "title" differently', $settings);
    }

    public function testStatingTypesenseDefaultsIsNotAConflict(): void
    {
        $settings = $this->settings([], null, [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class],
            ['handle' => 'events', 'collection' => 'content', 'formatter' => EventsFormatter::class],
        ]);

        $this->assertSame([], $settings->getProblems([]));
    }

    public function testAFormatterWhoseSchemaThrowsIsAProblemNotACrash(): void
    {
        $this->assertProblem('could not give its schema: schema exploded', $this->settings([], null, [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => ThrowingFormatter::class],
        ]));
    }

    public function testTwoCollectionsResolvingToOneLiveName(): void
    {
        // TN-4
        $settings = $this->settings(['collectionPrefix' => 'dev_'], [
            'content' => [],
            'other' => ['name' => 'dev_content'],
        ]);

        $this->assertProblem('Collections "content", "other" all resolve to the live name "dev_content"', $settings);
    }

    public function testAnExplicitNameThatResolvesToNothing(): void
    {
        $this->assertProblem('Collection "content" is named "$TS_TEST_UNSET", which resolves to nothing', $this->settings([], [
            'content' => ['name' => '$TS_TEST_UNSET'],
        ]));
    }

    public function testAReferenceIntoAnUndeclaredCollection(): void
    {
        $this->assertProblem('field "authorId" references "people.id", which is not a declared collection', $this->settings([], [
            'posts' => [],
        ], [
            ['handle' => 'posts', 'collection' => 'posts', 'formatter' => ReferencingFormatter::class],
        ]));
    }

    public function testAReferenceFollowsTheLiveName(): void
    {
        $settings = $this->settings(['collectionPrefix' => 'dev_'], ['posts' => [], 'people' => []], [
            ['handle' => 'posts', 'collection' => 'posts', 'formatter' => ReferencingFormatter::class],
            ['kind' => 'users', 'collection' => 'people', 'formatter' => NewsFormatter::class],
        ]);

        $this->assertSame([], $settings->getProblems([]));
    }

    public function testAReferenceInConfigSchemaExtrasIsCheckedToo(): void
    {
        $this->assertProblem('field "tagId" references "tags.id"', $this->settings([], [
            'content' => ['schema' => [['name' => 'tagId', 'type' => 'string', 'reference' => 'tags.id']]],
        ]));
    }

    public function testAReferenceCycle(): void
    {
        $settings = $this->settings([], ['posts' => [], 'people' => []], [
            ['handle' => 'posts', 'collection' => 'posts', 'formatter' => ReferencingFormatter::class],
            ['kind' => 'users', 'collection' => 'people', 'formatter' => BackReferencingFormatter::class],
        ]);

        $this->assertProblem('posts → people → posts', $settings);
        $this->assertCount(1, $settings->getProblems([]), 'one cycle is reported once');
    }

    public function testASelfReferenceIsACycle(): void
    {
        $this->assertProblem('content → content', $this->settings([], null, [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => SelfReferencingFormatter::class],
        ]));
    }

    // Declaration shape and unknown keys (TN-14) ----------------------------------------------

    public function testUnknownKeysInTheFileAreNamed(): void
    {
        // Craft drops these without a word, so the plugin must name them.
        $settings = $this->settings();

        $this->assertContains(
            '`config/typesense-sync.php` sets an unknown key "colections".',
            $settings->getProblems(['host' => 'x', 'colections' => []]),
        );
    }

    public function testAFileOnlyKeyThatIsNotAnArray(): void
    {
        $this->assertContains(
            '`config/typesense-sync.php` sets "sources" to something other than an array.',
            $this->settings()->getProblems(['sources' => 'news']),
        );
    }

    public function testUnknownKeysInCollectionsSourcesAndOverrides(): void
    {
        $settings = $this->settings([], ['content' => ['counter' => ['views'], 'search' => ['exclude' => []]]], [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class, 'formater' => 'x',
                'entryTypes' => ['event' => ['colection' => 'x']], ],
        ]);

        $this->assertProblem('Collection "content" sets an unknown key "counter"', $settings);
        $this->assertProblem('Collection "content" sets an unknown search key "exclude"', $settings);
        $this->assertProblem('Source 1 sets an unknown key "formater"', $settings);
        $this->assertProblem('section:news/event sets an unknown key "colection"', $settings);
    }

    public function testAValidPresetAndItsUseAreNotProblems(): void
    {
        $settings = $this->settings([], ['content' => [
            'presets' => ['default' => ['per_page' => 5, 'query_by' => 'title', 'prefix' => true], 'wide-1' => []],
            'search' => ['preset' => 'default'],
        ]]);

        $this->assertSame([], $settings->getProblems([]));
        $collection = $settings->getCollectionConfig('content');
        $this->assertNotNull($collection);
        $this->assertSame('default', $collection->preset);
        $this->assertSame(['default', 'wide-1'], array_keys($collection->getValidPresets()));
    }

    public function testAPresetSettingWhatThePluginOrRequestOwnsIsAProblem(): void
    {
        // BR-9, TS-4 step 5: each reserved parameter, a non-scalar value, a list, a bad handle.
        $reserved = array_fill_keys(CollectionConfig::PRESET_RESERVED, 'x');
        $settings = $this->settings([], ['content' => ['presets' => [
            'bad' => $reserved,
            'nested' => ['query_by' => ['title', 'body']],
            'listed' => ['per_page', 5],
            'not a handle' => ['per_page' => 5],
            'fine' => ['per_page' => 5],
        ]]]);

        foreach (CollectionConfig::PRESET_RESERVED as $param) {
            $this->assertProblem('Preset "bad" of collection "content" sets "' . $param . '", which the plugin or the search request sets.', $settings);
        }

        $this->assertProblem('Preset "nested" of collection "content" sets "query_by" to something other than a single value.', $settings);
        $this->assertProblem('Preset "listed" of collection "content" must be a map of search parameters.', $settings);
        $this->assertProblem('Collection "content" declares a preset "not a handle"', $settings);
        $this->assertSame(['fine'], array_keys((array)$settings->getCollectionConfig('content')?->getValidPresets()), 'only a valid preset is pushed');
    }

    public function testAnUndeclaredOrMalformedPresetInUseIsAProblem(): void
    {
        // TN-4.
        $this->assertProblem(
            'Collection "content" uses the preset "default", which it does not declare under "presets".',
            $this->settings([], ['content' => ['search' => ['preset' => 'default']]]),
        );
        $this->assertProblem(
            'Collection "content" sets "search.preset" to something other than a preset handle.',
            $this->settings([], ['content' => ['presets' => [], 'search' => ['preset' => ['default']]]]),
        );
        $this->assertProblem(
            'Collection "content" sets "presets" to something other than a map of presets.',
            $this->settings([], ['content' => ['presets' => 'default']]),
        );
    }

    public function testMalformedSources(): void
    {
        $settings = $this->settings([], null, [
            'news',
            ['kind' => 'entries', 'handle' => 'news'],
            ['collection' => 'content'],
            ['kind' => 'categoryGroup', 'handle' => 'topics', 'collection' => 'content', 'formatter' => NewsFormatter::class,
                'entryTypes' => ['x' => []], ],
        ]);

        $this->assertProblem('Source 1 is not an array', $settings);
        $this->assertProblem('Source 2 has unknown kind "entries"', $settings);
        $this->assertProblem('Source 3 (section) has no handle', $settings);
        $this->assertProblem('categoryGroup:topics sets entryTypes, which only a section has', $settings);
    }

    public function testADuplicateSourceIsAProblemAndTheFirstWins(): void
    {
        $settings = $this->settings([], ['content' => [], 'other' => []], [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class],
            ['handle' => 'news', 'collection' => 'other', 'formatter' => NewsFormatter::class],
        ]);

        $this->assertProblem('section:news is declared more than once', $settings);
        $this->assertSame('content', $settings->resolveTarget(SourceConfig::KIND_SECTION, 'news')?->collection);
    }

    public function testAnUnknownSite(): void
    {
        $this->assertProblem('names site "nowhere", which does not exist', $this->settings([], null, [
            ['handle' => 'news', 'site' => 'nowhere', 'collection' => 'content', 'formatter' => NewsFormatter::class],
        ]));
    }

    // Commerce (BR-5) -------------------------------------------------------------------------

    public function testProductsWithoutCommerceWarnAndAreIgnored(): void
    {
        $settings = $this->settings([], null, [
            ['kind' => 'productType', 'handle' => 'shoes', 'collection' => 'nowhere'],
        ]);

        $this->assertSame([], $settings->getProblems([]), 'a warning, not an error');
        $this->assertSame(['productType:shoes is ignored because Commerce is not installed.'], $settings->getWarnings());
        $this->assertNull($settings->resolveTarget(SourceConfig::KIND_PRODUCT_TYPE, 'shoes'));
    }

    public function testProductsWithCommerceAreValidatedAndResolve(): void
    {
        $config = [
            'collections' => ['content' => []],
            'sources' => [['kind' => 'productType', 'handle' => 'shoes', 'collection' => 'content', 'formatter' => NewsFormatter::class]],
        ];

        $settings = new class($config) extends Settings {
            protected function isCommerceInstalled(): bool
            {
                return true;
            }
        };

        $this->assertSame([], $settings->getWarnings());
        $this->assertTrue($settings->resolveTarget(SourceConfig::KIND_PRODUCT_TYPE, 'shoes')?->isIndexable());
    }

    // Semantic search (1.3.0) -----------------------------------------------------------------

    public function testAValidSemanticCollectionParsesWithoutProblems(): void
    {
        $settings = $this->settings([], ['content' => [
            'schema' => [['name' => 'summary', 'type' => 'string[]']],
            'semantic' => ['from' => ['title', 'summary'], 'model' => 'ts/all-MiniLM-L12-v2', 'distanceThreshold' => 0.7],
        ] + self::WORD_PRESET]);

        $this->assertSame([], $settings->getProblems([]));
        $this->assertSame([], $settings->getWarnings());
        $this->assertSame(['title', 'summary'], $settings->getCollectionConfig('content')?->semantic?->from);
    }

    public function testACollectionWithoutSemanticHasNoMeaningAndMayKeepAnEmbeddingField(): void
    {
        $settings = $this->settings([], null, [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => EmbeddingFormatter::class],
        ]);

        $this->assertNull($settings->getCollectionConfig('content')?->semantic);
        $this->assertSame([], $settings->getProblems([]), 'a 1.2 site\'s own vector field stays valid');
    }

    /**
     * TN-4 and TN-3 reach getProblems() through the collection, as every config key does.
     */
    public function testSemanticProblemsAreConfigProblems(): void
    {
        $this->assertProblem('sets an unknown semantic key "modle"', $this->settings([], ['content' => [
            'semantic' => ['from' => ['title'], 'model' => 'ts/e5-small', 'modle' => 'x'],
        ]]));

        $settings = $this->settings([], ['content' => [
            'semantic' => ['from' => ['title'], 'model' => 'openai/text-embedding-3-small', 'apiKey' => 'sk-literal-secret'],
        ]]);
        $this->assertProblem('Put the key in the environment and refer to it as $NAME', $settings);
        $this->assertStringNotContainsString('sk-literal-secret', implode("\n", $settings->getProblems([])), 'BR-4');
    }

    /**
     * TN-1: a missing field, and a field that is not text.
     */
    public function testFromMustNameTextFieldsOfTheCollection(): void
    {
        $settings = $this->settings([], ['content' => [
            'schema' => [['name' => 'views', 'type' => 'int32']],
            'semantic' => ['from' => ['title', 'body', 'views'], 'model' => 'ts/e5-small', 'distanceThreshold' => null],
        ] + self::WORD_PRESET]);

        $this->assertProblem('reads its meaning from "body" in "semantic.from", which is not one of its fields', $settings);
        $this->assertProblem('reads its meaning from "views" in "semantic.from", a int32 field', $settings);
        $this->assertCount(2, $settings->getProblems([]), '"title" is the formatter\'s string field');
    }

    public function testASchemaExtraReplacesTheFormattersFieldForFrom(): void
    {
        $settings = $this->settings([], ['content' => [
            'schema' => [['name' => 'title', 'type' => 'int64']],
            'semantic' => ['from' => ['title'], 'model' => 'ts/e5-small', 'distanceThreshold' => null],
        ]]);

        $this->assertProblem('"title" in "semantic.from", a int64 field', $settings);
    }

    /**
     * TN-2: `embedding` is the plugin's on a semantic collection, from a formatter or the extras.
     */
    public function testDeclaringTheMeaningFieldIsAProblem(): void
    {
        $semantic = ['from' => ['title'], 'model' => 'ts/e5-small', 'distanceThreshold' => null];

        $this->assertProblem('formatter ' . EmbeddingFormatter::class . ' declares the field "embedding"', $this->settings([], ['content' => ['semantic' => $semantic]], [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => EmbeddingFormatter::class],
        ]));

        $this->assertProblem('declares the field "embedding" in its schema', $this->settings([], ['content' => [
            'schema' => [['name' => 'embedding', 'type' => 'float[]', 'num_dim' => 3]],
            'semantic' => $semantic,
        ]]));
    }

    public function testNothingRoutedMeansNoFieldToCheck(): void
    {
        $settings = $this->settings([], ['content' => [
            'semantic' => ['from' => ['body'], 'model' => 'ts/e5-small', 'distanceThreshold' => null],
        ] + self::WORD_PRESET], []);

        $this->assertSame([], $settings->getProblems([]));
    }

    /**
     * BR-12: a warning, not a problem, until a threshold applies or null is declared.
     */
    public function testNoThresholdIsAWarning(): void
    {
        $_SERVER['TS_TEST_EMBED_KEY'] = 'sk-test-1234';
        $settings = $this->settings([], ['content' => [
            'semantic' => ['from' => ['title'], 'model' => 'openai/text-embedding-3-small', 'apiKey' => '$TS_TEST_EMBED_KEY'],
        ] + self::WORD_PRESET]);

        $this->assertSame([], $settings->getProblems([]));
        $this->assertSame(['Collection "content": searches will always find something; set semantic.distanceThreshold.'], $settings->getWarnings());
    }

    /**
     * TN-13 (BR-9): the key blends meaning into its preset's `query_by`, so a meaning collection
     * with no preset, or one without `query_by`, is a problem; an undeclared preset is named once,
     * by its own problem.
     */
    public function testAMeaningCollectionNeedsAPresetThatSetsQueryBy(): void
    {
        $semantic = ['from' => ['title'], 'model' => 'ts/e5-small', 'distanceThreshold' => null];
        $sentence = 'Collection "content" searches by meaning, so its "search.preset" must set "query_by"';

        $this->assertProblem($sentence, $this->settings([], ['content' => ['semantic' => $semantic]]));
        $this->assertProblem($sentence, $this->settings([], ['content' => [
            'semantic' => $semantic,
            'presets' => ['default' => ['per_page' => 20, 'query_by' => ' , ']],
            'search' => ['preset' => 'default'],
        ]]));

        $undeclared = $this->settings([], ['content' => ['semantic' => $semantic, 'search' => ['preset' => 'missing']]]);
        $this->assertProblem('uses the preset "missing", which it does not declare', $undeclared);
        $this->assertStringNotContainsString($sentence, implode("\n", $undeclared->getProblems([])));

        $this->assertSame([], $this->settings([], ['content' => ['semantic' => $semantic] + self::WORD_PRESET])->getProblems([]));
        $this->assertSame([], $this->settings([], ['content' => []])->getProblems([]), 'a word-only collection needs no preset');
    }

    // Helpers ---------------------------------------------------------------------------------

    /**
     * @param array<string, mixed> $attributes
     * @param array<string, mixed>|null $collections
     * @param array<int|string, mixed>|null $sources
     */
    private function settings(array $attributes = [], ?array $collections = null, ?array $sources = null): Settings
    {
        return new Settings($attributes + [
            'collections' => $collections ?? ['content' => []],
            'sources' => $sources ?? [['handle' => 'news', 'collection' => 'content', 'formatter' => NewsFormatter::class]],
        ]);
    }

    private function assertProblem(string $needle, Settings $settings): void
    {
        $problems = $settings->getProblems([]);

        foreach ($problems as $problem) {
            if (str_contains($problem, $needle)) {
                $this->addToAssertionCount(1);
                return;
            }
        }

        $this->fail(sprintf("No problem contains \"%s\". Problems:\n%s", $needle, implode("\n", $problems) ?: '(none)'));
    }
}
