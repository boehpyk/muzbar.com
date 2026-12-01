<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Persistence\Doctrine;

use App\Domain\Listing\Entity\Enquiry;
use App\Domain\Listing\Exception\EnquiryNotFound;
use App\Domain\Listing\Port\EnquiryRepository;
use App\Domain\Listing\ValueObject\EnquiryId;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The `Enquiry` aggregate's adapter (ADR-0007: implements the port, does not extend
 * `ServiceEntityRepository`). Not called inside `holdSteady()` (plan D10), so each save is its own
 * flush. The seller's page reads through `DbalSellerDrafts::enquiryFor()`, never through here.
 */
final readonly class DoctrineEnquiryRepository implements EnquiryRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function nextIdentity(): EnquiryId
    {
        return EnquiryId::fromString(Uuid::v7()->toRfc4122());
    }

    public function get(EnquiryId $id): Enquiry
    {
        return $this->entityManager->find(Enquiry::class, $id) ?? throw EnquiryNotFound::withId($id);
    }

    public function save(Enquiry $enquiry): void
    {
        $this->entityManager->persist($enquiry);
        $this->entityManager->flush();
    }
}
