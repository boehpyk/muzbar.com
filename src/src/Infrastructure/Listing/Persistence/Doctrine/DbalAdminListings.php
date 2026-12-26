<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Persistence\Doctrine;

use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\ValueObject\Currency;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\Photos;
use App\Domain\Listing\ValueObject\Price;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Shared\Port\Clock;
use App\Infrastructure\Listing\Persistence\Doctrine\Type\ListingPhotosType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/**
 * Listings as the moderator reads them (ADR-0042 D8): every status, no seller filter. A read model
 * with no port, the `DbalSellerDrafts` shape — not a method there, whose name says "a seller's".
 * **The only Listing read that selects `seller_id`** besides the seller filters: shown as an id,
 * never an email (emails are Identity's).
 *
 * `expired` (list) and `live` (detail) are decided **in SQL** against the `Clock`'s instant, bound as
 * `:now` — never `now()` (ADR-0031): `expired` is `DbalSellerDrafts`' exact complement of L-30, `live`
 * is L-30 itself. One statement per method (AC-5, AC-6).
 *
 * @phpstan-type AdminListingRow array{id: string, title: string, price: string, currency: string, status: ListingStatus, publishedAt: ?string, expiresAt: ?string, expired: bool, sellerId: string}
 * @phpstan-type AdminListing array{id: string, categoryId: string, title: string, description: string, price: string, currency: string, status: ListingStatus, publishedAt: ?string, expiresAt: ?string, takenDownAt: ?string, live: bool, photos: Photos, sellerId: string, enquiries: int, reported: int}
 */
final readonly class DbalAdminListings
{
    public const int PER_PAGE = 20;

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {
    }

    /**
     * One page of every listing, newest first (`id DESC` — UUIDv7). Filters combine with AND; the
     * total rides `COUNT(*) OVER ()`. No `MAX_PAGE` clamp — the admin is trusted (ADR-0042 D9).
     *
     * ponytail: seq scan on `status`; `seller_id` has an index already.
     *
     * @return array{total: int, listings: list<AdminListingRow>}
     */
    public function page(?ListingStatus $status, ?SellerId $seller, int $page): array
    {
        $where = ['TRUE'];
        $params = ['now' => $this->now(), 'offset' => (max(1, $page) - 1) * self::PER_PAGE];

        if (null !== $status) {
            $where[] = 'status = :status';
            $params['status'] = $status->value;
        }

        if (null !== $seller) {
            $where[] = 'seller_id = :seller';
            $params['seller'] = $seller->toString();
        }

        /** @var list<array{id: string, title: string, price_amount: int, price_currency: string, status: string, published_at: ?string, expires_at: ?string, expired: ?bool, seller_id: string, total: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT id, title, price_amount, price_currency, status, published_at, expires_at,
                    (status = 'published' AND (expires_at >= :now) IS NOT TRUE) AS expired,
                    seller_id, COUNT(*) OVER () AS total
             FROM listing_listing
             WHERE ".implode(' AND ', $where).'
             ORDER BY id DESC
             LIMIT '.self::PER_PAGE.' OFFSET :offset',
            $params,
            ['offset' => ParameterType::INTEGER],
        );

        return [
            'total' => [] === $rows ? 0 : (int) $rows[0]['total'],
            'listings' => array_map(static fn (array $row): array => [
                'id' => $row['id'],
                'title' => $row['title'],
                ...self::price($row['price_amount'], $row['price_currency']),
                'status' => ListingStatus::from($row['status']),
                'publishedAt' => $row['published_at'],
                'expiresAt' => $row['expires_at'],
                'expired' => true === $row['expired'],
                'sellerId' => $row['seller_id'],
            ], $rows),
        ];
    }

    /**
     * One listing, every status, with how many enquiries (and spam reports) hang off it. Null for an
     * unknown or malformed id (no statement for the latter).
     *
     * @return AdminListing|null
     */
    public function find(string $id): ?array
    {
        try {
            $listingId = ListingId::fromString($id);
        } catch (InvalidListingId) {
            return null;
        }

        /** @var array{id: string, category_id: string, title: string, description: string, price_amount: int, price_currency: string, status: string, published_at: ?string, expires_at: ?string, taken_down_at: ?string, photos: string, live: ?bool, seller_id: string, enquiries: int, reported: int}|false $row */
        $row = $this->connection->fetchAssociative(
            "SELECT id, category_id, title, description, price_amount, price_currency, status,
                    published_at, expires_at, taken_down_at, photos,
                    (status = 'published' AND expires_at >= :now) AS live, seller_id,
                    (SELECT count(*) FROM listing_enquiry e WHERE e.listing_id = l.id) AS enquiries,
                    (SELECT count(*) FROM listing_enquiry e WHERE e.listing_id = l.id AND e.reported_at IS NOT NULL) AS reported
             FROM listing_listing l
             WHERE id = :id",
            ['id' => $listingId->toString(), 'now' => $this->now()],
        );

        if (false === $row) {
            return null;
        }

        /** @var Photos $photos */
        $photos = $this->connection->convertToPHPValue($row['photos'], ListingPhotosType::NAME);

        return [
            'id' => $row['id'],
            'categoryId' => $row['category_id'],
            'title' => $row['title'],
            'description' => $row['description'],
            ...self::price($row['price_amount'], $row['price_currency']),
            'status' => ListingStatus::from($row['status']),
            'publishedAt' => $row['published_at'],
            'expiresAt' => $row['expires_at'],
            'takenDownAt' => $row['taken_down_at'],
            'live' => true === $row['live'],
            'photos' => $photos,
            'sellerId' => $row['seller_id'],
            'enquiries' => $row['enquiries'],
            'reported' => $row['reported'],
        ];
    }

    /** @return array{price: string, currency: string} */
    private static function price(int $amount, string $code): array
    {
        $currency = Currency::fromCode($code);

        return ['price' => Price::fromMinorUnits($amount, $currency)->toDecimalString(), 'currency' => $currency->value];
    }

    /** The `Clock`'s instant as a bound parameter, typed by the `timestamptz` column — no cast, never `now()`. */
    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:sP');
    }
}
