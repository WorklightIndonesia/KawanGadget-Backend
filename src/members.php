<?php
declare(strict_types=1);

// ---------- shared ----------

/** The member's own view of the account. */
function member_view(array $m): array
{
    return [
        'id' => $m['id'],
        'member_no' => $m['member_no'],
        'name' => $m['name'],
        'phone' => $m['phone'],
        'birth_date' => $m['birth_date'],
        'barcode_token' => $m['barcode_token'],
        'points_balance' => $m['points_balance'],
        'stamps' => $m['stamps'],
        'created_at' => iso_utc($m['created_at']),
    ];
}

function barcode_member_id(string $barcode): ?int
{
    $id = db_q('SELECT id FROM members WHERE barcode_token = ? AND deleted_at IS NULL', [$barcode])->fetchColumn();
    return $id === false ? null : $id;
}

/**
 * Lock an existing member row for a points change. With $barcode (cashier flows) the member must
 * also be active and still hold that barcode; admins may adjust blocked members.
 */
function member_lock(int $id, ?string $barcode = null): array
{
    $m = db_q('SELECT id, status, barcode_token, points_balance FROM members WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$id])->fetch();
    if (!$m || ($barcode !== null && strcasecmp($m['barcode_token'], $barcode) !== 0)) {
        throw new ApiError(404, 'MEMBER_NOT_FOUND', 'Member not found');
    }
    if ($barcode !== null && $m['status'] !== 'active') {
        throw new ApiError(403, 'MEMBER_BLOCKED', 'This member is not active');
    }
    return $m;
}

/** Validated profile fields present in $in (name, birth_date). birth_date may be null. */
function profile_fields(array $in): array
{
    $set = [];
    $errors = [];
    if (array_key_exists('name', $in)) {
        $set['name'] = str_in($in, 'name');
        $errors['name'] = ($set['name'] === '' || mb_strlen($set['name']) > 100) ? 'Required, max 100 characters' : null;
    }
    if (array_key_exists('birth_date', $in)) {
        $set['birth_date'] = $in['birth_date'] === null ? null : str_in($in, 'birth_date');
        $errors['birth_date'] = ($set['birth_date'] !== null && !valid_birth_date($set['birth_date'])) ? 'Must be a valid past date (YYYY-MM-DD) or null' : null;
    }
    return [$set, $errors];
}

/** $set keys are column names chosen by our code, never by the client. */
function member_update(int $id, array $set): void
{
    if (!$set) {
        throw new ApiError(422, 'VALIDATION_FAILED', 'Nothing to update');
    }
    db_q('UPDATE members SET ' . implode(' = ?, ', array_keys($set)) . ' = ? WHERE id = ?', [...array_values($set), $id]);
}

function device_view(array $d): array
{
    return [
        'id' => $d['id'],
        'device_name' => $d['device_name'],
        'serial_number' => $d['serial_number'],
        'product_id' => $d['product_id'],
        'purchased_at' => $d['purchased_at'],
        'warranty_until' => $d['warranty_until'],
        'notes' => $d['notes'],
    ];
}

// ---------- /v1/me ----------

function me_get(array $member): never
{
    json_ok(member_view($member));
}

function me_update(array $member): never
{
    [$set, $errors] = profile_fields(parse_json());
    validate($errors);
    member_update($member['id'], $set);
    audit('member', $member['id'], 'member.update', 'member', (string) $member['id'], ['fields' => array_keys($set)]);
    json_ok(member_view($set + $member));
}

function me_change_pin(array $member): never
{
    $in = parse_json();
    $current = str_in($in, 'current_pin');
    $new = str_in($in, 'new_pin');
    validate([
        'current_pin' => valid_pin($current) ? null : 'Must be exactly 6 digits',
        'new_pin' => !valid_pin($new) ? 'Must be exactly 6 digits' : ($new === $current ? 'Must differ from the current PIN' : null),
    ]);
    member_verify_pin($member['id'], $current);
    $hash = password_hash($new, PASSWORD_DEFAULT);
    db_tx(static function () use ($member, $hash): void {
        db_q('UPDATE members SET pin_hash = ? WHERE id = ?', [$hash, $member['id']]);
        db_q('DELETE FROM sessions WHERE member_id = ? AND id <> ?', [$member['id'], $member['session_id']]);
        audit('member', $member['id'], 'member.pin_change', 'member', (string) $member['id']);
    });
    json_ok(['changed' => true]);
}

function me_rotate_barcode(array $member): never
{
    $token = new_barcode_token();
    $now = now_utc();
    db_q('UPDATE members SET barcode_token = ?, barcode_rotated_at = ? WHERE id = ?', [$token, $now, $member['id']]);
    audit('member', $member['id'], 'member.barcode_rotate', 'member', (string) $member['id']);
    json_ok(['barcode_token' => $token, 'rotated_at' => iso_utc($now)]);
}

function me_devices(array $member): never
{
    json_list('*', 'member_devices WHERE member_id = ?', [$member['id']], 'id DESC', device_view(...));
}

/** Product ids only: names and prices come from the published catalog, so drafts never leak here. */
function me_favorites(array $member): never
{
    json_list('product_id, created_at', 'favorites WHERE member_id = ?', [$member['id']], 'created_at DESC, product_id', static fn (array $f): array => [
        'product_id' => $f['product_id'],
        'created_at' => iso_utc($f['created_at']),
    ]);
}

function me_favorite_put(array $member, string $product_id): never
{
    $productId = path_id($product_id);
    if (!db_q("SELECT 1 FROM products WHERE id = ? AND status = 'active'", [$productId])->fetchColumn()) {
        throw new ApiError(404, 'NOT_FOUND', 'Product not found');
    }
    db_q(
        'INSERT INTO favorites (member_id, product_id, created_at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE product_id = product_id',
        [$member['id'], $productId, now_utc()]
    );
    json_ok(['product_id' => $productId, 'favorite' => true]);
}

function me_favorite_delete(array $member, string $product_id): never
{
    $productId = path_id($product_id);
    db_q('DELETE FROM favorites WHERE member_id = ? AND product_id = ?', [$member['id'], $productId]);
    json_ok(['product_id' => $productId, 'favorite' => false]);
}

/**
 * Anonymize the account. Ledger, sales and redemptions stay so the books still add up. phone and
 * barcode_token are NOT NULL UNIQUE, so they get unique placeholders; the phone can register again.
 */
function me_delete(array $member): never
{
    $pin = str_in(parse_json(), 'pin');
    validate(['pin' => valid_pin($pin) ? null : 'Must be exactly 6 digits']);
    member_verify_pin($member['id'], $pin);
    $id = $member['id'];
    db_tx(static function () use ($id): void {
        member_lock($id);
        db_q(
            "UPDATE members SET name = 'Deleted member', phone = ?, phone_verified_at = NULL, birth_date = NULL, pin_hash = NULL,
                    barcode_token = ?, status = 'blocked', deleted_at = ? WHERE id = ?",
            ["deleted:{$id}", new_barcode_token(), now_utc(), $id]
        );
        foreach (['sessions', 'favorites', 'member_devices', 'external_customer_map'] as $table) {
            db_q("DELETE FROM {$table} WHERE member_id = ?", [$id]);
        }
        db_q('UPDATE sales_transactions SET customer_phone = NULL WHERE member_id = ?', [$id]);
        audit('member', $id, 'member.delete', 'member', (string) $id);
    });
    json_ok(['deleted' => true]);
}

// ---------- admin ----------

function admin_member_view(array $m): array
{
    $view = member_view($m) + [
        'status' => $m['status'],
        'phone_verified_at' => iso_utc($m['phone_verified_at']),
        'locked_until' => iso_utc($m['locked_until']),
        'deleted_at' => iso_utc($m['deleted_at']),
    ];
    unset($view['barcode_token']); // a live barcode is a credential at the till
    return $view;
}

function admin_member_get_row(int $id): array
{
    return db_q('SELECT * FROM members WHERE id = ?', [$id])->fetch() ?: throw new ApiError(404, 'MEMBER_NOT_FOUND', 'Member not found');
}

function admin_members_list(array $staff): never
{
    $where = 'deleted_at IS NULL';
    $params = [];
    $q = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
    if ($q !== '') {
        $like = '%' . addcslashes($q, '\\%_') . '%';
        $where .= ' AND (name LIKE ? OR member_no LIKE ? OR phone LIKE ? OR phone = ?)';
        array_push($params, $like, $like, $like, normalize_phone($q) ?? '');
    }
    if (in_array($_GET['status'] ?? null, ['active', 'blocked', 'merged'], true)) {
        $where .= ' AND status = ?';
        $params[] = $_GET['status'];
    }
    json_list('*', "members WHERE {$where}", $params, 'id DESC', admin_member_view(...));
}

function admin_member_get(array $staff, string $id): never
{
    $m = admin_member_get_row(path_id($id));
    $devices = db_q('SELECT * FROM member_devices WHERE member_id = ? ORDER BY id DESC', [$m['id']])->fetchAll();
    json_ok(admin_member_view($m) + ['devices' => array_map(device_view(...), $devices)]);
}

/** Also the PIN reset path while OTP is unavailable. Phone, PIN or block changes end all sessions. */
function admin_member_update(array $staff, string $id): never
{
    $id = path_id($id);
    $in = parse_json();
    [$set, $errors] = profile_fields($in);
    if (array_key_exists('phone', $in)) {
        $set['phone'] = normalize_phone(str_in($in, 'phone'));
        $errors['phone'] = $set['phone'] === null ? 'Must be an Indonesian mobile number' : null;
    }
    if (array_key_exists('status', $in)) {
        $set['status'] = str_in($in, 'status');
        $errors['status'] = in_array($set['status'], ['active', 'blocked'], true) ? null : 'Must be active or blocked';
    }
    $pin = array_key_exists('pin', $in) ? str_in($in, 'pin') : null;
    if ($pin !== null) {
        $errors['pin'] = valid_pin($pin) ? null : 'Must be exactly 6 digits';
    }
    validate($errors);
    if ($pin !== null) {
        $set += ['pin_hash' => password_hash($pin, PASSWORD_DEFAULT), 'fail_count' => 0, 'locked_until' => null];
    }

    try {
        db_tx(static function () use ($staff, $id, $set, $pin): void {
            $m = member_lock($id);
            if ($m['status'] === 'merged') {
                throw new ApiError(409, 'MEMBER_MERGED', 'Merged members cannot be edited');
            }
            // A new number has not been verified, whatever the old one was.
            member_update($id, isset($set['phone']) ? $set + ['phone_verified_at' => null] : $set);
            if ($pin !== null || isset($set['phone']) || ($set['status'] ?? '') === 'blocked') {
                db_q('DELETE FROM sessions WHERE member_id = ?', [$id]);
            }
            $fields = array_values(array_diff(array_keys($set), ['fail_count', 'locked_until', 'pin_hash']));
            audit('staff', $staff['id'], $pin !== null ? 'member.pin_reset' : 'member.admin_update', 'member', (string) $id, ['fields' => $fields]);
        });
    } catch (PDOException $e) {
        throw is_dup($e, 'uq_members_phone') ? new ApiError(409, 'PHONE_TAKEN', 'Phone number is already registered') : $e;
    }
    json_ok(admin_member_view(admin_member_get_row($id)));
}

function admin_member_device_add(array $staff, string $id): never
{
    $id = path_id($id);
    $in = parse_json();
    $name = str_in($in, 'device_name');
    $serial = str_in($in, 'serial_number');
    $notes = str_in($in, 'notes');
    $productId = $in['product_id'] ?? null;
    $purchased = isset($in['purchased_at']) ? str_in($in, 'purchased_at') : null;
    $warranty = isset($in['warranty_until']) ? str_in($in, 'warranty_until') : null;
    $isDate = static fn (string $d): bool => ($p = DateTimeImmutable::createFromFormat('!Y-m-d', $d)) && $p->format('Y-m-d') === $d;
    validate([
        'device_name' => ($name === '' || mb_strlen($name) > 200) ? 'Required, max 200 characters' : null,
        'serial_number' => mb_strlen($serial) > 64 ? 'Max 64 characters' : null,
        'notes' => mb_strlen($notes) > 500 ? 'Max 500 characters' : null,
        'product_id' => $productId !== null && (!is_int($productId) || !db_q('SELECT 1 FROM products WHERE id = ?', [$productId])->fetchColumn()) ? 'Unknown product' : null,
        'purchased_at' => $purchased !== null && !$isDate($purchased) ? 'Must be YYYY-MM-DD' : null,
        'warranty_until' => $warranty !== null && !$isDate($warranty) ? 'Must be YYYY-MM-DD' : null,
    ]);
    $deviceId = db_tx(static function (PDO $pdo) use ($staff, $id, $name, $serial, $notes, $productId, $purchased, $warranty): int {
        member_lock($id);
        db_q(
            'INSERT INTO member_devices (member_id, product_id, device_name, serial_number, purchased_at, warranty_until, notes, created_by_staff_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$id, $productId, $name, $serial ?: null, $purchased, $warranty, $notes ?: null, $staff['id']]
        );
        $deviceId = (int) $pdo->lastInsertId();
        audit('staff', $staff['id'], 'member.device_add', 'member', (string) $id, ['device_id' => $deviceId]);
        return $deviceId;
    });
    json_ok(device_view(db_q('SELECT * FROM member_devices WHERE id = ?', [$deviceId])->fetch()), [], 201);
}
