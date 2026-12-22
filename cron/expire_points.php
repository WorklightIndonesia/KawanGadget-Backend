<?php
declare(strict_types=1);

// Daily at 01:00 WIB (18:00 UTC): php cron/expire_points.php
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

// GET_LOCK names are shared by the whole DB server, so include the database name.
$lock = db_q("SELECT CONCAT(DATABASE(), ':expire_points')")->fetchColumn();
if ((int) db_q('SELECT GET_LOCK(?, 0)', [$lock])->fetchColumn() !== 1) {
    echo "Already running, skipped.\n";
    exit(0);
}

$now = now_utc();
$day = gmdate('Y-m-d', time() + 7 * 3600);
$members = $total = $failed = 0;
try {
    // ponytail: rescans every member with any expired lot; add a processed marker if this gets slow.
    $ids = db_q('SELECT DISTINCT member_id FROM points_ledger WHERE points > 0 AND expires_at <= ?', [$now])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        try {
            $points = member_expire($id, $now, $day);
            $members += $points > 0 ? 1 : 0;
            $total += $points;
        } catch (Throwable $e) {
            $failed++;
            log_write('error', 'expire_points: member failed', ['member_id' => $id, 'err' => $e->getMessage()]);
        }
    }
    audit('cron', null, 'points.expire', null, null, ['day' => $day, 'members' => $members, 'points' => $total, 'failed' => $failed]);
} finally {
    db_q('SELECT RELEASE_LOCK(?)', [$lock]);
}
echo "Expired {$total} points from {$members} member(s), {$failed} failed.\n";
exit($failed ? 1 : 0);
