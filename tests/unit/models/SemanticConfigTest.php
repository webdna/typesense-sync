<?php

namespace webdna\typesensesync\tests\unit\models;

use Codeception\Test\Unit;
use webdna\typesensesync\models\SemanticConfig;
use webdna\typesensesync\services\Semantic;

/**
 * The `semantic` collection key as a model (semantic search spec §4, BR-1, BR-3, BR-12).
 */
class SemanticConfigTest extends Unit
{
    protected function _after(): void
    {
        unset($_SERVER['TS_TEST_EMBED_KEY'], $_SERVER['TS_TEST_EMBED_URL']);
    }

    public function testABuiltInDeclarationTakesTheDefaults(): void
    {
        $semantic = SemanticConfig::fromConfig(['from' => ['title', 'body'], 'model' => 'ts/all-MiniLM-L12-v2']);

        $this->assertNotNull($semantic);
        $this->assertSame(['title', 'body'], $semantic->from, 'order kept: Typesense joins them in it');
        $this->assertTrue($semantic->isBuiltIn());
        $this->assertFalse($semantic->isProvider());
        $this->assertSame(0.3, $semantic->weight);
        $this->assertSame('', $semantic->getApiKey());
        $this->assertNull($semantic->getUrl());
        $this->assertSame([], SemanticConfig::problems('content', ['from' => ['title'], 'model' => 'ts/all-MiniLM-L12-v2']));
    }

    public function testAProviderKeyAndAddressResolveFromTheEnvironmentButAreKeptAsReferences(): void
    {
        $_SERVER['TS_TEST_EMBED_KEY'] = 'sk-secret-9876';
        $_SERVER['TS_TEST_EMBED_URL'] = 'http://embedder:8000';
        $config = ['from' => ['title'], 'model' => 'openai/text-embedding-3-small', 'apiKey' => '$TS_TEST_EMBED_KEY', 'url' => '$TS_TEST_EMBED_URL', 'weight' => 0.5, 'distanceThreshold' => 0.8];
        $semantic = SemanticConfig::fromConfig($config);

        $this->assertNotNull($semantic);
        $this->assertTrue($semantic->isProvider());
        $this->assertSame('$TS_TEST_EMBED_KEY', $semantic->apiKey);
        $this->assertSame('sk-secret-9876', $semantic->getApiKey());
        $this->assertSame('http://embedder:8000', $semantic->getUrl());
        $this->assertSame(0.5, $semantic->weight);
        $this->assertSame(0.8, $semantic->getDistanceThreshold());
        $this->assertSame([], SemanticConfig::problems('content', $config));
    }

    public function testNotAMapIsOneProblem(): void
    {
        $this->assertNull(SemanticConfig::fromConfig(['title']));
        $this->assertNull(SemanticConfig::fromConfig(true));
        $this->assertSame(['Collection "content" sets "semantic" to something other than a map of settings.'], SemanticConfig::problems('content', true));
    }

    /**
     * TN-4.
     */
    public function testAnUnknownKeyIsNamed(): void
    {
        $this->assertContains(
            'Collection "content" sets an unknown semantic key "modle".',
            SemanticConfig::problems('content', ['from' => ['title'], 'model' => 'ts/e5-small', 'modle' => 'x']),
        );
    }

    /**
     * TN-1 (the empty half; a missing or int32 field is Settings').
     */
    public function testFromMustNameAtLeastOneField(): void
    {
        foreach ([[], 'title', null, ['a' => 'title'], ['']] as $from) {
            $problems = SemanticConfig::problems('content', ['from' => $from, 'model' => 'ts/e5-small']);

            $this->assertCount(1, $problems, var_export($from, true));
            $this->assertStringContainsString('"semantic.from"', $problems[0]);
        }
    }

    public function testTheModelMustBeBuiltInOrProvider(): void
    {
        foreach ([null, '', 'ts/', 'openai/', 'cohere/embed', 'all-MiniLM-L12-v2'] as $model) {
            $problems = SemanticConfig::problems('content', ['from' => ['title'], 'model' => $model]);

            $this->assertCount(1, $problems, var_export($model, true));
            $this->assertStringContainsString('"semantic.model"', $problems[0]);
        }
    }

    /**
     * TN-3, BR-3, and BR-4's first half: a literal key is never quoted back.
     */
    public function testAProviderKeyMustBeAnEnvironmentReference(): void
    {
        $literal = SemanticConfig::problems('content', ['from' => ['title'], 'model' => 'openai/x', 'apiKey' => 'sk-literal-secret']);
        $this->assertSame(['Collection "content" writes its "semantic.apiKey" into the config. Put the key in the environment and refer to it as $NAME.'], $literal);

        $missing = SemanticConfig::problems('content', ['from' => ['title'], 'model' => 'openai/x']);
        $this->assertCount(1, $missing);
        $this->assertStringContainsString('needs "semantic.apiKey"', $missing[0]);

        $unset = SemanticConfig::problems('content', ['from' => ['title'], 'model' => 'openai/x', 'apiKey' => '$TS_TEST_EMBED_KEY']);
        $this->assertSame(['Collection "content" takes "semantic.apiKey" from $TS_TEST_EMBED_KEY, which is not set in the environment.'], $unset);
    }

    /**
     * TN-3: a built-in model is given no key and no address.
     */
    public function testABuiltInModelTakesNoKeyOrAddress(): void
    {
        $problems = SemanticConfig::problems('content', ['from' => ['title'], 'model' => 'ts/e5-small', 'apiKey' => '$X', 'url' => 'http://x']);

        $this->assertSame([
            'Collection "content" gives "semantic.apiKey" for a built-in model, which needs none.',
            'Collection "content" gives "semantic.url" for a built-in model; an address is only for an "openai/" model.',
        ], $problems);
    }

    public function testWeightThresholdAndPrefixesAreChecked(): void
    {
        $base = ['from' => ['title'], 'model' => 'ts/e5-small'];

        foreach ([-0.1, 1.5, '0.3', null] as $weight) {
            $this->assertSame(['Collection "content" sets "semantic.weight" outside 0 to 1.'], SemanticConfig::problems('content', $base + ['weight' => $weight]), var_export($weight, true));
        }
        foreach ([0, 1, 0.0, 1.0] as $weight) {
            $this->assertSame([], SemanticConfig::problems('content', $base + ['weight' => $weight]));
        }

        foreach ([-1, 2.01, 'far'] as $threshold) {
            $this->assertCount(1, SemanticConfig::problems('content', $base + ['distanceThreshold' => $threshold]), var_export($threshold, true));
        }
        foreach ([null, 0, 2, 0.75] as $threshold) {
            $this->assertSame([], SemanticConfig::problems('content', $base + ['distanceThreshold' => $threshold]));
        }

        $this->assertSame(
            ['Collection "content" sets "semantic.queryPrefix" to something other than text.'],
            SemanticConfig::problems('content', $base + ['indexingPrefix' => 'passage: ', 'queryPrefix' => 1]),
        );
    }

    /**
     * BR-12: the declared threshold, else the tuned one for a built-in model, else none; an
     * explicit null is none on purpose and does not warn.
     */
    public function testTheThresholdThatApplies(): void
    {
        /** @var array<string, float> $table empty until task 6.1 tunes it */
        $table = Semantic::THRESHOLDS;
        $tuned = array_key_first($table);

        if ($tuned !== null) {
            $semantic = SemanticConfig::fromConfig(['from' => ['title'], 'model' => $tuned]);
            $this->assertNotNull($semantic);
            $this->assertSame($table[$tuned], $semantic->getDistanceThreshold());
            $this->assertFalse($semantic->lacksThreshold());
        }

        $untuned = SemanticConfig::fromConfig(['from' => ['title'], 'model' => 'ts/not-in-the-table']);
        $this->assertNull($untuned?->getDistanceThreshold());
        $this->assertTrue($untuned?->lacksThreshold());

        $provider = SemanticConfig::fromConfig(['from' => ['title'], 'model' => 'openai/x', 'apiKey' => '$K']);
        $this->assertTrue($provider?->lacksThreshold());

        $silenced = SemanticConfig::fromConfig(['from' => ['title'], 'model' => 'openai/x', 'apiKey' => '$K', 'distanceThreshold' => null]);
        $this->assertNull($silenced?->getDistanceThreshold());
        $this->assertFalse($silenced?->lacksThreshold());

        $declared = SemanticConfig::fromConfig(['from' => ['title'], 'model' => 'ts/not-in-the-table', 'distanceThreshold' => 1]);
        $this->assertSame(1.0, $declared?->getDistanceThreshold());
    }

    /**
     * BR-15 (and BR-4): the status line names the model, the fields in order, the weight and the
     * threshold that applies, and a provider key only by its `$VAR` reference, never resolved and
     * never a literal.
     */
    public function testTheStatusLine(): void
    {
        $builtIn = SemanticConfig::fromConfig(['from' => ['title', 'summary'], 'model' => 'ts/not-in-the-table']);
        $this->assertSame('Searches by meaning: ts/not-in-the-table, from title, summary (weight 0.3, threshold none)', $builtIn?->describe());

        putenv('SEMANTIC_STATUS_KEY=sk-resolved-secret-1234');

        try {
            $provider = SemanticConfig::fromConfig([
                'from' => ['body'], 'model' => 'openai/text-embedding-3-small', 'apiKey' => '$SEMANTIC_STATUS_KEY',
                'weight' => 0.75, 'distanceThreshold' => 0.5,
            ]);
            $line = (string)$provider?->describe();
            $this->assertSame('Searches by meaning: openai/text-embedding-3-small, from body (weight 0.75, threshold 0.5), key $SEMANTIC_STATUS_KEY', $line);
            $this->assertStringNotContainsString('sk-resolved', $line);
        } finally {
            putenv('SEMANTIC_STATUS_KEY');
        }

        $literal = SemanticConfig::fromConfig(['from' => ['body'], 'model' => 'openai/x', 'apiKey' => 'sk-typed-in-1234']);
        $this->assertNull($literal?->keyReference());
        $this->assertStringNotContainsString('sk-typed-in', (string)$literal?->describe(), 'a literal key (a BR-3 problem) is never shown');
    }
}
