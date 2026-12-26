<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Persistence\Doctrine;

use App\Domain\Listing\Exception\InvalidEnquiryId;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\InvalidSellerId;
use App\Domain\Listing\ValueObject\Currency;
use App\Domain\Listing\ValueObject\EnquiryId;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\Photos;
use App\Domain\Listing\ValueObject\Price;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Shared\Port\Clock;
use App\Infrastructure\Listing\Persistence\Doctrine\Type\ListingPhotosType;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * A seller's own drafts, for "my drafts" and the edit form's pre-fill (plan D8, D13). A read model
 * with no port, the `DbalCategoryOutline` shape: only controllers consume it, and it goes through
 * DBAL so it never serves a stale object from the identity map.
 *
 * **The seller filter is in the SQL of both methods.** It is the read side of L-6: a draft is
 * private, and someone else's id must look exactly like an unknown one (AC-29). Never filter in PHP.
 *
 * `price` is the decimal string, formatted by `Price::toDecimalString()` — the Domain's one
 * definition of how minor units read back, so no float is ever involved.
 *
 * **`findPublished()` is the public page's read; it and `liveWithBrand()` have no seller filter.**
 * It filters **live** in SQL instead — `status = 'published' AND expires_at >= :now`, L-30, the
 * same `Clock` instant bound (listing-expiry D3; live *at* the expiry second) — and it **never selects `seller_id`**: the column
 * a page cannot leak is the one it never read (listing-publish D10, Constitution §8). It **joins** on
 * it, exactly once — the predicate `p.seller_id = l.seller_id`, never a select list, never PHP — to
 * read the seller's contact handles, and each handle is gated by its own opt-in **in SQL**
 * (`CASE WHEN p.phone_shown THEN p.phone END`): a handle the seller does not show never reaches PHP,
 * so no template change can leak it (L-19, ADR-0021 d.10 as amended by ADR-0029). The join is
 * `LEFT`: a seller with no profile row still has a page, with both handles null.
 *
 * `publishedAt` is an ISO 8601 string (`DATE_ATOM`), null for a listing that was never published;
 * `expiresAt` likewise (L-29).
 *
 * **`expired` is decided in the SQL of `forSeller()`/`find()`** — `status = 'published' AND
 * (expires_at >= :now) IS NOT TRUE`, the exact complement of L-30's live predicate (listing-expiry D13). Never compare in
 * PHP or Twig: that would be one more definition of "live". **`:now` is the `Clock`'s, bound as a
 * parameter — never `now()` or `CURRENT_TIMESTAMP`** (D4): the database's clock has microseconds, is
 * frozen at transaction start, and no test can move it.
 *
 * @phpstan-type DraftRow array{id: string, categoryId: string, title: string, description: string, price: string, currency: string, latitude: ?float, longitude: ?float, photos: Photos, status: string, statusLabel: string, publishedAt: ?string, expiresAt: ?string, expired: bool}
 * @phpstan-type PublicRow array{id: string, categoryId: string, title: string, description: string, price: string, currency: string, latitude: ?float, longitude: ?float, photos: Photos, publishedAt: string, phone: ?string, telegram: ?string}
 * @phpstan-type EnquiryRow array{id: string, listingId: string, title: string, sentAt: string, answeredAt: ?string, reportedAt: ?string}
 * @phpstan-type ContactsRow array{phone: ?string, showPhone: bool, telegram: ?string, showTelegram: bool}
 */
final readonly class DbalSellerDrafts
{
    // Never `seller_id` (see the class docblock): the seller filters name it, no select list does.
    private const string COLUMNS = 'id, category_id, title, description, price_amount, price_currency, location_latitude, location_longitude, photos, published_at';

    // L-30 for the public reads here (alias `l`, bound `:now`): one definition, shared by both.
    private const string LIVE = "l.status = 'published' AND l.expires_at >= :now";

    // D13: the exact complement of L-30's live predicate, against the bound `:now` — `IS NOT TRUE` so a
    // published row with a NULL `expires_at` (missed by the backfill) reads expired here, as `findPublished()` hides it.
    private const string EXPIRY = "status, expires_at, (status = 'published' AND (expires_at >= :now) IS NOT TRUE) AS expired";

    public function __construct(
        private Connection $connection,
        private Clock $clock,
    ) {
    }

    /**
     * Newest first: UUIDv7 ids are minted in time order (plan D11).
     *
     * @return list<DraftRow>
     */
    public function forSeller(string $sellerId): array
    {
        if (null === ($seller = self::sellerId($sellerId))) {
            return [];
        }

        /** @var list<array{id: string, category_id: string, title: string, description: string, price_amount: int, price_currency: string, location_latitude: ?float, location_longitude: ?float, photos: string, published_at: ?string, status: string, expires_at: ?string, expired: ?bool}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT '.self::COLUMNS.', '.self::EXPIRY.' FROM listing_listing WHERE seller_id = :seller ORDER BY id DESC',
            ['seller' => $seller->toString(), 'now' => $this->now()],
        );

        return array_map($this->toDraftRow(...), $rows);
    }

    /**
     * The draft, if it exists **and** belongs to `$sellerId`; null otherwise — including for a
     * malformed id, which is answered without a query.
     *
     * @return DraftRow|null
     */
    public function find(string $id, string $sellerId): ?array
    {
        try {
            $listingId = ListingId::fromString($id);
        } catch (InvalidListingId) {
            return null;
        }

        if (null === ($seller = self::sellerId($sellerId))) {
            return null;
        }

        /** @var array{id: string, category_id: string, title: string, description: string, price_amount: int, price_currency: string, location_latitude: ?float, location_longitude: ?float, photos: string, published_at: ?string, status: string, expires_at: ?string, expired: ?bool}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT '.self::COLUMNS.', '.self::EXPIRY.' FROM listing_listing WHERE id = :id AND seller_id = :seller',
            ['id' => $listingId->toString(), 'seller' => $seller->toString(), 'now' => $this->now()],
        );

        return false === $row ? null : $this->toDraftRow($row);
    }

    /**
     * The listing, if it exists **and** is live (published, `expires_at >= :now`); null otherwise —
     * a draft, a withdrawn listing, an expired one, an unknown id, and a malformed id (answered
     * without a query) all look the same (AC-23, listing-expiry AC-11).
     *
     * @return PublicRow|null
     */
    public function findPublished(string $id): ?array
    {
        try {
            $listingId = ListingId::fromString($id);
        } catch (InvalidListingId) {
            return null;
        }

        // `published_at` is non-null for every published row (L-16, kept by the aggregate). The
        // handles ride this one statement (no second query); see the class docblock for why
        // `seller_id` appears only in the ON predicate and the opt-in is a CASE, not a PHP `if`.
        /** @var array{id: string, category_id: string, title: string, description: string, price_amount: int, price_currency: string, location_latitude: ?float, location_longitude: ?float, photos: string, published_at: string, phone: ?string, telegram: ?string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT l.id, l.category_id, l.title, l.description, l.price_amount, l.price_currency,
                    l.location_latitude, l.location_longitude, l.photos, l.published_at,
                    CASE WHEN p.phone_shown THEN p.phone END AS phone,
                    CASE WHEN p.telegram_shown THEN p.telegram END AS telegram
             FROM listing_listing l
             LEFT JOIN listing_seller_profile p ON p.seller_id = l.seller_id
             WHERE l.id = :id AND '.self::LIVE,
            ['id' => $listingId->toString(), 'now' => $this->now()],
        );

        return false === $row ? null : $this->toRow($row) + [
            'publishedAt' => self::isoDate($row['published_at']),
            'phone' => $row['phone'],
            'telegram' => $row['telegram'],
        ];
    }

    /**
     * The live listings whose Brand is one of `$optionIds`, newest first, each with its Model text: what
     * an article page chooses from (ADR-0045). The caller folds the names; nothing here judges them. A
     * listing holding values of two `$modelAttributes` (one dormant) comes back once per value.
     * Whether a value is dormant through a category move is not visible here — accepted. Never names
     * `seller_id`. No option: `[]` without a query.
     *
     * @param list<string> $brandAttributes
     * @param list<string> $optionIds       of those attributes; with them, the option index serves the read
     * @param list<string> $modelAttributes
     *
     * @return list<array{id: string, title: string, price: string, currency: string, optionId: string, model: ?string}>
     */
    public function liveWithBrand(array $brandAttributes, array $optionIds, array $modelAttributes): array
    {
        if ([] === $brandAttributes || [] === $optionIds) {
            return [];
        }

        /** @var list<array{id: string, title: string, price_amount: int, price_currency: string, option_id: string, model: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT l.id, l.title, l.price_amount, l.price_currency, b.option_id, m.value_text AS model
             FROM listing_attribute_value b
             JOIN listing_listing l ON l.id = b.listing_id
             LEFT JOIN listing_attribute_value m ON m.listing_id = l.id AND m.attribute_id IN (:models)
             WHERE b.attribute_id IN (:brands) AND b.option_id IN (:options) AND '.self::LIVE.'
             ORDER BY l.published_at DESC, l.id DESC',
            [
                'brands' => $brandAttributes,
                'options' => $optionIds,
                // `IN ()` is a syntax error; no attribute has this id.
                'models' => [] === $modelAttributes ? ['00000000-0000-0000-0000-000000000000'] : $modelAttributes,
                'now' => $this->now(),
            ],
            ['brands' => ArrayParameterType::STRING, 'options' => ArrayParameterType::STRING, 'models' => ArrayParameterType::STRING],
        );

        return array_map(static function (array $row): array {
            $currency = Currency::fromCode($row['price_currency']);

            return [
                'id' => $row['id'],
                'title' => $row['title'],
                'price' => Price::fromMinorUnits($row['price_amount'], $currency)->toDecimalString(),
                'currency' => $currency->value,
                'optionId' => $row['option_id'],
                'model' => $row['model'],
            ];
        }, $rows);
    }

    /**
     * The seller's own contact channels, for the profile page's prefill — handles as stored (shown
     * or not: the seller sees their own). No row (never saved) and a malformed id (answered without
     * a query) both give the empty profile. DBAL, never the EntityManager: a GET reads, it does not
     * load an aggregate it could flush (ADR-0015: no GET changes state).
     *
     * @return ContactsRow
     */
    public function contactsOf(string $sellerId): array
    {
        $none = ['phone' => null, 'showPhone' => false, 'telegram' => null, 'showTelegram' => false];

        if (null === ($seller = self::sellerId($sellerId))) {
            return $none;
        }

        /** @var array{phone: ?string, phone_shown: bool, telegram: ?string, telegram_shown: bool}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT phone, phone_shown, telegram, telegram_shown FROM listing_seller_profile WHERE seller_id = :seller',
            ['seller' => $seller->toString()],
        );

        return false === $row ? $none : [
            'phone' => $row['phone'],
            'showPhone' => $row['phone_shown'],
            'telegram' => $row['telegram'],
            'showTelegram' => $row['telegram_shown'],
        ];
    }

    /**
     * The draft's stored details as the edit form's prefill, keyed by attribute id: an option id, a
     * whole number as a string, `yes`/`no`, or the text — exactly what the form would submit.
     *
     * **No seller or status filter**: call it only with an id `find()` has already passed for this
     * seller, or that `findPublished()` has just returned.
     *
     * @return array<string, string>
     */
    public function valuesOf(string $listingId): array
    {
        /** @var array<string, string> $values */
        $values = $this->connection->fetchAllKeyValue(
            "SELECT attribute_id, COALESCE(option_id::text, value_int::text,
                    CASE WHEN value_bool THEN 'yes' WHEN NOT value_bool THEN 'no' END, value_text)
             FROM listing_attribute_value WHERE listing_id = :listing",
            ['listing' => $listingId],
        );

        return $values;
    }

    /**
     * One enquiry, for its seller's page (ADR-0030): the enquiry if it exists **and** `$sellerId` is
     * its seller; null otherwise — someone else's, unknown, and malformed ids (answered without a
     * query) all look the same, the read side of L-23. The seller filter is in the SQL, never PHP.
     * **Never selects `buyer_id`**: the seller's page cannot show what it never read (L-25).
     *
     * Dates are ISO 8601 strings (`DATE_ATOM`).
     *
     * @return EnquiryRow|null
     *
     * @phpstan-impure a database read: two calls in one request may differ (a concurrent answer)
     */
    public function enquiryFor(string $enquiryId, string $sellerId): ?array
    {
        try {
            $id = EnquiryId::fromString($enquiryId);
        } catch (InvalidEnquiryId) {
            return null;
        }

        if (null === ($seller = self::sellerId($sellerId))) {
            return null;
        }

        /** @var array{id: string, listing_id: string, title: string, sent_at: string, answered_at: ?string, reported_at: ?string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT e.id, e.listing_id, l.title, e.sent_at, e.answered_at, e.reported_at
             FROM listing_enquiry e
             JOIN listing_listing l ON l.id = e.listing_id
             WHERE e.id = :id AND e.seller_id = :seller',
            ['id' => $id->toString(), 'seller' => $seller->toString()],
        );

        return false === $row ? null : [
            'id' => $row['id'],
            'listingId' => $row['listing_id'],
            'title' => $row['title'],
            'sentAt' => self::isoDate($row['sent_at']),
            'answeredAt' => null === $row['answered_at'] ? null : self::isoDate($row['answered_at']),
            'reportedAt' => null === $row['reported_at'] ? null : self::isoDate($row['reported_at']),
        ];
    }

    /** The `Clock`'s instant as a bound parameter, typed by the `timestamptz` column (D4) — no cast. */
    private function now(): string
    {
        return $this->clock->now()->format('Y-m-d H:i:sP');
    }

    private static function sellerId(string $value): ?SellerId
    {
        try {
            return SellerId::fromString($value);
        } catch (InvalidSellerId) {
            return null;
        }
    }

    /**
     * @param array{id: string, category_id: string, title: string, description: string, price_amount: int, price_currency: string, location_latitude: ?float, location_longitude: ?float, photos: string, published_at: ?string, status: string, expires_at: ?string, expired: ?bool} $row
     *
     * @return DraftRow
     */
    private function toDraftRow(array $row): array
    {
        return $this->toRow($row) + [
            'status' => $row['status'],
            // The UI word (AC-19) — never the raw backing string, `taken_down` least of all.
            'statusLabel' => ListingStatus::from($row['status'])->label(),
            'publishedAt' => null === $row['published_at'] ? null : self::isoDate($row['published_at']),
            'expiresAt' => null === $row['expires_at'] ? null : self::isoDate($row['expires_at']),
            // NULL is a published row the backfill missed: not live either (D3); the runbook finds it.
            'expired' => true === $row['expired'],
        ];
    }

    private static function isoDate(string $timestamp): string
    {
        return new \DateTimeImmutable($timestamp)->format(\DATE_ATOM);
    }

    /**
     * The location columns hold the stored area as is — already snapped by `Location` (L-34); a
     * reader never re-snaps or rounds it in PHP. pdo_pgsql returns `double precision` as a float.
     *
     * @param array{id: string, category_id: string, title: string, description: string, price_amount: int, price_currency: string, location_latitude: ?float, location_longitude: ?float, photos: string} $row
     *
     * @return array{id: string, categoryId: string, title: string, description: string, price: string, currency: string, latitude: ?float, longitude: ?float, photos: Photos}
     */
    private function toRow(array $row): array
    {
        $currency = Currency::fromCode($row['price_currency']);
        /** @var Photos $photos */
        $photos = $this->connection->convertToPHPValue($row['photos'], ListingPhotosType::NAME);

        return [
            'id' => $row['id'],
            'categoryId' => $row['category_id'],
            'title' => $row['title'],
            'description' => $row['description'],
            'price' => Price::fromMinorUnits($row['price_amount'], $currency)->toDecimalString(),
            'currency' => $currency->value,
            'latitude' => $row['location_latitude'],
            'longitude' => $row['location_longitude'],
            'photos' => $photos,
        ];
    }
}
