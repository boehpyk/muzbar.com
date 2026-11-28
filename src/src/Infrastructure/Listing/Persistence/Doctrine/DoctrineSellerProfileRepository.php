<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Persistence\Doctrine;

use App\Domain\Listing\Entity\SellerProfile;
use App\Domain\Listing\Port\SellerProfileRepository;
use App\Domain\Listing\ValueObject\SellerId;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The `SellerProfile` aggregate's adapter (ADR-0007: implements the port, does not extend
 * `ServiceEntityRepository`). Not called inside `holdSteady()` (ADR-0029 decision 6), so `save()`'s
 * flush is its own transaction. Two concurrent *first* saves both INSERT and one dies on the primary
 * key; the controller turns that into a 409 (plan D9).
 */
final readonly class DoctrineSellerProfileRepository implements SellerProfileRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function find(SellerId $seller): ?SellerProfile
    {
        return $this->entityManager->find(SellerProfile::class, $seller);
    }

    public function save(SellerProfile $profile): void
    {
        $this->entityManager->persist($profile);
        $this->entityManager->flush();
    }
}
