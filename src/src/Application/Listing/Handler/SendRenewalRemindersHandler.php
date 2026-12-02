<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\SendRenewalReminders;
use App\Application\Listing\RenewalReminderRun;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\RenewalReminders;
use App\Domain\Shared\Port\Clock;

/**
 * Reminds sellers, once per period, that a listing stops being public within
 * `Listing::RENEWAL_REMINDER_DAYS` (L-32, L-33, ADR-0032). Idempotent: a repeated run at the same
 * instant selects nothing it has claimed, and two overlapping runs each claim a listing at most once
 * between them (plan D7) — no lock.
 */
final readonly class SendRenewalRemindersHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
        private RenewalReminders $reminders,
        private Clock $clock,
    ) {
    }

    public function __invoke(SendRenewalReminders $command): RenewalReminderRun
    {
        // One "now" for the whole run (ADR-0031 D4): the selection and every decision agree on it.
        $now = $this->clock->now();
        $ids = $this->listings->dueForRenewalReminder($now, Listing::renewalReminderDueBy($now), $command->limit);

        $reminded = 0;
        $skipped = 0;

        // ponytail: aborts on the first failure; catch per listing and report failed ids when a
        // poison row is ever seen (plan D8).
        foreach ($ids as $id) {
            // Claim, THEN mail, both INSIDE `holdSteady()` (plan D6) — neither `SendEnquiryHandler`
            // (save, then relay outside any lock) nor `AnswerEnquiryHandler` (relay, then save). The
            // `async` transport is `doctrine://default`, the closure's connection, so the mark and
            // the queued mail commit together: a crash leaves neither, and the next run retries. If
            // `async` ever leaves PostgreSQL, the order still holds: a failed mail rolls the claim
            // back, a failed commit after a sent mail costs one duplicate reminder — whereas mailing
            // first would warn about a listing whose claim then refuses (a raced renew).
            // Never `save()` here: it would revert a seller's edit made since `get()` (plan D5).
            $sent = $this->categories->holdSteady(function () use ($id, $now): bool {
                $listing = $this->listings->get($id);

                if (!$listing->remindToRenew($now) || !$this->listings->saveRenewalReminder($listing)) {
                    return false;
                }

                $this->reminders->send($listing);

                return true;
            });

            if ($sent) {
                ++$reminded;
            } else {
                ++$skipped;
            }
        }

        return new RenewalReminderRun($reminded, $skipped, \count($ids) === $command->limit);
    }
}
