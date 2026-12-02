<?php

namespace webdna\typesensesync\tests\integration;

use Codeception\Attribute\Group;
use Codeception\Test\Unit;
use Craft;
use Typesense\Client as TypesenseClient;
use webdna\typesensesync\formatters\BaseFormatter;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\services\Collections;
use webdna\typesensesync\services\Search;
use webdna\typesensesync\services\Semantic;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\Support\TestCollections;
use webdna\typesensesync\TypesenseSync;

/**
 * TS-2 on a real built-in model (semantic search spec §7, task 6.1): the meaning fixture indexed
 * with `ts/all-MiniLM-L12-v2` and the plugin's tuned threshold (BR-12), searched through a key the
 * plugin signs, as a page would. Meaning finds a page none of the words name, an exact title
 * still comes first, and nonsense finds nothing until the threshold is switched off.
 *
 * The `real-model` group, run by `composer test:semantic` against the `typesense-semantic`
 * service, never by `composer check`: the first run downloads the model (about 130 MB), and the
 * server needs memory CI does not have.
 *
 * The library garden's text never says "quiet", "somewhere" or "read": Typesense prefix-matches a
 * query's last word, so "reading" would let the words find it and prove nothing about meaning.
 */
#[Group('real-model')]
class SemanticRealModelTest extends Unit
{
    private const MODEL = 'ts/all-MiniLM-L12-v2';

    /**
     * The meaning fixture: eight pages, one answer per question (§7 "Meaning fixture").
     */
    private const PAGES = [
        'garden' => ['The library garden', 'Benches under the plane trees, deep shade all afternoon, and a trolley of books by the gate: bring a novel and stay until closing.'],
        'parking' => ['Car park charges', 'Pay and display, cards accepted, free after six in the evening.'],
        'swimming' => ['Swimming lessons', 'Group lessons for beginners in the main pool on Monday and Wednesday evenings.'],
        'bins' => ['Recycling collections', 'Bins are emptied every other Tuesday; flatten boxes and rinse cans first.'],
        'tax' => ['Council tax bands', 'How bands are set, and how a household pays monthly or yearly.'],
        'skate' => ['The skate park', 'Ramps, rails and a bowl, floodlit until nine, helmets advised.'],
        'weddings' => ['Wedding ceremonies', 'The old town hall can be hired for ceremonies of up to eighty guests.'],
        'noise' => ['Noise complaints', 'Report loud music or barking dogs online, day or night.'],
    ];

    private TypesenseSync $plugin;

    private TypesenseClient $admin;

    private string $prefix;

    private string $searchKey = '';

    private ?int $searchKeyId = null;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->prefix = 'rm' . bin2hex(random_bytes(4)) . '_';
        Craft::$app->getCache()->flush();

        $this->admin = $this->plugin->client->createClient($this->settings(), 0);
        $key = $this->admin->keys->create(['description' => $this->prefix . 'search', 'actions' => ['documents:search'], 'collections' => ['*']]);
        $this->searchKey = (string)$key['value'];
        $this->searchKeyId = (int)$key['id'];
    }

    protected function _after(): void
    {
        TestCollections::deleteAll($this->admin, $this->prefix);

        if ($this->searchKeyId !== null) {
            $this->admin->keys[$this->searchKeyId]->delete();
        }

        Search::forgetLiveMeaning();
        $this->plugin->targets->setSettings(null);
        $this->plugin->client->setClient(null);
    }

    public function testMeaningFindsWhatTheWordsCannotAndTheThresholdStopsNonsense(): void
    {
        // Step 1: built with the plugin's own threshold, not one the config declares (BR-12).
        $this->assertArrayHasKey(self::MODEL, Semantic::THRESHOLDS);
        $this->useSettings($this->settings());
        $this->assertSame(Semantic::THRESHOLDS[self::MODEL], $this->plugin->targets->getSettings()->getCollectionConfig('pages')?->semantic?->getDistanceThreshold());

        $applied = $this->plugin->collections->apply('pages');
        $this->assertSame(Collections::ACTION_CREATE, $applied['action'], $applied['message']);
        $this->plugin->presets->apply('pages');
        $this->plugin->sync->import('pages', array_map(
            fn(string $id) => $this->document($id, ...self::PAGES[$id]),
            array_keys(self::PAGES),
        ));

        // Step 2: none of the words are in the page; its meaning is.
        $hits = $this->search('somewhere quiet to read')['hits'];
        $garden = array_values(array_filter($hits, static fn(array $hit) => $hit['document']['id'] === 'garden'))[0] ?? null;
        $this->assertNotNull($garden, 'the library garden is among the hits: ' . $this->titles($hits));
        $this->assertSame(0, (int)($garden['text_match'] ?? 0), 'found by meaning, not by a word');
        $this->assertArrayHasKey('vector_distance', $garden);

        // Step 3: an exact title still comes first.
        $this->assertSame('garden', $this->search('The library garden')['hits'][0]['document']['id'] ?? null);

        // Step 4: nonsense finds nothing.
        $this->assertSame(0, $this->search('asdf qwerty')['found'], 'the threshold drops every meaning-only match');

        // Step 5: without the threshold, the same nonsense finds pages, so step 4 was the threshold.
        $this->useSettings($this->settings(['distanceThreshold' => null]));
        $this->assertNull($this->plugin->targets->getSettings()->getCollectionConfig('pages')?->semantic?->getDistanceThreshold());
        $this->assertGreaterThan(0, $this->search('asdf qwerty')['found']);
    }

    /**
     * Search through a key the plugin signs, sending only `q`, as a page's script would.
     *
     * @return array<string, mixed>
     */
    private function search(string $q): array
    {
        $key = (string)$this->plugin->search->scopedKey('pages');
        $client = $this->plugin->client->createClient($this->settings(), 0, $key);

        return $client->collections[$this->prefix . 'pages']->documents->search(['q' => $q]);
    }

    /**
     * @param array<int, array<string, mixed>> $hits
     */
    private function titles(array $hits): string
    {
        return implode(', ', array_map(static fn(array $hit) => sprintf('%s (%s)', $hit['document']['title'], $hit['vector_distance'] ?? '-'), $hits)) ?: 'none';
    }

    /**
     * @return array<string, mixed>
     */
    private function document(string $id, string $title, string $text): array
    {
        return ['id' => $id, 'title' => $title, 'type' => 'Page', 'priority' => 1, 'postDate' => time() - 3600, 'expiryDate' => BaseFormatter::FAR_FUTURE, 'keywords' => $text];
    }

    /**
     * @param array<string, mixed> $semantic Overrides for the meaning declaration.
     */
    private function settings(array $semantic = []): Settings
    {
        return new Settings([
            'host' => (string)getenv('TYPESENSE_TEST_SEMANTIC_HOST'),
            'port' => (string)getenv('TYPESENSE_TEST_PORT'),
            'protocol' => (string)getenv('TYPESENSE_TEST_PROTOCOL'),
            'apiKey' => (string)getenv('TYPESENSE_TEST_API_KEY'),
            'searchApiKey' => $this->searchKey,
            // The first create downloads the model.
            'timeout' => 300,
            'collectionPrefix' => $this->prefix,
            'collections' => ['pages' => [
                'presets' => ['default' => ['query_by' => 'title,keywords']],
                'search' => ['preset' => 'default'],
                'semantic' => $semantic + ['from' => ['title', 'keywords'], 'model' => self::MODEL],
            ]],
            'sources' => [['handle' => 'pages', 'collection' => 'pages', 'formatter' => DocumentFormatter::class]],
        ]);
    }

    private function useSettings(Settings $settings): void
    {
        $this->plugin->targets->setSettings($settings);
        $this->plugin->client->setClient($this->plugin->client->createClient($settings, 0));
        Search::forgetLiveMeaning();
    }
}
