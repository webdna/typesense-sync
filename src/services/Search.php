<?php

namespace webdna\typesensesync\services;

use Craft;
use Throwable;
use webdna\typesensesync\events\DefineScopedKeyEvent;
use webdna\typesensesync\models\CollectionConfig;
use webdna\typesensesync\models\SemanticConfig;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\TypesenseSync;
use yii\base\Component;
use yii\caching\TagDependency;

/**
 * Scoped search keys: what a search page is handed instead of a real key (BR-17, BR-18).
 *
 * A scoped key is the search-only key plus embedded parameters, signed with it. Typesense applies
 * the embedded `filter_by` on top of whatever the browser asks for, and the browser cannot
 * override the embedded `exclude_fields` or `expires_at`. So the key, not the page, decides what
 * can be fetched. Its parameters are readable base64, so a key hides nothing about its filter.
 *
 * Every method answers null rather than throwing when the plugin is unconfigured, the collection
 * is unknown or the key cannot be made; the reason is logged to the `typesense-sync` category.
 *
 * @since 1.0.0
 */
class Search extends Component
{
    /**
     * Raised while a scoped key is being built, before it is signed (BR-18, BR-27).
     *
     * @see DefineScopedKeyEvent
     */
    public const EVENT_DEFINE_SCOPED_KEY = 'defineScopedKey';

    /**
     * Seconds a scoped key lasts when the caller does not say.
     */
    public const DEFAULT_TTL = 3600;

    /**
     * Embedded parameters the plugin sets itself; a caller's value for one is ignored.
     */
    public const RESERVED_PARAMS = ['filter_by', 'exclude_fields', 'stopwords', 'expires_at'];

    /**
     * Embedded parameters the plugin also sets for a collection that searches by meaning (semantic
     * search BR-9); a caller's value for one is ignored there, and embedded as it is elsewhere.
     *
     * @since 1.3.0
     */
    public const MEANING_PARAMS = ['query_by', 'query_by_weights', 'prefix', 'vector_query'];

    /**
     * The cache tag on what keys know of each live collection's meaning field, invalidated by
     * forgetLiveMeaning() whenever the plugin changes a live schema or moves an alias.
     *
     * @since 1.3.0
     */
    public const LIVE_MEANING_TAG = 'typesense-sync:live-meaning';

    /**
     * Seconds what was read of a live meaning field is kept: the backstop for a schema changed
     * outside the plugin. A read that failed is kept for LIVE_MEANING_RETRY instead.
     */
    private const LIVE_MEANING_TTL = 300;

    private const LIVE_MEANING_RETRY = 60;

    /**
     * Caller parameters the plugin reads rather than embedding as they are.
     */
    private const OWN_PARAMS = ['filter', 'ttl', 'excludeFields', 'preset'];

    private ?int $now = null;

    /**
     * Fixes the time keys are made at, for tests of the publication window and the TTL; null
     * returns to the real clock.
     */
    public function setNow(?int $now): void
    {
        $this->now = $now;
    }

    /**
     * The time keys are made at: the injected time, else now.
     */
    public function now(): int
    {
        return $this->now ?? time();
    }

    /**
     * The filter that keeps out content not yet published or already expired.
     *
     * Every document carries both dates, with a far-future sentinel for "none" (BR-11), so this
     * needs no handling for a missing date.
     */
    public function publicationWindow(?int $now = null): string
    {
        $now ??= $this->now();

        return "postDate:<=$now && expiryDate:>$now";
    }

    /**
     * The live (alias) name of a declared collection, or null when it is not declared or its
     * name resolves to nothing.
     */
    public function collectionName(string $handle): ?string
    {
        $collection = $this->collection($handle);

        return $collection === null ? null : $this->liveName($collection);
    }

    /**
     * What a search page needs to reach one collection: the server, the collection's live name,
     * and a scoped key, with the time that key stops working. Null when any of it cannot be had.
     *
     * The admin key is never part of this (BR-17).
     *
     * @param array<string, mixed> $params As for scopedKey().
     * @return array{host: string, port: int, protocol: string, collection: string, apiKey: string, expiresAt: int}|null
     */
    public function searchConfig(string $handle, array $params = []): ?array
    {
        $embedded = $this->scopedKeyParams($handle, $params);
        $collection = $this->collectionName($handle);

        if ($embedded === null || $collection === null) {
            return null;
        }

        $key = $this->sign($embedded);

        if ($key === null) {
            return null;
        }

        $settings = $this->settings();

        return [
            'host' => $settings->getHost(),
            'port' => $settings->getPort(),
            'protocol' => $settings->getProtocol(),
            'collection' => $collection,
            'apiKey' => $key,
            'expiresAt' => (int)$embedded['expires_at'],
        ];
    }

    /**
     * A scoped key for one collection, signed with the search-only key, or null.
     *
     * @param array<string, mixed> $params `filter` (a Typesense filter ANDed in), `ttl` (seconds,
     *        default 3600), `excludeFields` (fields to exclude on top of the collection's), and
     *        any other Typesense search parameter to embed as it is (`limit_hits`, …).
     */
    public function scopedKey(string $handle, array $params = []): ?string
    {
        $embedded = $this->scopedKeyParams($handle, $params);

        return $embedded === null ? null : $this->sign($embedded);
    }

    /**
     * The parameters a scoped key for the collection embeds (BR-18), or null when no key could be
     * made for it: the plugin is unconfigured, the collection is not declared, there is no
     * usable search-only key, its name resolves to nothing, or an EVENT_DEFINE_SCOPED_KEY handler
     * refused it.
     *
     * `filter_by` ANDs the collection's publication window (unless its config turns it off), the
     * caller's filter and every filter added by EVENT_DEFINE_SCOPED_KEY, each in parentheses so an
     * `||` in one cannot widen another. `exclude_fields` is the collection's config plus the
     * caller's and the handlers' additions. `stopwords` is the collection's picked set, and absent
     * when it picks none; it is reserved, so neither caller nor handler can set it (BR-3). `preset` is the caller's `preset` (a handle the collection declares) or else the collection's
     * `search.preset`, as its name on the server, and `''` when neither names one (BR-10). A
     * parameter the browser sends still overrides the preset's value for it, which is Typesense's
     * own precedence; a request's own `preset=` is ignored. `expires_at` is now + TTL.
     * An undeclared preset gives no key, as an invalid one would.
     *
     * For a collection that declares `semantic` (since 1.3.0), `exclude_fields` always holds
     * `embedding` (BR-10), MEANING_PARAMS are reserved too, and once its meaning field is live the
     * key embeds the blend: `query_by`, `query_by_weights`, `prefix` for a remote model, and
     * `vector_query` (see blend()). Embedded, they beat the request's in a single search and in
     * each search of a multi-search, so the page's own field list cannot leave meaning out.
     *
     * @param array<string, mixed> $params As for scopedKey().
     * @return array<string, mixed>|null
     */
    public function scopedKeyParams(string $handle, array $params = []): ?array
    {
        $collection = $this->collection($handle);

        if ($collection === null || $this->searchKey() === null) {
            return null;
        }

        $presetHandle = $this->presetHandle($collection, $params);

        if ($presetHandle === null) {
            return null;
        }

        $preset = $presetHandle === '' ? '' : $collection->getPresetName($presetHandle);
        $meaning = $collection->semantic !== null;

        $now = $this->now();

        $event = new DefineScopedKeyEvent([
            'collection' => $collection,
            'params' => $params,
            'now' => $now,
        ]);

        if ($this->hasEventHandlers(self::EVENT_DEFINE_SCOPED_KEY)) {
            $this->trigger(self::EVENT_DEFINE_SCOPED_KEY, $event);
        }

        if (!$event->isValid) {
            Craft::info(sprintf('A handler refused a scoped key for "%s"; none was made.', $handle), TypesenseSync::HANDLE);

            return null;
        }

        $filters = array_merge(
            $collection->publicationWindow ? [$this->publicationWindow($now)] : [],
            [$this->stringParam($params, 'filter', $handle)],
            $event->filters,
        );

        $embedded = [];

        foreach ($params as $name => $value) {
            if (in_array($name, self::OWN_PARAMS, true)) {
                continue;
            }

            if (in_array($name, self::RESERVED_PARAMS, true) || ($meaning && in_array($name, self::MEANING_PARAMS, true))) {
                Craft::warning(sprintf('A scoped key for "%s" was asked for its own %s, which the plugin sets; it was ignored.', $handle, $name), TypesenseSync::HANDLE);

                continue;
            }

            $embedded[$name] = $value;
        }

        $filter = $this->combine($filters);

        if ($filter !== '') {
            $embedded['filter_by'] = $filter;
        }

        // Semantic BR-10: vectors never reach the browser, whatever the page asks to include.
        $exclude = $this->fieldList(array_merge(
            $collection->excludeFields,
            (array)($params['excludeFields'] ?? []),
            $event->excludeFields,
            $meaning ? [SemanticConfig::FIELD] : [],
        ));

        if ($exclude !== []) {
            $embedded['exclude_fields'] = implode(',', $exclude);
        }

        // The collection's pick, read from Craft and never the server: a key is signed on every
        // page view. Embedded, it beats a request's own `stopwords=`, so the browser can neither
        // switch the set off nor swap it. With no pick nothing is embedded: 30.0 reads `''` as a
        // set named `` and fails every search (probed 6 Nov 2026), so *none* cannot be locked in.
        // A pick that cannot be read (the table not migrated yet, or dropped) is read as none, the
        // state a site with no pick is in anyway, rather than leaving the page with no search.
        try {
            $stopwords = $this->plugin()->stopwords->getPick($handle);
        } catch (Throwable $e) {
            Craft::warning(sprintf('The stopword set picked for "%s" could not be read, so its key names none: %s', $handle, $e->getMessage()), TypesenseSync::HANDLE);
            $stopwords = null;
        }

        if ($stopwords !== null) {
            $embedded['stopwords'] = $stopwords;
        }

        if ($collection->semantic !== null) {
            $embedded += $this->blend($collection, $collection->semantic, $presetHandle);
        }

        // Never left out: an empty name stops a request's own `preset=` choosing one, which
        // a key with no `preset` would let it do (probed on 30.0, 5 Nov 2026).
        $embedded['preset'] = $preset;
        $embedded['expires_at'] = $now + $this->ttl($params);

        return $embedded;
    }

    /**
     * Forget what keys know of every live collection's meaning field, so the next key reads it
     * from the server again. Called whenever the plugin creates or alters a live collection or
     * moves an alias (semantic search BR-9).
     *
     * @since 1.3.0
     */
    public static function forgetLiveMeaning(): void
    {
        TagDependency::invalidate(Craft::$app->getCache(), self::LIVE_MEANING_TAG);
    }

    /**
     * The preset a key embeds, by handle: the caller's, else the collection's `search.preset`;
     * `''` for none (the caller can ask for none with `preset: ''`). Null, with a warning, when
     * the handle is not one the collection declares and can push (BR-9, BR-10, TN-4), so no key
     * names a preset that is not there.
     *
     * @param array<string, mixed> $params
     */
    private function presetHandle(CollectionConfig $collection, array $params): ?string
    {
        $handle = array_key_exists('preset', $params) && $params['preset'] !== null ? $params['preset'] : $collection->preset;

        if ($handle === null || $handle === '') {
            return '';
        }

        if (!is_string($handle) || !array_key_exists($handle, $collection->getValidPresets())) {
            Craft::warning(sprintf('A scoped key for "%s" was asked for the preset "%s", which the collection does not declare or cannot push; none was made.', $collection->handle, is_scalar($handle) ? (string)$handle : get_debug_type($handle)), TypesenseSync::HANDLE);

            return null;
        }

        return $handle;
    }

    /**
     * The blend a key for a meaning collection embeds (semantic search BR-9, BR-11, BR-12), or
     * nothing while the live collection has no meaning field: declared but not yet rebuilt, the
     * search stays word-only, because a key searching a field the collection lacks fails every
     * search ("Field `embedding` does not have a vector query index.").
     *
     * An embedded `vector_query` alone fails every request that names its own `query_by`, so the
     * key embeds `query_by` too: the preset's word fields plus `embedding`, with the preset's
     * weights (1 each when it has none) plus one equal to their lowest. The key's preset is the
     * one it names, else the collection's `search.preset`; with no `query_by` in either (a
     * problem, TN-13) the key does not blend. A remote model refuses prefix search on the
     * embedding, so for one the key embeds `prefix` per field: the preset's for the word fields,
     * `false` for the embedding. Remote or built-in is read from the live field, since that is
     * the one the search reaches until a rebuild.
     *
     * @return array<string, string>
     */
    private function blend(CollectionConfig $collection, SemanticConfig $semantic, string $presetHandle): array
    {
        $live = $this->liveMeaning($collection);

        if (!$live['field']) {
            return [];
        }

        $presets = $collection->getValidPresets();
        $preset = $presets[$presetHandle] ?? [];

        if (self::listParam($preset['query_by'] ?? null) === []) {
            $preset = $presets[(string)$collection->preset] ?? [];
        }

        $fields = self::listParam($preset['query_by'] ?? null);

        if ($fields === []) {
            Craft::warning(sprintf('A scoped key for "%s" searches by words only: its preset sets no query_by to blend the meaning field into.', $collection->handle), TypesenseSync::HANDLE);

            return [];
        }

        $weights = self::listParam($preset['query_by_weights'] ?? null);
        $prefixes = self::listParam($preset['prefix'] ?? null);

        if (count($weights) !== count($fields)) {
            $weights = array_fill(0, count($fields), '1');
        }

        if (count($prefixes) === 1) {
            $prefixes = array_fill(0, count($fields), $prefixes[0]);
        } elseif (count($prefixes) !== count($fields)) {
            $prefixes = array_fill(0, count($fields), 'true');
        }

        // A preset that already names the field gives up that place: the key's own comes last.
        foreach (array_keys($fields, SemanticConfig::FIELD, true) as $index) {
            unset($fields[$index], $weights[$index], $prefixes[$index]);
        }

        if ($fields === []) {
            Craft::warning(sprintf('A scoped key for "%s" searches by words only: its preset sets no word field in query_by to blend the meaning field into.', $collection->handle), TypesenseSync::HANDLE);

            return [];
        }

        $lowest = min(array_map('floatval', $weights));
        $vector = sprintf('%s:([], alpha: %s', SemanticConfig::FIELD, self::number($semantic->weight));
        $threshold = $semantic->getDistanceThreshold();

        if ($threshold !== null) {
            $vector .= ', distance_threshold: ' . self::number($threshold);
        }

        $blend = [
            'query_by' => implode(',', [...$fields, SemanticConfig::FIELD]),
            'query_by_weights' => implode(',', [...$weights, self::number($lowest)]),
        ];

        if ($live['remote']) {
            $blend['prefix'] = implode(',', [...$prefixes, 'false']);
        }

        $blend['vector_query'] = $vector . ')';

        return $blend;
    }

    /**
     * Whether the live collection has the meaning field, and whether a remote (provider) model
     * fills it. Read from the server once and cached under LIVE_MEANING_TAG: a key is signed on
     * every page view. A failed read is "no field", kept for a minute, so the page gets a word
     * search rather than none.
     *
     * @return array{field: bool, remote: bool}
     */
    private function liveMeaning(CollectionConfig $collection): array
    {
        $cache = Craft::$app->getCache();
        $key = self::LIVE_MEANING_TAG . ':' . $collection->getName();
        $known = $cache->get($key);

        if (is_array($known) && is_bool($known['field'] ?? null) && is_bool($known['remote'] ?? null)) {
            return ['field' => $known['field'], 'remote' => $known['remote']];
        }

        $state = ['field' => false, 'remote' => false];
        $ttl = self::LIVE_MEANING_TTL;

        try {
            foreach ($this->plugin()->collections->getLiveSchema($collection->handle)['fields'] ?? [] as $field) {
                if (is_array($field) && ($field['name'] ?? null) === SemanticConfig::FIELD && is_array($field['embed'] ?? null)) {
                    $model = $field['embed']['model_config']['model_name'] ?? '';
                    $state = ['field' => true, 'remote' => is_string($model) && str_starts_with($model, SemanticConfig::PROVIDER)];
                }
            }
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not read whether "%s" has its meaning field live, so its keys search by words for now: %s', $collection->handle, $e->getMessage()), TypesenseSync::HANDLE);
            $ttl = self::LIVE_MEANING_RETRY;
        }

        $cache->set($key, $state, $ttl, new TagDependency(['tags' => [self::LIVE_MEANING_TAG]]));

        return $state;
    }

    /**
     * A search parameter's comma-separated list, trimmed, as strings; [] for none.
     *
     * @return list<string>
     */
    private static function listParam(mixed $value): array
    {
        if (is_bool($value)) {
            return [$value ? 'true' : 'false'];
        }

        if (!is_scalar($value)) {
            return [];
        }

        return array_values(array_filter(array_map('trim', explode(',', (string)$value)), fn(string $item) => $item !== ''));
    }

    /**
     * A number as a search parameter writes it: no exponent, no trailing zeros. The status line
     * (semantic BR-15) writes the weight and threshold the same way.
     *
     * @internal
     */
    public static function number(float $value): string
    {
        return rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.');
    }

    /**
     * @param array<string, mixed> $embedded
     */
    private function sign(array $embedded): ?string
    {
        $key = $this->searchKey();
        $client = $this->client()->getClient();

        if ($key === null || $client === null) {
            return null;
        }

        try {
            return $client->keys->generateScopedSearchKey($key, $embedded);
        } catch (Throwable $e) {
            Craft::error('Could not make a scoped search key: ' . $e->getMessage(), TypesenseSync::HANDLE);

            return null;
        }
    }

    /**
     * The search-only key, or null when there is none — or when it is the admin key, since a key
     * signed with the admin key would carry admin rights into page HTML (BR-17).
     */
    private function searchKey(): ?string
    {
        $settings = $this->settings();
        $key = trim($settings->getSearchApiKey());

        if ($key === '') {
            Craft::warning('No search-only API key is set, so no scoped search key can be made.', TypesenseSync::HANDLE);

            return null;
        }

        if ($key === trim($settings->getApiKey())) {
            Craft::error('The search-only API key is the admin key; no scoped key is made from it.', TypesenseSync::HANDLE);

            return null;
        }

        return $key;
    }

    private function collection(string $handle): ?CollectionConfig
    {
        $settings = $this->settings();

        if (!$settings->isConfigured()) {
            return null;
        }

        $collection = $settings->getCollectionConfig($handle);

        if ($collection === null) {
            Craft::warning(sprintf('No Typesense collection "%s" is declared.', $handle), TypesenseSync::HANDLE);

            return null;
        }

        return $this->liveName($collection) === null ? null : $collection;
    }

    private function liveName(CollectionConfig $collection): ?string
    {
        try {
            return $collection->getName();
        } catch (Throwable $e) {
            Craft::warning($e->getMessage(), TypesenseSync::HANDLE);

            return null;
        }
    }

    /**
     * @param string[] $clauses
     */
    private function combine(array $clauses): string
    {
        $clauses = array_values(array_filter(array_map('trim', $clauses), fn(string $clause) => $clause !== ''));

        if (count($clauses) < 2) {
            return $clauses[0] ?? '';
        }

        return implode(' && ', array_map(fn(string $clause) => "($clause)", $clauses));
    }

    /**
     * @param array<mixed> $fields
     * @return string[]
     */
    private function fieldList(array $fields): array
    {
        $names = [];

        foreach ($fields as $field) {
            if (is_string($field) && trim($field) !== '') {
                $names[] = trim($field);
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function stringParam(array $params, string $name, string $handle): string
    {
        $value = $params[$name] ?? null;

        if ($value === null || is_string($value)) {
            return (string)$value;
        }

        Craft::warning(sprintf('A scoped key for "%s" was given a %s that is not a string; it was ignored.', $handle, $name), TypesenseSync::HANDLE);

        return '';
    }

    /**
     * @param array<string, mixed> $params
     */
    private function ttl(array $params): int
    {
        $ttl = $params['ttl'] ?? null;

        return is_numeric($ttl) && (int)$ttl > 0 ? (int)$ttl : self::DEFAULT_TTL;
    }

    private function settings(): Settings
    {
        return $this->plugin()->targets->getSettings();
    }

    private function client(): Client
    {
        return $this->plugin()->client;
    }

    private function plugin(): TypesenseSync
    {
        $plugin = TypesenseSync::getInstance();
        assert($plugin !== null);

        return $plugin;
    }
}
