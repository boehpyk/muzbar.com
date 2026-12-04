<?php

declare(strict_types=1);

namespace App\Domain\Notification\Port;

use App\Domain\Notification\ValueObject\ListingId;
use App\Domain\Notification\ValueObject\SubscriberId;

/**
 * The notice ledger: N-11's claim (ADR-0034 d.6). **A member is told about a listing at most once** —
 * however many of their alerts match, however often the listing is published, however often the
 * match is retried. A claim is not an aggregate (no behaviour, no transition): this port is its only
 * writer and reader.
 */
interface AlertNotices
{
    /**
     * Records that `$subscriber` is told about `$listing` and — **only if that record is new** — runs
     * `$tell` **in the same transaction**, so the record and whatever `$tell` writes commit or roll back
     * together. Returns whether `$tell` ran.
     *
     * `false` (and `$tell` not run) when the member was already told. An exception from `$tell` rolls
     * the record back and propagates, so a retry finds no claim.
     *
     * @param \DateTimeImmutable $at   the `Clock`'s now (whole seconds)
     * @param callable(): void   $tell
     */
    public function once(SubscriberId $subscriber, ListingId $listing, \DateTimeImmutable $at, callable $tell): bool;
}
