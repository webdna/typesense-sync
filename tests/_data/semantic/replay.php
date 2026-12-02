<?php
/**
 * The semantic search replay (spec 2026-11-06-semantic-search.md, TS-5): runs every search in a
 * replay file through a key the plugin signs, as a site's page does, and saves the hits. Not part
 * of any suite: it runs inside a real Craft site with the plugin installed (craft5 for task 6.1,
 * a copy of a client's site before their switch-on, Appendix A row 1).
 *
 *   php replay.php <collection handle> <replay.json> <out.json> [per page]
 *
 * CRAFT_BOOTSTRAP names the site's bootstrap file (default /var/www/html/bootstrap.php, DDEV's).
 * The page sends only `q` (and `per_page` when given): everything else comes from the key, so the
 * replay sees what a visitor sees. Each hit keeps its `text_match` (0 when only meaning found it)
 * and its `vector_distance` (absent when the collection has no meaning field), which is what
 * tuning a threshold needs: one run with `distanceThreshold: null` shows what any threshold would
 * drop (a hit with no word match and a distance above it).
 */

use webdna\typesensesync\TypesenseSync;

[, $handle, $replayFile, $outFile] = $argv + [null, null, null, null];
$perPage = isset($argv[4]) ? (int)$argv[4] : null;

if ($handle === null || $replayFile === null || $outFile === null) {
    fwrite(STDERR, "usage: php replay.php <collection handle> <replay.json> <out.json> [per page]\n");
    exit(2);
}

require getenv('CRAFT_BOOTSTRAP') ?: '/var/www/html/bootstrap.php';
$app = require CRAFT_VENDOR_PATH . '/craftcms/cms/bootstrap/console.php';

$plugin = TypesenseSync::getInstance();
$replay = json_decode((string)file_get_contents($replayFile), true, 512, JSON_THROW_ON_ERROR);
$key = $plugin->search->scopedKey($handle, ['ttl' => 600]);
$name = $plugin->search->collectionName($handle);

if ($key === null || $name === null) {
    fwrite(STDERR, "No key or no collection for \"$handle\": check the plugin's settings.\n");
    exit(1);
}

$client = $plugin->client->createClient($plugin->getSettings(), 0, $key);
$out = ['collection' => $name, 'ranAt' => date('c'), 'meaning' => null, 'searches' => []];

foreach (['failed', 'succeeded', 'nonsense'] as $list) {
    foreach ($replay[$list] ?? [] as $q) {
        $params = ['q' => $q] + ($perPage !== null ? ['per_page' => $perPage] : []);
        $result = $client->collections[$name]->documents->search($params);
        $out['searches'][] = [
            'list' => $list,
            'q' => $q,
            'found' => (int)$result['found'],
            'hits' => array_map(static fn(array $hit) => array_filter([
                'title' => $hit['document']['title'] ?? $hit['document']['id'],
                'text_match' => (int)($hit['text_match'] ?? 0),
                'vector_distance' => isset($hit['vector_distance']) ? round((float)$hit['vector_distance'], 4) : null,
            ], static fn($v) => $v !== null), $result['hits'] ?? []),
        ];
    }
}

// Whether meaning took part: only a blended search gives a hit a distance.
$out['meaning'] = array_filter($out['searches'], static fn(array $s) => array_filter($s['hits'], static fn(array $h) => isset($h['vector_distance'])) !== []) !== [];

file_put_contents($outFile, json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
echo count($out['searches']), " searches -> $outFile\n";
