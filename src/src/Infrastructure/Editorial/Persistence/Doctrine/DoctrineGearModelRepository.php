<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine;

use App\Domain\Editorial\Entity\GearModel;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\Port\GearModelRepository;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\MatchKey;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * `DoctrineArticleRepository`'s shape: a race lost at the unique index is the pre-check's exception,
 * and the EntityManager is **closed** after it, so callers redirect or read through DBAL.
 */
final readonly class DoctrineGearModelRepository implements GearModelRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function nextIdentity(): GearModelId
    {
        return GearModelId::fromString(Uuid::v7()->toRfc4122());
    }

    public function find(GearModelId $id): ?GearModel
    {
        return $this->entityManager->find(GearModel::class, $id);
    }

    public function findByKey(GearBrandId $brandId, MatchKey $key): ?GearModel
    {
        return $this->entityManager->getRepository(GearModel::class)->findOneBy(['brandId' => $brandId, 'matchKey' => $key->toString()]);
    }

    public function allExist(array $ids): bool
    {
        return [] === $ids || \count($ids) === $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM editorial_gear_model WHERE id IN (:ids)',
            ['ids' => array_map(static fn (GearModelId $id): string => $id->toString(), $ids)],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    public function save(GearModel $model): void
    {
        $this->entityManager->persist($model);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            throw GearNameTaken::by($model->name(), $e);
        }
    }

    public function remove(GearModel $model): void
    {
        $this->entityManager->remove($model);
        $this->entityManager->flush();
    }
}
