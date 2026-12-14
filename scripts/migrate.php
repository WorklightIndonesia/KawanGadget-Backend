<?php
declare(strict_types=1);

// Usage: php scripts/migrate.php   — applies unapplied migrations/*.sql in name order.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

$pdo = db();
$pdo->exec('CREATE TABLE IF NOT EXISTS schema_migrations (
  version VARCHAR(191) NOT NULL PRIMARY KEY,
  applied_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');

$applied = array_flip($pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN));
$files = glob(dirname(__DIR__) . '/migrations/*.sql');
sort($files);

$ran = 0;
foreach ($files as $file) {
    $version = basename($file, '.sql');
    if (isset($applied[$version])) {
        continue;
    }
    // ponytail: naive split on ';' at end of line; fine for plain DDL/DML, breaks on routines/triggers.
    $sql = preg_replace('/^\s*--.*$/m', '', file_get_contents($file));
    $statements = array_filter(array_map('trim', preg_split('/;\s*$/m', $sql)));
    echo "Applying {$version} (" . count($statements) . " statements)...\n";
    foreach ($statements as $i => $stmt) {
        try {
            $pdo->exec($stmt);
        } catch (PDOException $e) {
            fwrite(STDERR, "FAILED {$version} statement #" . ($i + 1) . ': ' . $e->getMessage() . "\n"
                . "DDL auto-commits: earlier statements stay applied. Fix the file and re-run (statements are IF NOT EXISTS).\n");
            exit(1);
        }
    }
    db_q('INSERT INTO schema_migrations (version, applied_at) VALUES (?, ?)', [$version, now_utc()]);
    echo "  ok\n";
    $ran++;
}
echo $ran ? "Done: {$ran} migration(s) applied.\n" : "Nothing to migrate.\n";
