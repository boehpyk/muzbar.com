<?php

declare(strict_types=1);

namespace App\Domain\Listing\ValueObject;

/**
 * Where a listing is in its life (L-12). Four statuses, all transitions owned by `Listing`:
 *
 * - `Draft → Published` and `Withdrawn → Published` by `publish()` (the seller's);
 * - `Published → Withdrawn` by `withdraw()` (the seller's);
 * - `Published | Withdrawn → TakenDown` by `takeDown()` and `TakenDown → Withdrawn` by `reinstate()`
 *   (a moderator's, L-36…L-38, ADR-0042). The seller can never leave `TakenDown`, and a moderator
 *   never makes anything public.
 *
 * **Nothing returns to `Draft`**: "was public once" is a fact (`publishedAt` stays set), and
 * Phase 2's lifecycle will want to tell a withdrawn listing from a never-published one. The backing
 * string is what the `varchar(16)` `status` column stores, so a new case needs no DDL.
 */
enum ListingStatus: string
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
