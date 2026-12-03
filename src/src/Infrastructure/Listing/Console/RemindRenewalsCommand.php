<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Console;

use App\Application\Listing\Command\SendRenewalReminders;
use App\Application\Listing\Handler\SendRenewalRemindersHandler;
use App\Domain\Shared\Port\Clock;
use Predis\ClientInterface as RedisClient;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The one entry point of the renewal reminder (ADR-0032): the Scheduler runs it hourly at :23 inside
 * `messenger-worker` (`DefaultSchedule`), and a hand run is the same code.
 *
 * The job's failure mode is silence, so it carries ADR-0012 d.7's signals, smaller (plan D9): one
 * INFO line per run — the all-zero run included — on the `renewal_reminders` channel (which has its
 * own handler in `monolog.yaml`, or `fingers_crossed` would discard it), and a Redis heartbeat
 * written **after** a successful run. The primary signal is `/health/ready`'s `overdue`, which no
 * run that does nothing can fake.
 *
 * No run lock (plan D7: the claim makes overlap safe). No catch (plan D8): an exception propagates —
 * exit ≠ 0, no heartbeat, `critical` from Messenger's `RunCommandMessage` handler → Sentry.
 */
#[AsCommand(
    name: 'muzbar:listing:remind-renewals',
    description: 'Mails each seller whose listing stops being public within 3 days, once per period.',
)]
final class RemindRenewalsCommand extends Command
{
    /** ATOM instant of the last successful run; no TTL (an old value is evidence, not an absence). */
    public const string HEARTBEAT_KEY = 'listing:renewal_reminders:last_run';

    public const int DEFAULT_LIMIT = 500;

    public function __construct(
        private readonly SendRenewalRemindersHandler $sendRenewalReminders,
        private readonly RedisClient $redis,
        private readonly Clock $clock,
        // Autowired by name → `monolog.logger.renewal_reminders` (the channel in `monolog.yaml`).
        private readonly LoggerInterface $renewalRemindersLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'At most this many listings this run (positive integer)', (string) self::DEFAULT_LIMIT);
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        // A CLI argument is untrusted input (Constitution §8). Digits only: `is_numeric()` would let
        // `-1`, `1.5` and `1e3` through to an `(int)` cast.
        $rawLimit = $input->getOption('limit');

        if (!\is_string($rawLimit) || !ctype_digit($rawLimit) || 0 === (int) $rawLimit) {
            $io->error(\sprintf(
                '--limit must be a positive integer, got "%s". Nothing was run.',
                \is_scalar($rawLimit) ? (string) $rawLimit : get_debug_type($rawLimit),
            ));

            return Command::INVALID;
        }

        $limit = (int) $rawLimit;
        $startedAt = $this->clock->now();

        $run = ($this->sendRenewalReminders)(new SendRenewalReminders($limit));

        // Every run, including the all-zero one: the line is the record that a run happened.
        // Counts and a flag only — nothing addressable.
        $this->renewalRemindersLogger->info('renewal reminders run', [
            'reminded' => $run->reminded,
            'skipped' => $run->skipped,
            'truncated' => $run->truncated,
            'limit' => $limit,
        ]);

        $this->writeHeartbeat($startedAt);

        $io->success(\sprintf(
            'Reminded %d, skipped %d%s.',
            $run->reminded,
            $run->skipped,
            $run->truncated ? ' — the limit was reached; the next run continues' : '',
        ));

        // Exit 0 when truncated too: the next hourly run continues (failure contract).
        return Command::SUCCESS;
    }

    /**
     * After the run, never before: a heartbeat for a run that then failed would say "alive" about a
     * job that is not. A Redis failure is one warning, not a failed run — the reminders are
     * committed in PostgreSQL, and `stale` turning true is then a true alarm about the signal.
     */
    private function writeHeartbeat(\DateTimeImmutable $at): void
    {
        try {
            $this->redis->set(self::HEARTBEAT_KEY, $at->format(\DateTimeInterface::ATOM));
        } catch (\Throwable $e) {
            $this->renewalRemindersLogger->warning('renewal reminders heartbeat failed', [
                'exception' => $e,
                'key' => self::HEARTBEAT_KEY,
            ]);
        }
    }
}
