<?php
declare(strict_types=1);

// Usage: BASE_URL=http://127.0.0.1:8080 SMOKE_ADMIN_PASS=... php tests/smoke.php
// Re-runnable: lockout checks use a random nonexistent username. Per-IP limits allow about 5 runs per
// 15 minutes; after that logins return 429. Reset on dev:
//   DELETE FROM rate_limits WHERE bucket LIKE 'register_ip:%' OR bucket LIKE 'member_login_ip:%'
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

// ---------- Fase 1 ----------
/** JSON request with optional bearer token and Idempotency-Key. */
function api(string $method, string $path, ?array $body = null, string $token = '', string $idem = ''): array
{
    $h = array_merge($token !== '' ? ["Authorization: Bearer {$token}"] : [], $idem !== '' ? ["Idempotency-Key: {$idem}"] : []);
    return req($method, $path, $body === null ? null : json_encode($body), $h);
}
function is_err(array $r, int $status, string $code): bool
{
    return $r['status'] === $status && ($r['body']['error']['code'] ?? '') === $code;
}
function uuid(): string
{
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
}

// --- member auth ---
$local = '899' . random_int(10000000, 99999999);
$pin = '482913';
$r = api('POST', '/v1/auth/register', ['name' => '', 'phone' => '12', 'pin' => '1234', 'birth_date' => '2020-02-31']);
check('register validation lists every field', $r['status'] === 422 && count($r['body']['error']['fields']) === 4, $r['raw']);
$r = api('POST', '/v1/auth/register', ['name' => 'Smoke Member', 'phone' => "0{$local}", 'pin' => $pin, 'birth_date' => '1995-05-20']);
$member = $r['body']['data']['member'] ?? [];
$mt = $r['body']['data']['token'] ?? '';
$barcode = $member['barcode_token'] ?? '';
check('register 201 with token', $r['status'] === 201 && strlen($mt) === 64, $r['raw']);
check('phone normalized to 62', ($member['phone'] ?? '') === "62{$local}");
check('barcode is KGB- + 20 characters', (bool) preg_match('/^KGB-[A-Z2-9]{20}$/', $barcode));
check('member_no is KG######', (bool) preg_match('/^KG\d{6}$/', $member['member_no'] ?? ''));
check('same phone again 409', is_err(api('POST', '/v1/auth/register', ['name' => 'X', 'phone' => "+62{$local}", 'pin' => $pin]), 409, 'PHONE_TAKEN'));
check('OTP routes do not exist', api('POST', '/v1/auth/otp')['status'] === 404 && api('POST', '/v1/auth/reset-pin')['status'] === 404);

$r = api('GET', '/v1/me', null, $mt);
check('GET /me', ($r['body']['data']['name'] ?? '') === 'Smoke Member', $r['raw']);
$r = api('PATCH', '/v1/me', ['name' => 'Smoke Dua'], $mt);
check('PATCH /me', ($r['body']['data']['name'] ?? '') === 'Smoke Dua', $r['raw']);
check('PATCH /me ignores points_balance', api('PATCH', '/v1/me', ['points_balance' => 999], $mt)['status'] === 422);
check('member token cannot use cashier or admin routes', api('GET', "/v1/cashier/members?barcode={$barcode}", null, $mt)['status'] === 401 && api('GET', '/v1/admin/members', null, $mt)['status'] === 401);

$r = api('POST', '/v1/me/barcode/rotate', null, $mt);
$oldBarcode = $barcode;
$barcode = $r['body']['data']['barcode_token'] ?? '';
check('barcode rotates', $r['status'] === 200 && $barcode !== $oldBarcode, $r['raw']);

$r = api('GET', '/v1/rewards', null, $mt);
$reward = current(array_filter($r['body']['data'] ?? [], static fn (array $w): bool => $w['name'] === 'Contoh Voucher')) ?: [];
check('rewards list has the seeded reward', ($reward['points_cost'] ?? 0) === 100, $r['raw']);

check('favorite unknown product 404', api('PUT', '/v1/me/favorites/999999999', null, $mt)['status'] === 404);
check('favorite with a non-numeric id 404', api('PUT', '/v1/me/favorites/abc', null, $mt)['status'] === 404);
foreach (['points', 'redemptions', 'devices', 'favorites'] as $list) {
    $r = api('GET', "/v1/me/{$list}?per_page=5", null, $mt);
    check("GET /me/{$list} is an empty list", $r['status'] === 200 && $r['body']['data'] === [] && $r['body']['meta']['total'] === 0 && $r['body']['meta']['per_page'] === 5, $r['raw']);
}

$r = api('POST', '/v1/auth/login', ['phone' => $local, 'pin' => $pin]);
$mt2 = $r['body']['data']['token'] ?? '';
check('login 200', $r['status'] === 200 && strlen($mt2) === 64, $r['raw']);
$newPin = '739150';
check('change PIN', api('POST', '/v1/me/pin', ['current_pin' => $pin, 'new_pin' => $newPin], $mt)['status'] === 200);
check('PIN change ends other sessions, keeps this one', api('GET', '/v1/me', null, $mt2)['status'] === 401 && api('GET', '/v1/me', null, $mt)['status'] === 200);

// --- cashier & admin ---
$r = $adminPass === '' ? [] : api('POST', '/v1/staff/login', ['username' => $adminUser, 'password' => $adminPass]);
$at = $r['body']['data']['token'] ?? '';
if ($at !== '') {
    $kPass = bin2hex(random_bytes(10));
    $kUser = 'smoke_' . bin2hex(random_bytes(4));
    $r = api('POST', '/v1/admin/staff', ['username' => $kUser, 'name' => 'Smoke Kasir', 'password' => $kPass, 'role' => 'kasir'], $at);
    $kid = $r['body']['data']['id'] ?? 0;
    check('admin creates kasir', $r['status'] === 201 && !str_contains($r['raw'], 'password'), $r['raw']);
    $kt = api('POST', '/v1/staff/login', ['username' => $kUser, 'password' => $kPass])['body']['data']['token'] ?? '';
    check('kasir gets 403 on admin routes', is_err(api('GET', '/v1/admin/members', null, $kt), 403, 'FORBIDDEN'));

    $r = api('GET', "/v1/cashier/members?barcode={$barcode}", null, $kt);
    check('lookup masks the phone', $r['status'] === 200 && !str_contains($r['raw'], $local) && str_contains($r['body']['data']['phone'], '****'), $r['raw']);
    check('rotated-out barcode is rejected', is_err(api('GET', "/v1/cashier/members?barcode={$oldBarcode}", null, $kt), 404, 'MEMBER_NOT_FOUND'));

    // purchases
    $nota = 'SMOKE-' . strtoupper(bin2hex(random_bytes(5)));
    $buy = ['nota' => $nota, 'barcode_token' => $barcode, 'items' => [['sku' => 'CCX-CLR', 'qty' => 2], ['sku' => 'CPX-128-BLK', 'qty' => 1, 'price' => 1, 'points' => 99999]]];
    $r = api('POST', '/v1/cashier/purchases', $buy, $kt);
    $earned = $r['body']['data']['points_earned'] ?? 0;
    check('purchase 201, awarded', $r['status'] === 201 && $r['body']['data']['points_status'] === 'awarded' && $earned > 0, $r['raw']);
    check('client price and points are ignored', ($r['body']['data']['total_amount'] ?? 0) === 2 * 155000 + 5799000, $r['raw']);
    $r = api('POST', '/v1/cashier/purchases', $buy, $kt);
    check('same nota replays, no double points', $r['status'] === 200 && $r['body']['meta']['replayed'] === true && $r['body']['data']['member']['points_balance'] === $earned, $r['raw']);
    $changed = $buy;
    $changed['items'][0]['qty'] = 3;
    check('same nota, different items 409', is_err(api('POST', '/v1/cashier/purchases', $changed, $kt), 409, 'NOTA_CONFLICT'));
    $r = api('POST', '/v1/cashier/purchases', ['nota' => $nota . 'X', 'items' => [['sku' => 'NOPE', 'qty' => 0]]], $kt);
    check('unknown SKU and bad qty 422', $r['status'] === 422 && isset($r['body']['error']['fields']['items.0.sku'], $r['body']['error']['fields']['items.0.qty']), $r['raw']);

    // unmatched queue
    $r = api('POST', '/v1/cashier/purchases', ['nota' => $nota . '-U', 'items' => [['sku' => 'CCX-CLR', 'qty' => 1]]], $kt);
    $pid = $r['body']['data']['id'] ?? 0;
    check('purchase without member needs_member', $r['status'] === 201 && $r['body']['data']['points_status'] === 'needs_member', $r['raw']);
    $r = api('GET', '/v1/cashier/purchases/unmatched', null, $kt);
    check('listed as unmatched', in_array($pid, array_column($r['body']['data'] ?? [], 'id'), true), $r['raw']);
    $r = api('POST', "/v1/cashier/purchases/{$pid}/member", ['barcode_token' => $barcode], $kt);
    $extra = $r['body']['data']['points_earned'] ?? 0;
    check('attach member awards points', $r['status'] === 200 && $extra > 0 && $r['body']['data']['points_status'] === 'awarded', $r['raw']);
    $r = api('POST', "/v1/cashier/purchases/{$pid}/member", ['barcode_token' => $barcode], $kt);
    check('attach twice is idempotent', $r['status'] === 200 && $r['body']['meta']['replayed'] === true && $r['body']['data']['member']['points_balance'] === $earned + $extra, $r['raw']);

    // redeem
    $redeem = ['barcode_token' => $barcode, 'reward_id' => $reward['id'] ?? 0];
    check('redeem without Idempotency-Key 400', is_err(api('POST', '/v1/cashier/redemptions', $redeem, $kt), 400, 'IDEMPOTENCY_KEY_REQUIRED'));
    $key = uuid();
    $r = api('POST', '/v1/cashier/redemptions', $redeem, $kt, $key);
    $rid = $r['body']['data']['id'] ?? 0;
    check('redeem 201', $r['status'] === 201 && $r['body']['data']['member']['points_balance'] === $earned + $extra - 100, $r['raw']);
    $r = api('POST', '/v1/cashier/redemptions', $redeem, $kt, $key);
    check('redeem retry returns the first result', $r['status'] === 200 && $r['body']['data']['id'] === $rid && $r['body']['data']['member']['points_balance'] === $earned + $extra - 100, $r['raw']);
    check('same key, other reward 409', is_err(api('POST', '/v1/cashier/redemptions', ['reward_id' => 999999] + $redeem, $kt, $key), 409, 'IDEMPOTENCY_CONFLICT'));

    // admin on member
    $mid = $member['id'];
    $adj = uuid();
    $before = $earned + $extra - 100;
    $r = api('POST', "/v1/admin/members/{$mid}/adjustments", ['points' => -10, 'note' => 'smoke'], $at, $adj);
    check('adjustment 201', $r['status'] === 201 && $r['body']['data']['points_balance'] === $before - 10, $r['raw']);
    $r = api('POST', "/v1/admin/members/{$mid}/adjustments", ['points' => -10, 'note' => 'smoke'], $at, $adj);
    check('adjustment retry does not repeat', $r['status'] === 200 && $r['body']['data']['points_balance'] === $before - 10, $r['raw']);
    check('adjustment below zero refused', is_err(api('POST', "/v1/admin/members/{$mid}/adjustments", ['points' => -999999, 'note' => 'smoke'], $at, uuid()), 409, 'POINTS_INSUFFICIENT'));
    check('admin adds device', api('POST', "/v1/admin/members/{$mid}/devices", ['device_name' => 'Contoh Phone X', 'serial_number' => 'SMOKE1', 'purchased_at' => '2026-12-01'], $at)['status'] === 201);
    $r = api('GET', "/v1/admin/members/{$mid}", null, $at);
    check('admin member detail, no barcode or PIN hash', count($r['body']['data']['devices'] ?? []) === 1 && !str_contains($r['raw'], $barcode) && !str_contains($r['raw'], 'pin_hash'), $r['raw']);
    $r = api('GET', "/v1/admin/members?q=0{$local}", null, $at);
    check('admin search by phone', ($r['body']['meta']['total'] ?? 0) === 1, $r['raw']);
    $r = api('GET', '/v1/me/points', null, $mt);
    check('member history has every entry', ($r['body']['meta']['total'] ?? 0) === 5 && array_sum(array_column($r['body']['data'], 'points')) === $before - 10, $r['raw']);

    check('point-rules list', (api('GET', '/v1/admin/point-rules', null, $at)['body']['data'][0]['version'] ?? 0) >= 1);
    $r = api('POST', '/v1/admin/point-rules', ['rupiah_per_point' => 0, 'effective_from' => '2020-01-01T00:00:00Z'], $at);
    check('invalid point rule 422', $r['status'] === 422 && isset($r['body']['error']['fields']['effective_from'], $r['body']['error']['fields']['rupiah_per_point']), $r['raw']);
    $r = api('GET', "/v1/admin/audit-log?entity=member&entity_id={$mid}", null, $at);
    check('audit log records the redeem', in_array('points.redeem', array_column($r['body']['data'] ?? [], 'action'), true), $r['raw']);

    // PIN reset by admin, block
    $pin = $newPin;
    $newPin = '605142';
    check('admin resets PIN', api('PATCH', "/v1/admin/members/{$mid}", ['pin' => $newPin], $at)['status'] === 200);
    check('PIN reset ends member sessions', api('GET', '/v1/me', null, $mt)['status'] === 401);
    check('admin blocks member', api('PATCH', "/v1/admin/members/{$mid}", ['status' => 'blocked'], $at)['status'] === 200);
    check('blocked member cannot log in', is_err(api('POST', '/v1/auth/login', ['phone' => $local, 'pin' => $newPin]), 403, 'MEMBER_BLOCKED'));
    check('blocked member cannot redeem', is_err(api('POST', '/v1/cashier/redemptions', $redeem, $kt, uuid()), 403, 'MEMBER_BLOCKED'));
    api('PATCH', "/v1/admin/members/{$mid}", ['status' => 'active'], $at);
    $mt = api('POST', '/v1/auth/login', ['phone' => $local, 'pin' => $newPin])['body']['data']['token'] ?? '';
    check('login with the new PIN', $mt !== '');

    $me = api('GET', '/v1/admin/staff', null, $at)['body']['data'] ?? [];
    $selfId = current(array_filter($me, static fn (array $s): bool => $s['username'] === $adminUser))['id'] ?? 0;
    check('admin cannot disable themselves', is_err(api('PATCH', "/v1/admin/staff/{$selfId}", ['status' => 'disabled'], $at), 409, 'CANNOT_CHANGE_SELF'));
    check('admin disables kasir', api('PATCH', "/v1/admin/staff/{$kid}", ['status' => 'disabled'], $at)['status'] === 200);
    check('disabled kasir loses access', api('GET', '/v1/cashier/purchases/unmatched', null, $kt)['status'] === 401);
    api('POST', '/v1/staff/logout', null, $at);
}

// --- delete account, then the phone is free again ---
check('delete needs the PIN', api('DELETE', '/v1/me', [], $mt)['status'] === 422);
check('delete account', api('DELETE', '/v1/me', ['pin' => $newPin], $mt)['status'] === 200);
check('session gone after delete', api('GET', '/v1/me', null, $mt)['status'] === 401);
$r = api('POST', '/v1/auth/register', ['name' => 'Smoke Lagi', 'phone' => $local, 'pin' => $pin]);
$mt = $r['body']['data']['token'] ?? '';
check('phone can register again, balance 0', $r['status'] === 201 && $r['body']['data']['member']['points_balance'] === 0 && $r['body']['data']['member']['id'] !== $member['id'], $r['raw']);

// --- logout & PIN lockout ---
check('member logout', api('POST', '/v1/auth/logout', null, $mt)['status'] === 200 && api('GET', '/v1/me', null, $mt)['status'] === 401);
$codes = [];
for ($i = 0; $i < 5; $i++) {
    $codes[] = api('POST', '/v1/auth/login', ['phone' => $local, 'pin' => '000001'])['status'];
}
check('5th wrong PIN locks', $codes === [401, 401, 401, 401, 423], implode(',', $codes));
check('correct PIN refused while locked', is_err(api('POST', '/v1/auth/login', ['phone' => $local, 'pin' => $pin]), 423, 'ACCOUNT_LOCKED'));

// --- CORS ---
$r = req('OPTIONS', '/v1/health', null, ['Origin: https://kawangadget.id', 'Access-Control-Request-Method: GET']);
check('preflight allowed origin 204 + ACAO', $r['status'] === 204 && ($r['headers']['access-control-allow-origin'] ?? '') === 'https://kawangadget.id', (string) $r['status']);
$r = req('GET', '/v1/health', null, ['Origin: https://evil.example']);
check('foreign origin gets no ACAO', !isset($r['headers']['access-control-allow-origin']));

echo $fails ? "\n{$fails} check(s) FAILED\n" : "\nAll checks passed\n";
exit($fails ? 1 : 0);
