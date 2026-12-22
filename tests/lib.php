<?php
declare(strict_types=1);

// Helpers for tests that talk to the dev/staging DB directly. They only touch rows they create.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';
if ((config()['env'] ?? '') === 'prod') {
    fwrite(STDERR, "Refusing to run tests: env is prod.\n");
    exit(1);
}

$fails = 0;
function check(string $name, bool $ok, string $detail = ''): void
{
    global $fails;
    echo ($ok ? '  PASS ' : '  FAIL ') . $name . ($ok || $detail === '' ? '' : " — {$detail}") . "\n";
    $fails += $ok ? 0 : 1;
}

/** @return array{id:int, barcode:string} */
function test_member(): array
{
    $barcode = new_barcode_token();
    db_q('INSERT INTO members (name, phone, barcode_token) VALUES (?, ?, ?)', ['Test Member', 'test:' . bin2hex(random_bytes(6)), $barcode]);
    return ['id' => (int) db()->lastInsertId(), 'barcode' => $barcode];
}

function test_member_delete(int $id): void
{
    db_q('DELETE FROM points_ledger WHERE member_id = ? ORDER BY id DESC', [$id]);
    db_q('DELETE FROM redemptions WHERE member_id = ?', [$id]);
    db_q('DELETE FROM sales_transactions WHERE member_id = ?', [$id]);
    db_q('DELETE FROM members WHERE id = ?', [$id]);
}

function balance(int $memberId): int
{
    return db_q('SELECT points_balance FROM members WHERE id = ?', [$memberId])->fetchColumn();
}

function ledger_sum(int $memberId): int
{
    return (int) db_q('SELECT SUM(points) FROM points_ledger WHERE member_id = ?', [$memberId])->fetchColumn();
}
