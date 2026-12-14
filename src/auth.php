<?php
declare(strict_types=1);

const STAFF_SESSION_TTL = 12 * 3600;
const STAFF_LOGIN_MAX_FAILS = 5;
const STAFF_LOGIN_WINDOW = 15 * 60;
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
        // Member auth lands in Fase 1; until then member routes are closed.
        throw new ApiError(401, 'UNAUTHENTICATED', 'Login required');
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
