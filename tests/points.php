<?php
declare(strict_types=1);

// Usage: php tests/points.php   — earn math, FIFO expiry, ledger idempotency.
require __DIR__ . '/lib.php';

// --- pure math ---
$rule = ['rupiah_per_point' => 10000, 'rate_device_permille' => 1000, 'rate_accessory_permille' => 2000];
check('device 5799000 -> 579', earn_points(5799000, 'device', $rule) === 579);
check('accessory 155000 at 2x -> 31', earn_points(155000, 'accessory', $rule) === 31);
check('rounds down', earn_points(9999, 'device', $rule) === 0);
check('no points for zero or negative', earn_points(0, 'device', $rule) === 0 && earn_points(-50000, 'device', $rule) === 0);

check('expiry: nothing spent', expiry_due([[100, true], [50, false]], 0) === 100);
check('expiry: oldest lot spent first', expiry_due([[100, true], [50, false]], 30) === 70);
check('expiry: spending passes into the next lot', expiry_due([[100, true], [50, false]], 120) === 0);
check('expiry: earlier expiry counts as spent', expiry_due([[100, true], [80, true], [50, false]], 100) === 80);

// --- database ---
$m = test_member();
$id = $m['id'];
$run = bin2hex(random_bytes(6));
$write = static fn (string $type, int $pts, string $key, ?string $exp = null): bool
    => db_tx(static fn (): bool => points_write($id, $type, $pts, "{$key}:{$run}", expiresAt: $exp));
try {
    check('first write accepted', $write('earn', 100, 'test:a', now_utc(-86400)));
    check('duplicate event_key ignored', !$write('earn', 100, 'test:a', now_utc(-86400)));
    check('duplicate leaves balance alone', balance($id) === 100, (string) balance($id));
    $write('earn', 50, 'test:b', now_utc(86400));
    $write('adjust', 20, 'test:c');
    $write('adjust', -30, 'test:d');

    check('expires 70 (100 - 30 spent)', member_expire($id, now_utc(), '2000-01-01') === 70);
    check('second run same day writes nothing', member_expire($id, now_utc(), '2000-01-01') === 0);
    check('second run next day writes nothing', member_expire($id, now_utc(), '2000-01-02') === 0);
    check('remaining balance 70', balance($id) === 70, (string) balance($id));

    // Sale before a rule existed must not silently use a later rule.
    $threw = false;
    try {
        point_rule_at('2000-01-01 00:00:00');
    } catch (RuntimeException) {
        $threw = true;
    }
    check('no rule in force -> error, not a guess', $threw);

    // Rule versions: scheduled rule applies only from its date; rolled back so dev rules stay untouched.
    db()->beginTransaction();
    $v = (int) db_q('SELECT MAX(version) FROM point_rules')->fetchColumn();
    db_q(
        'INSERT INTO point_rules (version, rupiah_per_point, rate_device_permille, rate_accessory_permille, max_balance, expiry_months, effective_from) VALUES (?, 5000, 1000, 1000, 100, 1, ?)',
        [$v + 1, now_utc(3600)]
    );
    check('old rule before the date, new rule after', point_rule_at(now_utc())['version'] === $v && point_rule_at(now_utc(3600))['version'] === $v + 1);

    db_q("INSERT INTO sales_transactions (source, external_id, member_id, transaction_at) VALUES ('manual', ?, ?, ?)", ["TEST-{$run}", $id, now_utc(3600)]);
    $tx = (int) db()->lastInsertId();
    db_q("INSERT INTO sales_items (transaction_id, line_no, qty, net_amount, reward_class) VALUES (?, 1, 1, 100000, 'device'), (?, 2, 1, 100000, 'device')", [$tx, $tx]);
    points_award($tx);
    $rows = db_q('SELECT points, rule_version, expires_at FROM points_ledger WHERE event_key LIKE ? ORDER BY id', ["earn:manual:TEST-{$run}:%"])->fetchAll();
    check('earn uses rule at transaction_at', ($rows[0]['points'] ?? 0) === 20 && $rows[0]['rule_version'] === $v + 1, json_encode($rows));
    check('max_balance clamps the last line to 10', ($rows[1]['points'] ?? 0) === 10 && balance($id) === 100, json_encode($rows));
    check('expires_at set about a month out', ($rows[0]['expires_at'] ?? '') > now_utc(27 * 86400) && $rows[0]['expires_at'] < now_utc(32 * 86400), json_encode($rows));
    points_award($tx);
    check('awarding twice adds nothing', balance($id) === 100);
    db()->rollBack();

    check('SUM(ledger) = points_balance', ledger_sum($id) === balance($id));
} finally {
    if (db()->inTransaction()) {
        db()->rollBack();
    }
    test_member_delete($id);
}

echo $fails ? "\n{$fails} check(s) FAILED\n" : "\nAll checks passed\n";
exit($fails ? 1 : 0);
