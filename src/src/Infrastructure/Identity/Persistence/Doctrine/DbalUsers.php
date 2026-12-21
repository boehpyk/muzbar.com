<?php

declare(strict_types=1);

namespace App\Infrastructure\Identity\Persistence\Doctrine;

use App\Domain\Identity\Exception\InvalidUserId;
use App\Domain\Identity\ValueObject\UserId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Accounts as the admin reads them (ADR-0043): a read model with no port, `identity_user` only.
 * One statement per method; the total rides `COUNT(*) OVER ()`.
 *
 * **Never selects `password_hash` or `oauth_identities` themselves** — only whether they are set, as
 * booleans computed in SQL (AC-3): a value the page never read is one no template change can leak.
 *
 * @phpstan-type AdminUserRow array{id: string, email: string, roles: list<string>, registeredAt: string, verified: bool, hasPassword: bool, hasGoogle: bool}
 * @phpstan-type AdminUser array{id: string, email: string, roles: list<string>, registeredAt: string, verified: bool, hasPassword: bool, hasGoogle: bool, emailVerifiedAt: ?string}
 */
final readonly class DbalUsers
{
    public const int PER_PAGE = 20;

    private const string COLUMNS = "id, email, roles, registered_at,
        email_verified_at IS NOT NULL AS verified,
        password_hash IS NOT NULL AS has_password,
        oauth_identities <> '[]'::jsonb AS has_google";

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * One page of every account, newest first (`id DESC` — UUIDv7). `$q` is a case-insensitive
     * substring of the email; its `%`, `_` and `\` are escaped here, so `q=%` matches only an email
     * containing `%` (D6). The controller bounds `$q` and `$page`.
     *
     * ponytail: seq scan on `ILIKE`; a `pg_trgm` GIN on `email` when the list slows down.
     *
     * @return array{total: int, users: list<AdminUserRow>}
     */
    public function page(?string $q, int $page): array
    {
        $where = 'TRUE';
        $params = ['offset' => (max(1, $page) - 1) * self::PER_PAGE];

        if (null !== $q) {
            $where = "email ILIKE :pattern ESCAPE '\\'";
            $params['pattern'] = '%'.addcslashes($q, '%_\\').'%';
        }

        /** @var list<array{id: string, email: string, roles: string, registered_at: string, verified: bool, has_password: bool, has_google: bool, total: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.', COUNT(*) OVER () AS total
             FROM identity_user
             WHERE '.$where.'
             ORDER BY id DESC
             LIMIT '.self::PER_PAGE.' OFFSET :offset',
            $params,
            ['offset' => ParameterType::INTEGER],
        );

        return [
            'total' => [] === $rows ? 0 : (int) $rows[0]['total'],
            'users' => array_map(self::row(...), $rows),
        ];
    }

    /**
     * One account; null for an unknown or malformed id (no statement).
     *
     * @return AdminUser|null
     */
    public function find(string $id): ?array
    {
        try {
            $userId = UserId::fromString($id);
        } catch (InvalidUserId) {
            return null;
        }

        /** @var array{id: string, email: string, roles: string, registered_at: string, verified: bool, has_password: bool, has_google: bool, email_verified_at: ?string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT '.self::COLUMNS.', email_verified_at FROM identity_user WHERE id = :id',
            ['id' => $userId->toString()],
        );

        return false === $row ? null : self::row($row) + ['emailVerifiedAt' => $row['email_verified_at']];
    }

    /**
     * @param array{id: string, email: string, roles: string, registered_at: string, verified: bool, has_password: bool, has_google: bool} $row
     *
     * @return AdminUserRow
     */
    private static function row(array $row): array
    {
        /** @var list<string> $roles */
        $roles = json_decode($row['roles'], true, 2, \JSON_THROW_ON_ERROR);

        return [
            'id' => $row['id'],
            'email' => $row['email'],
            'roles' => $roles,
            'registeredAt' => $row['registered_at'],
            'verified' => $row['verified'],
            'hasPassword' => $row['has_password'],
            'hasGoogle' => $row['has_google'],
        ];
    }
}
