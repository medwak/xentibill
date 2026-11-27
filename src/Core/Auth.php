<?php

declare(strict_types=1);

namespace Xentibill\Core;

final class Auth
{
    private static ?array $user = null;

    public static function attempt(string $email, string $password): bool
    {
        $user = Db::get()->one(
            'SELECT u.*, t.status AS tenant_status FROM users u JOIN tenants t ON t.id = u.tenant_id WHERE lower(u.email) = lower(:e)',
            ['e' => $email]
        );
        if ($user === null || !password_verify($password, $user['password_hash'])) {
            return false;
        }
        if ($user['tenant_status'] !== 'active') {
            return false;
        }
        Session::regenerate();
        Session::put('user_id', (int) $user['id']);
        Db::get()->exec('UPDATE users SET last_login_at = now() WHERE id = :id', ['id' => $user['id']]);
        self::$user = null;
        return true;
    }

    public static function login(int $userId): void
    {
        Session::regenerate();
        Session::put('user_id', $userId);
        self::$user = null;
    }

    public static function logout(): void
    {
        self::$user = null;
        Session::destroy();
    }

    public static function check(): bool
    {
        return self::user() !== null;
    }

    /** @return array<string,mixed>|null */
    public static function user(): ?array
    {
        if (self::$user !== null) {
            return self::$user;
        }
        $id = Session::get('user_id');
        if (!is_int($id)) {
            return null;
        }
        self::$user = Db::get()->one(
            'SELECT u.id, u.tenant_id, u.name, u.email, u.role, t.name AS tenant_name, t.slug AS tenant_slug
               FROM users u JOIN tenants t ON t.id = u.tenant_id
              WHERE u.id = :id AND t.status = \'active\'',
            ['id' => $id]
        );
        return self::$user;
    }

    public static function tenantId(): int
    {
        return (int) (self::user()['tenant_id'] ?? 0);
    }

    public static function id(): ?int
    {
        $u = self::user();
        return $u ? (int) $u['id'] : null;
    }

    public static function can(string ...$roles): bool
    {
        $u = self::user();
        return $u !== null && in_array($u['role'], $roles, true);
    }

    /** @param array<string,mixed> $data */
    public static function audit(string $action, ?string $entity = null, ?int $entityId = null, array $data = []): void
    {
        Db::get()->insert('audit_log', [
            'tenant_id' => self::tenantId() ?: null,
            'user_id' => self::id(),
            'action' => $action,
            'entity' => $entity,
            'entity_id' => $entityId,
            'data' => json_encode($data),
        ]);
    }
}
