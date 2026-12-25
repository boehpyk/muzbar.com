<?php

declare(strict_types=1);

namespace App\Infrastructure\Scheduling;

use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Attribute\AsSchedule;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * The application's recurring work (ADR-0032 plan D1, ADR-0012 d.5 amendment): consumed as the
 * `scheduler_default` transport by the existing `messenger-worker`, so the schedule ships in git and
 * is switched on by the deploy. Each entry runs a console command, so a hand run is the same code.
 *
 * Replaces the Flex recipe's `src/Schedule.php` (namespace `App`, outside the three layers —
 * Deptrac `--fail-on-uncovered` would fail on it). Restore that file on a recipe update and this
 * one stops being the only schedule named `default`.
 *
 * **The `from` anchor is load-bearing.** The worker restarts every hour (`--time-limit=3600`), and
 * an unanchored `every('1 hour')` counts from each start — it could never fire. Anchored, every
 * restart re-derives the next :23 UTC. **Not stateful, no `processOnlyLastMissedRun`** (the
 * recipe's defaults, removed): a missed tick is simply not replayed, because the selection is "due
 * and not reminded", not "due this hour" — the next tick catches up.
 *
 * The media sweep (ADR-0046) runs once a day, anchored for the same reason. A missed day is skipped:
 * an orphaned file one day longer on disk is harmless.
 */
#[AsSchedule('default')]
final class DefaultSchedule implements ScheduleProviderInterface
{
    public function getSchedule(): Schedule
    {
        return (new Schedule())->add(
            RecurringMessage::every(
                '1 hour',
                new RunCommandMessage('muzbar:listing:remind-renewals'),
                from: '2026-01-01T00:23:00+00:00',
            ),
            RecurringMessage::every(
                '1 day',
                new RunCommandMessage('muzbar:media:sweep'),
                from: '2026-01-01T03:41:00+00:00',
            ),
        );
    }
}
