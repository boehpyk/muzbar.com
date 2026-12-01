<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

use App\Domain\Listing\ValueObject\EnquiryId;

/** L-24: an enquiry is answered at most once. */
final class EnquiryAlreadyAnswered extends \DomainException
{
    public static function for(EnquiryId $id): self
    {
        return new self(\sprintf('Enquiry "%s" has already been answered.', $id->toString()));
    }
}
