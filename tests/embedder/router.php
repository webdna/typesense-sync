<?php

declare(strict_types=1);

/**
 * Stub embedder (semantic search spec §7, test data): an OpenAI-compatible embeddings service for
 * the integration suite, so the provider route, the key scrubbing and the refusals are exercised
 * without a model download or a real account. Served by `php -S` (the `embedder` service in
 * docker-compose.yml); Typesense reaches it as `http://embedder:8000`.
 *
 * The provider:
 *   POST /v1/embeddings   {"model": "...", "input": "text" | ["text", ...]}, `Authorization: Bearer <key>`
 *     - a key not in STUB_KEYS (default `stub-key,stub-key-2`) → 401, and the message ECHOES THE KEY,
 *       as OpenAI's does, so the scrubber (BR-4) has something to scrub;
 *     - model `unknown-model` → 404 `model_not_found`;
 *     - otherwise one deterministic vector per input: a hashed bag of words, STUB_DIM wide (default
 *       32), unit length. Same words, same vector, whatever their order.
 *
 * The switches and the log (state is files under /tmp/embedder, shared by every worker):
 *   GET    /_stub/calls    {"calls": [{t, path, key, model, n, first}, ...]} - every embeddings call,
 *                          refused ones included, `n` the number of inputs (TS-4: "one validation
 *                          call", "no re-embedding", "reach the stub with the new key").
 *   DELETE /_stub/calls    empties the log and the accepted-call count.
 *   GET    /_stub/config   the switches.
 *   PUT    /_stub/config   {"delay": seconds per call (TN-7), "failAfter": accepted calls that succeed
 *                          before every later one answers 500 (0 = never), "down": true → every call
 *                          answers 503 (TN-10)}. Keys left out keep their value.
 *   DELETE /_stub/config   back to no delay, no failure, up.
 *   GET    /               "ok" (health).
 */

const STATE_DIR = '/tmp/embedder';
const DEFAULTS = ['delay' => 0.0, 'failAfter' => 0, 'down' => false];

if (!is_dir(STATE_DIR)) {
    @mkdir(STATE_DIR, 0777, true);
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = (string)parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($path === '/' && $method === 'GET') {
    header('Content-Type: text/plain');
    echo 'ok';
    return;
}

if ($path === '/_stub/calls') {
    if ($method === 'DELETE') {
        withLock(function(): void {
            file_put_contents(STATE_DIR . '/calls.jsonl', '');
            file_put_contents(STATE_DIR . '/count', '0');
        });
        respond(200, ['calls' => []]);
        return;
    }
    $calls = [];
    foreach (file(STATE_DIR . '/calls.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $calls[] = json_decode($line, true);
    }
    respond(200, ['calls' => $calls]);
    return;
}

if ($path === '/_stub/config') {
    if ($method === 'DELETE') {
        @unlink(STATE_DIR . '/config.json');
    } elseif ($method === 'PUT' || $method === 'POST') {
        $body = json_decode((string)file_get_contents('php://input'), true);
        $config = array_merge(config(), array_intersect_key(is_array($body) ? $body : [], DEFAULTS));
        file_put_contents(STATE_DIR . '/config.json', json_encode([
            'delay' => (float)$config['delay'],
            'failAfter' => (int)$config['failAfter'],
            'down' => (bool)$config['down'],
        ]));
    }
    respond(200, config());
    return;
}

if ($method !== 'POST' || !str_ends_with($path, '/embeddings')) {
    respond(404, ['error' => ['message' => "No route for $method $path", 'type' => 'invalid_request_error']]);
    return;
}

$body = json_decode((string)file_get_contents('php://input'), true);
$body = is_array($body) ? $body : [];
$inputs = $body['input'] ?? [];
$inputs = array_values(array_map('strval', is_array($inputs) ? $inputs : [$inputs]));
$model = isset($body['model']) ? (string)$body['model'] : null;
$auth = (string)($_SERVER['HTTP_AUTHORIZATION'] ?? '');
$key = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : $auth;

withLock(function() use ($path, $key, $model, $inputs): void {
    file_put_contents(STATE_DIR . '/calls.jsonl', json_encode([
        't' => round(microtime(true), 3),
        'path' => $path,
        'key' => $key,
        'model' => $model,
        'n' => count($inputs),
        'first' => isset($inputs[0]) ? mb_substr($inputs[0], 0, 60) : null,
    ]) . "\n", FILE_APPEND);
});

$config = config();
$keys = array_filter(array_map('trim', explode(',', getenv('STUB_KEYS') ?: 'stub-key,stub-key-2')));

if ($config['down']) {
    respond(503, ['error' => ['message' => 'The stub embedder is down.', 'type' => 'server_error']]);
    return;
}
if (!in_array($key, $keys, true)) {
    respond(401, ['error' => [
        'message' => "Incorrect API key provided: $key. You can find your API key at https://platform.openai.com/account/api-keys.",
        'type' => 'invalid_request_error',
        'code' => 'invalid_api_key',
    ]]);
    return;
}
if ($model === 'unknown-model') {
    respond(404, ['error' => [
        'message' => 'The model `unknown-model` does not exist or you do not have access to it.',
        'type' => 'invalid_request_error',
        'code' => 'model_not_found',
    ]]);
    return;
}

$count = withLock(function(): int {
    $count = (int)@file_get_contents(STATE_DIR . '/count') + 1;
    file_put_contents(STATE_DIR . '/count', (string)$count);
    return $count;
});
if ($config['failAfter'] > 0 && $count > $config['failAfter']) {
    respond(500, ['error' => ['message' => 'The stub embedder failed (failAfter).', 'type' => 'server_error']]);
    return;
}
if ($config['delay'] > 0) {
    usleep((int)($config['delay'] * 1_000_000));
}

$dim = max(2, (int)(getenv('STUB_DIM') ?: 32));
$data = [];
foreach ($inputs as $i => $text) {
    $data[] = ['object' => 'embedding', 'index' => $i, 'embedding' => vector($text, $dim)];
}
respond(200, [
    'object' => 'list',
    'data' => $data,
    'model' => $model,
    'usage' => ['prompt_tokens' => count($inputs), 'total_tokens' => count($inputs)],
]);

/**
 * A hashed bag of words, unit length. Text with no words points along the first axis, because a zero
 * vector has no cosine distance.
 *
 * @return list<float>
 */
function vector(string $text, int $dim): array
{
    $v = array_fill(0, $dim, 0.0);
    foreach (preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
        $v[crc32($word) % $dim] += 1.0;
    }
    $norm = sqrt(array_sum(array_map(fn(float $x): float => $x * $x, $v)));
    if ($norm == 0.0) {
        $v[0] = 1.0;
        return $v;
    }
    return array_map(fn(float $x): float => $x / $norm, $v);
}

/**
 * @return array{delay: float, failAfter: int, down: bool}
 */
function config(): array
{
    $stored = json_decode((string)@file_get_contents(STATE_DIR . '/config.json'), true);
    $config = array_merge(DEFAULTS, is_array($stored) ? $stored : []);
    return ['delay' => (float)$config['delay'], 'failAfter' => (int)$config['failAfter'], 'down' => (bool)$config['down']];
}

/**
 * Runs $fn holding an exclusive lock, so parallel workers neither interleave log lines nor lose a count.
 *
 * @template T
 * @param callable(): T $fn
 * @return T
 */
function withLock(callable $fn): mixed
{
    $handle = fopen(STATE_DIR . '/lock', 'c');
    if ($handle === false) {
        return $fn();
    }
    flock($handle, LOCK_EX);
    try {
        return $fn();
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

/**
 * @param array<string, mixed> $body
 */
function respond(int $status, array $body): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($body);
}
