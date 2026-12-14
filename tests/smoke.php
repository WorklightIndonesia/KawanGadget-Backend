<?php
declare(strict_types=1);

// Usage: BASE_URL=http://127.0.0.1:8080 SMOKE_ADMIN_PASS=... php tests/smoke.php
// Re-runnable: lockout checks use a random nonexistent username.
$base = rtrim(getenv('BASE_URL') ?: 'http://127.0.0.1:8080', '/');
$adminUser = getenv('SMOKE_ADMIN_USER') ?: 'admin';
$adminPass = getenv('SMOKE_ADMIN_PASS') ?: '';

$fails = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : " — {$detail}") . "\n";
    $fails += $ok ? 0 : 1;
}

/** @return array{status:int, headers:array<string,string>, body:?array, raw:string} */
function req(string $method, string $path, ?string $body = null, array $headers = []): array
{
    global $base;
    $h = [];
    $ch = curl_init($base . $path);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$h): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $h[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return ['status' => $status, 'headers' => $h, 'body' => json_decode($raw, true), 'raw' => $raw];
}

echo "Smoke against {$base}\n";

// --- health & envelope ---
$r = req('GET', '/v1/health');
check('health 200', $r['status'] === 200, $r['raw']);
check('health data.status=ok', ($r['body']['data']['status'] ?? null) === 'ok');
check('empty meta encodes as {}', str_contains($r['raw'], '"meta":{}'), $r['raw']);
check('X-Request-Id header present', isset($r['headers']['x-request-id']));

$r = req('GET', '/v1/health', null, ['X-Request-Id: smoke-req-12345678']);
check('incoming X-Request-Id echoed', ($r['headers']['x-request-id'] ?? '') === 'smoke-req-12345678');

$r = req('GET', '/v1/does-not-exist');
check('unknown route 404 NOT_FOUND', $r['status'] === 404 && ($r['body']['error']['code'] ?? '') === 'NOT_FOUND', $r['raw']);
check('error has request_id + fields {}', isset($r['body']['request_id']) && str_contains($r['raw'], '"fields":{}'), $r['raw']);

$r = req('GET', '/v1/staff/login');
check('wrong method 405', $r['status'] === 405, $r['raw']);

// --- input validation ---
$r = req('POST', '/v1/staff/login', '{bad json');
check('invalid JSON 400', $r['status'] === 400 && ($r['body']['error']['code'] ?? '') === 'INVALID_JSON', $r['raw']);
$r = req('POST', '/v1/staff/login', '{}');
check('missing fields 422 with fields', $r['status'] === 422 && isset($r['body']['error']['fields']['username'], $r['body']['error']['fields']['password']), $r['raw']);

// --- staff login / logout ---
if ($adminPass === '') {
    check('SMOKE_ADMIN_PASS set', false, 'export the admin password printed by seed_dev.php');
} else {
    $r = req('POST', '/v1/staff/login', json_encode(['username' => $adminUser, 'password' => $adminPass]));
    $token = $r['body']['data']['token'] ?? '';
    check('admin login 200', $r['status'] === 200, $r['raw']);
    check('token is 64 hex', (bool) preg_match('/^[a-f0-9]{64}$/', $token));
    check('expires_at is ISO UTC (Z)', (bool) preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $r['body']['data']['expires_at'] ?? ''));
    check('role admin', ($r['body']['data']['staff']['role'] ?? '') === 'admin');

    $r = req('POST', '/v1/staff/logout');
    check('logout without token 401', $r['status'] === 401 && ($r['body']['error']['code'] ?? '') === 'UNAUTHENTICATED', $r['raw']);

    $r = req('POST', '/v1/staff/logout', null, ["Authorization: Bearer {$token}"]);
    check('logout 200', $r['status'] === 200, $r['raw']);
    $r = req('POST', '/v1/staff/logout', null, ["Authorization: Bearer {$token}"]);
    check('token rejected after logout', $r['status'] === 401, $r['raw']);
}

// --- rate limit: 5 failures per 15 min per username, then 429 ---
$ghost = 'smoke_' . bin2hex(random_bytes(4));
$codes = [];
for ($i = 0; $i < 6; $i++) {
    $r = req('POST', '/v1/staff/login', json_encode(['username' => $ghost, 'password' => 'wrong-password']));
    $codes[] = $r['status'];
}
check('5x 401 then 429', $codes === [401, 401, 401, 401, 401, 429], implode(',', $codes));

// --- CORS ---
$r = req('OPTIONS', '/v1/health', null, ['Origin: https://kawangadget.id', 'Access-Control-Request-Method: GET']);
check('preflight allowed origin 204 + ACAO', $r['status'] === 204 && ($r['headers']['access-control-allow-origin'] ?? '') === 'https://kawangadget.id', (string) $r['status']);
$r = req('GET', '/v1/health', null, ['Origin: https://evil.example']);
check('foreign origin gets no ACAO', !isset($r['headers']['access-control-allow-origin']));

echo $fails ? "\n{$fails} check(s) FAILED\n" : "\nAll checks passed\n";
exit($fails ? 1 : 0);
