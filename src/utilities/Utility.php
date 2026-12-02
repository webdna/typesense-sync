<?php

namespace webdna\typesensesync\utilities;

use Craft;
use craft\base\Utility as BaseUtility;
use Throwable;
use webdna\typesensesync\services\Client;
use webdna\typesensesync\services\Presets;
use webdna\typesensesync\services\Rules;
use webdna\typesensesync\services\Stopwords;
use webdna\typesensesync\TypesenseSync;

/**
 * Utilities → Typesense Sync: the connection, the config's problems, and each collection's
 * health — its alias and live version, document count and schema difference — with the actions
 * that fix what it shows.
 *
 * Everything is read live from the server, because this is the page a person opens when search
 * is wrong. So nothing here may throw: an unreachable server or a broken formatter becomes a
 * message on the page (BR-10).
 *
 * @since 1.0.0
 */
class Utility extends BaseUtility
{
    /**
     * The permission Craft derives from the utility's id; the utility's actions, the element
     * action and the edit-screen menu item all require it (BR-22).
     */
    public const PERMISSION = 'utility:typesense-sync';

    public static function displayName(): string
    {
        return Craft::t('typesense-sync', 'Typesense Sync');
    }

    public static function id(): string
    {
        return 'typesense-sync';
    }

    public static function icon(): ?string
    {
        return 'magnifying-glass';
    }

    public static function contentHtml(): string
    {
        return Craft::$app->getView()->renderTemplate('typesense-sync/_utility.twig', self::variables());
    }

    /**
     * What the utility shows, as data. Public so it can be tested without rendering.
     *
     * `state` is one of `unconfigured` (no host or admin key), `unreachable` (the server did not
     * answer, or is older than 30.0), `empty` (connected, nothing declared) or `ready`. Once
     * `ready`, `analytics` holds each declared rule's state, or null while analytics is off, and
     * each collection its rule and synonym sets' states (`sets`, BR-14) and the sets linked to it
     * that the plugin does not own (`alsoLinked`, BR-3), its declared presets' states (`presets`),
     * the presets under its name it does not declare (`unmanagedPresets`, BR-8) and its stopword
     * pick (`pick`: none, set or missing, insights BR-5; null when it could not be read), and
     * for a collection searching by meaning its one line (`semantic`, semantic BR-15; null
     * otherwise).
     * `stopwords` says whether the shipped `common_en` is on the server (`shipped`, insights BR-4)
     * or why that could not be read (`error`). `orphans` counts the rows kept for collections no
     * longer declared (BR-21), in every state. `trials` names the semantic trial collections left
     * on the server (semantic TN-6), once it answers.
     *
     * @return array<string, mixed>
     */
    public static function variables(): array
    {
        $plugin = TypesenseSync::getInstance();
        assert($plugin !== null);
        $settings = $plugin->targets->getSettings();

        $variables = [
            'state' => 'unconfigured',
            'version' => null,
            'connectionProblems' => [],
            'problems' => $settings->getProblems(),
            'warnings' => $settings->getWarnings(),
            'collections' => [],
            'analytics' => null,
            'stopwords' => null,
            'orphans' => [],
            'trials' => [],
        ];

        // Read from Craft's own tables, so listed whatever the connection (BR-21).
        try {
            $variables['orphans'] = $plugin->rules->orphans();
        } catch (Throwable $e) {
            Craft::warning(sprintf('Could not list orphaned rules: %s', $e->getMessage()), TypesenseSync::HANDLE);
        }

        if (!$settings->isConfigured()) {
            return $variables;
        }

        $connection = $plugin->client->testConnection();
        $variables['version'] = $connection['version'];
        $variables['connectionProblems'] = $connection['problems'];

        // A search-key problem is shown, but the collections can still be worked on; a server that
        // did not answer, or is too old, cannot (BR-24).
        if ($connection['version'] === null || Client::versionProblem($connection['version']) !== null) {
            $variables['state'] = 'unreachable';

            return $variables;
        }

        $handles = array_keys($settings->getCollectionConfigs());
        $variables['state'] = $handles === [] ? 'empty' : 'ready';
        $variables['trials'] = $plugin->semantic->leftoverTrials();

        // One read of every set for the shipped one and every pick.
        $picks = [];

        try {
            $sets = $plugin->stopwords->getSets();
            $picks = $plugin->stopwords->states($sets);
            $variables['stopwords'] = ['shipped' => isset($sets[Stopwords::COMMON_EN]), 'error' => null];
        } catch (Throwable $e) {
            $variables['stopwords'] = ['shipped' => null, 'error' => $e->getMessage()];
        }

        foreach ($handles as $handle) {
            $variables['collections'][] = self::describeCollection($handle) + ['pick' => $picks[$handle] ?? null];
        }

        $variables['analytics'] = self::describeAnalytics();

        return $variables;
    }

    /**
     * Each declared analytics rule against the server, or null while analytics is off or nothing
     * is declared. Read-only: rules are applied from the console (`analytics/apply`), where the
     * events key they may need is also made.
     *
     * @return array{rules: list<array<string, mixed>>, retired: string[], unmanaged: string[], error: string|null}|null
     */
    private static function describeAnalytics(): ?array
    {
        $plugin = TypesenseSync::getInstance();
        assert($plugin !== null);

        if (!$plugin->analytics->isEnabled() && !$plugin->analytics->hasRetired()) {
            return null;
        }

        try {
            $diff = $plugin->analytics->diff();

            return ['rules' => array_values($diff['rules']), 'retired' => $diff['retired'], 'unmanaged' => $diff['unmanaged'], 'error' => null];
        } catch (Throwable $e) {
            // A server without analytics switched on refuses the read; say so on the page.
            return ['rules' => [], 'retired' => [], 'unmanaged' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function describeCollection(string $handle): array
    {
        $plugin = TypesenseSync::getInstance();
        assert($plugin !== null);
        $config = $plugin->targets->getSettings()->getCollectionConfig($handle);

        $row = [
            'handle' => $handle,
            'alias' => $config?->getName() ?? '',
            'fieldCount' => 0,
            'diff' => null,
            'dependants' => [],
            'sets' => [],
            'setsBehind' => false,
            'alsoLinked' => [],
            'presets' => [],
            'unmanagedPresets' => [],
            // Semantic BR-15: one line for a collection searching by meaning, null otherwise.
            'semantic' => $config?->semantic?->describe(),
            'error' => null,
        ];

        try {
            $row['fieldCount'] = count($plugin->collections->getDesiredFields($handle));
            $row['diff'] = $plugin->collections->diff($handle);
            $row['dependants'] = $plugin->collections->getDependants($handle);
            $row['alsoLinked'] = $row['diff']['foreignLinks'];
        } catch (Throwable $e) {
            // A field conflict, a failing formatter or a cycle shows on its own row, not as an
            // error page.
            $row['error'] = $e->getMessage();
        }

        try {
            $row['sets'] = [];

            foreach ($plugin->rules->state($handle) as $kind => $set) {
                $row['sets'][$kind] = $set + ['description' => Rules::describeState($set)];
            }

            $row['setsBehind'] = array_filter($row['sets'], fn(array $set) => in_array($set['state'], [Rules::STATE_NOT_LIVE, Rules::STATE_OUT_OF_STEP], true)) !== [];
        } catch (Throwable $e) {
            $row['error'] ??= $e->getMessage();
        }

        // BR-8: read only. A preset that is missing or differs offers Apply, which pushes it.
        try {
            $presets = $plugin->presets->state($handle);

            foreach ($presets['presets'] as $preset) {
                $row['presets'][] = $preset + ['description' => Presets::describeState($preset['state'])];
            }

            $row['unmanagedPresets'] = $presets['unmanaged'];

            if (array_filter($row['presets'], fn(array $preset) => in_array($preset['state'], [Presets::STATE_MISSING, Presets::STATE_DIFFERS], true)) !== []) {
                $row['setsBehind'] = true;
            }
        } catch (Throwable $e) {
            $row['error'] ??= $e->getMessage();
        }

        return $row;
    }
}
