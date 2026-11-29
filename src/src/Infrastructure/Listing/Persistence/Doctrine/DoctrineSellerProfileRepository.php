<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Persistence\Doctrine;

use App\Domain\Listing\Entity\SellerProfile;
use App\Domain\Listing\Port\SellerProfileRepository;
use App\Domain\Listing\ValueObject\SellerId;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The `SellerProfile` aggregate's adapter (ADR-0007: implements the port, does not extend
 * `ServiceEntityRepository`). Not called inside `holdSteady()` (ADR-0029 decision 6), so each save is
 * its own transaction. Two concurrent *first* saves both INSERT and one dies on the primary key; the
 * controller turns that into a 409 (plan D9).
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
        if (!$this->entityManager->contains($profile)) {
            $this->entityManager->persist($profile);
            $this->entityManager->flush();

            return;
        }

        // A later save writes ALL FOUR columns, never a flush. Doctrine's UPDATE names only the
        // columns that changed (booleans compare by value), and `find()` → `save()` holds no lock, so
        // two tabs could merge column by column into a row that breaks L-18: tab A ticks the phone
        // (writes `phone_shown`), tab B clears it (writes `phone` only) → shown, with no phone. One
        // full-row UPDATE makes "last writer wins" a choice between two whole decisions, each of
        // which the aggregate checked. Detached after, so no later flush re-sends a partial diff.
        $this->entityManager->getConnection()->update(
            'listing_seller_profile',
            [
                'phone' => $profile->phone()?->toString(),
                'phone_shown' => $profile->showsPhone(),
                'telegram' => $profile->telegram()?->toString(),
                'telegram_shown' => $profile->showsTelegram(),
            ],
            ['seller_id' => $profile->sellerId()->toString()],
            [ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::STRING, ParameterType::BOOLEAN, ParameterType::STRING],
        );
        $this->entityManager->detach($profile);
    }
}
