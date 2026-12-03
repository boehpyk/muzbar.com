<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Infrastructure\Listing\Console\RemindRenewalsCommand;
use Predis\ClientInterface as RedisClient;

/**
 * Clears (and sets) the renewal-reminder heartbeat — `ClearsPruningState`'s hazard for this job's one
 * Redis key. **DAMA rolls back Postgres and does nothing for Redis**, and the key is written with no
 * TTL on purpose, so a heartbeat left by one test would make another test's `stale: false` (or its
 * absence) depend on file order. Raw Predis key, no cache pool: `ClearsRateLimiters` cannot see it.
 *
 * Use in `setUp()` **and** `tearDown()` of any test that runs `muzbar:listing:remind-renewals` or
 * reads `/health/ready`'s `jobs.renewal_reminders`.
 */
trait ClearsRenewalReminderState
{
    private function clearRenewalReminderState(): void
    {
        $redis = self::getContainer()->get(RedisClient::class);
        self::assertInstanceOf(RedisClient::class, $redis);

        $redis->del([RemindRenewalsCommand::HEARTBEAT_KEY]);
    }

    /** Formatted exactly as the command writes it, so the test cannot drift from the producer. */
    private function setRenewalReminderHeartbeat(\DateTimeImmutable $at): void
    {
        $redis = self::getContainer()->get(RedisClient::class);
        self::assertInstanceOf(RedisClient::class, $redis);

        $redis->set(RemindRenewalsCommand::HEARTBEAT_KEY, $at->format(\DateTimeInterface::ATOM));
    }

    private function renewalReminderHeartbeat(): ?string
    {
        $redis = self::getContainer()->get(RedisClient::class);
        self::assertInstanceOf(RedisClient::class, $redis);

        $value = $redis->get(RemindRenewalsCommand::HEARTBEAT_KEY);

        return \is_string($value) ? $value : null;
    }
}
