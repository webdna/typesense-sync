<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Test\Unit;
use Craft;
use Typesense\Client as TypesenseClient;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\helpers\Secrets;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\services\Collections;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\fixtures\formatters\NewsFormatter;
use webdna\typesensesync\tests\fixtures\formatters\ReferencingFormatter;
use webdna\typesensesync\tests\fixtures\formatters\WiderFormatter;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;
use yii\log\Logger;

/**
 * Apply against the real server (BR-3, BR-16): what it creates, that what it created then reads
 * back as up to date — which is what calibrates normalise() against Typesense's own defaults —
 * and a formatter change showing as a difference and altering in place (TS-4 step 1).
 *
 * Nothing here needs a section to exist: the schema comes from the declaration alone.
 */
class CollectionsTest extends Unit
{
    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->prefix = 'it' . bin2hex(random_bytes(4)) . '_';
        $this->useSettings($this->settings());
        $this->admin = $this->plugin->client->createClient($this->settings(), 0);
    }

    protected function _after(): void
    {
        TestCollections::deleteAll($this->admin, $this->prefix);
        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
    }

    public function testApplyCreatesTheFirstVersionBehindTheAliasThenHasNothingToDo(): void
    {
        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_CREATE, $result['action'], $result['message']);
        $this->assertSame($this->prefix . 'content_1', $result['collection']);
        $alias = $this->admin->aliases[$this->prefix . 'content']->retrieve();
        $this->assertSame($this->prefix . 'content_1', $alias['collection_name']);

        $again = $this->collections()->apply('content');
        $this->assertSame(Collections::ACTION_NONE, $again['action'], 'no phantom difference: ' . json_encode($this->collections()->diff('content')));
        $this->assertTrue($this->collections()->diff('content')['upToDate']);
    }

    public function testASortingFieldAndNestingOffReadBackAsDeclared(): void
    {
        $this->useSettings($this->settings(['defaultSortingField' => 'priority', 'enableNestedFields' => false]));

        $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_NONE, $this->collections()->apply('content')['action']);
    }

    public function testAReferenceFieldReadsBackUpToDate(): void
    {
        $this->useSettings($this->settings(sources: [
            ['handle' => 'news', 'collection' => 'content', 'formatter' => ReferencingFormatter::class],
            ['handle' => 'staff', 'collection' => 'people', 'formatter' => NewsFormatter::class],
        ], collections: ['people' => []]));

        $this->assertSame(Collections::ACTION_CREATE, $this->collections()->apply('people')['action']);
        $this->assertSame(Collections::ACTION_CREATE, $this->collections()->apply('content')['action']);

        $diff = $this->collections()->diff('content');
        $this->assertTrue($diff['upToDate'], json_encode($diff) ?: '');
    }

    public function testAFormatterGainingAFieldShowsAsADifferenceAndIsAlteredInPlace(): void
    {
        $this->collections()->apply('content');
        $this->plugin->sync->import('content', [['id' => '1', 'title' => 'Kept', 'type' => 'Doc', 'priority' => 1, 'postDate' => 0, 'expiryDate' => 0]]);

        // The developer adds a field to the formatter (TS-4 step 1).
        $this->useSettings($this->settings(sources: [$this->source(WiderFormatter::class)]));
        $diff = $this->collections()->diff('content');

        $this->assertFalse($diff['upToDate']);
        $this->assertSame(['subtitle'], $diff['added']);
        $this->assertSame(1, $diff['documents']);

        $dry = $this->collections()->apply('content', true);
        $this->assertSame(Collections::ACTION_ALTER, $dry['action']);
        $this->assertFalse($this->collections()->diff('content')['upToDate'], 'a dry run changed nothing');

        $result = $this->collections()->apply('content');
        $this->assertSame(Collections::ACTION_ALTER, $result['action']);
        $this->assertTrue($result['reindex'], 'BR-16: says a reindex is needed');
        $this->assertSame($this->prefix . 'content_1', $result['collection'], 'altered in place, same version');
        $this->assertTrue($this->collections()->diff('content')['upToDate']);
        $this->assertSame('Kept', $this->admin->collections[$this->prefix . 'content']->documents['1']->retrieve()['title']);
    }

    public function testAChangedSortingFieldIsRefusedAndLeftAlone(): void
    {
        $this->collections()->apply('content');

        $this->useSettings($this->settings(['defaultSortingField' => 'priority']));
        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_NEEDS_RECREATE, $result['action']);
        $this->assertSame('', $this->admin->collections[$this->prefix . 'content_1']->retrieve()['default_sorting_field']);
    }

    /**
     * Semantic regression row 1: a meaning field the server built (key masked, num_dim and the
     * rest filled in) reads back as up to date, through the stub embedder.
     */
    public function testAMeaningFieldReadsBackUpToDate(): void
    {
        $this->useSettings($this->settings(['semantic' => [
            'from' => ['title'],
            'model' => 'openai/stub-model',
            'apiKey' => '$TYPESENSE_TEST_EMBED_KEY',
            'url' => '$TYPESENSE_TEST_EMBEDDER_URL',
            'queryPrefix' => '',
        ]], [$this->source(NewsFormatter::class)]));

        $result = $this->collections()->apply('content');
        $this->assertSame(Collections::ACTION_CREATE, $result['action'], $result['message']);

        $live = $this->admin->collections[$this->prefix . 'content_1']->retrieve();
        $embedding = array_column($live['fields'], null, 'name')['embedding'];
        $this->assertArrayHasKey('num_dim', $embedding, 'the server filled it in');
        $this->assertNotSame(getenv('TYPESENSE_TEST_EMBED_KEY'), $embedding['embed']['model_config']['api_key'], 'read back masked');

        $diff = $this->collections()->diff('content');
        $this->assertTrue($diff['upToDate'], 'no phantom difference: ' . json_encode($diff));
        $this->assertSame(Collections::ACTION_NONE, $this->collections()->apply('content')['action']);
    }

    /**
     * BR-4, TN-5 on the real server: a refused key comes back from 30.0 quoting the provider's
     * answer (the stub echoes the key, as OpenAI does); the exception, its chain and the log carry
     * it masked, and nothing is left behind.
     */
    public function testARefusedProviderKeyIsScrubbedFromTheRefusal(): void
    {
        $wrong = 'sk-wrong-integration-key-' . bin2hex(random_bytes(4));
        $_SERVER['TS_IT_WRONG_EMBED_KEY'] = $wrong;
        $this->useSettings($this->settings(['semantic' => [
            'from' => ['title'], 'model' => 'openai/stub-model', 'apiKey' => '$TS_IT_WRONG_EMBED_KEY', 'url' => '$TYPESENSE_TEST_EMBEDDER_URL',
        ]], [$this->source(NewsFormatter::class)]));

        $logger = Craft::getLogger();
        $capture = new Logger(['flushInterval' => 0]);
        Craft::setLogger($capture);

        try {
            $this->collections()->apply('content');
            $this->fail('A refused key fails the create.');
        } catch (SyncException $e) {
            $chain = '';

            for ($link = $e; $link !== null; $link = $link->getPrevious()) {
                $chain .= $link->getMessage() . "\n";
            }
        } finally {
            Craft::setLogger($logger);
            unset($_SERVER['TS_IT_WRONG_EMBED_KEY']);
        }

        $logged = implode("\n", array_map(static fn(array $m) => (string)$m[0], $capture->messages));
        $this->assertStringContainsString(Secrets::mask($wrong), $e->getMessage(), 'the refusal quoted the key: ' . $e->getMessage());
        $this->assertStringNotContainsString($wrong, $chain);
        $this->assertStringNotContainsString($wrong, $logged);
        $this->assertSame([], array_values(array_filter(
            array_column($this->admin->collections->retrieve(), 'name'),
            fn(string $name) => str_starts_with($name, $this->prefix),
        )), 'nothing was created');
    }

    /**
     * BR-6 on the real server: adding meaning to a live collection is refused for a recreate and
     * leaves the live schema alone; removing it again is an alter that drops the field.
     */
    public function testAddingMeaningNeedsARecreateAndRemovingItAlters(): void
    {
        $this->useSettings($this->settings(sources: [$this->source(NewsFormatter::class)]));
        $this->collections()->apply('content');

        $semantic = ['from' => ['title'], 'model' => 'openai/stub-model', 'apiKey' => '$TYPESENSE_TEST_EMBED_KEY', 'url' => '$TYPESENSE_TEST_EMBEDDER_URL'];
        $this->useSettings($this->settings(['semantic' => $semantic], [$this->source(NewsFormatter::class)]));
        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_NEEDS_RECREATE, $result['action']);
        $this->assertStringContainsString('meaning field added', $result['message']);
        $names = array_column($this->admin->collections[$this->prefix . 'content_1']->retrieve()['fields'], 'name');
        $this->assertNotContains('embedding', $names, 'never added by alter');

        // Built whole (as a recreate will), then switched off: an alter that drops it.
        TestCollections::deleteAll($this->admin, $this->prefix);
        $this->collections()->apply('content');
        $this->useSettings($this->settings(sources: [$this->source(NewsFormatter::class)]));
        $result = $this->collections()->apply('content');

        $this->assertSame(Collections::ACTION_ALTER, $result['action'], $result['message']);
        $names = array_column($this->admin->collections[$this->prefix . 'content_1']->retrieve()['fields'], 'name');
        $this->assertNotContains('embedding', $names);
        $this->assertTrue($this->collections()->diff('content')['upToDate']);
    }

    /**
     * @param array<string, mixed> $content
     * @param list<array<string, mixed>>|null $sources
     * @param array<string, array<string, mixed>> $collections
     */
    private function settings(array $content = [], ?array $sources = null, array $collections = []): Settings
    {
        return new Settings([
            'host' => (string)getenv('TYPESENSE_TEST_HOST'),
            'port' => (string)getenv('TYPESENSE_TEST_PORT'),
            'protocol' => (string)getenv('TYPESENSE_TEST_PROTOCOL'),
            'apiKey' => (string)getenv('TYPESENSE_TEST_API_KEY'),
            'collectionPrefix' => $this->prefix,
            'collections' => ['content' => $content] + $collections,
            'sources' => $sources ?? [$this->source(DocumentFormatter::class)],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function source(string $formatter): array
    {
        return ['handle' => 'news', 'collection' => 'content', 'formatter' => $formatter];
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($this->plugin->client->createClient($settings, 0));
    }

    private function collections(): Collections
    {
        return $this->plugin->collections;
    }
}
