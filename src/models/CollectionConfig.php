<?php

namespace webdna\typesensesync\models;

use Craft;
use craft\base\Model;
use craft\helpers\App;
use yii\base\InvalidConfigException;

/**
 * One Typesense collection, as declared in `config/typesense-sync.php`.
 *
 * The handle (`content`) is stable and is what sources route to. The live name is the explicit,
 * env-aware `name` when one is given, else the collection prefix plus the handle (BR-3). The live
 * name is always an alias, pointing at a versioned physical collection (`<name>_1`, `_2`, …), so
 * a rebuild can fill the next version while the current one keeps answering.
 *
 * @since 1.0.0
 */
class CollectionConfig extends Model
{
    /**
     * Keys a collection may carry in `config/typesense-sync.php`.
     */
    public const KEYS = ['name', 'typeField', 'schema', 'defaultSortingField', 'enableNestedFields', 'counters', 'presets', 'insights', 'search', 'semantic'];

    /**
     * The field a BaseFormatter writes the document type into unless the collection names another.
     */
    public const DEFAULT_TYPE_FIELD = 'type';

    /**
     * The other fields a BaseFormatter writes on every document, which the type cannot share.
     */
    public const BASE_FIELDS = ['id', 'title', 'url', 'priority', 'postDate', 'expiryDate', 'keywords'];

    /**
     * Keys the collection's `search` array may carry.
     */
    public const SEARCH_KEYS = ['publicationWindow', 'excludeFields', 'preset'];

    /**
     * Search parameters a preset may not set (BR-9): the plugin or the request owns them, and
     * `searches` makes a multi-search preset, which a collection's preset is not.
     */
    public const PRESET_RESERVED = ['collection', 'q', 'filter_by', 'exclude_fields', 'expires_at', 'stopwords', 'preset', 'searches'];

    /**
     * What a preset handle may be made of. It becomes part of the preset's name on the server.
     */
    public const PRESET_HANDLE_PATTERN = '/^[A-Za-z0-9_-]+$/';

    public string $handle = '';

    /**
     * Explicit live name, or an `$ENV_VAR` reference to one. Null derives it from the prefix.
     */
    public ?string $name = null;

    /**
     * Collection prefix from the plugin settings, already resolved.
     */
    public string $prefix = '';

    /**
     * The field a BaseFormatter writes the document type into. A collection names another when
     * its documents already use `type` for something else. Not env-aware: it changes the schema.
     */
    public string $typeField = self::DEFAULT_TYPE_FIELD;

    /**
     * Field definitions added on top of the union of the formatters' schemas.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $schema = [];

    /**
     * Typesense `default_sorting_field`. An alter cannot change it; only a recreate can.
     */
    public ?string $defaultSortingField = null;

    /**
     * Typesense `enable_nested_fields`.
     */
    public bool $enableNestedFields = true;

    /**
     * Fields whose live values a reindex carries over rather than resetting (BR-14).
     *
     * @var string[]
     */
    public array $counters = [];

    /**
     * Whether a scoped key limits this collection to its publication window (BR-18).
     */
    public bool $publicationWindow = true;

    /**
     * Fields a scoped key never returns (BR-18).
     *
     * @var string[]
     */
    public array $excludeFields = [];

    /**
     * Named search settings, each pushed as `<live name>_<handle>` (BR-8), as declared: checked by
     * presetProblems(), never cleaned up here.
     *
     * @var array<mixed>
     */
    public array $presets = [];

    /**
     * The preset every scoped key for this collection embeds (BR-10), or null for none.
     */
    public ?string $preset = null;

    /**
     * Whether the plugin declares the two insights analytics rules for this collection (BR-11).
     */
    public bool $insights = false;

    /**
     * Search by meaning (semantic search spec §4), or null when the collection searches by words
     * only. Built as declared; Settings::getProblems() decides whether it can be used.
     *
     * @since 1.3.0
     */
    public ?SemanticConfig $semantic = null;

    /**
     * Whether a live name can be resolved: an explicit name must not resolve to empty.
     */
    public function hasName(): bool
    {
        return $this->name === null || $this->name === '' || $this->resolvedName() !== '';
    }

    /**
     * The live (alias) name that search uses.
     *
     * @throws InvalidConfigException if an explicit name resolves to nothing.
     */
    public function getName(): string
    {
        if ($this->name === null || $this->name === '') {
            return $this->prefix . $this->handle;
        }

        $name = $this->resolvedName();

        if ($name === '') {
            throw new InvalidConfigException(Craft::t('typesense-sync', 'Typesense collection "{collection}" is named "{name}", which resolves to nothing.', [
                'collection' => $this->handle,
                'name' => (string)$this->name,
            ]));
        }

        return $name;
    }

    /**
     * The physical collection behind the alias for a version, e.g. `content_2`.
     */
    public function getVersionedName(int $version): string
    {
        return $this->getName() . '_' . $version;
    }

    /**
     * The version encoded in a physical collection name, or null if the name is not one of this
     * collection's versions.
     */
    public function getVersionFromName(string $name): ?int
    {
        $pattern = '/^' . preg_quote($this->getName(), '/') . '_(\d+)$/';

        return preg_match($pattern, $name, $matches) ? (int)$matches[1] : null;
    }

    /**
     * A declared preset's name on the server: the live name plus its handle, e.g. `content_default`.
     */
    public function getPresetName(string $handle): string
    {
        return $this->getName() . '_' . $handle;
    }

    /**
     * Whether a preset by this handle is declared, valid or not.
     */
    public function hasPreset(string $handle): bool
    {
        return array_key_exists($handle, $this->presets);
    }

    /**
     * Why each declared preset cannot be pushed (BR-9), by handle; a valid one is not listed.
     * A preset must be a map of search parameters to scalar values, and may not set any of
     * PRESET_RESERVED.
     *
     * @return array<string, string[]>
     */
    public function presetProblems(): array
    {
        $problems = [];

        foreach ($this->presets as $handle => $value) {
            $handle = (string)$handle;
            $reasons = [];

            if (!preg_match(self::PRESET_HANDLE_PATTERN, $handle)) {
                $reasons[] = Craft::t('typesense-sync', 'Collection "{collection}" declares a preset "{preset}"; a preset handle is letters, digits, "-" and "_" only.', [
                    'collection' => $this->handle,
                    'preset' => $handle,
                ]);
            }

            if (!is_array($value) || ($value !== [] && array_is_list($value))) {
                $reasons[] = Craft::t('typesense-sync', 'Preset "{preset}" of collection "{collection}" must be a map of search parameters.', [
                    'collection' => $this->handle,
                    'preset' => $handle,
                ]);
                $problems[$handle] = $reasons;
                continue;
            }

            foreach ($value as $param => $setting) {
                if (in_array($param, self::PRESET_RESERVED, true)) {
                    $reasons[] = Craft::t('typesense-sync', 'Preset "{preset}" of collection "{collection}" sets "{param}", which the plugin or the search request sets.', [
                        'collection' => $this->handle,
                        'preset' => $handle,
                        'param' => $param,
                    ]);
                } elseif (!is_scalar($setting)) {
                    $reasons[] = Craft::t('typesense-sync', 'Preset "{preset}" of collection "{collection}" sets "{param}" to something other than a single value.', [
                        'collection' => $this->handle,
                        'preset' => $handle,
                        'param' => $param,
                    ]);
                }
            }

            if ($reasons !== []) {
                $problems[$handle] = $reasons;
            }
        }

        return $problems;
    }

    /**
     * The declared presets that can be pushed, by handle, each a map of search parameter to value.
     *
     * @return array<string, array<string, scalar>>
     */
    public function getValidPresets(): array
    {
        $problems = $this->presetProblems();
        $valid = [];

        foreach ($this->presets as $handle => $value) {
            if (!isset($problems[(string)$handle]) && is_array($value)) {
                /** @var array<string, scalar> $value */
                $valid[(string)$handle] = $value;
            }
        }

        return $valid;
    }

    private function resolvedName(): string
    {
        return trim((string)App::parseEnv((string)$this->name));
    }
}
