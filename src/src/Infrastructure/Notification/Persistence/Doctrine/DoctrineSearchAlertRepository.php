<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Persistence\Doctrine;

use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Exception\SearchAlertAlreadyExists;
use App\Domain\Notification\Exception\SearchAlertNotFound;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Notification\ValueObject\SubscriberId;
use App\Infrastructure\Notification\Persistence\Doctrine\Type\AlertCriteriaType;
use App\Infrastructure\Notification\Persistence\Doctrine\Type\SearchAlertIdType;
use App\Infrastructure\Notification\Persistence\Doctrine\Type\SubscriberIdType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The `SearchAlert` aggregate's adapter (ADR-0007: implements the port, no `ServiceEntityRepository`).
 * Reads hydrate through the EntityManager; **every write is DBAL** (plan D7):
 *
 * - `save()` is `INSERT … ON CONFLICT (subscriber_id, criteria_key) DO NOTHING`, never a flush. A
 *   unique violation inside `flush()` closes the EntityManager for the rest of the request (CLAUDE.md
 *   footgun); `ON CONFLICT` raises nothing, so N-4's backstop is a row count, and the connection
 *   stays usable. An alert is immutable (N-6), so the EM never needs to track one it did not load.
 * - `remove()` is a plain `DELETE` by id: an aggregate governs its transitions, not its own
 *   non-existence (ADR-0012); N-7 is the handler's, through the aggregate, before this.
 */
final readonly class DoctrineSearchAlertRepository implements SearchAlertRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function nextIdentity(): SearchAlertId
    {
        return SearchAlertId::fromString(Uuid::v7()->toRfc4122());
    }

    public function get(SearchAlertId $id): SearchAlert
    {
        return $this->entityManager->find(SearchAlert::class, $id) ?? throw SearchAlertNotFound::withId($id);
    }

    public function save(SearchAlert $alert): void
    {
        $inserted = $this->entityManager->getConnection()->executeStatement(
            <<<'SQL'
                INSERT INTO notification_search_alert (id, subscriber_id, criteria, criteria_key, created_at)
                VALUES (:id, :subscriber_id, :criteria, :criteria_key, :created_at)
                ON CONFLICT (subscriber_id, criteria_key) DO NOTHING
                SQL,
            [
                'id' => $alert->id(),
                'subscriber_id' => $alert->subscriberId(),
                'criteria' => $alert->criteria(),
                'criteria_key' => $alert->criteriaKey(),
                'created_at' => $alert->createdAt(),
            ],
            [
                'id' => SearchAlertIdType::NAME,
                'subscriber_id' => SubscriberIdType::NAME,
                'criteria' => AlertCriteriaType::NAME,
                'criteria_key' => Types::STRING,
                'created_at' => Types::DATETIMETZ_IMMUTABLE,
            ],
        );

        if (1 !== (int) $inserted) {
            throw SearchAlertAlreadyExists::forCriteria($alert->criteriaKey());
        }
    }

    public function remove(SearchAlertId $id): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'DELETE FROM notification_search_alert WHERE id = :id',
            ['id' => $id],
            ['id' => SearchAlertIdType::NAME],
        );
    }

    public function countFor(SubscriberId $subscriber): int
    {
        $count = $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM notification_search_alert WHERE subscriber_id = :subscriber',
            ['subscriber' => $subscriber],
            ['subscriber' => SubscriberIdType::NAME],
        );

        if (!is_numeric($count)) {
            throw new \UnexpectedValueException('COUNT(*) returned a non-numeric value.');
        }

        return (int) $count;
    }

    public function existsFor(SubscriberId $subscriber, string $criteriaKey): bool
    {
        return false !== $this->entityManager->getConnection()->fetchOne(
            'SELECT 1 FROM notification_search_alert WHERE subscriber_id = :subscriber AND criteria_key = :key',
            ['subscriber' => $subscriber, 'key' => $criteriaKey],
            ['subscriber' => SubscriberIdType::NAME, 'key' => Types::STRING],
        );
    }

    public function ownedBy(SubscriberId $subscriber): array
    {
        /** @var list<SearchAlert> $alerts */
        $alerts = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(SearchAlert::class, 'a')
            ->where('a.subscriberId = :subscriber')
            ->orderBy('a.createdAt', 'DESC')
            ->addOrderBy('a.id', 'DESC')
            ->setParameter('subscriber', $subscriber, SubscriberIdType::NAME)
            ->getQuery()
            ->getResult();

        return $alerts;
    }

    public function all(): array
    {
        // ponytail: no category pre-filter and no paging — every alert is evaluated on every publish
        // (≤ 5 statements each, in the worker). Pre-filter by the listing's lineage and page by id
        // keyset at ~10 k alerts. Also: one row that no longer parses (a currency dropped from the
        // allow-list, a browse-URL shape change) throws here, before the handler's per-alert isolation
        // starts, so it stops alert mail for everyone — hydrate per row inside the loop if that bites.
        /** @var list<SearchAlert> $alerts */
        $alerts = $this->entityManager->createQueryBuilder()
            ->select('a')
            ->from(SearchAlert::class, 'a')
            ->orderBy('a.createdAt', 'ASC')
            ->addOrderBy('a.id', 'ASC')
            ->getQuery()
            ->getResult();

        return $alerts;
    }
}
