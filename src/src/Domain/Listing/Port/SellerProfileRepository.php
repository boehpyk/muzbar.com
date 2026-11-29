<?php

declare(strict_types=1);

namespace App\Domain\Listing\Port;

use App\Domain\Listing\Entity\SellerProfile;
use App\Domain\Listing\ValueObject\SellerId;

/**
 * The collection of seller profiles, keyed by the seller (L-20). Not called inside
 * `Categories::holdSteady()`: a profile reads no catalog fact (ADR-0019, 2026-11-28 amendment).
 */
interface SellerProfileRepository
{
    /** Null until the seller first saves their contacts. */
    public function find(SellerId $seller): ?SellerProfile;

    /** Persists the aggregate, new or changed. */
    public function save(SellerProfile $profile): void;
}
