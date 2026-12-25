<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Infrastructure\Scheduling\DefaultSchedule;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Component\Scheduler\ScheduleProviderInterface;

/**
 * listing-renewal-reminder AC-13 / mutation (s): the `default` schedule is the job's only trigger
 * (the old "scheduler is not installed" guard was retired with T9), so it is pinned here — that
 * command, hourly at :23 UTC, taken from the container. The media sweep is the only other entry.
 */
final class DefaultScheduleTest extends KernelTestCase
{
    private function schedule(): Schedule
    {
        self::bootKernel();
        $provider = self::getContainer()->get(DefaultSchedule::class);
        self::assertInstanceOf(ScheduleProviderInterface::class, $provider);

        return $provider->getSchedule();
    }

    public function testTheScheduleHoldsTwoRecurringMessagesTheFirstRunningTheReminderCommand(): void
    {
        $messages = $this->schedule()->getRecurringMessages();

        self::assertCount(2, $messages);
        $generated = [...$messages[0]->getMessages(new MessageContext('default', $messages[0]->getId(), $messages[0]->getTrigger(), new \DateTimeImmutable('2026-12-02T10:23:00+00:00')))];
        self::assertCount(1, $generated);
        self::assertInstanceOf(RunCommandMessage::class, $generated[0]);
        self::assertSame('muzbar:listing:remind-renewals', $generated[0]->input);
    }

    public function testTheTriggerFiresAtTwentyThreePastEveryHourUtc(): void
    {
        $trigger = $this->schedule()->getRecurringMessages()[0]->getTrigger();

        self::assertEquals(new \DateTimeImmutable('2026-12-02T10:23:00+00:00'), $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-02T10:20:00+00:00')));
        self::assertEquals(new \DateTimeImmutable('2026-12-02T11:23:00+00:00'), $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-02T10:23:00+00:00')));
    }

    /** article-header-image AC-21: the media sweep, daily at 03:41 UTC. */
    public function testTheSecondEntryRunsTheMediaSweepDailyAtThreeFortyOneUtc(): void
    {
        $message = $this->schedule()->getRecurringMessages()[1];
        $trigger = $message->getTrigger();
        $generated = [...$message->getMessages(new MessageContext('default', $message->getId(), $trigger, new \DateTimeImmutable('2026-12-02T03:41:00+00:00')))];

        self::assertCount(1, $generated);
        self::assertInstanceOf(RunCommandMessage::class, $generated[0]);
        self::assertSame('muzbar:media:sweep', $generated[0]->input);
        self::assertEquals(new \DateTimeImmutable('2026-12-02T03:41:00+00:00'), $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-02T00:00:00+00:00')));
        self::assertEquals(new \DateTimeImmutable('2026-12-03T03:41:00+00:00'), $trigger->getNextRunDate(new \DateTimeImmutable('2026-12-02T03:41:00+00:00')));
    }

    public function testTheWorkerConsumesTheSchedulerTransportBeforeAsync(): void
    {
        $compose = \dirname(__DIR__, 4).'/docker-compose.yml';
        if (!is_file($compose)) {
            self::markTestSkipped('docker-compose.yml is outside the dev container; CI (a repository checkout) reads it.');
        }

        self::assertMatchesRegularExpression('/messenger:consume\W+scheduler_default\W+async\b/', (string) file_get_contents($compose));
    }
}
