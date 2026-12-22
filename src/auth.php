<?php
declare(strict_types=1);

const STAFF_SESSION_TTL = 12 * 3600;
const STAFF_LOGIN_MAX_FAILS = 5;
const STAFF_LOGIN_WINDOW = 15 * 60;
const MEMBER_SESSION_TTL = 90 * 86400;
const MEMBER_SESSION_CAP = 365 * 86400;
const PIN_MAX_FAILS = 5;
const PIN_LOCK_SEC = 15 * 60;
// Per-IP limits are loose on purpose: customers in a store share one Wi-Fi address.
const REGISTER_IP_MAX = 20;
const REGISTER_IP_WINDOW = 3600;
const MEMBER_LOGIN_IP_MAX_FAILS = 30;
const MEMBER_LOGIN_IP_WINDOW = 15 * 60;
// Hash of a throwaway string: lets unknown usernames cost the same as real ones.
const DUMMY_HASH = '$2y$10$xQWO8ZYIHR.xThbs74PBHuqZkRGEpsfGTTowF3IQ6POlQTGs70tKm';

// ---------- tokens & sessions ----------

/** Create a session row and return the raw token (only its SHA-256 is stored). */
function session_create(string $subjectType, int $subjectId, int $ttlSeconds): array
{
    $token = bin2hex(random_bytes(32));
    $now = now_utc();
    $expires = now_utc($ttlSeconds);
    db_q(
        'INSERT INTO sessions (token_hash, subject_type, member_id, staff_id, created_at, last_used_at, expires_at, ip, user_agent)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            hash('sha256', $token), $subjectType,
            $subjectType === 'member' ? $subjectId : null,
            $subjectType === 'staff' ? $subjectId : null,
            $now, $now, $expires, client_ip(),
            substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        ]
    );
    return ['token' => $token, 'expires_at' => $expires];
}

function bearer_token(): ?string
{
    $h = $_SERVER['HTTP_AUTHORIZATION']
        ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
        ?? (function_exists('getallheaders') ? (array_change_key_case(getallheaders())['authorization'] ?? '') : '');
    return preg_match('/^Bearer\s+([a-f0-9]{64})$/i', trim((string) $h), $m) ? strtolower($m[1]) : null;
}

/** Valid, unexpired staff session for the current request, or null. */
function current_staff(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $token = bearer_token();
    $cache = null;
    if ($token !== null) {
        $row = db_q(
            "SELECT s.id AS session_id, st.id, st.username, st.name, st.role
               FROM sessions s JOIN staff st ON st.id = s.staff_id
              WHERE s.token_hash = ? AND s.subject_type = 'staff' AND s.expires_at > ? AND st.status = 'active'",
            [hash('sha256', $token), now_utc()]
        )->fetch();
        $cache = $row ?: null;
    }
    return $cache;
}

/** Valid session of an active member (slides the expiry), or null. */
function current_member(): ?array
{
    $token = bearer_token();
    if ($token === null) {
        return null;
    }
    $row = db_q(
        "SELECT s.id AS session_id, s.created_at AS session_created_at, s.last_used_at,
                m.id, m.member_no, m.name, m.phone, m.birth_date, m.barcode_token, m.points_balance, m.stamps, m.created_at
           FROM sessions s JOIN members m ON m.id = s.member_id
          WHERE s.token_hash = ? AND s.subject_type = 'member' AND s.expires_at > ?
            AND m.status = 'active' AND m.deleted_at IS NULL",
        [hash('sha256', $token), now_utc()]
    )->fetch();
    if (!$row) {
        return null;
    }
    // Slide at most once an hour to avoid a write on every request.
    if ($row['last_used_at'] < now_utc(-3600)) {
        $cap = gmdate('Y-m-d H:i:s', strtotime($row['session_created_at']) + MEMBER_SESSION_CAP);
        db_q(
            'UPDATE sessions SET last_used_at = ?, expires_at = ? WHERE id = ?',
            [now_utc(), min(now_utc(MEMBER_SESSION_TTL), $cap), $row['session_id']]
        );
    }
    return $row;
}

/**
 * Route guard. $role: null (public) | staff (any staff) | kasir (kasir or admin) | admin | member.
 * Returns the authenticated principal (or null for public routes).
 */
function require_role(?string $role): ?array
{
    if ($role === null) {
        return null;
    }
    if ($role === 'member') {
        return current_member() ?? throw new ApiError(401, 'UNAUTHENTICATED', 'Login required');
    }
    $staff = current_staff();
    if ($staff === null) {
        throw new ApiError(401, 'UNAUTHENTICATED', 'Login required');
    }
    $allowed = match ($role) {
        'staff', 'kasir' => ['kasir', 'admin'],
        'admin' => ['admin'],
    };
    if (!in_array($staff['role'], $allowed, true)) {
        throw new ApiError(403, 'FORBIDDEN', 'Insufficient role');
    }
    return $staff;
}

// ---------- rate limits ----------

/** Hits in the current window for $bucket (0 if none/expired). */
function rate_count(string $bucket, int $windowSec): int
{
    $hits = db_q(
        'SELECT hits FROM rate_limits WHERE bucket = ? AND window_start >= ?',
        [$bucket, now_utc(-$windowSec)]
    )->fetchColumn();
    return (int) $hits;
}

/** Record one hit; resets the counter when the window has expired. Returns hits in window. */
function rate_hit(string $bucket, int $windowSec): int
{
    $now = now_utc();
    $cutoff = now_utc(-$windowSec);
    // hits must be assigned BEFORE window_start: MySQL evaluates SET left to right.
    db_q(
        'INSERT INTO rate_limits (bucket, hits, window_start) VALUES (?, 1, ?)
         ON DUPLICATE KEY UPDATE hits = IF(window_start < ?, 1, hits + 1),
                                 window_start = IF(window_start < ?, ?, window_start)',
        [$bucket, $now, $cutoff, $cutoff, $now]
    );
    return rate_count($bucket, $windowSec);
}

function rate_clear(string $bucket): void
{
    db_q('DELETE FROM rate_limits WHERE bucket = ?', [$bucket]);
}

// ---------- staff handlers ----------

function staff_login(): never
{
    $in = parse_json();
    $username = is_string($in['username'] ?? null) ? strtolower(trim($in['username'])) : '';
    $password = is_string($in['password'] ?? null) ? $in['password'] : '';
    validate([
        'username' => ($username === '' || strlen($username) > 64) ? 'Required, max 64 characters' : null,
        'password' => ($password === '' || strlen($password) > 200) ? 'Required, max 200 characters' : null,
    ]);

    $bucket = 'staff_login:' . $username;
    if (rate_count($bucket, STAFF_LOGIN_WINDOW) >= STAFF_LOGIN_MAX_FAILS) {
        throw new ApiError(429, 'RATE_LIMITED', 'Too many failed attempts, try again later');
    }

    $staff = db_q('SELECT id, username, name, role, status, password_hash FROM staff WHERE username = ?', [$username])->fetch();
    // Always run password_verify (dummy hash for unknown users) so timing doesn't reveal usernames.
    $ok = password_verify($password, $staff['password_hash'] ?? DUMMY_HASH) && $staff && $staff['status'] === 'active';
    if (!$ok) {
        rate_hit($bucket, STAFF_LOGIN_WINDOW);
        audit('system', null, 'staff.login_failed', 'staff', $staff ? (string) $staff['id'] : null, ['username' => $username]);
        throw new ApiError(401, 'INVALID_CREDENTIALS', 'Invalid username or password');
    }

    rate_clear($bucket);
    if (password_needs_rehash($staff['password_hash'], PASSWORD_DEFAULT)) {
        db_q('UPDATE staff SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $staff['id']]);
    }
    $session = session_create('staff', (int) $staff['id'], STAFF_SESSION_TTL);
    db_q('UPDATE staff SET last_login_at = ? WHERE id = ?', [now_utc(), $staff['id']]);
    audit('staff', (int) $staff['id'], 'staff.login', 'staff', (string) $staff['id']);

    json_ok([
        'token' => $session['token'],
        'expires_at' => iso_utc($session['expires_at']),
        'staff' => [
            'id' => (int) $staff['id'],
            'username' => $staff['username'],
            'name' => $staff['name'],
            'role' => $staff['role'],
        ],
    ]);
}

function staff_logout(array $staff): never
{
    db_q('DELETE FROM sessions WHERE id = ?', [$staff['session_id']]);
    audit('staff', (int) $staff['id'], 'staff.logout', 'staff', (string) $staff['id']);
    json_ok(['logged_out' => true]);
}

// ---------- member credentials ----------

/** 08.. / 8.. / 62.. / +62.. -> 628..; null when it is not an Indonesian mobile number. */
function normalize_phone(string $raw): ?string
{
    $d = preg_replace('/[\s().-]+/', '', $raw);
    return preg_match('/^(?:\+?62|0)?(8\d{7,11})$/D', $d, $m) ? '62' . $m[1] : null;
}

function valid_pin(string $pin): bool
{
    return preg_match('/^\d{6}$/D', $pin) === 1;
}

/** KGB- + 20 random characters (no 0/O/1/I), 24 in total. */
function new_barcode_token(): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $out = 'KGB-';
    for ($i = 0; $i < 20; $i++) {
        $out .= $alphabet[random_int(0, 31)];
    }
    return $out;
}

/**
 * Check a member's PIN, counting failures. Throws 401 on a wrong PIN and 423 when locked.
 * The row lock makes the counter exact under parallel guesses. The outcome is thrown only
 * AFTER commit; throwing inside db_tx would roll the counter back.
 */
function member_verify_pin(int $memberId, string $pin): void
{
    $outcome = db_tx(static function () use ($memberId, $pin): string {
        $m = db_q('SELECT pin_hash, fail_count, locked_until FROM members WHERE id = ? FOR UPDATE', [$memberId])->fetch();
        if (!$m) {
            return 'bad';
        }
        if ($m['locked_until'] !== null && $m['locked_until'] > now_utc()) {
            return 'locked';
        }
        if (password_verify($pin, $m['pin_hash'] ?? DUMMY_HASH) && $m['pin_hash'] !== null) {
            $hash = password_needs_rehash($m['pin_hash'], PASSWORD_DEFAULT) ? password_hash($pin, PASSWORD_DEFAULT) : $m['pin_hash'];
            db_q('UPDATE members SET fail_count = 0, locked_until = NULL, pin_hash = ? WHERE id = ?', [$hash, $memberId]);
            return 'ok';
        }
        $fails = $m['fail_count'] + 1;
        $lock = $fails >= PIN_MAX_FAILS;
        db_q(
            'UPDATE members SET fail_count = ?, locked_until = ? WHERE id = ?',
            [$lock ? 0 : $fails, $lock ? now_utc(PIN_LOCK_SEC) : null, $memberId]
        );
        if ($lock) {
            audit('system', null, 'member.locked', 'member', (string) $memberId);
        }
        return $lock ? 'locked' : 'bad';
    });
    if ($outcome === 'locked') {
        throw new ApiError(423, 'ACCOUNT_LOCKED', 'Too many wrong PIN attempts, try again in 15 minutes');
    }
    if ($outcome === 'bad') {
        throw new ApiError(401, 'INVALID_CREDENTIALS', 'Invalid phone number or PIN');
    }
}

// ---------- member handlers ----------

function member_session_response(int $memberId, int $status): never
{
    $session = session_create('member', $memberId, MEMBER_SESSION_TTL);
    $m = db_q('SELECT * FROM members WHERE id = ?', [$memberId])->fetch();
    json_ok([
        'token' => $session['token'],
        'expires_at' => iso_utc($session['expires_at']),
        'member' => member_view($m),
    ], [], $status);
}

// OTP is skipped until a WhatsApp provider exists: phone_verified_at stays NULL.
function member_register(): never
{
    $in = parse_json();
    $name = str_in($in, 'name');
    $phone = normalize_phone(str_in($in, 'phone'));
    $pin = str_in($in, 'pin');
    $birth = isset($in['birth_date']) ? str_in($in, 'birth_date') : null;
    validate([
        'name' => ($name === '' || mb_strlen($name) > 100) ? 'Required, max 100 characters' : null,
        'phone' => $phone === null ? 'Must be an Indonesian mobile number' : null,
        'pin' => valid_pin($pin) ? null : 'Must be exactly 6 digits',
        'birth_date' => ($birth !== null && !valid_birth_date($birth)) ? 'Must be a valid past date (YYYY-MM-DD)' : null,
    ]);
    if (rate_hit('register_ip:' . client_ip(), REGISTER_IP_WINDOW) > REGISTER_IP_MAX) {
        throw new ApiError(429, 'RATE_LIMITED', 'Too many registrations, try again later');
    }

    $hash = password_hash($pin, PASSWORD_DEFAULT);
    try {
        $id = db_tx(static function (PDO $pdo) use ($name, $phone, $birth, $hash): int {
            db_q(
                'INSERT INTO members (name, phone, birth_date, pin_hash, barcode_token, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$name, $phone, $birth, $hash, new_barcode_token(), now_utc()]
            );
            $id = (int) $pdo->lastInsertId();
            db_q('UPDATE members SET member_no = ? WHERE id = ?', [sprintf('KG%06d', $id), $id]);
            audit('member', $id, 'member.register', 'member', (string) $id);
            return $id;
        });
    } catch (PDOException $e) {
        throw is_dup($e, 'uq_members_phone') ? new ApiError(409, 'PHONE_TAKEN', 'Phone number is already registered') : $e;
    }
    member_session_response($id, 201);
}

function member_login(): never
{
    $in = parse_json();
    $phone = normalize_phone(str_in($in, 'phone'));
    $pin = str_in($in, 'pin');
    validate([
        'phone' => $phone === null ? 'Must be an Indonesian mobile number' : null,
        'pin' => valid_pin($pin) ? null : 'Must be exactly 6 digits',
    ]);

    // Per-account lockout alone does not stop one PIN being tried against many phones.
    $bucket = 'member_login_ip:' . client_ip();
    if (rate_count($bucket, MEMBER_LOGIN_IP_WINDOW) >= MEMBER_LOGIN_IP_MAX_FAILS) {
        throw new ApiError(429, 'RATE_LIMITED', 'Too many failed attempts, try again later');
    }
    $m = db_q('SELECT id, status FROM members WHERE phone = ?', [$phone])->fetch();
    try {
        if (!$m) {
            password_verify($pin, DUMMY_HASH); // same cost as a real account
            throw new ApiError(401, 'INVALID_CREDENTIALS', 'Invalid phone number or PIN');
        }
        member_verify_pin($m['id'], $pin);
    } catch (ApiError $e) {
        rate_hit($bucket, MEMBER_LOGIN_IP_WINDOW);
        throw $e;
    }
    if ($m['status'] !== 'active') {
        throw new ApiError(403, 'MEMBER_BLOCKED', 'This account is not active, contact the store');
    }
    audit('member', $m['id'], 'member.login', 'member', (string) $m['id']);
    member_session_response($m['id'], 200);
}

function member_logout(array $member): never
{
    db_q('DELETE FROM sessions WHERE id = ?', [$member['session_id']]);
    audit('member', $member['id'], 'member.logout', 'member', (string) $member['id']);
    json_ok(['logged_out' => true]);
}

// ---------- admin: staff accounts ----------

function staff_view(array $s): array
{
    return [
        'id' => $s['id'],
        'username' => $s['username'],
        'name' => $s['name'],
        'role' => $s['role'],
        'status' => $s['status'],
        'last_login_at' => iso_utc($s['last_login_at']),
        'created_at' => iso_utc($s['created_at']),
    ];
}

function admin_staff_list(array $staff): never
{
    json_list('*', 'staff', [], 'id', staff_view(...));
}

/** Field errors for the staff fields present in $in. Passwords are taken verbatim, as in staff_login. */
function staff_field_errors(array $in): array
{
    $password = is_string($in['password'] ?? null) ? $in['password'] : '';
    $errors = [
        'name' => str_in($in, 'name') === '' || mb_strlen(str_in($in, 'name')) > 100 ? 'Required, max 100 characters' : null,
        // bcrypt ignores everything after 72 bytes.
        'password' => strlen($password) < 10 || strlen($password) > 72 ? 'Must be 10-72 characters' : null,
        'role' => in_array($in['role'] ?? null, ['admin', 'kasir'], true) ? null : 'Must be admin or kasir',
        'status' => in_array($in['status'] ?? null, ['active', 'disabled'], true) ? null : 'Must be active or disabled',
    ];
    return array_intersect_key($errors, $in);
}

function admin_staff_create(array $staff): never
{
    $in = parse_json() + ['name' => '', 'password' => '', 'role' => ''];
    unset($in['status']);
    $username = strtolower(str_in($in, 'username'));
    validate(staff_field_errors($in) + [
        'username' => preg_match('/^[a-z0-9._-]{3,64}$/D', $username) ? null : 'Must be 3-64 characters of a-z 0-9 . _ -',
    ]);
    try {
        db_q(
            'INSERT INTO staff (username, name, password_hash, role) VALUES (?, ?, ?, ?)',
            [$username, str_in($in, 'name'), password_hash($in['password'], PASSWORD_DEFAULT), $in['role']]
        );
    } catch (PDOException $e) {
        throw is_dup($e, 'uq_staff_username') ? new ApiError(409, 'USERNAME_TAKEN', 'Username is already used') : $e;
    }
    $id = (int) db()->lastInsertId();
    audit('staff', $staff['id'], 'staff.create', 'staff', (string) $id, ['username' => $username, 'role' => $in['role']]);
    json_ok(staff_view(db_q('SELECT * FROM staff WHERE id = ?', [$id])->fetch()), [], 201);
}

function admin_staff_update(array $staff, string $id): never
{
    $id = path_id($id);
    $in = array_intersect_key(parse_json(), array_flip(['name', 'password', 'role', 'status']));
    if (!$in) {
        throw new ApiError(422, 'VALIDATION_FAILED', 'Nothing to update');
    }
    validate(staff_field_errors($in));
    if (!db_q('SELECT 1 FROM staff WHERE id = ?', [$id])->fetchColumn()) {
        throw new ApiError(404, 'NOT_FOUND', 'Staff not found');
    }
    // Keeps at least one working admin: nobody can demote or disable themselves.
    if ($id === $staff['id'] && (isset($in['role']) || isset($in['status']))) {
        throw new ApiError(409, 'CANNOT_CHANGE_SELF', 'You cannot change your own role or status');
    }
    $set = array_diff_key($in, ['password' => 1]);
    if (isset($set['name'])) {
        $set['name'] = trim($set['name']);
    }
    if (isset($in['password'])) {
        $set['password_hash'] = password_hash($in['password'], PASSWORD_DEFAULT);
    }
    db_tx(static function () use ($staff, $id, $in, $set): void {
        db_q('UPDATE staff SET ' . implode(' = ?, ', array_keys($set)) . ' = ? WHERE id = ?', [...array_values($set), $id]);
        if (isset($in['password']) || ($in['status'] ?? '') === 'disabled') {
            db_q('DELETE FROM sessions WHERE staff_id = ?', [$id]);
        }
        audit('staff', $staff['id'], 'staff.update', 'staff', (string) $id, ['fields' => array_keys($in)]);
    });
    json_ok(staff_view(db_q('SELECT * FROM staff WHERE id = ?', [$id])->fetch()));
}
