<?php
declare(strict_types=1);

// Copy to config.php (outside public/, never committed) and fill in per environment.
return [
    'env' => 'dev', // dev | staging | prod
    'db' => [
        'host' => 'localhost',
        'port' => 3306,
        'name' => 'kg_dev',
        'user' => 'kg_dev',
        'pass' => '',
    ],
    // Extra CORS origins, honoured ONLY when env = dev (e.g. http://localhost:5173).
    'cors_dev_origins' => [],
    'log_dir' => __DIR__ . '/logs',
];
