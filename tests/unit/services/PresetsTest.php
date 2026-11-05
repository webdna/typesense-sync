<?php

namespace webdna\typesensesync\tests\unit\services;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\Response;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\services\Client;
use webdna\typesensesync\services\Presets;
use webdna\typesensesync\tests\fixtures\formatters\DocumentFormatter;
use webdna\typesensesync\tests\fixtures\MockedClient;
use webdna\typesensesync\TypesenseSync;

/**
 * Presets with the server's answers scripted: how a live preset is compared (BR-8), which names
 * under a collection are its unmanaged ones, and that a refused preset is never sent (BR-9).
 */
class PresetsTest extends Unit
{
    private TypesenseSync $plugin;

    private Client $originalClient;

    private MockedClient $http;

    protected function _before(): void
    {
        $this->plugin = TypesenseSync::getInstance();
        $this->originalClient = $this->plugin->client;
    }

    protected function _after(): void
    {
        $this->plugin->targets->setSettings(null);
        $this->plugin->set('client', $this->originalClient);
    }

    public function testALivePresetMatchesInAnyOrderAndAsTextButNotWithAParameterMoreOrLess(): void
    {
        // 30.0 keeps a value as sent and sorts the keys on read (probed 5 Nov 2026).
        $wanted = ['query_by' => 'title', 'per_page' => 5, 'prefix' => true];

        $this->assertTrue(Presets::matches(['per_page' => 5, 'prefix' => true, 'query_by' => 'title'], $wanted));
        $this->assertTrue(Presets::matches(['per_page' => '5', 'prefix' => 'true', 'query_by' => 'title'], $wanted));
        $this->assertFalse(Presets::matches(['per_page' => 6, 'prefix' => true, 'query_by' => 'title'], $wanted));
        $this->assertFalse(Presets::matches(['per_page' => 5, 'prefix' => false, 'query_by' => 'title'], $wanted));
        $this->assertFalse(Presets::matches(['per_page' => 5, 'query_by' => 'title'], $wanted));
        $this->assertFalse(Presets::matches(['per_page' => 5, 'prefix' => true, 'query_by' => 'title', 'sort_by' => 'x'], $wanted));
        $this->assertFalse(Presets::matches(null, $wanted));
        $this->assertFalse(Presets::matches(['per_page' => [5], 'prefix' => true, 'query_by' => 'title'], $wanted));
    }

    public function testStateReadsEachDeclaredPresetAndListsOnlyThisCollectionsUnmanagedOnes(): void
    {
        $this->useSettings([
            'content' => ['presets' => [
                'same' => ['per_page' => 5],
                'changed' => ['per_page' => 5],
                'absent' => ['per_page' => 5],
                'bad' => ['q' => 'x'],
            ]],
            'content_pages' => ['presets' => ['own' => ['per_page' => 1]]],
        ]);
        $this->respond(['presets' => [
            ['name' => 't_content_same', 'value' => ['per_page' => 5]],
            ['name' => 't_content_changed', 'value' => ['per_page' => 9]],
            ['name' => 't_content_bad', 'value' => ['q' => 'x']],
            ['name' => 't_content_old', 'value' => ['per_page' => 1]],
            ['name' => 't_content_pages_own', 'value' => ['per_page' => 1]],
            ['name' => 't_content_pages_byhand', 'value' => ['per_page' => 1]],
            ['name' => 't_contents_x', 'value' => ['per_page' => 1]],
            ['name' => 'other', 'value' => ['per_page' => 1]],
        ]]);

        $state = $this->plugin->presets->state('content');

        $this->assertSame([
            'same' => Presets::STATE_IN_STEP,
            'changed' => Presets::STATE_DIFFERS,
            'absent' => Presets::STATE_MISSING,
            'bad' => Presets::STATE_REFUSED,
        ], array_map(fn(array $row) => $row['state'], $state['presets']));
        $this->assertSame('t_content_absent', $state['presets']['absent']['name']);
        $this->assertNotSame([], $state['presets']['bad']['problems']);
        $this->assertSame(['t_content_old'], $state['unmanaged'], 'the longer collection\'s presets are its own');
    }

    public function testApplyPushesOnlyWhatDiffersOrIsMissingAndNeverARefusedPreset(): void
    {
        $this->useSettings(['content' => ['presets' => [
            'same' => ['per_page' => 5],
            'changed' => ['per_page' => 5],
            'absent' => ['per_page' => 5],
            'bad' => ['filter_by' => 'id:*'],
        ]]]);
        $this->respond(['presets' => [
            ['name' => 't_content_same', 'value' => ['per_page' => 5]],
            ['name' => 't_content_changed', 'value' => ['per_page' => 9]],
        ]]);
        $this->respond(['name' => 't_content_changed', 'value' => ['per_page' => 5]]);
        $this->respond(['name' => 't_content_absent', 'value' => ['per_page' => 5]]);

        $results = $this->plugin->presets->apply('content');

        $this->assertSame([
            'same' => Presets::ACTION_NONE,
            'changed' => Presets::ACTION_REPLACE,
            'absent' => Presets::ACTION_CREATE,
            'bad' => Presets::ACTION_REFUSED,
        ], array_column($results, 'action', 'handle'));
        $this->assertSame([
            'GET /presets [admin-key]',
            'PUT /presets/t_content_changed [admin-key]',
            'PUT /presets/t_content_absent [admin-key]',
        ], $this->http->requests());
        $this->assertSame('{"value":{"per_page":5}}', (string)$this->http->history[1]['request']->getBody());
    }

    public function testACollectionDeclaringNoPresetsAsksNothing(): void
    {
        $this->useSettings(['content' => []]);

        $this->assertSame([], $this->plugin->presets->apply('content'));
        $this->assertSame([], $this->http->requests());
    }

    /**
     * @param array<string, mixed> $body
     */
    private function respond(array $body): void
    {
        $this->http->handler->append(new Response(200, ['Content-Type' => 'application/json'], (string)json_encode($body)));
    }

    /**
     * @param array<string, array<string, mixed>> $collections
     */
    private function useSettings(array $collections): void
    {
        $settings = new Settings([
            'host' => 'typesense.test',
            'port' => '8108',
            'protocol' => 'http',
            'apiKey' => 'admin-key',
            'searchApiKey' => 'search-key',
            'collectionPrefix' => 't_',
            'collections' => $collections,
            'sources' => [['handle' => 'news', 'collection' => 'content', 'formatter' => DocumentFormatter::class]],
        ]);
        $this->plugin->targets->setSettings($settings);
        $this->http = new MockedClient();
        $this->http->setClient($this->http->createClient($settings, 0));
        $this->plugin->set('client', $this->http);
    }
}
