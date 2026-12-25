<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine;

use App\Domain\Editorial\Entity\GearBrand;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\Port\GearBrandRepository;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\MatchKey;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * `DoctrineArticleRepository`'s shape: a race lost at the unique index is the pre-check's exception,
 * and the EntityManager is **closed** after it, so callers redirect or read through DBAL.
 */
final readonly class DoctrineGearBrandRepository implements GearBrandRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function nextIdentity(): GearBrandId
    {
        return GearBrandId::fromString(Uuid::v7()->toRfc4122());
    }

    public function find(GearBrandId $id): ?GearBrand
    {
        return $this->entityManager->find(GearBrand::class, $id);
    }

    public function findByKey(MatchKey $key): ?GearBrand
    {
        return $this->entityManager->getRepository(GearBrand::class)->findOneBy(['matchKey' => $key->toString()]);
    }

    public function hasModels(GearBrandId $id): bool
    {
        return (bool) $this->entityManager->getConnection()->fetchOne(
            'SELECT EXISTS (SELECT 1 FROM editorial_gear_model WHERE brand_id = :brand)',
            ['brand' => $id->toString()],
        );
    }

    public function allExist(array $ids): bool
    {
        return [] === $ids || \count($ids) === $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM editorial_gear_brand WHERE id IN (:ids)',
            ['ids' => array_map(static fn (GearBrandId $id): string => $id->toString(), $ids)],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    public function save(GearBrand $brand): void
    {
        $this->entityManager->persist($brand);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            throw GearNameTaken::by($brand->name(), $e);
        }
    }

    public function remove(GearBrand $brand): void
    {
        $this->entityManager->remove($brand);
        $this->entityManager->flush();
    }
}
