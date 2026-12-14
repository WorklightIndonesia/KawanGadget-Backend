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
