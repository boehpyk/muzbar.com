<?php

declare(strict_types=1);

namespace App\Domain\Listing\Port;

use App\Domain\Listing\Entity\Enquiry;
use App\Domain\Listing\Exception\EnquiryNotFound;
use App\Domain\Listing\ValueObject\EnquiryId;

/**
 * The collection of enquiries. Not called inside `Categories::holdSteady()`: an enquiry reads no
 * catalog fact and its writes are not writes of a `Listing` (plan D10).
 */
interface EnquiryRepository
{
    /** Mints the identity for an Enquiry that does not exist yet (UUIDv7 in the adapter). */
    public function nextIdentity(): EnquiryId;

    /**
     * @throws EnquiryNotFound
     */
    public function get(EnquiryId $id): Enquiry;

    /** Persists the aggregate, new or changed. */
    public function save(Enquiry $enquiry): void;
}
