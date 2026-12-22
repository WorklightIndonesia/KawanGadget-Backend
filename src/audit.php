<?php
declare(strict_types=1);

function audit(string $actorType, ?int $actorId, string $action, ?string $entity = null, ?string $entityId = null, array $data = []): void
{
    db_q(
        'INSERT INTO audit_log (actor_type, actor_id, action, entity, entity_id, data_json, request_id, ip, created_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [
            $actorType, $actorId, $action, $entity, $entityId,
            $data ? json_encode(redact($data), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : null,
            request_id(), client_ip(), now_utc(),
        ]
    );
}

function admin_audit_log(array $staff): never
{
    $where = '1 = 1';
    $params = [];
    foreach (['action', 'entity', 'entity_id', 'actor_type'] as $f) {
        if (is_string($_GET[$f] ?? null) && $_GET[$f] !== '') {
            $where .= " AND {$f} = ?";
            $params[] = $_GET[$f];
        }
    }
    json_list('*', "audit_log WHERE {$where}", $params, 'id DESC', static fn (array $r): array => [
        'id' => $r['id'],
        'actor_type' => $r['actor_type'],
        'actor_id' => $r['actor_id'],
        'action' => $r['action'],
        'entity' => $r['entity'],
        'entity_id' => $r['entity_id'],
        'data' => (object) json_decode($r['data_json'] ?? '{}', true),
        'request_id' => $r['request_id'],
        'ip' => $r['ip'],
        'created_at' => iso_utc($r['created_at']),
    ]);
}
