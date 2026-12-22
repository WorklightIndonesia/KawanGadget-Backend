<?php
declare(strict_types=1);

// Usage: php tests/concurrency_redeem.php [rounds]
// `php -S` serves one request at a time (always so on Windows), so one server could never show a
// race. This starts TWO servers on the same DB and fires one request at each, in parallel.
require __DIR__ . '/lib.php';

const COST = 100;
$rounds = max(1, (int) ($argv[1] ?? 5));
$ports = [18081, 18082];
$root = dirname(__DIR__);

/** Fire one redeem per [port, barcode, reward, key] at the same time. Returns decoded bodies + status. */
function fire(array $jobs, string $token): array
{
    $mh = curl_multi_init();
    $handles = [];
    foreach ($jobs as [$port, $barcode, $reward, $key]) {
        $ch = curl_init("http://127.0.0.1:{$port}/v1/cashier/redemptions");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$token}", "Idempotency-Key: {$key}"],
            CURLOPT_POSTFIELDS => json_encode(['barcode_token' => $barcode, 'reward_id' => $reward]),
        ]);
        curl_multi_add_handle($mh, $ch);
        $handles[] = $ch;
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.1);
    } while ($running);
    return array_map(static fn ($ch): array => [
        'status' => curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
        'start' => curl_getinfo($ch, CURLINFO_PRETRANSFER_TIME),
        'total' => curl_getinfo($ch, CURLINFO_TOTAL_TIME),
        'body' => json_decode((string) curl_multi_getcontent($ch), true),
    ], $handles);
}

/** Sorted list of outcomes, e.g. ['201', 'POINTS_INSUFFICIENT']. */
function outcomes(array $res): array
{
    $out = array_map(static fn (array $r): string => $r['body']['error']['code'] ?? (string) $r['status'], $res);
    sort($out);
    return $out;
}

$servers = $members = $staffIds = $rewards = [];
try {
    foreach ($ports as $port) {
        $servers[] = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', "{$root}/public", "{$root}/public/index.php"],
            [['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']],
            $pipes
        );
    }
    foreach ($ports as $port) {
        for ($i = 0; $i < 50 && !($s = @fsockopen('127.0.0.1', $port, $no, $str, 0.2)); $i++) {
            usleep(100_000);
        }
        $s ? fclose($s) : throw new RuntimeException("Server on port {$port} did not start");
    }

    $newReward = static function (?int $stock) use (&$rewards): int {
        db_q("INSERT INTO rewards (name, points_cost, stock, status) VALUES ('Test Reward', ?, ?, 'active')", [COST, $stock]);
        return $rewards[] = (int) db()->lastInsertId();
    };
    // A fresh cashier per round keeps the 10-per-minute redeem limit out of the way.
    $newCashier = static function () use (&$staffIds): string {
        db_q("INSERT INTO staff (username, name, password_hash, role) VALUES (?, 'Test Kasir', '!', 'kasir')", ['test_' . bin2hex(random_bytes(6))]);
        $staffIds[] = $id = (int) db()->lastInsertId();
        return session_create('staff', $id, 600)['token'];
    };
    $newMember = static function (int $points) use (&$members): array {
        $m = test_member();
        $members[] = $m['id'];
        db_tx(static fn (): bool => points_write($m['id'], 'adjust', $points, 'test:' . bin2hex(random_bytes(8))));
        return $m;
    };
    $key = static fn (): string => bin2hex(random_bytes(16));
    $unlimited = $newReward(null);

    for ($n = 1; $n <= $rounds; $n++) {
        $token = $newCashier();

        $m = $newMember(COST);
        $res = fire([[$ports[0], $m['barcode'], $unlimited, $key()], [$ports[1], $m['barcode'], $unlimited, $key()]], $token);
        check("round {$n}: one redeem wins, one POINTS_INSUFFICIENT", outcomes($res) === ['201', 'POINTS_INSUFFICIENT'], json_encode(outcomes($res)));
        check("round {$n}: balance 0 and SUM(ledger) matches", balance($m['id']) === 0 && ledger_sum($m['id']) === 0);
        check("round {$n}: requests overlapped", max($res[0]['start'], $res[1]['start']) < min($res[0]['total'], $res[1]['total']));

        $m = $newMember(COST * 3);
        $k = $key();
        $res = fire([[$ports[0], $m['barcode'], $unlimited, $k], [$ports[1], $m['barcode'], $unlimited, $k]], $token);
        check("round {$n}: same key charges once", outcomes($res) === ['200', '201'] && balance($m['id']) === COST * 2, json_encode(outcomes($res)) . ' balance ' . balance($m['id']));

        $limited = $newReward(1);
        [$a, $b] = [$newMember(COST), $newMember(COST)];
        $res = fire([[$ports[0], $a['barcode'], $limited, $key()], [$ports[1], $b['barcode'], $limited, $key()]], $token);
        $stock = db_q('SELECT stock FROM rewards WHERE id = ?', [$limited])->fetchColumn();
        check("round {$n}: last item goes to one member only", outcomes($res) === ['201', 'OUT_OF_STOCK'] && $stock === 0, json_encode(outcomes($res)) . " stock {$stock}");
    }
} finally {
    foreach ($servers as $p) {
        proc_terminate($p);
    }
    array_map(test_member_delete(...), $members);
    foreach ($rewards as $id) {
        db_q('DELETE FROM rewards WHERE id = ?', [$id]);
    }
    foreach ($staffIds as $id) {
        db_q('DELETE FROM staff WHERE id = ?', [$id]);
        rate_clear("redeem:{$id}");
    }
}

echo $fails ? "\n{$fails} check(s) FAILED\n" : "\nAll checks passed\n";
exit($fails ? 1 : 0);
