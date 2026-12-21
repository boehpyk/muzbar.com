<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

use App\Domain\Listing\ValueObject\ListingId;

/**
 * L-12: only a published listing can be withdrawn — a draft was never public. L-21: only a live
 * listing can be enquired about. L-31: only a published listing, live or expired, can be renewed.
 * L-36: only a listing that was published can be taken down.
 */
final class ListingNotPublished extends \DomainException
{
    public static function cannotWithdraw(ListingId $id): self
    {
        return new self(\sprintf('Listing "%s" is not published, so it cannot be withdrawn.', $id->toString()));
    }

    public static function cannotEnquire(ListingId $id): self
    {
        return new self(\sprintf('Listing "%s" is not published, so it cannot be enquired about.', $id->toString()));
    }

    public static function cannotRenew(ListingId $id): self
    {
        return new self(\sprintf('Listing "%s" is not published, so it cannot be renewed.', $id->toString()));
    }

    public static function cannotTakeDown(ListingId $id): self
    {
        return new self(\sprintf('Listing "%s" was never published, so it cannot be taken down.', $id->toString()));
    }
}
