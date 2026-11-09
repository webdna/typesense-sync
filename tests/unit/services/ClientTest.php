<?php

namespace webdna\typesensesync\tests\unit\services;

use Codeception\Test\Unit;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\services\Client;
use webdna\typesensesync\tests\fixtures\MockedClient;
use webdna\typesensesync\TypesenseSync;

/**
 * The client service with HTTP mocked: bounded timeouts, the version gate (BR-24), the
 * search-only key check (BR-19), and failures reported rather than thrown (BR-10).
 */
class ClientTest extends Unit
{
    private const ADMIN_KEY = 'admin-key-1234';
    private const SEARCH_KEY = 'srch-key-5678';

    // Version gate ----------------------------------------------------------------------------

    /**
     * @return array<string, array{string, bool}>
     */
    public static function versions(): array
    {
        return [
            'minimum' => ['30.0', true],
            'patch' => ['30.2', true],
            'next major' => ['31.0', true],
            'v prefix' => ['v30.1', true],
            'older major' => ['29.0', false],
            'pre-27 numbering' => ['0.25.2', false],
            'nightly' => ['nightly', false],
            'unknown' => ['', false],
        ];
    }

    /**
     * @dataProvider versions
     */
    public function testVersionGate(string $version, bool $supported): void
    {
        $problem = Client::versionProblem($version);

        if ($supported) {
            $this->assertNull($problem);
        } else {
            $this->assertNotNull($problem);
            $this->assertStringContainsString('30.0 or later', $problem);
            if ($version !== '') {
                $this->assertStringContainsString($version, $problem, 'The refusal names the version found');
            }
        }
    }

    // The client ------------------------------------------------------------------------------

    public function testClientIsBoundedByTheConfiguredTimeouts(): void
    {
        $service = new MockedClient();
        $service->createClient($this->settings(['connectTimeout' => 3, 'timeout' => 7]));

        $this->assertSame([['connect_timeout' => 3, 'timeout' => 7]], $service->guzzleConfigs);
    }

    /**
     * Semantic search BR-13: the import client waits 120 s (or the settings' timeout, if longer),
     * never retries a failed request, and is forgotten with the main client.
     */
    public function testTheImportClientWaitsLongerAndDoesNotRetry(): void
    {
        $plugin = TypesenseSync::getInstance();
        $plugin->targets->setSettings($this->settings(['connectTimeout' => 3, 'timeout' => 7, 'numRetries' => 3]));

        try {
            $service = new MockedClient();
            $import = $service->getImportClient();

            $this->assertNotNull($import);
            $this->assertSame([['connect_timeout' => 3, 'timeout' => 120]], $service->guzzleConfigs);
            $this->assertSame($import, $service->getImportClient(), 'memoised');

            $service->handler->append(new ConnectException('Operation timed out', new Request('POST', '/')), $this->json(['ok' => true]));

            try {
                $import->collections['c']->documents->import([['id' => 'a']]);
                $this->fail('A timed-out import is not retried into success.');
            } catch (ConnectException) {
                $this->assertCount(1, $service->history, 'one attempt, despite numRetries 3');
            }

            $service->setClient(null);
            $service->getImportClient();
            $this->assertCount(2, $service->guzzleConfigs, 'forgotten with the main client');

            $plugin->targets->setSettings($this->settings(['timeout' => 300]));
            $service->setClient(null);
            $service->getImportClient();
            $this->assertSame(300, $service->guzzleConfigs[2]['timeout'], 'a longer request timeout is kept');
        } finally {
            $plugin->targets->setSettings(null);
        }
    }

    public function testNoClientWithoutAServerAndKey(): void
    {
        $service = new MockedClient();
        $service->setClient(null);

        $this->assertNull($service->getClient(), 'The test site has no connection configured');
        $this->assertSame([], $service->guzzleConfigs);
    }

    // Connection test -------------------------------------------------------------------------

    public function testUnconfiguredSettingsAreRefusedWithoutARequest(): void
    {
        $service = new MockedClient();
        $result = $service->testConnection(new Settings());

        $this->assertFalse($result['ok']);
        $this->assertSame(['Enter a host and an admin API key.'], $result['problems']);
        $this->assertSame([], $service->history);
    }

    public function testAZeroTimeoutIsRefusedNotTried(): void
    {
        $service = new MockedClient();
        $result = $service->testConnection($this->settings(['timeout' => 0]));

        $this->assertFalse($result['ok']);
        $this->assertCount(1, $result['problems']);
        $this->assertStringContainsString('Request timeout', $result['problems'][0]);
        $this->assertSame([], $service->history);
    }

    public function testConnectedReportsTheVersion(): void
    {
        $service = new MockedClient([$this->json(['version' => '30.2'])]);
        $result = $service->testConnection($this->settings());

        $this->assertSame(['ok' => true, 'version' => '30.2', 'problems' => []], $result);
        $this->assertSame(['GET /debug [' . self::ADMIN_KEY . ']'], $service->requests());
    }

    public function testAWrongAdminKeyNamesAuthentication(): void
    {
        $service = new MockedClient([$this->json(['message' => 'Forbidden'], 401)]);
        $result = $service->testConnection($this->settings());

        $this->assertFalse($result['ok']);
        $this->assertNull($result['version']);
        $this->assertSame(['Authentication failed: the server refused the admin API key.'], $result['problems']);
    }

    /**
     * TN-5: whatever the server answers is scrubbed of every provider key before it is shown.
     */
    public function testAnErrorEchoingAProviderKeyIsScrubbed(): void
    {
        $_SERVER['TS_CLIENT_EMBED_KEY'] = 'sk-client-secret-4321';

        try {
            $service = new MockedClient([$this->json(['message' => 'Bad key sk-client-secret-4321'], 400)]);
            $result = $service->testConnection($this->settings(['collections' => ['content' => ['semantic' => [
                'from' => ['title'], 'model' => 'openai/text-embedding-3-small', 'apiKey' => '$TS_CLIENT_EMBED_KEY',
            ]]]]));
        } finally {
            unset($_SERVER['TS_CLIENT_EMBED_KEY']);
        }

        $this->assertSame(['The server answered with an error: Bad key ••••4321'], $result['problems']);
    }

    public function testAnOldServerIsRefusedWithItsVersion(): void
    {
        $service = new MockedClient([$this->json(['version' => '29.1'])]);
        $result = $service->testConnection($this->settings());

        $this->assertFalse($result['ok']);
        $this->assertSame('29.1', $result['version']);
        $this->assertSame(['Typesense 29.1 found; version 30.0 or later is required.'], $result['problems']);
    }

    public function testAnUnreachableServerIsAProblemNotAnException(): void
    {
        $service = new MockedClient([
            new ConnectException('Connection refused', new Request('GET', 'http://ts.test:8108/debug')),
        ]);
        $result = $service->testConnection($this->settings());

        $this->assertFalse($result['ok']);
        $this->assertCount(1, $result['problems']);
        $this->assertStringStartsWith('Could not reach http://ts.test:8108: ', $result['problems'][0]);
        $this->assertCount(1, $service->history, 'The test makes one attempt, never the configured retries');
    }

    // Before a CP action (BR-24) ---------------------------------------------------------------

    public function testServerProblemIsNullForAReachableCurrentServer(): void
    {
        $service = $this->withSavedSettings(new MockedClient([$this->json(['version' => '30.2'])]), $this->settings());

        $this->assertNull($service->serverProblem());
        $this->assertSame(['GET /debug [' . self::ADMIN_KEY . ']'], $service->requests(), 'one request, and no search-key probe');
    }

    public function testServerProblemNamesAnOldVersionAnUnreachableServerAndNoSettings(): void
    {
        $old = $this->withSavedSettings(new MockedClient([$this->json(['version' => '29.1'])]), $this->settings());
        $this->assertSame('Typesense 29.1 found; version 30.0 or later is required.', $old->serverProblem());

        $down = $this->withSavedSettings(new MockedClient([
            new ConnectException('Connection refused', new Request('GET', 'http://ts.test:8108/debug')),
        ]), $this->settings());
        $this->assertStringStartsWith('Could not reach http://ts.test:8108: ', (string)$down->serverProblem());
        $this->assertCount(1, $down->history, 'one attempt');

        $none = $this->withSavedSettings(new MockedClient(), new Settings());
        $this->assertStringContainsString('not connected', (string)$none->serverProblem());
        $this->assertSame([], $none->history);
    }

    // Search-only key (BR-19) -----------------------------------------------------------------

    public function testTheAdminKeyInTheSearchFieldIsRefusedWithoutAProbe(): void
    {
        $service = new MockedClient([$this->json(['version' => '30.2'])]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::ADMIN_KEY]));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('allows more than search', $result['problems'][0]);
        $this->assertCount(1, $service->history);
    }

    public function testASearchKeyThatCanListCollectionsIsRefused(): void
    {
        // The server's bootstrap key is not in /keys, so only the probe can catch it.
        $service = new MockedClient([$this->json(['version' => '30.2']), $this->json([])]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('allows more than search', $result['problems'][0]);
        $this->assertSame('GET /collections [' . self::SEARCH_KEY . ']', $service->requests()[1]);
    }

    public function testASearchOnlyKeyPasses(): void
    {
        $service = $this->withKeys([
            ['value_prefix' => 'srch', 'actions' => ['documents:search'], 'collections' => ['*']],
            ['value_prefix' => 'othr', 'actions' => ['*'], 'collections' => ['*']],
        ]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertSame(['ok' => true, 'version' => '30.2', 'problems' => []], $result);
        $this->assertSame([
            'GET /debug [' . self::ADMIN_KEY . ']',
            'GET /collections [' . self::SEARCH_KEY . ']',
            'GET /keys [' . self::ADMIN_KEY . ']',
        ], $service->requests());
    }

    public function testASearchKeyWithAnyOtherActionIsRefused(): void
    {
        $service = $this->withKeys([
            ['value_prefix' => 'srch', 'actions' => ['documents:search', 'documents:get']],
        ]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('allows more than search', $result['problems'][0]);
    }

    public function testAnotherKeySharingThePrefixIsToldApartByAProbe(): void
    {
        // Seen in a real site: a search-only key and an events key both starting `harb`. The
        // search key is refused the events key's action, so it is not that key.
        $service = $this->withKeys([
            ['value_prefix' => 'srch', 'actions' => ['documents:search'], 'collections' => ['*']],
            ['value_prefix' => 'srch', 'actions' => ['analytics/events:create'], 'collections' => ['*']],
        ], [$this->forbidden()]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertSame(['ok' => true, 'version' => '30.2', 'problems' => []], $result);
        $this->assertSame('POST /analytics/events [' . self::SEARCH_KEY . ']', $service->requests()[3]);
    }

    public function testASharedPrefixIsRefusedWhenTheSearchKeyHoldsTheBroaderAction(): void
    {
        // Allowed through authentication: the server answers 404 for the missing document.
        $service = $this->withKeys([
            ['value_prefix' => 'srch', 'actions' => ['documents:search'], 'collections' => ['*']],
            ['value_prefix' => 'srch', 'actions' => ['documents:*'], 'collections' => ['*']],
        ], [$this->json(['message' => 'Not found.'], 404)]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('allows more than search', $result['problems'][0]);
        $this->assertStringStartsWith('GET /collections/', $service->requests()[3]);
    }

    public function testASharedPrefixWithAnUnprobeableKeyIsRefused(): void
    {
        $service = $this->withKeys([
            ['value_prefix' => 'srch', 'actions' => ['documents:search'], 'collections' => ['*']],
            ['value_prefix' => 'srch', 'actions' => ['stopwords:upsert'], 'collections' => ['*']],
        ]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('cannot be told apart', $result['problems'][0]);
        $this->assertCount(3, $service->requests(), 'Nothing is probed that the plugin cannot read safely');
    }

    public function testASoleKeyWithThePrefixIsDecisiveWithoutAProbe(): void
    {
        $service = $this->withKeys([['value_prefix' => 'srch', 'actions' => ['documents:*'], 'collections' => ['*']]]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertStringContainsString('allows more than search', $result['problems'][0]);
        $this->assertCount(3, $service->requests());
    }

    public function testASearchKeyThatIsNoneOfTheBroadKeysSharingItsPrefixIsNotOnTheServer(): void
    {
        $service = $this->withKeys([
            ['value_prefix' => 'srch', 'actions' => ['keys:*'], 'collections' => ['*']],
            ['value_prefix' => 'srch', 'actions' => ['aliases:list'], 'collections' => ['*']],
        ], [$this->forbidden(), $this->forbidden()]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertSame(['The search-only API key is not a key on this server.'], $result['problems']);
    }

    public function testASearchKeyTheServerDoesNotHoldIsRefused(): void
    {
        $service = $this->withKeys([['value_prefix' => 'othr', 'actions' => ['documents:search']]]);
        $result = $service->testConnection($this->settings(['searchApiKey' => self::SEARCH_KEY]));

        $this->assertSame(['The search-only API key is not a key on this server.'], $result['problems']);
    }

    // Form values -----------------------------------------------------------------------------

    public function testFormValuesApplyToACopy(): void
    {
        $saved = $this->settings();
        $tested = $saved->withConnection([
            'host' => ' other.test ',
            'apiKey' => '',
            'timeout' => '9',
            'connectTimeout' => 'soon',
            'batchSize' => '1',
            'collections' => ['x' => []],
        ]);

        $this->assertNotSame($saved, $tested);
        $this->assertSame('ts.test', $saved->host);
        $this->assertSame('other.test', $tested->host);
        $this->assertSame(self::ADMIN_KEY, $tested->apiKey, 'A blank admin key keeps the saved one');
        $this->assertSame(9, $tested->timeout);
        $this->assertSame(0, $tested->connectTimeout, 'Not a number: left for validation to refuse');
        $this->assertSame(100, $tested->batchSize, 'Not a connection setting');
        $this->assertSame([], $tested->collections);
    }

    public function testAConfigFileValueWinsOverTheForm(): void
    {
        $tested = $this->settings()->withConnection(['host' => 'form.test', 'port' => '9000'], ['host']);

        $this->assertSame('ts.test', $tested->host);
        $this->assertSame('9000', $tested->port);
    }

    // Helpers ---------------------------------------------------------------------------------

    protected function _after(): void
    {
        TypesenseSync::getInstance()->targets->setSettings(null);
    }

    private function withSavedSettings(MockedClient $service, Settings $settings): MockedClient
    {
        TypesenseSync::getInstance()->targets->setSettings($settings);

        return $service;
    }

    /**
     * @param list<array<string, mixed>> $keys
     * @param list<Response> $probes answers to the probes that follow the key listing
     */
    private function withKeys(array $keys, array $probes = []): MockedClient
    {
        return new MockedClient([
            $this->json(['version' => '30.2']),
            $this->forbidden(),
            $this->json(['keys' => $keys]),
            ...$probes,
        ]);
    }

    private function forbidden(): Response
    {
        return $this->json(['message' => 'Forbidden - a valid `x-typesense-api-key` header must be sent.'], 401);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function settings(array $values = []): Settings
    {
        return new Settings($values + [
            'host' => 'ts.test',
            'port' => '8108',
            'protocol' => 'http',
            'apiKey' => self::ADMIN_KEY,
        ]);
    }

    /**
     * @param array<mixed> $body
     */
    private function json(array $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], (string)json_encode($body));
    }
}
