<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

/** L-22: a member cannot enquire about their own listing. The message is the failure contract's. */
final class CannotEnquireAboutOwnListing extends \DomainException
{
    public static function create(): self
    {
        return new self('This is your own listing.');
    }
}
