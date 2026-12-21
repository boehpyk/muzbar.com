<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

/**
 * Where a place is in its life (D-9). `Draft → Published` and `Withdrawn → Published` by
 * `publish()`; `Published → Withdrawn` by `withdraw()`; nothing returns to `Draft`. Only a published
 * place is public (D-10). The backing string is what the `varchar(16)` `status` column stores.
 * `Published | Withdrawn → TakenDown` by `takeDown()` and `TakenDown → Withdrawn` by `reinstate()`
 * are a moderator's (D-23…D-25, ADR-0042); the owner can never leave `TakenDown`.
 *
 * `Listing\ValueObject\ListingStatus` has the same four cases — **copied, not shared** (ADR-0036
 * decision 3): two lifecycles with one shape and different reasons.
 */
enum ProviderStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Withdrawn = 'withdrawn';
    case TakenDown = 'taken_down';

    /** The UI word — never the raw backing string (AC-19). */
    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Published => 'Published',
            self::Withdrawn => 'Withdrawn',
            self::TakenDown => 'Taken down by a moderator',
        };
    }
}
