<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

use App\Domain\Listing\ValueObject\EnquiryId;
use App\Domain\Listing\ValueObject\ListingId;

/**
 * L-6: only the seller may revise a listing. The HTTP layer answers it with the same 404 as
 * `ListingNotFound` — a 403 would confirm that a private draft exists (ADR-0019 decision 8).
 *
 * L-23 / L-27: only an enquiry's seller may answer it or report it — answered with the same 404 as
 * `EnquiryNotFound`.
 */
final class NotTheSeller extends \DomainException
{
    public static function of(ListingId $id): self
    {
        return new self(\sprintf('Only the seller may revise listing "%s".', $id->toString()));
    }

    public static function cannotAnswer(EnquiryId $id): self
    {
        return new self(\sprintf('Only the seller may answer enquiry "%s".', $id->toString()));
    }

    public static function cannotReport(EnquiryId $id): self
    {
        return new self(\sprintf('Only the seller may report enquiry "%s".', $id->toString()));
    }
}
