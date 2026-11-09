<?php

namespace webdna\typesensesync\tests\unit\helpers;

use Codeception\Test\Unit;
use RuntimeException;
use webdna\typesensesync\helpers\Secrets;
use webdna\typesensesync\models\Settings;

/**
 * The one scrubber every schema and Typesense message passes before output (semantic search
 * spec BR-4, TN-5).
 */
class SecretsTest extends Unit
{
    private const KEY = 'sk-proj-unit-secret-abcd1234';

    protected function _after(): void
    {
        unset($_SERVER['TS_SECRETS_KEY'], $_SERVER['TS_SECRETS_KEY_2']);
    }

    public function testTheMaskIsTheAdminKeysForm(): void
    {
        $this->assertSame('••••1234', Secrets::mask(self::KEY));
        $this->assertSame('••••', Secrets::mask('abcd'), 'a key of four characters or fewer shows none of them');
        $this->assertSame('', Secrets::mask(''));
    }

    public function testTheKeysAreEveryCollectionsResolvedProviderKey(): void
    {
        $_SERVER['TS_SECRETS_KEY'] = self::KEY;
        $_SERVER['TS_SECRETS_KEY_2'] = 'second-provider-key-9999';

        $settings = $this->settings([
            'content' => ['semantic' => $this->semantic('$TS_SECRETS_KEY')],
            'products' => ['semantic' => $this->semantic('$TS_SECRETS_KEY_2')],
            'pages' => ['semantic' => ['from' => ['title'], 'model' => 'ts/all-MiniLM-L12-v2']],
            'plain' => [],
        ]);

        $this->assertSame([self::KEY, 'second-provider-key-9999'], Secrets::keys($settings), 'longest first, built-in models have none');
    }

    public function testAnUnsetVariableOrAnUnreadableConfigGivesNoKeysAndNeverThrows(): void
    {
        $this->assertSame([], Secrets::keys($this->settings(['content' => ['semantic' => $this->semantic('$TS_SECRETS_KEY')]])));
        $unreadable = new class(['host' => 'typesense.test']) extends Settings {
            public function getCollectionConfigs(): array
            {
                throw new RuntimeException('Collection "content" has no name.');
            }
        };

        $this->assertSame([], Secrets::keys($unreadable));
    }

    /**
     * TN-5: the provider's refusal as Typesense 30.0 quotes it (P1), with the whole key.
     */
    public function testARefusalThatEchoesTheKeyIsScrubbed(): void
    {
        $message = 'OpenAI API error: Incorrect API key provided: ' . self::KEY . '. You can find your API key at https://platform.openai.com/account/api-keys.';

        $scrubbed = Secrets::scrubWith($message, [self::KEY]);

        $this->assertStringNotContainsString(self::KEY, $scrubbed);
        $this->assertSame('OpenAI API error: Incorrect API key provided: ••••1234. You can find your API key at https://platform.openai.com/account/api-keys.', $scrubbed);
    }

    public function testEveryFormTheKeyCanTakeInAMessageIsScrubbed(): void
    {
        $key = 'sk/with+odd"chars-5678';
        $text = implode(' | ', [
            $key,
            substr((string)json_encode($key), 1, -1),
            rawurlencode($key),
            substr($key, 0, 5) . str_repeat('*', strlen($key) - 5),
        ]);

        $this->assertSame('••••5678 | ••••5678 | ••••5678 | ••••5678', Secrets::scrubWith($text, [$key]), 'raw, JSON-escaped, URL-encoded and the server\'s masked read-back');
    }

    public function testAnEmbeddingErrorLineIsScrubbed(): void
    {
        $error = (string)json_encode([
            'embedding_error' => ['error' => 'OpenAI API error: Incorrect API key provided: ' . self::KEY, 'request' => ['url' => 'http://embedder:8000/v1/embeddings', 'body' => ['input' => ['Hello']]]],
        ]);

        $this->assertStringNotContainsString(self::KEY, Secrets::scrubWith($error, [self::KEY]));
        $this->assertStringContainsString('••••1234', Secrets::scrubWith($error, [self::KEY]));
    }

    public function testAKeyInsideAnotherIsReplacedWhole(): void
    {
        $this->assertSame('••••9999 and ••••-key', Secrets::scrubWith('stub-key-9999 and stub-key', ['stub-key', 'stub-key-9999']));
    }

    public function testArraysAreScrubbedThroughoutKeysAndValues(): void
    {
        $schema = ['fields' => [['name' => 'embedding', 'embed' => ['model_config' => ['api_key' => self::KEY, 'num_dim' => 384]]]], self::KEY => true];

        $this->assertSame(
            ['fields' => [['name' => 'embedding', 'embed' => ['model_config' => ['api_key' => '••••1234', 'num_dim' => 384]]]], '••••1234' => true],
            Secrets::scrubArrayWith($schema, [self::KEY]),
        );
    }

    public function testNoKeysLeavesTheTextAlone(): void
    {
        $this->assertSame('Could not create "x": Bad request.', Secrets::scrubWith('Could not create "x": Bad request.', []));
    }

    public function testACauseHoldingTheKeyIsDroppedOtherwiseKept(): void
    {
        $clean = new RuntimeException('Not found.');
        $deep = new RuntimeException('outer', 0, new RuntimeException('inner ' . self::KEY));

        $this->assertSame($clean, Secrets::causeWith($clean, [self::KEY]));
        $this->assertNull(Secrets::causeWith(new RuntimeException('Incorrect API key provided: ' . self::KEY), [self::KEY]));
        $this->assertNull(Secrets::causeWith($deep, [self::KEY]), 'a queue job logs the whole chain');
    }

    /**
     * @return array<string, mixed>
     */
    private function semantic(string $apiKey): array
    {
        return ['from' => ['title'], 'model' => 'openai/text-embedding-3-small', 'apiKey' => $apiKey, 'url' => 'http://embedder:8000'];
    }

    /**
     * @param array<string, array<string, mixed>> $collections
     */
    private function settings(array $collections): Settings
    {
        return new Settings(['host' => 'typesense.test', 'apiKey' => 'admin-key', 'collections' => $collections]);
    }
}
