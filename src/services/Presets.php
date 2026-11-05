<?php

namespace webdna\typesensesync\services;

use Craft;
use craft\base\Component;
use Throwable;
use Typesense\Client as TypesenseClient;
use webdna\typesensesync\errors\SyncException;
use webdna\typesensesync\models\CollectionConfig;
use webdna\typesensesync\models\Settings;
use webdna\typesensesync\TypesenseSync;

/**
 * Search presets: a collection's search settings, declared once in config and pushed to Typesense
 * (BR-8), then named by every scoped key for the collection (BR-10, `Search::scopedKeyParams()`).
 *
 * Each preset is `<live name>_<handle>` on the server, so apply touches only what this site
 * declared. A preset on the server under the collection's live name that is not declared is
 * listed as unmanaged and never deleted, not even when it was declared once and has since been
 * removed from config.
 *
 * Typesense keeps a preset exactly as sent and reads it back with its keys sorted (30.0, probed
 * 5 Nov 2026), so a comparison sorts the keys and compares each value as text. A key naming a
 * preset that does not exist searches without one, silently, so a missing preset shows only here.
 *
 * @since 1.2.0
 */
class Presets extends Component
{
    /**
     * The preset on the server says what is declared.
     */
    public const STATE_IN_STEP = 'in-step';

    /**
     * The preset on the server says something else; apply replaces it.
     */
    public const STATE_DIFFERS = 'differs';

    /**
     * The preset is not on the server; apply creates it.
     */
    public const STATE_MISSING = 'missing';

    /**
     * The declaration breaks BR-9, so it is never pushed. `Settings::getProblems()` names why.
     */
    public const STATE_REFUSED = 'refused';

    /**
     * The preset was created.
     */
    public const ACTION_CREATE = 'create';

    /**
     * The preset existed but said something else, and was replaced.
     */
    public const ACTION_REPLACE = 'replace';

    /**
     * The preset already says what is declared.
     */
    public const ACTION_NONE = 'none';

    /**
     * The declaration breaks BR-9; nothing was sent for it.
     */
    public const ACTION_REFUSED = 'refused';

    /**
     * Each preset the collection declares against the server, and the presets under its live name
     * that it does not declare.
     *
     * @return array{presets: array<string, array{handle: string, name: string, state: string, problems: string[]}>, unmanaged: string[]}
     * @throws SyncException when the server cannot be asked.
     */
    public function state(string $handle): array
    {
        $collection = $this->collection($handle);

        if ($collection === null) {
            return ['presets' => [], 'unmanaged' => []];
        }

        $live = $this->livePresets();
        $valid = $collection->getValidPresets();
        $problems = $collection->presetProblems();
        $rows = [];

        foreach (array_keys($collection->presets) as $preset) {
            $preset = (string)$preset;
            $name = $collection->getPresetName($preset);

            $rows[$preset] = [
                'handle' => $preset,
                'name' => $name,
                'state' => match (true) {
                    !isset($valid[$preset]) => self::STATE_REFUSED,
                    !array_key_exists($name, $live) => self::STATE_MISSING,
                    self::matches($live[$name], $valid[$preset]) => self::STATE_IN_STEP,
                    default => self::STATE_DIFFERS,
                },
                'problems' => $problems[$preset] ?? [],
            ];
        }

        return ['presets' => $rows, 'unmanaged' => $this->unmanaged($collection, array_keys($live))];
    }

    /**
     * A preset's state in words, for status and the utility.
     */
    public static function describeState(string $state): string
    {
        return match ($state) {
            self::STATE_IN_STEP => Craft::t('typesense-sync', 'in step'),
            self::STATE_DIFFERS => Craft::t('typesense-sync', 'differs from config; apply pushes it'),
            self::STATE_MISSING => Craft::t('typesense-sync', 'not on the server; apply pushes it'),
            default => Craft::t('typesense-sync', 'not pushed: the config has a problem'),
        };
    }

    /**
     * Push each declared preset that is missing or differs. One already in step is left alone, so
     * a second run changes nothing, and one breaking BR-9 is never sent.
     *
     * @return list<array{handle: string, name: string, action: string, message: string}>
     * @throws SyncException when the server cannot be asked or refuses a write.
     */
    public function apply(string $handle, bool $dryRun = false): array
    {
        $collection = $this->collection($handle);

        if ($collection === null || $collection->presets === []) {
            return [];
        }

        $live = $this->livePresets();
        $valid = $collection->getValidPresets();
        $results = [];

        foreach (array_keys($collection->presets) as $preset) {
            $preset = (string)$preset;
            $name = $collection->getPresetName($preset);

            if (!isset($valid[$preset])) {
                $results[] = ['handle' => $preset, 'name' => $name, 'action' => self::ACTION_REFUSED, 'message' => Craft::t('typesense-sync', '{name} was not pushed: {reason}', [
                    'name' => $name,
                    'reason' => implode(' ', $collection->presetProblems()[$preset] ?? []),
                ])];
                continue;
            }

            $value = $valid[$preset];

            if (array_key_exists($name, $live) && self::matches($live[$name], $value)) {
                $results[] = ['handle' => $preset, 'name' => $name, 'action' => self::ACTION_NONE, 'message' => Craft::t('typesense-sync', '{name} is up to date.', ['name' => $name])];
                continue;
            }

            $action = array_key_exists($name, $live) ? self::ACTION_REPLACE : self::ACTION_CREATE;

            if ($dryRun) {
                $results[] = ['handle' => $preset, 'name' => $name, 'action' => $action, 'message' => Craft::t('typesense-sync', $action === self::ACTION_CREATE ? 'Would create {name}: {payload}' : 'Would replace {name}: {payload}', [
                    'name' => $name,
                    'payload' => json_encode(['value' => $value], JSON_UNESCAPED_SLASHES),
                ])];
                continue;
            }

            try {
                $this->client()->presets->upsert($name, ['value' => $value]);
            } catch (Throwable $e) {
                throw $this->failure(Craft::t('typesense-sync', 'Could not write preset "{name}"', ['name' => $name]), $e);
            }

            $results[] = ['handle' => $preset, 'name' => $name, 'action' => $action, 'message' => Craft::t('typesense-sync', $action === self::ACTION_CREATE ? 'Created {name}.' : 'Replaced {name}.', ['name' => $name])];
        }

        return $results;
    }

    /**
     * Every preset on the server, ours or not: its value by name.
     *
     * @return array<string, mixed>
     * @throws SyncException
     */
    public function livePresets(): array
    {
        try {
            $presets = $this->client()->presets->retrieve();
        } catch (Throwable $e) {
            throw $this->failure('Could not list the presets', $e);
        }

        $byName = [];

        foreach ((array)($presets['presets'] ?? []) as $preset) {
            if (is_array($preset) && is_string($preset['name'] ?? null)) {
                $byName[$preset['name']] = $preset['value'] ?? null;
            }
        }

        return $byName;
    }

    /**
     * Whether a live preset's value says what is declared: the same parameters, each value the
     * same as text, in any order.
     *
     * @param array<string, scalar> $wanted
     */
    public static function matches(mixed $live, array $wanted): bool
    {
        return is_array($live) && self::normalise($live) === self::normalise($wanted);
    }

    /**
     * A preset value in the one form two are compared in: keys sorted, each scalar as text,
     * `true` / `false` spelled out. Anything else is JSON, so it can only match itself.
     *
     * @param array<mixed> $value
     * @return array<string, string>
     */
    public static function normalise(array $value): array
    {
        $normal = [];

        foreach ($value as $key => $setting) {
            $normal[(string)$key] = match (true) {
                is_bool($setting) => $setting ? 'true' : 'false',
                is_scalar($setting) => (string)$setting,
                default => (string)json_encode($setting),
            };
        }

        ksort($normal);

        return $normal;
    }

    /**
     * The presets named under the collection's live name that it does not declare. A name under
     * a longer declared live name (`content_pages_…` beside `content`) is that collection's, and
     * none of a declared preset's names is ever listed.
     *
     * @param string[] $names Every preset name on the server.
     * @return string[]
     */
    private function unmanaged(CollectionConfig $collection, array $names): array
    {
        $alias = $collection->getName();
        $others = [];
        $declared = [];

        foreach ($this->settings()->getCollectionConfigs() as $config) {
            if (!$config->hasName()) {
                continue;
            }

            foreach (array_keys($config->presets) as $preset) {
                $declared[] = $config->getPresetName((string)$preset);
            }

            if ($config->handle !== $collection->handle && str_starts_with($config->getName(), $alias . '_')) {
                $others[] = $config->getName() . '_';
            }
        }

        $unmanaged = array_filter($names, function(string $name) use ($alias, $others, $declared) {
            if (!str_starts_with($name, $alias . '_') || in_array($name, $declared, true)) {
                return false;
            }

            foreach ($others as $prefix) {
                if (str_starts_with($name, $prefix)) {
                    return false;
                }
            }

            return true;
        });

        sort($unmanaged);

        return $unmanaged;
    }

    private function collection(string $handle): ?CollectionConfig
    {
        $collection = $this->settings()->getCollectionConfig($handle);

        return $collection !== null && $collection->hasName() ? $collection : null;
    }

    private function failure(string $what, Throwable $e): SyncException
    {
        $message = sprintf('%s: %s', $what, $e->getMessage());
        Craft::error($message, TypesenseSync::HANDLE);

        return new SyncException($message, 0, $e);
    }

    /**
     * @throws SyncException
     */
    private function client(): TypesenseClient
    {
        return TypesenseSync::getInstance()->client->getClient()
            ?? throw new SyncException(Craft::t('typesense-sync', 'Typesense is not configured: set a host and an admin API key.'));
    }

    private function settings(): Settings
    {
        return TypesenseSync::getInstance()->targets->getSettings();
    }
}
