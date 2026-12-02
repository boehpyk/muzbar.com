<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

use App\Domain\Shared\Port\Clock;
use App\Infrastructure\Shared\Clock\SystemClock;
use Symfony\Component\DependencyInjection\Container;

/**
 * A `Clock` a functional test can move between requests, and that counts how often it was asked
 * (listing-expiry AC-11, AC-15). Whole seconds and UTC, as the port demands.
 *
 * Install it with `MovableClock::install($container)` **before** anything resolves `SystemClock` —
 * `TestContainer::set()` refuses a service that is already initialised, and `KernelBrowser` reboots
 * discard overrides, so call `$client->disableReboot()` first (as `MessengerQueueHealthTest` does).
 */
final class MovableClock implements Clock
{
    private \DateTimeImmutable $now;
    private int $reads = 0;
    private int $step = 0;

    public function __construct(?\DateTimeImmutable $now = null)
    {
        $this->at($now ?? new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
    }

    /** Replaces the `SystemClock` service with a new movable clock starting at the real now. */
    public static function install(Container $container): self
    {
        $clock = new self();
        $container->set(SystemClock::class, $clock);

        return $clock;
    }

    public function at(\DateTimeImmutable $now): void
    {
        $utc = $now->setTimezone(new \DateTimeZone('UTC'));
        $this->now = $utc->setTime((int) $utc->format('H'), (int) $utc->format('i'), (int) $utc->format('s'));
    }

    public function now(): \DateTimeImmutable
    {
        ++$this->reads;
        $now = $this->now;
        $this->now = $now->modify(\sprintf('+%d seconds', $this->step));

        return $now;
    }

    /** Makes every `now()` move the clock on by `$seconds` afterwards, so two reads of one request can never agree by luck. */
    public function advancingBy(int $seconds): void
    {
        $this->step = $seconds;
    }

    /** How many times `now()` was called since construction or the last `resetReads()`. */
    public function reads(): int
    {
        return $this->reads;
    }

    public function resetReads(): void
    {
        $this->reads = 0;
    }
}
