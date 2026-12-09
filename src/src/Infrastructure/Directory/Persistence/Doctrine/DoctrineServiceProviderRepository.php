<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Infrastructure\Directory\Persistence\Doctrine\Type\OwnerIdType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The `ServiceProvider` aggregate's adapter (ADR-0007: implements the port, no
 * `ServiceEntityRepository`). Every save is a plain flush guarded by the mapping's `version` column
 * (ADR-0036 decision 10): an interleaved second save throws `OptimisticLockException` and writes
 * nothing — the controller maps it to a 409. Unlike `DoctrineSellerProfileRepository`, never a
 * full-row UPDATE: this row also holds `status`, which a stale full-row write would put back.
 */
final readonly class DoctrineServiceProviderRepository implements ServiceProviderRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function nextIdentity(): ServiceProviderId
    {
        return ServiceProviderId::fromString(Uuid::v7()->toRfc4122());
    }

    public function nextRoomIdentity(): RoomId
    {
        return RoomId::fromString(Uuid::v7()->toRfc4122());
    }

    public function find(ServiceProviderId $id): ?ServiceProvider
    {
        return $this->entityManager->find(ServiceProvider::class, $id);
    }

    public function save(ServiceProvider $provider): void
    {
        $this->entityManager->persist($provider);
        $this->entityManager->flush();
    }

    public function countOwnedBy(OwnerId $owner): int
    {
        // Every status (D-11): a withdrawn place still counts, or withdraw-and-create beats the cap.
        $count = $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM directory_service_provider WHERE owner_id = :owner',
            ['owner' => $owner],
            ['owner' => OwnerIdType::NAME],
        );

        if (!is_numeric($count)) {
            throw new \UnexpectedValueException('COUNT(*) returned a non-numeric value.');
        }

        return (int) $count;
    }
}
