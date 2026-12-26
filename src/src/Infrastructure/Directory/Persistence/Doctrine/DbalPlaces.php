<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine;

use App\Domain\Directory\Entity\Room;
use App\Domain\Directory\Exception\InvalidOwnerId;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\ValueObject\BoundingBox;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\Photos;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Infrastructure\Directory\Persistence\Doctrine\Type\RoomListType;
use App\Infrastructure\Directory\Persistence\Doctrine\Type\ServiceProviderPhotosType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Places as the pages read them (ADR-0036 decision 11). A read model with no port, the
 * `DbalSellerDrafts` shape: only controllers consume it, and it goes through DBAL, so a GET never
 * loads an aggregate it could flush and never serves a stale object from the identity map.
 *
 * - **`findPublished()` is the public page's one statement.** It filters `status = 'published'` in
 *   SQL (D-10), **never selects `owner_id`** (D-12 — the column a page cannot leak is the one it
 *   never read), and gates each handle by its own tick **in SQL** (`CASE WHEN phone_shown THEN phone
 *   END`, D-8's read side): a handle the owner does not show never reaches PHP.
 * - **`ownedBy()` and `findOwned()` filter the owner in SQL.** Someone else's place must look exactly
 *   like an unknown one (one 404, never 403). Raw handles and ticks: the owner sees their own.
 *
 * A malformed id is answered without a statement. Coordinates come back as decimal strings
 * (`degrees()`): what the public page shows, what the OSM link carries, and what the edit form
 * prefills — so a prefilled form re-parses through `GeoPoint::fromInput()` unchanged.
 *
 * **Rooms ride the same row** (ADR-0037 D3): `rooms` is selected in the one statement and decoded
 * through `RoomListType` — the one decoder of the stored shape — so the public page and the owner's
 * pages stay one statement, and a room is public exactly when its place is (D-10). Never a second
 * read of rooms by place id: it would not carry the `status = 'published'` filter.
 *
 * **Photos too**, through `ServiceProviderPhotosType`, as Directory's `Photos`.
 *
 * - **`published()` is `/places`' one statement** (directory-map D4, ADR-0038). The same column rules as
 *   `findPublished()` — status in SQL, never `owner_id`, never a handle, `rooms` or `description` —
 *   with the total from `COUNT(*) OVER ()` so the page costs one statement. Its `WHERE` is the one
 *   definition of "in view" (D-21, edges inclusive); `search-near` starts from it.
 *
 * - **`forAdmin()` and `findForAdmin()` are the moderator's reads** (ADR-0042 D8): every status, and
 *   the only reads here that select `owner_id` — shown as an id, never an email. The detail read
 *   still gates each handle by its tick **in SQL**: moderation judges what is or was public, and an
 *   unticked handle is the owner's private data even from the admin (AC-12).
 *
 * @phpstan-type PlaceCard array{id: string, kind: ProviderKind, name: string, address: string, latitude: string, longitude: string, photos: Photos}
 * @phpstan-type PublicPlace array{id: string, kind: ProviderKind, name: string, description: string, address: string, latitude: string, longitude: string, phone: ?string, telegram: ?string, website: ?string, rooms: list<Room>, photos: Photos}
 * @phpstan-type OwnedPlace array{id: string, kind: ProviderKind, name: string, status: ProviderStatus, photos: Photos}
 * @phpstan-type AdminPlaceRow array{id: string, kind: ProviderKind, name: string, status: ProviderStatus, publishedAt: ?string, ownerId: string}
 * @phpstan-type AdminPlace array{id: string, kind: ProviderKind, name: string, description: string, address: string, latitude: string, longitude: string, phone: ?string, telegram: ?string, website: ?string, status: ProviderStatus, publishedAt: ?string, takenDownAt: ?string, ownerId: string, rooms: list<Room>, photos: Photos}
 * @phpstan-type EditablePlace array{id: string, kind: ProviderKind, name: string, description: string, address: string, latitude: string, longitude: string, phone: ?string, showPhone: bool, telegram: ?string, showTelegram: bool, website: ?string, showWebsite: bool, status: ProviderStatus, rooms: list<Room>, photos: Photos}
 */
final readonly class DbalPlaces
{
    /** Cards per page on `/places` (D-22). */
    public const int PER_PAGE = 20;

    /** The last page `/places` serves (OFFSET ≤ 980); a larger `page` is dropped to 1 by the controller. */
    public const int MAX_PAGE = 50;

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The place, if it exists **and** is published; null otherwise — a draft, a withdrawn place, an
     * unknown id and a malformed one (no statement) all look the same, to everyone, the owner too.
     *
     * @return PublicPlace|null
     */
    public function findPublished(string $id): ?array
    {
        if (null === ($placeId = self::placeId($id))) {
            return null;
        }

        /** @var array{id: string, kind: string, name: string, description: string, address: string, latitude: float|string, longitude: float|string, phone: ?string, telegram: ?string, website: ?string, rooms: string, photos: string}|false $row */
        $row = $this->connection->fetchAssociative(
            "SELECT id, kind, name, description, address, latitude, longitude,
                    CASE WHEN phone_shown THEN phone END AS phone,
                    CASE WHEN telegram_shown THEN telegram END AS telegram,
                    CASE WHEN website_shown THEN website END AS website,
                    rooms, photos
             FROM directory_service_provider
             WHERE id = :id AND status = 'published'",
            ['id' => $placeId->toString()],
        );

        if (false === $row) {
            return null;
        }

        return [
            'id' => $row['id'],
            'kind' => ProviderKind::from($row['kind']),
            'name' => $row['name'],
            'description' => $row['description'],
            'address' => $row['address'],
            'latitude' => self::degrees($row['latitude']),
            'longitude' => self::degrees($row['longitude']),
            'phone' => $row['phone'],
            'telegram' => $row['telegram'],
            'website' => $row['website'],
            'rooms' => $this->rooms($row['rooms']),
            'photos' => $this->photos($row['photos']),
        ];
    }

    /**
     * One page of published places, newest published first (D-22), optionally of one kind and inside
     * one viewport (D-21: `south ≤ latitude ≤ north` and `west ≤ longitude ≤ east`, edges included).
     * Bounds are bound as the box's canonical decimal strings — PostgreSQL casts them against the
     * `double precision` columns, so no `::` cast is written. No `now()`: places do not expire (D-10).
     *
     * `total` is the window count of the matching rows. A page past the last has no row to carry it,
     * so it reads 0 there — the page then says "No places on this page." rather than a count; a
     * second statement to learn it is not worth the budget (plan D4).
     *
     * **`photos` comes from a subselect, never the plain column.** `COUNT(*) OVER ()` keeps every
     * matching row with its select list; the subselect runs after the sort, by primary key, for
     * every row up to `OFFSET` + 20: 20 times on page 1, 1 000 on page 50.
     * Measured 2026-12-26, 10 000 places of 10 photos: plain column (or `photos->0`) 25–31 ms and 1 221
     * temp blocks written, over ADR-0038's 20 ms; subselect 11.3 ms and none.
     *
     * @return array{total: int, places: list<PlaceCard>}
     */
    public function published(?ProviderKind $kind, ?BoundingBox $view, int $page): array
    {
        $where = ["status = 'published'"];
        $params = ['offset' => (max(1, min(self::MAX_PAGE, $page)) - 1) * self::PER_PAGE];

        if (null !== $kind) {
            $where[] = 'kind = :kind';
            $params['kind'] = $kind->value;
        }

        if (null !== $view) {
            $where[] = 'latitude BETWEEN :south AND :north AND longitude BETWEEN :west AND :east';
            [$params['west'], $params['south'], $params['east'], $params['north']] = explode(',', $view->toQuery());
        }

        /** @var list<array{id: string, kind: string, name: string, address: string, latitude: float|string, longitude: float|string, photos: string, total: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, kind, name, address, latitude, longitude,
                    (SELECT c.photos FROM directory_service_provider c WHERE c.id = p.id) AS photos,
                    COUNT(*) OVER () AS total
             FROM directory_service_provider p
             WHERE '.implode(' AND ', $where).'
             ORDER BY published_at DESC, id DESC
             LIMIT '.self::PER_PAGE.' OFFSET :offset',
            $params,
            ['offset' => ParameterType::INTEGER],
        );

        return [
            'total' => [] === $rows ? 0 : (int) $rows[0]['total'],
            'places' => array_map(fn (array $row): array => [
                'id' => $row['id'],
                'kind' => ProviderKind::from($row['kind']),
                'name' => $row['name'],
                'address' => $row['address'],
                'latitude' => self::degrees($row['latitude']),
                'longitude' => self::degrees($row['longitude']),
                'photos' => $this->photos($row['photos']),
            ], $rows),
        ];
    }

    /**
     * Every place of the owner, every status, newest first (UUIDv7 ids are minted in time order).
     *
     * @return list<OwnedPlace>
     */
    public function ownedBy(string $ownerId): array
    {
        if (null === ($owner = self::ownerId($ownerId))) {
            return [];
        }

        /** @var list<array{id: string, kind: string, name: string, status: string, photos: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, kind, name, status, photos FROM directory_service_provider WHERE owner_id = :owner ORDER BY id DESC',
            ['owner' => $owner->toString()],
        );

        return array_map(fn (array $row): array => [
            'id' => $row['id'],
            'kind' => ProviderKind::from($row['kind']),
            'name' => $row['name'],
            'status' => ProviderStatus::from($row['status']),
            'photos' => $this->photos($row['photos']),
        ], $rows);
    }

    /**
     * The edit form's prefill: the place, if it exists **and** belongs to `$ownerId`; null for an
     * unknown, malformed (no statement) or someone else's id — one 404.
     *
     * @return EditablePlace|null
     */
    public function findOwned(string $id, string $ownerId): ?array
    {
        if (null === ($placeId = self::placeId($id)) || null === ($owner = self::ownerId($ownerId))) {
            return null;
        }

        /** @var array{id: string, kind: string, name: string, description: string, address: string, latitude: float|string, longitude: float|string, phone: ?string, phone_shown: bool, telegram: ?string, telegram_shown: bool, website: ?string, website_shown: bool, status: string, rooms: string, photos: string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT id, kind, name, description, address, latitude, longitude, phone, phone_shown,
                    telegram, telegram_shown, website, website_shown, status, rooms, photos
             FROM directory_service_provider
             WHERE id = :id AND owner_id = :owner',
            ['id' => $placeId->toString(), 'owner' => $owner->toString()],
        );

        if (false === $row) {
            return null;
        }

        return [
            'id' => $row['id'],
            'kind' => ProviderKind::from($row['kind']),
            'name' => $row['name'],
            'description' => $row['description'],
            'address' => $row['address'],
            'latitude' => self::degrees($row['latitude']),
            'longitude' => self::degrees($row['longitude']),
            'phone' => $row['phone'],
            'showPhone' => $row['phone_shown'],
            'telegram' => $row['telegram'],
            'showTelegram' => $row['telegram_shown'],
            'website' => $row['website'],
            'showWebsite' => $row['website_shown'],
            'status' => ProviderStatus::from($row['status']),
            'rooms' => $this->rooms($row['rooms']),
            'photos' => $this->photos($row['photos']),
        ];
    }

    /**
     * One page of every place, every status, newest first (`id DESC` — UUIDv7), for the moderator.
     * Filters combine with AND. One statement; the total rides `COUNT(*) OVER ()` (AC-2). No
     * `MAX_PAGE` clamp — the admin is trusted (ADR-0042 D9); the controller bounds `page`.
     *
     * ponytail: seq scan on the filters; an `(owner_id)` index when the admin list slows down.
     *
     * @return array{total: int, places: list<AdminPlaceRow>}
     */
    public function forAdmin(?ProviderKind $kind, ?ProviderStatus $status, ?OwnerId $owner, int $page): array
    {
        $where = ['TRUE'];
        $params = ['offset' => (max(1, $page) - 1) * self::PER_PAGE];

        if (null !== $kind) {
            $where[] = 'kind = :kind';
            $params['kind'] = $kind->value;
        }

        if (null !== $status) {
            $where[] = 'status = :status';
            $params['status'] = $status->value;
        }

        if (null !== $owner) {
            $where[] = 'owner_id = :owner';
            $params['owner'] = $owner->toString();
        }

        /** @var list<array{id: string, kind: string, name: string, status: string, published_at: ?string, owner_id: string, total: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, kind, name, status, published_at, owner_id, COUNT(*) OVER () AS total
             FROM directory_service_provider
             WHERE '.implode(' AND ', $where).'
             ORDER BY id DESC
             LIMIT '.self::PER_PAGE.' OFFSET :offset',
            $params,
            ['offset' => ParameterType::INTEGER],
        );

        return [
            'total' => [] === $rows ? 0 : (int) $rows[0]['total'],
            'places' => array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'kind' => ProviderKind::from($row['kind']),
                'name' => $row['name'],
                'status' => ProviderStatus::from($row['status']),
                'publishedAt' => $row['published_at'],
                'ownerId' => $row['owner_id'],
            ], $rows),
        ];
    }

    /**
     * The moderator's view of one place, every status; null for an unknown or malformed id (no
     * statement). Handles only where ticked, in SQL (AC-12). One statement (AC-6).
     *
     * @return AdminPlace|null
     */
    public function findForAdmin(string $id): ?array
    {
        if (null === ($placeId = self::placeId($id))) {
            return null;
        }

        /** @var array{id: string, kind: string, name: string, description: string, address: string, latitude: float|string, longitude: float|string, phone: ?string, telegram: ?string, website: ?string, status: string, published_at: ?string, taken_down_at: ?string, owner_id: string, rooms: string, photos: string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT id, kind, name, description, address, latitude, longitude,
                    CASE WHEN phone_shown THEN phone END AS phone,
                    CASE WHEN telegram_shown THEN telegram END AS telegram,
                    CASE WHEN website_shown THEN website END AS website,
                    status, published_at, taken_down_at, owner_id, rooms, photos
             FROM directory_service_provider
             WHERE id = :id',
            ['id' => $placeId->toString()],
        );

        if (false === $row) {
            return null;
        }

        return [
            'id' => $row['id'],
            'kind' => ProviderKind::from($row['kind']),
            'name' => $row['name'],
            'description' => $row['description'],
            'address' => $row['address'],
            'latitude' => self::degrees($row['latitude']),
            'longitude' => self::degrees($row['longitude']),
            'phone' => $row['phone'],
            'telegram' => $row['telegram'],
            'website' => $row['website'],
            'status' => ProviderStatus::from($row['status']),
            'publishedAt' => $row['published_at'],
            'takenDownAt' => $row['taken_down_at'],
            'ownerId' => $row['owner_id'],
            'rooms' => $this->rooms($row['rooms']),
            'photos' => $this->photos($row['photos']),
        ];
    }

    /** @return list<Room> */
    private function rooms(string $stored): array
    {
        /** @var list<Room> $rooms the column is NOT NULL, so never null */
        $rooms = $this->connection->convertToPHPValue($stored, RoomListType::NAME);

        return $rooms;
    }

    private function photos(string $stored): Photos
    {
        /** @var Photos $photos the column is NOT NULL, so never null */
        $photos = $this->connection->convertToPHPValue($stored, ServiceProviderPhotosType::NAME);

        return $photos;
    }

    /**
     * Fixed-point, at most 6 decimals, no trailing zeros: `57.699124`, `11.94738`, `0`. Never PHP's
     * float-to-string or PostgreSQL's text form — both print `1.0E-6`/`1e-06` for 0.000001, which
     * `GeoPoint`'s decimal-only pattern refuses, so a prefilled form could not be saved again.
     */
    private static function degrees(float|string $value): string
    {
        $fixed = rtrim(rtrim(\sprintf('%.6F', (float) $value), '0'), '.');

        return '-0' === $fixed ? '0' : $fixed;
    }

    private static function placeId(string $value): ?ServiceProviderId
    {
        try {
            return ServiceProviderId::fromString($value);
        } catch (InvalidServiceProviderId) {
            return null;
        }
    }

    private static function ownerId(string $value): ?OwnerId
    {
        try {
            return OwnerId::fromString($value);
        } catch (InvalidOwnerId) {
            return null;
        }
    }
}
