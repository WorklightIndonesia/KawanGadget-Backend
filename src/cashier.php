<?php
declare(strict_types=1);

// ---------- lookup & redeem ----------

function cashier_member(array $staff): never
{
    $barcode = is_string($_GET['barcode'] ?? null) ? trim($_GET['barcode']) : '';
    validate(['barcode' => $barcode === '' ? 'Required' : null]);
    $id = barcode_member_id($barcode) ?? throw new ApiError(404, 'MEMBER_NOT_FOUND', 'Barcode is not valid, ask the member to refresh it');
    json_ok(cashier_member_view($id));
}

/** 62812****90. Masks any stored format, unlike the logger's redact(), which only matches valid numbers. */
function mask_phone(string $phone): string
{
    return substr($phone, 0, 5) . '****' . substr($phone, -2);
}

/** What a cashier may see: name and masked phone, never the full number. */
function cashier_member_view(int $id): array
{
    $m = db_q('SELECT id, member_no, name, phone, points_balance, status FROM members WHERE id = ?', [$id])->fetch();
    return [
        'id' => $m['id'],
        'member_no' => $m['member_no'],
        'name' => $m['name'],
        'phone' => mask_phone($m['phone']),
        'points_balance' => $m['points_balance'],
        'status' => $m['status'],
    ];
}

function cashier_redeem(array $staff): never
{
    $key = idempotency_key();
    $in = parse_json();
    $barcode = str_in($in, 'barcode_token');
    $rewardId = $in['reward_id'] ?? null;
    validate([
        'barcode_token' => $barcode === '' ? 'Required' : null,
        'reward_id' => is_int($rewardId) && $rewardId > 0 ? null : 'Must be a positive integer',
    ]);
    ['redemption' => $r, 'replayed' => $replayed] = points_redeem($staff['id'], $barcode, $rewardId, $key);
    json_ok(
        redemption_view($r) + ['member' => cashier_member_view($r['member_id'])],
        ['replayed' => $replayed],
        $replayed ? 200 : 201
    );
}

// ---------- manual purchases ----------

function purchase_view(array $t): array
{
    $items = db_q(
        "SELECT i.line_no, i.sku, i.product_name, i.qty, i.net_amount, COALESCE(l.points, 0) AS points
           FROM sales_items i LEFT JOIN points_ledger l ON l.sales_item_id = i.id AND l.type = 'earn'
          WHERE i.transaction_id = ? ORDER BY i.line_no",
        [$t['id']]
    )->fetchAll();
    return [
        'id' => $t['id'],
        'source' => $t['source'],
        'nota' => $t['external_id'],
        'transaction_at' => iso_utc($t['transaction_at']),
        'total_amount' => $t['total_amount'],
        'points_status' => $t['points_status'],
        'points_earned' => array_sum(array_column($items, 'points')),
        'customer_phone' => $t['customer_phone'] === null ? null : mask_phone($t['customer_phone']),
        'member' => $t['member_id'] === null ? null : cashier_member_view($t['member_id']),
        'items' => $items,
    ];
}

function purchase_by_nota(string $nota): ?array
{
    return db_q("SELECT * FROM sales_transactions WHERE source = 'manual' AND type = 'sale' AND external_id = ?", [$nota])->fetch() ?: null;
}

/** Same nota again: return the stored purchase if the request matches it, otherwise 409. */
function purchase_replay(array $t, int $staffId, ?int $memberId, array $lines): never
{
    $stored = db_q('SELECT sku, qty FROM sales_items WHERE transaction_id = ? ORDER BY line_no', [$t['id']])->fetchAll(PDO::FETCH_NUM);
    $sent = array_map(static fn (array $l): array => [$l['sku'], $l['qty']], $lines);
    if ($t['staff_id'] !== $staffId || $stored !== $sent || ($memberId !== null && $t['member_id'] !== $memberId)) {
        throw new ApiError(409, 'NOTA_CONFLICT', 'This nota number is already recorded with different data');
    }
    json_ok(purchase_view($t), ['replayed' => true]);
}

/** Prices, reward classes and points all come from the server; the cashier only sends SKU and qty. */
function cashier_purchase_create(array $staff): never
{
    $in = parse_json();
    $nota = strtoupper(str_in($in, 'nota'));
    $barcode = isset($in['barcode_token']) ? str_in($in, 'barcode_token') : null;
    $items = $in['items'] ?? null;
    validate([
        'nota' => preg_match('#^[A-Z0-9][A-Z0-9/._-]{0,63}$#D', $nota) ? null : 'Required, max 64 characters of A-Z 0-9 / . _ -',
        'barcode_token' => $barcode === '' ? 'Must be a barcode token or omitted' : null,
        'items' => is_array($items) && array_is_list($items) && count($items) >= 1 && count($items) <= 50 ? null : 'Must be a list of 1-50 items',
    ]);

    $lines = [];
    $errors = [];
    foreach ($items as $i => $item) {
        $sku = is_array($item) ? str_in($item, 'sku') : '';
        $qty = is_array($item) ? ($item['qty'] ?? null) : null;
        if (!is_int($qty) || $qty < 1 || $qty > 100) {
            $errors["items.{$i}.qty"] = 'Must be an integer 1-100';
        }
        $variant = $sku === '' ? false : db_q(
            'SELECT v.id, v.sku, v.price, p.name, c.reward_class FROM variants v
               JOIN products p ON p.id = v.product_id JOIN categories c ON c.id = p.category_id WHERE v.sku = ?',
            [$sku]
        )->fetch();
        if (!$variant) {
            $errors["items.{$i}.sku"] = 'Unknown SKU';
        }
        $lines[] = $variant ? $variant + ['qty' => $qty] : [];
    }
    validate($errors);

    $memberId = $barcode === null ? null : barcode_member_id($barcode);
    if ($old = purchase_by_nota($nota)) {
        purchase_replay($old, $staff['id'], $memberId, $lines);
    }
    if ($barcode !== null && $memberId === null) {
        throw new ApiError(404, 'MEMBER_NOT_FOUND', 'Barcode is not valid, ask the member to refresh it');
    }

    try {
        db_tx(static function (PDO $pdo) use ($staff, $nota, $memberId, $barcode, $lines): void {
            if ($memberId !== null) {
                member_lock($memberId, $barcode);
            }
            $total = array_sum(array_map(static fn (array $l): int => $l['price'] * $l['qty'], $lines));
            db_q(
                "INSERT INTO sales_transactions (source, external_id, member_id, transaction_at, total_amount, points_status, staff_id)
                 VALUES ('manual', ?, ?, ?, ?, ?, ?)",
                [$nota, $memberId, now_utc(), $total, $memberId === null ? 'needs_member' : 'pending', $staff['id']]
            );
            $id = (int) $pdo->lastInsertId();
            foreach ($lines as $i => $l) {
                db_q(
                    'INSERT INTO sales_items (transaction_id, line_no, sku, variant_id, product_name, qty, net_amount, reward_class) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
                    [$id, $i + 1, $l['sku'], $l['id'], $l['name'], $l['qty'], $l['price'] * $l['qty'], $l['reward_class']]
                );
            }
            if ($memberId !== null) {
                points_award($id);
            }
            audit('staff', $staff['id'], 'purchase.create', 'sales_transaction', (string) $id, ['nota' => $nota, 'total' => $total]);
        });
    } catch (PDOException $e) {
        if (is_dup($e, 'uq_sales_source_external')) {
            purchase_replay(purchase_by_nota($nota), $staff['id'], $memberId, $lines);
        }
        throw $e;
    }
    json_ok(purchase_view(purchase_by_nota($nota)), ['replayed' => false], 201);
}

function cashier_purchases_unmatched(array $staff): never
{
    json_list('*', "sales_transactions WHERE points_status = 'needs_member'", [], 'transaction_at DESC, id DESC', purchase_view(...));
}

/** Attach a member to an unmatched sale. Points use the rule in force when the sale happened. */
function cashier_purchase_attach(array $staff, string $id): never
{
    $id = path_id($id);
    $barcode = str_in(parse_json(), 'barcode_token');
    validate(['barcode_token' => $barcode === '' ? 'Required' : null]);
    $memberId = barcode_member_id($barcode) ?? throw new ApiError(404, 'MEMBER_NOT_FOUND', 'Barcode is not valid, ask the member to refresh it');

    $replayed = db_tx(static function () use ($staff, $id, $barcode, $memberId): bool {
        member_lock($memberId, $barcode);
        $t = db_q('SELECT member_id, points_status FROM sales_transactions WHERE id = ? FOR UPDATE', [$id])->fetch();
        if (!$t) {
            throw new ApiError(404, 'NOT_FOUND', 'Purchase not found');
        }
        if ($t['member_id'] === $memberId) {
            return true;
        }
        if ($t['member_id'] !== null || $t['points_status'] !== 'needs_member') {
            throw new ApiError(409, 'PURCHASE_NOT_ATTACHABLE', 'This purchase already has a member or cannot earn points');
        }
        db_q('UPDATE sales_transactions SET member_id = ? WHERE id = ?', [$memberId, $id]);
        points_award($id);
        audit('staff', $staff['id'], 'purchase.attach_member', 'sales_transaction', (string) $id, ['member_id' => $memberId]);
        return false;
    });
    json_ok(purchase_view(db_q('SELECT * FROM sales_transactions WHERE id = ?', [$id])->fetch()), ['replayed' => $replayed]);
}
