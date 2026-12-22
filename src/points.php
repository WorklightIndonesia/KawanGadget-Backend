<?php
declare(strict_types=1);

// Lock order everywhere in this file and cashier.php: members -> sales_transactions / rewards.

const REDEEM_MAX_PER_MINUTE = 10;
const UUID_RE = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD';

// ---------- rules & ledger ----------

/** Rule in force at $at (UTC DATETIME): highest version whose effective_from has passed. */
function point_rule_at(string $at): array
{
    $rule = db_q('SELECT * FROM point_rules WHERE effective_from <= ? ORDER BY version DESC LIMIT 1', [$at])->fetch();
    return $rule ?: throw new RuntimeException("No point rule in force at {$at}");
}

function earn_points(int $netAmount, string $rewardClass, array $rule): int
{
    $permille = $rewardClass === 'device' ? $rule['rate_device_permille'] : $rule['rate_accessory_permille'];
    return $netAmount <= 0 ? 0 : intdiv($netAmount * $permille, 1000 * $rule['rupiah_per_point']);
}

/**
 * The only writer of points_ledger. Must run in the caller's transaction so the ledger row and
 * the cached balance commit together. Returns false when $eventKey was already recorded.
 */
function points_write(
    int $memberId,
    string $type,
    int $points,
    string $eventKey,
    ?int $ruleVersion = null,
    ?int $salesItemId = null,
    ?int $redemptionId = null,
    ?string $expiresAt = null,
    ?string $note = null,
    ?int $staffId = null,
): bool {
    if (!db()->inTransaction()) {
        throw new LogicException('points_write needs an open transaction');
    }
    try {
        db_q(
            'INSERT INTO points_ledger (member_id, type, points, event_key, rule_version, sales_item_id, redemption_id, expires_at, note, staff_id, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$memberId, $type, $points, $eventKey, $ruleVersion, $salesItemId, $redemptionId, $expiresAt, $note, $staffId, now_utc()]
        );
    } catch (PDOException $e) {
        if (is_dup($e, 'uq_points_event')) {
            return false;
        }
        throw $e;
    }
    db_q('UPDATE members SET points_balance = points_balance + ? WHERE id = ?', [$points, $memberId]);
    return true;
}

/**
 * Earn points for every item of a sale that already has a member. Runs in the caller's transaction,
 * and the caller must already hold the member row lock (lock order: members first).
 */
function points_award(int $transactionId): void
{
    $tx = db_q('SELECT source, external_id, member_id, transaction_at FROM sales_transactions WHERE id = ? FOR UPDATE', [$transactionId])->fetch();
    $balance = db_q('SELECT points_balance FROM members WHERE id = ? FOR UPDATE', [$tx['member_id']])->fetchColumn();
    $rule = point_rule_at($tx['transaction_at']);
    $expiresAt = $rule['expiry_months'] === null ? null
        : db_q('SELECT CAST(DATE_ADD(?, INTERVAL ? MONTH) AS DATETIME)', [$tx['transaction_at'], $rule['expiry_months']])->fetchColumn();

    $items = db_q('SELECT id, line_no, net_amount, reward_class FROM sales_items WHERE transaction_id = ? ORDER BY line_no', [$transactionId])->fetchAll();
    foreach ($items as $item) {
        $points = $item['reward_class'] === null ? 0 : earn_points($item['net_amount'], $item['reward_class'], $rule);
        if ($rule['max_balance'] !== null) {
            $points = min($points, $rule['max_balance'] - $balance);
        }
        $key = "earn:{$tx['source']}:{$tx['external_id']}:{$item['line_no']}";
        if ($points > 0 && points_write($tx['member_id'], 'earn', $points, $key, ruleVersion: $rule['version'], salesItemId: $item['id'], expiresAt: $expiresAt)) {
            $balance += $points;
        }
    }
    db_q("UPDATE sales_transactions SET points_status = 'awarded' WHERE id = ?", [$transactionId]);
}

// ---------- expiry ----------

/**
 * Points that must expire now. $lots = [[points, isExpired], ...] in spending order; $spent = all
 * points ever deducted (redeem, negative adjust, earlier expiry), taken from the oldest lots first.
 */
function expiry_due(array $lots, int $spent): int
{
    $due = 0;
    foreach ($lots as [$points, $expired]) {
        $used = min($points, $spent);
        $spent -= $used;
        $due += $expired ? $points - $used : 0;
    }
    return $due;
}

/** Expire what is due for one member. $day (WIB) makes the event key. Returns points removed. */
function member_expire(int $memberId, string $now, string $day): int
{
    return db_tx(static function () use ($memberId, $now, $day): int {
        $balance = (int) db_q('SELECT points_balance FROM members WHERE id = ? FOR UPDATE', [$memberId])->fetchColumn();
        $rows = db_q(
            'SELECT points, expires_at FROM points_ledger WHERE member_id = ? ORDER BY expires_at IS NULL, expires_at, id',
            [$memberId]
        )->fetchAll();
        // Fase 3 note: a reversal must cancel its own earn lot instead of counting as generic spending.
        $lots = [];
        $spent = 0;
        foreach ($rows as $r) {
            if ($r['points'] > 0) {
                $lots[] = [$r['points'], $r['expires_at'] !== null && $r['expires_at'] <= $now];
            } else {
                $spent -= $r['points'];
            }
        }
        $due = min(expiry_due($lots, $spent), $balance);
        return $due > 0 && points_write($memberId, 'expiry', -$due, "expiry:{$day}:{$memberId}") ? $due : 0;
    });
}

// ---------- redeem ----------

function redemption_by_key(string $key): ?array
{
    return db_q(
        'SELECT r.*, w.name AS reward_name FROM redemptions r JOIN rewards w ON w.id = r.reward_id WHERE r.idempotency_key = ?',
        [$key]
    )->fetch() ?: null;
}

/**
 * Redeem a reward for the member holding $barcode. Same key + same request returns the first result.
 * @return array{redemption:array, replayed:bool}
 */
function points_redeem(int $staffId, string $barcode, int $rewardId, string $key): array
{
    $memberId = barcode_member_id($barcode);
    $replay = static function (array $r) use ($staffId, $memberId, $rewardId): array {
        // An unknown barcode is fine here: the member may have rotated it since the first attempt.
        if ($r['staff_id'] !== $staffId || $r['reward_id'] !== $rewardId || ($memberId !== null && $r['member_id'] !== $memberId)) {
            throw new ApiError(409, 'IDEMPOTENCY_CONFLICT', 'Idempotency-Key was already used for a different request');
        }
        return ['redemption' => $r, 'replayed' => true];
    };

    if ($old = redemption_by_key($key)) {
        return $replay($old);
    }
    if ($memberId === null) {
        throw new ApiError(404, 'MEMBER_NOT_FOUND', 'Barcode is not valid, ask the member to refresh it');
    }
    if (rate_hit("redeem:{$staffId}", 60) > REDEEM_MAX_PER_MINUTE) {
        throw new ApiError(429, 'RATE_LIMITED', 'Too many redemptions, wait a minute');
    }

    try {
        return db_tx(static function (PDO $pdo) use ($staffId, $barcode, $memberId, $rewardId, $key, $replay): array {
            $member = member_lock($memberId, $barcode);
            // A parallel retry may have finished while we waited for the lock.
            if ($old = redemption_by_key($key)) {
                return $replay($old);
            }
            $reward = db_q('SELECT * FROM rewards WHERE id = ?', [$rewardId])->fetch();
            if ($reward && $reward['stock'] !== null) {
                $reward = db_q('SELECT * FROM rewards WHERE id = ? FOR UPDATE', [$rewardId])->fetch();
            }
            $now = now_utc();
            if (!$reward) {
                throw new ApiError(404, 'NOT_FOUND', 'Reward not found');
            }
            if ($reward['status'] !== 'active' || ($reward['starts_at'] ?? $now) > $now || ($reward['ends_at'] ?? $now) < $now) {
                throw new ApiError(409, 'REWARD_UNAVAILABLE', 'Reward is not available right now');
            }
            $cost = $reward['points_cost'];
            $min = point_rule_at($now)['min_redeem'];
            if ($cost < $min) {
                throw new ApiError(409, 'MIN_REDEEM_NOT_MET', "Minimum redemption is {$min} points");
            }
            if ($member['points_balance'] < $cost) {
                throw new ApiError(409, 'POINTS_INSUFFICIENT', 'Not enough points');
            }
            if ($reward['stock'] !== null && $reward['stock'] < 1) {
                throw new ApiError(409, 'OUT_OF_STOCK', 'Reward is out of stock');
            }

            db_q(
                'INSERT INTO redemptions (member_id, reward_id, points, idempotency_key, staff_id, created_at) VALUES (?, ?, ?, ?, ?, ?)',
                [$memberId, $rewardId, $cost, $key, $staffId, $now]
            );
            $id = (int) $pdo->lastInsertId();
            if (!points_write($memberId, 'redeem', -$cost, "redeem:{$key}", redemptionId: $id, staffId: $staffId)) {
                throw new LogicException('Ledger already has this redemption'); // rolls the redemption back
            }
            if ($reward['stock'] !== null) {
                db_q('UPDATE rewards SET stock = stock - 1 WHERE id = ?', [$rewardId]);
            }
            audit('staff', $staffId, 'points.redeem', 'member', (string) $memberId, ['redemption_id' => $id, 'points' => $cost]);
            return ['redemption' => redemption_by_key($key), 'replayed' => false];
        });
    } catch (PDOException $e) {
        // Same key racing for two different members: they hold different locks and meet here.
        if (is_dup($e, 'uq_redemptions_idem') && ($old = redemption_by_key($key))) {
            return $replay($old);
        }
        throw $e;
    }
}

function redemption_view(array $r): array
{
    return [
        'id' => $r['id'],
        'reward' => ['id' => $r['reward_id'], 'name' => $r['reward_name']],
        'points' => $r['points'],
        'status' => $r['status'],
        'created_at' => iso_utc($r['created_at']),
    ];
}

// ---------- member handlers ----------

function rewards_list(array $member): never
{
    $now = now_utc();
    json_list(
        'w.*, md.path AS image_path',
        "rewards w LEFT JOIN media md ON md.id = w.image_media_id
          WHERE w.status = 'active' AND (w.starts_at IS NULL OR w.starts_at <= ?) AND (w.ends_at IS NULL OR w.ends_at >= ?)",
        [$now, $now],
        'w.sort, w.id',
        static fn (array $w): array => [
            'id' => $w['id'],
            'name' => $w['name'],
            'description' => $w['description'],
            'image_path' => $w['image_path'],
            'points_cost' => $w['points_cost'],
            'in_stock' => $w['stock'] === null || $w['stock'] > 0,
            'ends_at' => iso_utc($w['ends_at']),
        ]
    );
}

function me_points(array $member): never
{
    json_list(
        'l.id, l.type, l.points, l.expires_at, l.note, l.created_at, si.product_name, w.name AS reward_name',
        'points_ledger l LEFT JOIN sales_items si ON si.id = l.sales_item_id
           LEFT JOIN redemptions r ON r.id = l.redemption_id LEFT JOIN rewards w ON w.id = r.reward_id
          WHERE l.member_id = ?',
        [$member['id']],
        'l.id DESC',
        static fn (array $l): array => [
            'id' => $l['id'],
            'type' => $l['type'],
            'points' => $l['points'],
            'description' => $l['product_name'] ?? $l['reward_name'] ?? $l['note'],
            'expires_at' => iso_utc($l['expires_at']),
            'created_at' => iso_utc($l['created_at']),
        ]
    );
}

function me_redemptions(array $member): never
{
    json_list(
        'r.*, w.name AS reward_name',
        'redemptions r JOIN rewards w ON w.id = r.reward_id WHERE r.member_id = ?',
        [$member['id']],
        'r.id DESC',
        redemption_view(...)
    );
}

// ---------- admin handlers ----------

function admin_member_adjust(array $staff, string $id): never
{
    $id = path_id($id);
    $uuid = strtolower(idempotency_key(UUID_RE, 'a UUID'));
    $in = parse_json();
    $points = $in['points'] ?? null;
    $note = str_in($in, 'note');
    validate([
        'points' => (!is_int($points) || $points === 0 || abs($points) > 1_000_000) ? 'Must be a non-zero integer, max 1000000' : null,
        'note' => ($note === '' || mb_strlen($note) > 255) ? 'Required, max 255 characters' : null,
    ]);
    $result = db_tx(static function () use ($staff, $id, $uuid, $points, $note): array {
        $member = member_lock($id);
        $created = false;
        $old = db_q('SELECT member_id, points FROM points_ledger WHERE event_key = ?', ["adjust:{$uuid}"])->fetch();
        if (!$old) {
            if ($member['points_balance'] + $points < 0) {
                throw new ApiError(409, 'POINTS_INSUFFICIENT', 'Balance cannot go below zero');
            }
            $created = points_write($id, 'adjust', $points, "adjust:{$uuid}", note: $note, staffId: $staff['id']);
        }
        if (!$created && ($old === false || $old['member_id'] !== $id || $old['points'] !== $points)) {
            throw new ApiError(409, 'IDEMPOTENCY_CONFLICT', 'Idempotency-Key was already used for a different request');
        }
        if ($created) {
            audit('staff', $staff['id'], 'points.adjust', 'member', (string) $id, ['points' => $points, 'note' => $note]);
        }
        return [$created, $member['points_balance'] + ($created ? $points : 0)];
    });
    json_ok(['member_id' => $id, 'points' => $points, 'points_balance' => $result[1]], ['replayed' => !$result[0]], $result[0] ? 201 : 200);
}

function point_rule_view(array $r): array
{
    return [
        'version' => $r['version'],
        'rupiah_per_point' => $r['rupiah_per_point'],
        'rate_device_permille' => $r['rate_device_permille'],
        'rate_accessory_permille' => $r['rate_accessory_permille'],
        'min_redeem' => $r['min_redeem'],
        'max_balance' => $r['max_balance'],
        'expiry_months' => $r['expiry_months'],
        'effective_from' => iso_utc($r['effective_from']),
        'notes' => $r['notes'],
        'created_at' => iso_utc($r['created_at']),
    ];
}

function admin_point_rules_list(array $staff): never
{
    json_list('*', 'point_rules', [], 'version DESC', point_rule_view(...));
}

/** Rules are append-only: this always adds a new version and never touches past transactions. */
function admin_point_rules_create(array $staff): never
{
    $in = parse_json();
    $int = static fn (string $k, int $min, int $max, bool $nullable = false): ?string =>
        ($nullable && ($in[$k] ?? null) === null) || (is_int($in[$k] ?? null) && $in[$k] >= $min && $in[$k] <= $max)
            ? null : "Must be an integer {$min}-{$max}" . ($nullable ? ' or null' : '');
    $from = isset($in['effective_from']) ? str_in($in, 'effective_from') : gmdate('Y-m-d\TH:i:s\Z');
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $from, new DateTimeZone('UTC'));
    $validFrom = $parsed && $parsed->format('Y-m-d\TH:i:s\Z') === $from && $parsed->getTimestamp() >= time() - 5;
    $notes = isset($in['notes']) ? str_in($in, 'notes') : null;
    validate([
        'rupiah_per_point' => $int('rupiah_per_point', 1, 100_000_000),
        'rate_device_permille' => $int('rate_device_permille', 0, 100_000),
        'rate_accessory_permille' => $int('rate_accessory_permille', 0, 100_000),
        'min_redeem' => $int('min_redeem', 0, 1_000_000_000),
        'max_balance' => $int('max_balance', 1, 1_000_000_000, true),
        'expiry_months' => $int('expiry_months', 1, 120, true),
        'effective_from' => $validFrom ? null : 'Must be YYYY-MM-DDTHH:MM:SSZ and not in the past',
        'notes' => $notes !== null && mb_strlen($notes) > 255 ? 'Max 255 characters' : null,
    ]);
    $version = db_tx(static function () use ($staff, $in, $parsed, $notes): int {
        $version = (int) db_q('SELECT MAX(version) FROM point_rules FOR UPDATE')->fetchColumn() + 1;
        db_q(
            'INSERT INTO point_rules (version, rupiah_per_point, rate_device_permille, rate_accessory_permille, min_redeem, max_balance, expiry_months, effective_from, notes, created_by_staff_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $version, $in['rupiah_per_point'], $in['rate_device_permille'], $in['rate_accessory_permille'], $in['min_redeem'],
                $in['max_balance'] ?? null, $in['expiry_months'] ?? null, $parsed->format('Y-m-d H:i:s'), $notes, $staff['id'],
            ]
        );
        audit('staff', $staff['id'], 'point_rules.create', 'point_rules', (string) $version);
        return $version;
    });
    json_ok(point_rule_view(db_q('SELECT * FROM point_rules WHERE version = ?', [$version])->fetch()), [], 201);
}
