<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Persistence\Doctrine;

use App\Domain\Identity\Port\QueuedMail;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Infrastructure\Listing\Persistence\Doctrine\Type\ListingPhotosType;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The `Listing` aggregate's adapter (ADR-0007: implements the port, does not extend
 * `ServiceEntityRepository`). Every caller runs inside `Categories::holdSteady()`, so `save()`
 * flushes in the lock's transaction.
 */
final readonly class DoctrineListingRepository implements ListingRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private QueuedMail $queuedMail,
    ) {
    }

    public function nextIdentity(): ListingId
    {
        return ListingId::fromString(Uuid::v7()->toRfc4122());
    }

    public function get(ListingId $id): Listing
    {
        return $this->entityManager->find(Listing::class, $id) ?? throw ListingNotFound::withId($id);
    }

    /**
     * Both halves are needed (ADR-0047 decision 2). A locking `find()` refreshes a listing that is
     * already loaded, where a plain one returns the old copy; but if its row was **deleted**, even the
     * locking one returns the old copy instead of null. So `lockRow()` asks the database first.
     */
    public function getLocked(ListingId $id): Listing
    {
        $this->lockRow($id);

        return $this->entityManager->find(Listing::class, $id, LockMode::PESSIMISTIC_WRITE) ?? throw ListingNotFound::withId($id);
    }

    /**
     * Flushes the listing, then rewrites its values (ADR-0020 decision 2).
     *
     * **This is the ONLY writer of `listing_attribute_value`.** The table is not mapped, so an
     * EntityManager flush alone persists no values — anything that saves a `Listing` some other way
     * (a fixture's `persist()`, a bulk import) silently drops its details. Same connection, so the
     * rows commit or roll back with the caller's `holdSteady()` transaction.
     */
    public function save(Listing $listing): void
    {
        $this->entityManager->persist($listing);
        $this->entityManager->flush();

        $this->writeValues($listing);
    }

    /**
     * One column, never a flush, then detach — the `saveRenewalReminder()` shape without its claim: the
     * caller holds the row lock from `getLocked()`, so no other request can have changed the list.
     */
    public function savePhotos(Listing $listing): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE listing_listing SET photos = :photos WHERE id = :id',
            ['photos' => $listing->photos(), 'id' => $listing->id()->toString()],
            ['photos' => ListingPhotosType::NAME],
        );
        $this->entityManager->detach($listing);
    }

    /**
     * The fourth copy of "live" (L-30, ADR-0031 d.3 — `Listing::isLiveAt()`, `findPublished()` and
     * `PostgresSearch` are the other three), plus L-32's window and "not reminded for this period".
     * One fragment for the selection and the health count, so they cannot disagree. `:now` and
     * `:due_by` are the `Clock`'s, bound — never the database's clock (ADR-0031 D4).
     *
     * ponytail: no index — one hourly scan of `listing_listing` (plan D9). Add a partial index on
     * `(expires_at) WHERE status = 'published'` if `EXPLAIN` on real volume ever shows the scan.
     */
    private const string DUE_FOR_REMINDER = "status = 'published' AND expires_at >= :now AND expires_at <= :due_by
          AND renewal_reminded_for IS DISTINCT FROM expires_at";

    public function dueForRenewalReminder(\DateTimeImmutable $now, \DateTimeImmutable $dueBy, int $limit): array
    {
        /** @var list<string> $ids */
        $ids = $this->entityManager->getConnection()->fetchFirstColumn(
            'SELECT id FROM listing_listing WHERE '.self::DUE_FOR_REMINDER.' ORDER BY expires_at, id LIMIT :limit',
            ['now' => $now, 'due_by' => $dueBy, 'limit' => $limit],
            ['now' => Types::DATETIMETZ_IMMUTABLE, 'due_by' => Types::DATETIMETZ_IMMUTABLE, 'limit' => ParameterType::INTEGER],
        );

        return array_map(ListingId::fromString(...), $ids);
    }

    public function countDueForRenewalReminder(\DateTimeImmutable $now, \DateTimeImmutable $dueBy): int
    {
        $count = $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM listing_listing WHERE '.self::DUE_FOR_REMINDER,
            ['now' => $now, 'due_by' => $dueBy],
            ['now' => Types::DATETIMETZ_IMMUTABLE, 'due_by' => Types::DATETIMETZ_IMMUTABLE],
        );

        if (!is_numeric($count)) {
            throw new \UnexpectedValueException('COUNT(*) returned a non-numeric value.');
        }

        return (int) $count;
    }

    /**
     * The claim (plan D5): a compare-and-set of ONE column, never a flush. `save()` would rewrite
     * every field and every attribute value from the copy the job loaded without excluding the
     * seller, reverting an edit committed in between. The `WHERE` re-states the facts the aggregate
     * decided on — still published, same `expires_at`, not yet marked for it — so if any moved, the
     * claim refuses (0 rows) and nothing is mailed. "Live" needs no re-check: `expires_at` is
     * unchanged and the run's "now" is fixed. Detached after, so no later flush re-sends the mark.
     */
    public function saveRenewalReminder(Listing $listing): bool
    {
        $for = $listing->renewalRemindedFor();

        if (null === $for) {
            throw new \LogicException('saveRenewalReminder() needs a listing remindToRenew() has just marked.');
        }

        $claimed = $this->entityManager->getConnection()->executeStatement(
            "UPDATE listing_listing SET renewal_reminded_for = :for
             WHERE id = :id AND status = 'published' AND expires_at = :for
               AND renewal_reminded_for IS DISTINCT FROM :for",
            ['for' => $for, 'id' => $listing->id()->toString()],
            ['for' => Types::DATETIMETZ_IMMUTABLE, 'id' => ParameterType::STRING],
        );
        $this->entityManager->detach($listing);

        return 1 === (int) $claimed;
    }

    /**
     * The `saveRenewalReminder()` shape: a compare-and-set of exactly the two columns a moderator's
     * act changes, on the status the moderator loaded (ADR-0042 D6), then detach — so no later flush
     * writes the loaded copy, and no attribute value is touched.
     */
    public function saveModeration(Listing $listing, ListingStatus $from): bool
    {
        $written = $this->entityManager->getConnection()->executeStatement(
            'UPDATE listing_listing SET status = :status, taken_down_at = :at WHERE id = :id AND status = :from',
            [
                'status' => $listing->status()->value,
                'at' => $listing->takenDownAt(),
                'id' => $listing->id()->toString(),
                'from' => $from->value,
            ],
            ['at' => Types::DATETIMETZ_IMMUTABLE],
        );
        $this->entityManager->detach($listing);

        return 1 === (int) $written;
    }

    /**
     * THE ORDER MATTERS (ADR-0042 amendment). The row lock first: a seller's save in progress holds it
     * and may have inserted values this transaction would otherwise not see. Then what is found through
     * the listing, the listing last. Search's text row follows by its own cascade (ADR-0025).
     *
     * The listing's id alone finds the waiting messages: every relay and alert mail links to the listing,
     * and `MatchSearchAlerts` carries its id. A new table with a `listing_id` belongs here;
     * `DeleteListingTest` fails until it is.
     */
    public function remove(Listing $listing): void
    {
        $id = $listing->id()->toString();
        $this->lockRow($listing->id());

        $this->queuedMail->discardMentioning($id);
        $connection = $this->entityManager->getConnection();
        $connection->executeStatement('DELETE FROM listing_enquiry WHERE listing_id = :id', ['id' => $id]);
        $connection->executeStatement('DELETE FROM listing_attribute_value WHERE listing_id = :id', ['id' => $id]);
        $connection->executeStatement('DELETE FROM listing_listing WHERE id = :id', ['id' => $id]);

        $this->entityManager->detach($listing);
    }

    /** @throws ListingNotFound the row is gone */
    private function lockRow(ListingId $id): void
    {
        if (false === $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM listing_listing WHERE id = :id FOR UPDATE',
            ['id' => $id->toString()],
        )) {
            throw ListingNotFound::withId($id);
        }
    }

    /**
     * Delete-then-insert, the aggregate's own state rewritten whole (as Doctrine rewrites a `jsonb`
     * column) — legitimate per ADR-0012: no invariant lives on a single row.
     *
     * ponytail: rewrites every value on every save; diff against a load snapshot if a listing ever
     * carries hundreds of values.
     */
    private function writeValues(Listing $listing): void
    {
        $connection = $this->entityManager->getConnection();
        $listingId = $listing->id()->toString();

        // Two saves of one listing (a double-clicked Save) both hold the *shared* tree lock, so
        // nothing else queues them: under READ COMMITTED the second DELETE misses the first's fresh
        // rows and its INSERT dies on the primary key (23505 → 500). The row lock serialises them.
        // Do not rely on the flush's UPDATE for this — it only happens because revise() swaps VO
        // instances, which Doctrine compares by identity.
        //
        // It also refuses a listing deleted since it was loaded. The flush says nothing then (an UPDATE of
        // no row), and values inserted for a missing listing would count as "in use" for good (C-25, C-26).
        $this->lockRow($listing->id());

        $connection->executeStatement(
            'DELETE FROM listing_attribute_value WHERE listing_id = :id',
            ['id' => $listingId],
        );

        $values = $listing->attributeValues()->toList();

        if ([] === $values) {
            return;
        }

        $rows = [];
        $params = [];
        $types = [];

        foreach ($values as $value) {
            // Exactly one typed column per kind; the CHECK refuses anything else.
            $rows[] = '(?, ?, ?, ?, ?, ?)';
            array_push(
                $params,
                $listingId,
                $value->attributeId()->toString(),
                $value->optionId()?->toString(),
                $value->number(),
                $value->boolean(),
                $value->text(),
            );
            array_push(
                $types,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::STRING,
                ParameterType::INTEGER,
                ParameterType::BOOLEAN,
                ParameterType::STRING,
            );
        }

        $connection->executeStatement(
            'INSERT INTO listing_attribute_value (listing_id, attribute_id, option_id, value_int, value_bool, value_text) VALUES '.implode(', ', $rows),
            $params,
            $types,
        );
    }
}
