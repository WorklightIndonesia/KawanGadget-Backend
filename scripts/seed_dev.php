<?php
declare(strict_types=1);

// Usage: php scripts/seed_dev.php [--reset-passwords]
// Idempotent dev/staging seed. Staff passwords are random and printed ONCE.
if (PHP_SAPI !== 'cli') {
    exit(1);
}
require dirname(__DIR__) . '/src/bootstrap.php';

if ((config()['env'] ?? '') === 'prod') {
    fwrite(STDERR, "Refusing to seed: env is prod.\n");
    exit(1);
}
$resetPasswords = in_array('--reset-passwords', $argv, true);
$json = static fn (mixed $v): string => json_encode($v, JSON_FLAGS);

// --- staff ---
foreach ([['admin', 'Admin Dev', 'admin'], ['kasir', 'Kasir Dev', 'kasir']] as [$username, $name, $role]) {
    $id = db_q('SELECT id FROM staff WHERE username = ?', [$username])->fetchColumn();
    if ($id && !$resetPasswords) {
        echo "staff {$username}: exists (use --reset-passwords to rotate)\n";
        continue;
    }
    $password = bin2hex(random_bytes(9));
    $hash = password_hash($password, PASSWORD_DEFAULT);
    if ($id) {
        db_q('UPDATE staff SET password_hash = ? WHERE id = ?', [$hash, $id]);
        db_q("DELETE FROM sessions WHERE staff_id = ?", [$id]);
    } else {
        db_q('INSERT INTO staff (username, name, password_hash, role) VALUES (?, ?, ?, ?)', [$username, $name, $hash, $role]);
    }
    echo "staff {$username} ({$role}) password: {$password}\n";
}

// --- point rules v1 (placeholders; real values arrive as a new version) ---
db_q(
    'INSERT IGNORE INTO point_rules (version, rupiah_per_point, rate_device_permille, rate_accessory_permille, min_redeem, max_balance, expiry_months, effective_from, notes)
     VALUES (1, 10000, 1000, 2000, 0, NULL, 12, ?, ?)',
    [now_utc(), 'Placeholder dev defaults']
);

// --- settings ---
foreach ([
    'app_min_version' => ['android' => '1.0.0', 'ios' => '1.0.0'],
    'maintenance' => ['enabled' => false, 'message' => null],
] as $key => $value) {
    db_q('INSERT IGNORE INTO settings (setting_key, value_json) VALUES (?, ?)', [$key, $json($value)]);
}

// --- sample catalog ---
db_q("INSERT IGNORE INTO brands (name, slug) VALUES ('Contoh Brand', 'contoh-brand')");
db_q("INSERT IGNORE INTO categories (name, slug, reward_class) VALUES ('Smartphone', 'smartphone', 'device'), ('Aksesoris', 'aksesoris', 'accessory')");
$brandId = (int) db_q("SELECT id FROM brands WHERE slug = 'contoh-brand'")->fetchColumn();
$catId = (int) db_q("SELECT id FROM categories WHERE slug = 'smartphone'")->fetchColumn();
db_q(
    "INSERT IGNORE INTO products (brand_id, category_id, name, slug, description, status) VALUES (?, ?, 'Contoh Phone X', 'contoh-phone-x', 'Produk contoh untuk dev.', 'active')",
    [$brandId, $catId]
);
$productId = (int) db_q("SELECT id FROM products WHERE slug = 'contoh-phone-x'")->fetchColumn();
db_q(
    "INSERT IGNORE INTO product_attributes (product_id, name, label, values_json) VALUES (?, 'color', 'Warna', ?)",
    [$productId, $json(['Hitam', 'Putih'])]
);
foreach ([['CPX-128-BLK', 'Hitam', '#111111'], ['CPX-128-WHT', 'Putih', '#F5F5F5']] as $i => [$sku, $color, $hex]) {
    db_q(
        'INSERT IGNORE INTO variants (product_id, sku, attrs_json, attrs_key, swatch_hex, srp, price, member_price, sort)
         VALUES (?, ?, ?, ?, ?, 5999000, 5799000, 5699000, ?)',
        [$productId, $sku, $json(['color' => $color]), 'color=' . strtolower($color), $hex, $i]
    );
}

// --- accessory sample (2x points rate) and one reward, so Fase 1 flows have data ---
$accId = (int) db_q("SELECT id FROM categories WHERE slug = 'aksesoris'")->fetchColumn();
db_q(
    "INSERT IGNORE INTO products (brand_id, category_id, name, slug, description, status) VALUES (?, ?, 'Contoh Case X', 'contoh-case-x', 'Aksesoris contoh untuk dev.', 'active')",
    [$brandId, $accId]
);
$caseId = (int) db_q("SELECT id FROM products WHERE slug = 'contoh-case-x'")->fetchColumn();
db_q("INSERT IGNORE INTO variants (product_id, sku, attrs_json, attrs_key, price) VALUES (?, 'CCX-CLR', ?, 'color=bening', 155000)", [$caseId, $json(['color' => 'Bening'])]);
if (!db_q("SELECT 1 FROM rewards WHERE name = 'Contoh Voucher'")->fetchColumn()) {
    db_q("INSERT INTO rewards (name, description, points_cost) VALUES ('Contoh Voucher', 'Reward contoh untuk dev.', 100)");
}

// --- initial published snapshots (v1) so public endpoints never read drafts ---
$variants = db_q('SELECT sku, attrs_json, swatch_hex, srp, price, member_price FROM variants WHERE product_id = ? ORDER BY sort', [$productId])->fetchAll();
foreach ($variants as &$v) {
    $v['attrs'] = json_decode($v['attrs_json'], true);
    unset($v['attrs_json']);
    foreach (['srp', 'price', 'member_price'] as $k) {
        $v[$k] = (int) $v[$k];
    }
}
unset($v);
$snapshots = [
    'home' => ['banners' => [], 'collections' => []],
    'catalog' => [
        'brands' => [['name' => 'Contoh Brand', 'slug' => 'contoh-brand']],
        'categories' => [
            ['name' => 'Smartphone', 'slug' => 'smartphone', 'reward_class' => 'device'],
            ['name' => 'Aksesoris', 'slug' => 'aksesoris', 'reward_class' => 'accessory'],
        ],
        'products' => [[
            'id' => $productId, 'slug' => 'contoh-phone-x', 'name' => 'Contoh Phone X',
            'brand' => 'contoh-brand', 'category' => 'smartphone', 'variants' => $variants,
        ]],
    ],
    'site' => ['content' => (object) []],
];
foreach ($snapshots as $channel => $payload) {
    $exists = db_q('SELECT 1 FROM published_snapshots WHERE channel = ?', [$channel])->fetchColumn();
    if (!$exists) {
        db_q('INSERT INTO published_snapshots (channel, version, payload) VALUES (?, 1, ?)', [$channel, $json($payload)]);
        echo "snapshot {$channel} v1 published\n";
    }
}

echo "Seed done.\n";
