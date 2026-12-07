<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

/**
 * Where a place is in its life (D-9). `Draft → Published` and `Withdrawn → Published` by
 * `publish()`; `Published → Withdrawn` by `withdraw()`; nothing returns to `Draft`. Only a published
 * place is public (D-10). The backing string is what the `varchar(16)` `status` column stores.
 *
 * `Listing\ValueObject\ListingStatus` has the same three cases — **copied, not shared** (ADR-0036
 * decision 3): two lifecycles with one shape and different reasons.
 */
enum ProviderStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Withdrawn = 'withdrawn';
}
