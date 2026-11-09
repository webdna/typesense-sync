<?php

namespace webdna\typesensesync\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use webdna\typesensesync\services\Search;
use webdna\typesensesync\services\Semantic;

/**
 * A collection's `semantic` key: search by meaning as well as by words (semantic search spec §4).
 *
 * Typesense fills the meaning field, `embedding`, from the `from` fields at index time; the
 * plugin never sends or stores a vector. A built-in model (`ts/<name>`) runs on the Typesense
 * server; a provider model (`openai/<name>`) is called by the server with the site's own key,
 * which is always an `$ENV` reference (BR-3) and is never printed (BR-4).
 *
 * Built from the declaration as written, loosely: problems() is what decides whether it can be
 * used, and the console and the utility refuse while it reports any.
 *
 * @since 1.3.0
 */
class SemanticConfig extends Model
{
    /**
     * Keys `semantic` may carry (BR-1).
     */
    public const KEYS = ['from', 'model', 'apiKey', 'url', 'indexingPrefix', 'queryPrefix', 'weight', 'distanceThreshold'];

    /**
     * The meaning field. The plugin's own name: no formatter or schema extra may declare it (BR-2).
     */
    public const FIELD = 'embedding';

    /**
     * A model name's prefix for a model the Typesense server runs itself.
     */
    public const BUILT_IN = 'ts/';

    /**
     * A model name's prefix for OpenAI or an OpenAI-compatible provider.
     */
    public const PROVIDER = 'openai/';

    /**
     * Typesense's own hybrid weight (`alpha`), the share the meaning has in the blend (BR-11).
     */
    public const DEFAULT_WEIGHT = 0.3;

    /**
     * The `model_config` keys a live meaning field is compared on (BR-5), each with the
     * `semantic` key that sets it. `api_key` is never among them.
     */
    private const COMPARED_MODEL_CONFIG = [
        'model_name' => 'model',
        'url' => 'url',
        'indexing_prefix' => 'indexingPrefix',
        'query_prefix' => 'queryPrefix',
    ];

    /**
     * What an `$ENV` reference looks like. A provider key must be one (BR-3).
     */
    private const ENV_REFERENCE = '/^\$[A-Za-z_][A-Za-z0-9_]*$/';

    /**
     * The fields the meaning is read from, in the order Typesense joins them.
     *
     * @var string[]
     */
    public array $from = [];

    public string $model = '';

    /**
     * The provider key as declared: an `$ENV` reference, never resolved here.
     */
    public ?string $apiKey = null;

    /**
     * An OpenAI-compatible address, or an `$ENV` reference to one, as declared.
     */
    public ?string $url = null;

    public ?string $indexingPrefix = null;

    public ?string $queryPrefix = null;

    public float $weight = self::DEFAULT_WEIGHT;

    /**
     * The declared distance threshold; see getDistanceThreshold() for the one that applies.
     */
    public ?float $distanceThreshold = null;

    /**
     * Whether `distanceThreshold` was declared at all, so an explicit null (no threshold, on
     * purpose) can be told from none given (BR-12).
     */
    public bool $thresholdDeclared = false;

    /**
     * The model from a collection's `semantic` declaration, or null when it is not a map.
     */
    public static function fromConfig(mixed $config): ?self
    {
        if (!is_array($config) || ($config !== [] && array_is_list($config))) {
            return null;
        }

        return new self([
            'from' => array_values(array_map('strval', array_filter((array)($config['from'] ?? []), 'is_scalar'))),
            'model' => is_string($config['model'] ?? null) ? trim($config['model']) : '',
            'apiKey' => is_string($config['apiKey'] ?? null) ? trim($config['apiKey']) : null,
            'url' => is_string($config['url'] ?? null) ? trim($config['url']) : null,
            'indexingPrefix' => is_string($config['indexingPrefix'] ?? null) ? $config['indexingPrefix'] : null,
            'queryPrefix' => is_string($config['queryPrefix'] ?? null) ? $config['queryPrefix'] : null,
            'weight' => is_int($config['weight'] ?? null) || is_float($config['weight'] ?? null) ? (float)$config['weight'] : self::DEFAULT_WEIGHT,
            'distanceThreshold' => is_int($config['distanceThreshold'] ?? null) || is_float($config['distanceThreshold'] ?? null) ? (float)$config['distanceThreshold'] : null,
            'thresholdDeclared' => array_key_exists('distanceThreshold', $config),
        ]);
    }

    /**
     * Why a collection's `semantic` declaration cannot be used (BR-1, BR-3), each line naming
     * the collection and the key. BR-2's field checks need the collection's schema and are
     * Settings'.
     *
     * @return string[]
     */
    public static function problems(string $collection, mixed $config): array
    {
        if (!is_array($config) || ($config !== [] && array_is_list($config))) {
            return [Craft::t('typesense-sync', 'Collection "{collection}" sets "semantic" to something other than a map of settings.', ['collection' => $collection])];
        }

        $problems = [];
        $say = static fn(string $message, array $params = []): string => Craft::t('typesense-sync', $message, ['collection' => $collection] + $params);

        foreach (array_diff(array_keys($config), self::KEYS) as $key) {
            $problems[] = $say('Collection "{collection}" sets an unknown semantic key "{key}".', ['key' => (string)$key]);
        }

        $from = $config['from'] ?? null;

        if (!is_array($from) || $from === [] || !array_is_list($from)) {
            $problems[] = $say('Collection "{collection}" sets "semantic.from" to something other than a list of field names; name at least one field to read the meaning from.');
        } else {
            foreach ($from as $field) {
                if (!is_string($field) || trim($field) === '') {
                    $problems[] = $say('Collection "{collection}" lists something other than a field name in "semantic.from".');
                    break;
                }
            }
        }

        $model = is_string($config['model'] ?? null) ? trim($config['model']) : '';
        $builtIn = self::isBuiltInModel($model);
        $provider = self::isProviderModel($model);

        if (!$builtIn && !$provider) {
            $problems[] = $say('Collection "{collection}" sets "semantic.model" to "{model}"; a model is "ts/<name>" for one the Typesense server runs, or "openai/<name>" for OpenAI or an OpenAI-compatible provider.', [
                'model' => is_scalar($config['model'] ?? null) ? (string)$config['model'] : '',
            ]);
        }

        $apiKey = $config['apiKey'] ?? null;

        if ($builtIn && $apiKey !== null) {
            $problems[] = $say('Collection "{collection}" gives "semantic.apiKey" for a built-in model, which needs none.');
        } elseif ($provider) {
            if (!is_string($apiKey) || trim($apiKey) === '') {
                $problems[] = $say('Collection "{collection}" uses a provider model, which needs "semantic.apiKey": put the key in the environment and refer to it as $NAME.');
            } elseif (!preg_match(self::ENV_REFERENCE, trim($apiKey))) {
                // Never quoted: it may be the key itself (BR-4).
                $problems[] = $say('Collection "{collection}" writes its "semantic.apiKey" into the config. Put the key in the environment and refer to it as $NAME.');
            } elseif (trim((string)App::parseEnv(trim($apiKey))) === '' || trim((string)App::parseEnv(trim($apiKey))) === trim($apiKey)) {
                $problems[] = $say('Collection "{collection}" takes "semantic.apiKey" from {name}, which is not set in the environment.', ['name' => trim($apiKey)]);
            }
        }

        $url = $config['url'] ?? null;

        if ($url !== null) {
            if ($builtIn) {
                $problems[] = $say('Collection "{collection}" gives "semantic.url" for a built-in model; an address is only for an "openai/" model.');
            } elseif (!is_string($url) || trim((string)App::parseEnv(trim($url))) === '') {
                $problems[] = $say('Collection "{collection}" sets "semantic.url" to something other than an address.');
            }
        }

        foreach (['indexingPrefix', 'queryPrefix'] as $key) {
            if (array_key_exists($key, $config) && !is_string($config[$key])) {
                $problems[] = $say('Collection "{collection}" sets "semantic.{key}" to something other than text.', ['key' => $key]);
            }
        }

        if (array_key_exists('weight', $config) && !self::isNumberWithin($config['weight'], 0.0, 1.0)) {
            $problems[] = $say('Collection "{collection}" sets "semantic.weight" outside 0 to 1.');
        }

        if (array_key_exists('distanceThreshold', $config) && $config['distanceThreshold'] !== null && !self::isNumberWithin($config['distanceThreshold'], 0.0, 2.0)) {
            $problems[] = $say('Collection "{collection}" sets "semantic.distanceThreshold" outside 0 to 2; set a distance, or null for none.');
        }

        return $problems;
    }

    public function isBuiltIn(): bool
    {
        return self::isBuiltInModel($this->model);
    }

    public function isProvider(): bool
    {
        return self::isProviderModel($this->model);
    }

    /**
     * The resolved provider key. Only for the schema sent to Typesense: never print it (BR-4).
     */
    public function getApiKey(): string
    {
        return $this->apiKey === null ? '' : trim((string)App::parseEnv($this->apiKey));
    }

    /**
     * The resolved provider address, or null for the provider's own.
     */
    public function getUrl(): ?string
    {
        if ($this->url === null) {
            return null;
        }

        $url = trim((string)App::parseEnv($this->url));

        return $url === '' ? null : $url;
    }

    /**
     * The threshold that applies (BR-12): the declared one, else the plugin's tuned value for a
     * built-in model, else none. An explicit null is none, on purpose.
     */
    public function getDistanceThreshold(): ?float
    {
        if ($this->thresholdDeclared) {
            return $this->distanceThreshold;
        }

        /** @var array<string, float> $tuned the table is empty until task 6.1 */
        $tuned = Semantic::THRESHOLDS;

        return $this->isBuiltIn() ? ($tuned[$this->model] ?? null) : null;
    }

    /**
     * The meaning field as the schema sends it (BR-2): Typesense fills it from the `from` fields.
     * It carries the resolved provider key, so it is for the server only: never print it (BR-4).
     * No `num_dim`: the server sets the model's own (P1).
     *
     * @return array{name: string, type: string, embed: array{from: string[], model_config: array<string, string>}}
     */
    public function fieldDefinition(): array
    {
        $modelConfig = ['model_name' => $this->model];

        if ($this->isProvider()) {
            $modelConfig['api_key'] = $this->getApiKey();

            if (($url = $this->getUrl()) !== null) {
                $modelConfig['url'] = $url;
            }
        }

        // An empty prefix is none (BR-5), so it is not sent.
        if ($this->indexingPrefix !== null && $this->indexingPrefix !== '') {
            $modelConfig['indexing_prefix'] = $this->indexingPrefix;
        }

        if ($this->queryPrefix !== null && $this->queryPrefix !== '') {
            $modelConfig['query_prefix'] = $this->queryPrefix;
        }

        return [
            'name' => self::FIELD,
            'type' => 'float[]',
            'embed' => ['from' => $this->from, 'model_config' => $modelConfig],
        ];
    }

    /**
     * An `embed` declaration, declared or retrieved, reduced to what is compared (BR-5): `from`
     * in order, and the model's name, address and prefixes, keys sorted. Never `api_key`: the
     * server reads it back masked, so it would never compare equal. An empty prefix is none.
     *
     * @return array{from: list<string>, model_config: array<string, string>}
     */
    public static function comparableEmbed(mixed $embed): array
    {
        $embed = is_array($embed) ? $embed : [];
        $from = is_array($embed['from'] ?? null) ? $embed['from'] : [];
        $declared = is_array($embed['model_config'] ?? null) ? $embed['model_config'] : [];
        $modelConfig = [];

        foreach (array_keys(self::COMPARED_MODEL_CONFIG) as $key) {
            $value = $declared[$key] ?? null;

            if (is_scalar($value) && (string)$value !== '') {
                $modelConfig[$key] = (string)$value;
            }
        }

        return [
            'from' => array_values(array_map('strval', array_filter($from, 'is_scalar'))),
            'model_config' => $modelConfig,
        ];
    }

    /**
     * What a difference in a comparable `embed` is called in a BR-6 reason: the `semantic` keys
     * that would change it, in KEYS order.
     *
     * @param array<string, mixed> $from
     * @param array<string, mixed> $to
     * @return list<string>
     */
    public static function embedChanges(array $from, array $to): array
    {
        $changes = [];

        if (($from['from'] ?? null) !== ($to['from'] ?? null)) {
            $changes[] = 'from';
        }

        foreach (self::COMPARED_MODEL_CONFIG as $key => $configKey) {
            if (($from['model_config'][$key] ?? null) !== ($to['model_config'][$key] ?? null)) {
                $changes[] = $configKey;
            }
        }

        return $changes;
    }

    /**
     * Whether searches will always find something (BR-12): no threshold applies, and none was
     * declared as null on purpose.
     */
    public function lacksThreshold(): bool
    {
        return !$this->thresholdDeclared && $this->getDistanceThreshold() === null;
    }

    /**
     * The line the utility and `collections/status` show for the collection (BR-15): the model,
     * the `from` fields, the weight and the threshold that applies. A provider key is named by its
     * `$VAR` reference only, and only when it is one: a literal (a BR-3 problem) is never shown,
     * nor anything resolved (BR-4).
     */
    public function describe(): string
    {
        $threshold = $this->getDistanceThreshold();
        $params = [
            'model' => $this->model,
            'fields' => implode(', ', $this->from),
            'weight' => Search::number($this->weight),
            'threshold' => $threshold === null ? Craft::t('typesense-sync', 'none') : Search::number($threshold),
        ];
        $key = $this->keyReference();

        if ($key === null) {
            return Craft::t('typesense-sync', 'Searches by meaning: {model}, from {fields} (weight {weight}, threshold {threshold})', $params);
        }

        return Craft::t('typesense-sync', 'Searches by meaning: {model}, from {fields} (weight {weight}, threshold {threshold}), key {key}', $params + ['key' => $key]);
    }

    /**
     * The provider key's `$VAR` name, or null when there is none or it is not a reference.
     */
    public function keyReference(): ?string
    {
        return $this->apiKey !== null && preg_match(self::ENV_REFERENCE, $this->apiKey) === 1 ? $this->apiKey : null;
    }

    private static function isBuiltInModel(string $model): bool
    {
        return str_starts_with($model, self::BUILT_IN) && strlen($model) > strlen(self::BUILT_IN);
    }

    private static function isProviderModel(string $model): bool
    {
        return str_starts_with($model, self::PROVIDER) && strlen($model) > strlen(self::PROVIDER);
    }

    private static function isNumberWithin(mixed $value, float $min, float $max): bool
    {
        return (is_int($value) || is_float($value)) && $value >= $min && $value <= $max;
    }
}
