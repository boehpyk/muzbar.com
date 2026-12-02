<?php

declare(strict_types=1);

namespace App\Application\Listing;

/**
 * What one run of `SendRenewalRemindersHandler` did, for the command that logs it
 * (`ChallengePruningReport`'s reason: the numbers describe a run a second query cannot rebuild).
 * Not in `Domain`: no domain expert speaks of a "reminder run".
 *
 * `$skipped` counts selected listings the aggregate or the claim refused — a renew, a withdraw or
 * another run got there first. `$truncated` means the selection hit the limit; the next run continues.
 */
final readonly class RenewalReminderRun
{
    public function __construct(
        public int $reminded,
        public int $skipped,
        public bool $truncated,
    ) {
    }
}
