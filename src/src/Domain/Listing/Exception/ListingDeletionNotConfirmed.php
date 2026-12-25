<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

/** The typed title is not the listing's. Never carries either title. */
final class ListingDeletionNotConfirmed extends \DomainException
{
    public static function create(): self
    {
        return new self("Type the listing's title to confirm.");
    }
}
