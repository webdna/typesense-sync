<?php

namespace webdna\typesensesync\tests\unit\services;

use Codeception\Test\Unit;
use GuzzleHttp\Psr7\Request;
use Http\Client\Exception\NetworkException;
use Typesense\Exceptions\ObjectNotFound;
use Typesense\Exceptions\RequestMalformed;
use webdna\typesensesync\helpers\Secrets;
use webdna\typesensesync\models\SemanticConfig;
use webdna\typesensesync\services\Semantic;

/**
 * The trial's classifier and shape (semantic search spec BR-8, TN-12, TN-15). Every text here is
 * one Typesense 30.0 answered with in probe P1 (profile, "Embedding fields").
 */
class SemanticTest extends Unit
{
    /**
     * @return array<string, array{0: string, 1: string|null}>
     */
    public static function refusals(): array
    {
        return [
            'refused key, OpenAI wording' => ['OpenAI API error: Incorrect API key provided: sk-wrong-1234. You can find your API key at https://platform.openai.com/account/api-keys.', Semantic::REFUSED_KEY],
            'refused key, scrubbed' => ['OpenAI API error: Incorrect API key provided: ••••1234. You can find your API key at https://platform.openai.com/account/api-keys.', Semantic::REFUSED_KEY],
            'unknown built-in model' => ['Model not found', Semantic::UNKNOWN_MODEL],
            'unknown namespace' => ['Model file not found', Semantic::UNKNOWN_MODEL],
            'unknown provider model' => ['OpenAI API error: The model `unknown-model` does not exist or you do not have access to it.', Semantic::UNKNOWN_MODEL],
            'memory (TN-12)' => ['Memory required to load the model exceeds free memory available.', Semantic::NO_MEMORY],
            'closed port' => ['OpenAI API error: ', Semantic::UNREACHABLE],
            'unresolvable host' => ['OpenAI API error: {"message": "Bad request."}', Semantic::UNREACHABLE],
            'missing key: passed through' => ['Property `embed.model_config.api_key is missing or is not a string.', null],
            'other provider error: passed through' => ['OpenAI API error: The stub embedder failed (failAfter).', null],
            'anything else' => ['Property `embed.from` can only refer to string, string array or image (for supported models) fields.', null],
        ];
    }

    /**
     * @dataProvider refusals
     */
    public function testEachRecordedTextIsClassified(string $message, ?string $kind): void
    {
        $this->assertSame($kind, Semantic::classify($message));
        $this->assertSame($kind, Semantic::classifyFailure(new RequestMalformed($message)));
    }

    public function testABuiltInModelsNotFoundComesAsA404AndIsStillTheModel(): void
    {
        $this->assertSame(Semantic::UNKNOWN_MODEL, Semantic::classifyFailure(new ObjectNotFound('Model not found')));
    }

    public function testADroppedConnectionMeansTheServerStoppedAnswering(): void
    {
        // TN-15: an OOM-killed server sends no answer, so the call fails below Typesense's errors.
        $dropped = new NetworkException('cURL error 52: Empty reply from server', new Request('POST', 'http://typesense:8108/collections'));

        $this->assertSame(Semantic::STOPPED, Semantic::classifyFailure($dropped));
        $this->assertSame(
            'Typesense stopped answering while loading the model; it may have run out of memory. Nothing was built for "articles". Typesense said: cURL error 52: Empty reply from server',
            Semantic::describe('articles', Semantic::STOPPED, $dropped->getMessage()),
        );
    }

    public function testACallThatTimedOutMeansTheServerIsStillLoading(): void
    {
        // 6.2: a first model load can outlast the client; the server is working, not gone.
        $slow = new NetworkException('cURL error 28: Operation timed out after 120001 milliseconds with 0 bytes received', new Request('POST', 'http://typesense:8108/collections'));

        $this->assertSame(Semantic::SLOW, Semantic::classifyFailure($slow));
        $this->assertStringStartsWith(
            'Typesense is still loading the model; try again in a minute. Nothing was built for "articles".',
            Semantic::describe('articles', Semantic::SLOW, $slow->getMessage()),
        );
    }

    public function testEveryRefusalHasItsSentence(): void
    {
        $this->assertSame('The provider refused the key', Semantic::sentence(Semantic::REFUSED_KEY));
        $this->assertSame('The model is not known to the server', Semantic::sentence(Semantic::UNKNOWN_MODEL));
        $this->assertSame('The server does not have enough memory for this model', Semantic::sentence(Semantic::NO_MEMORY));
        $this->assertSame('The provider could not be reached', Semantic::sentence(Semantic::UNREACHABLE));
        $this->assertSame('Typesense stopped answering while loading the model; it may have run out of memory', Semantic::sentence(Semantic::STOPPED));
        $this->assertSame('Typesense is still loading the model; try again in a minute', Semantic::sentence(Semantic::SLOW));
    }

    public function testTheMessageLeadsWithTheSentenceAndKeepsWhatTypesenseSaid(): void
    {
        $scrubbed = Secrets::scrubWith('OpenAI API error: Incorrect API key provided: sk-wrong-abcd1234.', ['sk-wrong-abcd1234']);

        $this->assertSame(
            'The provider refused the key. Nothing was built for "articles". Typesense said: OpenAI API error: Incorrect API key provided: ••••1234.',
            Semantic::describe('articles', Semantic::classify($scrubbed), $scrubbed),
        );
        $this->assertSame(
            'Typesense refused the meaning field: Property `embed.from` can only refer to string fields. Nothing was built for "articles".',
            Semantic::describe('articles', null, 'Property `embed.from` can only refer to string fields.'),
        );
    }

    public function testAFailedEmbeddingIsClassifiedLikeARefusedCreate(): void
    {
        // An import line from 30.0 for a document whose embedding failed (BR-8: classified the same way).
        $line = [
            'success' => false,
            'code' => 400,
            'error' => 'OpenAI API error: Incorrect API key provided: ••••1234.',
            'embedding_error' => ['error' => 'OpenAI API error: Incorrect API key provided: ••••1234.', 'request' => ['url' => 'http://embedder:8000/v1/embeddings']],
        ];

        $this->assertSame(Semantic::REFUSED_KEY, Semantic::classify(Semantic::importError($line)));
        $this->assertStringContainsString('http://embedder:8000/v1/embeddings', Semantic::importError($line));
    }

    public function testTheTrialCollectionHoldsTheSourceFieldsAndTheMeaningField(): void
    {
        $semantic = SemanticConfig::fromConfig(['from' => ['title', 'summary'], 'model' => 'ts/all-MiniLM-L12-v2']);
        $this->assertNotNull($semantic);
        $fields = [
            ['name' => 'author', 'type' => 'string', 'reference' => 'people.id'],
            ['name' => 'summary', 'type' => 'string', 'reference' => 'people.id', 'async_reference' => true],
            ['name' => 'title', 'type' => 'string', 'sort' => true],
            $semantic->fieldDefinition(),
        ];

        $schema = Semantic::trialSchema('it_semantic_trial_ab12', $semantic, $fields);

        $this->assertSame('it_semantic_trial_ab12', $schema['name'] ?? null);
        $this->assertSame([
            ['name' => 'title', 'type' => 'string', 'sort' => true, 'optional' => true],
            ['name' => 'summary', 'type' => 'string', 'optional' => true],
            $semantic->fieldDefinition(),
        ], $schema['fields']);
    }

    public function testNoMeaningFieldMeansNoTrial(): void
    {
        $semantic = SemanticConfig::fromConfig(['from' => ['title'], 'model' => 'ts/all-MiniLM-L12-v2']);
        $this->assertNotNull($semantic);

        $this->assertNull(Semantic::trialSchema('x', $semantic, [['name' => 'title', 'type' => 'string']]));
    }

    public function testTheTrialDocumentCarriesOnlyTheIdAndTheSourceFields(): void
    {
        $semantic = SemanticConfig::fromConfig(['from' => ['title', 'summary'], 'model' => 'ts/all-MiniLM-L12-v2']);
        $this->assertNotNull($semantic);

        $this->assertSame(
            ['id' => '42', 'title' => 'The library garden'],
            Semantic::trialDocument(['id' => 42, 'title' => 'The library garden', 'author' => '7', 'uri' => '/x'], $semantic),
        );
    }
}
