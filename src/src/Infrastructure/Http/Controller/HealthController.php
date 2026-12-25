<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\Controller;

use App\Domain\Identity\Entity\EmailVerificationRequest;
use App\Domain\Identity\Entity\PasswordResetRequest;
use App\Domain\Identity\Port\EmailVerificationRequestRepository;
use App\Domain\Identity\Port\PasswordResetRequestRepository;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Shared\Port\Clock;
use App\Infrastructure\Identity\Console\PruneChallengesCommand;
use App\Infrastructure\Listing\Console\RemindRenewalsCommand;
use Doctrine\DBAL\Connection;
use Predis\ClientInterface as RedisClient;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Liveness vs readiness — never a bare `return 'ok'` (Constitution §7, infrastructure.md).
 *
 * - /health/live  : the process is up. No dependency calls. For Docker/Traefik liveness.
 * - /health/ready : actively probes Postgres + Redis; 503 if any dependency is down.
 *
 * `/health/ready` additionally *reports* on background work it does not gate on — see
 * `challengePruningStatus()` for why "reports" and "gates" are two different words here.
 */
final class HealthController extends AbstractController
{
    /**
     * How old the pruning heartbeat may get before `/health/ready` calls it stale: 10 800 s.
     *
     * **Three missed hourly runs, not two, and the extra hour is deliberate.** A single skipped run
     * is an ordinary event with several benign causes — a lock still held by a long first sweep, a
     * deploy restarting the `app` container across the cron minute, a clock nudge. A threshold that
     * flagged one of those would produce an alarm the operator learns to ignore, which is worse than
     * no alarm, because the flag would still be `true` on the day it meant something. Three runs is
     * long enough that "nothing ran" is the only remaining explanation and short enough to notice
     * within a working day.
     */
    public const int PRUNING_STALE_AFTER_SECONDS = 10800;

    /**
     * How long the oldest *due* mail may wait before `/health/ready` calls the queue stale: 600 s.
     *
     * Longer than every benign pause — the worker's hourly `--time-limit` exit (seconds), the
     * deploy's stop-migrate-start window (under two minutes), retry delays (1/2/4 s, and not due
     * anyway) — and shorter than the shortest link any queued mail carries (password reset: 60
     * minutes), so mail ten minutes late is already a user-visible failure. A class constant, not
     * config: it has no per-environment value (tests move the clock, not the knob), and an env var
     * would be a new boot-path input for a value that never changes. Compared strictly (`>`).
     */
    public const int MESSENGER_STALE_AFTER_SECONDS = 600;

    /**
     * The Doctrine transport's default `redeliver_timeout` (symfony/doctrine-messenger
     * `Transport\Connection::DEFAULT_OPTIONS`); the `async` DSN in `messenger.yaml` does not set it.
     * A row a worker claimed longer ago than this is handed out again — so it is due again here too.
     */
    private const int MESSENGER_REDELIVER_TIMEOUT_SECONDS = 3600;

    /** The renewal-reminder heartbeat's stale age: three missed hourly ticks, as for pruning (plan D9). */
    public const int RENEWAL_REMINDERS_STALE_AFTER_SECONDS = 10800;

    /**
     * How long a listing may have been due for a reminder before it counts as `overdue`: three hours,
     * so one missed or slow tick is not an alarm (plan D9).
     */
    public const int RENEWAL_REMINDERS_OVERDUE_GRACE_SECONDS = 10800;

    /** How full the disk may get before `/health/ready` calls it low, in percent. */
    public const int DISK_LOW_FROM_PERCENT = 90;

    #[Route('/health/live', name: 'health_live', methods: ['GET'])]
    public function live(): JsonResponse
    {
        return $this->json(['status' => 'alive']);
    }

    #[Route('/health/ready', name: 'health_ready', methods: ['GET'])]
    public function ready(
        Connection $db,
        RedisClient $redis,
        EmailVerificationRequestRepository $verificationRequests,
        PasswordResetRequestRepository $resetRequests,
        ListingRepository $listings,
        Clock $clock,
        #[Autowire('%app.media_dir%')]
        string $mediaDir,
    ): JsonResponse {
        $checks = [
            'postgres' => $this->probe(static fn () => $db->executeQuery('SELECT 1')),
            'redis' => $this->probe(static fn () => $redis->ping()),
        ];

        $ready = !\in_array(false, array_column($checks, 'ok'), true);

        return $this->json(
            [
                'status' => $ready ? 'ready' : 'unavailable',
                'checks' => $checks,
                // REPORTING ONLY. `$ready` above is computed before this line and is not touched by
                // it — see `challengePruningStatus()` for the argument, which is the whole reason
                // the section is assembled here rather than folded into `$checks`.
                'jobs' => [
                    'challenge_pruning' => $this->challengePruningStatus(
                        $redis,
                        $verificationRequests,
                        $resetRequests,
                        $clock,
                    ),
                    'messenger' => $this->messengerStatus($db, $clock),
                    'renewal_reminders' => $this->renewalRemindersStatus($redis, $listings, $clock),
                ],
                'disk' => $this->diskStatus($mediaDir),
            ],
            $ready ? JsonResponse::HTTP_OK : JsonResponse::HTTP_SERVICE_UNAVAILABLE,
        );
    }

    /**
     * What `muzbar:identity:prune-challenges` has been up to — **reported, never gated on** (AC-22,
     * AC-23).
     *
     * WHY THIS CANNOT MOVE THE STATUS CODE, WHICH IS THE ONLY DECISION IN THIS METHOD. Readiness
     * answers exactly one question: *should traffic come to this instance?* A housekeeping job that
     * stopped is not an answer to it. The instance serves every request correctly with a month of
     * un-pruned rows sitting in two tables; nothing a visitor does touches them. So with the
     * heartbeat absent, with the heartbeat ancient, and with an enormous backlog, this endpoint
     * still returns 200 as long as Postgres and Redis answer.
     *
     * The concrete cost of getting it wrong is worth naming, because "surely a stalled job should
     * fail the health check" is the improvement a future reader will offer. `/health/ready` is what
     * Docker and Traefik consult. A 503 here takes a **healthy** container out of rotation and, with
     * a restart policy in front of it, restarts it — whereupon the new container finds the same
     * un-swept rows and 503s again. A hygiene problem with a hours-long tolerance would have been
     * converted into a restart loop and a genuine outage, by a probe whose job was to prevent one.
     * The signal belongs in the body, where something that reads bodies can act on it.
     *
     * WHY `overdue_*` IS THE FIELD TO TRUST AND `last_run` IS NOT (AC-24). A heartbeat can be
     * written by a job that runs and does nothing, and it vanishes entirely if Redis is flushed.
     * The backlog is counted straight out of Postgres against the two aggregates' own retention
     * thresholds: it is ~0 after every healthy run, it grows monotonically when nothing runs, and
     * **no amount of the job lying about itself can move it.** The heartbeat earns its place only as
     * the *early* signal — it distinguishes "has not run" from "ran and had nothing to do" before a
     * backlog has had time to build — which is exactly the job of a secondary.
     *
     * WHY NOTHING HERE MAY THROW, AND HOW THAT IS EXPRESSED. This section reads Redis and runs two
     * `COUNT`s; every one of those can fail. An uncaught failure would produce a 500 from the one
     * endpoint whose entire purpose is to answer while things are going wrong — and it would do it
     * *because of the reporting-only section*, which would then have changed the status code after
     * all, in the worst possible direction. So each reading is guarded independently and a failed
     * one reports `null` rather than propagating: the shape of the section is fixed, and a null
     * field says "could not read this" while the endpoint still delivers its actual verdict. The
     * guards are per-reading rather than one around the lot so that a Redis outage does not also
     * hide the backlog, which is the number that matters most precisely when something is down.
     *
     * WHAT THIS DELIBERATELY DOES NOT DO. It says nothing about the mail queue. ADR-0010's open
     * question — `messenger-worker` crash-looped while this endpoint reported 200 throughout — was
     * kept out of this slice on purpose and answered by its own: see `messengerStatus()`, which
     * applies the same report-never-gate rule to the other background job.
     *
     * @return array{last_run: string|null, age_seconds: int|null, overdue_verification: int|null, overdue_reset: int|null, stale: bool}
     */
    private function challengePruningStatus(
        RedisClient $redis,
        EmailVerificationRequestRepository $verificationRequests,
        PasswordResetRequestRepository $resetRequests,
        Clock $clock,
    ): array {
        // `stale` starts `true` and is only ever argued down. An absent heartbeat means stale
        // (AC-22), an unreadable one means stale, and a garbled one means stale — all three are
        // "nothing here proves the job is alive", which is the same answer. Defaulting to `false`
        // and setting it on failure would make every new failure path silently report healthy.
        $status = [
            'last_run' => null,
            'age_seconds' => null,
            'overdue_verification' => null,
            'overdue_reset' => null,
            'stale' => true,
        ];

        try {
            $now = $clock->now();
        } catch (\Throwable) {
            return $status;
        }

        try {
            $raw = $redis->get(PruneChallengesCommand::HEARTBEAT_KEY);
            $lastRun = \is_string($raw)
                ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $raw)
                : false;

            if (false !== $lastRun) {
                // Clamped at zero. A heartbeat in the future means the clocks disagree, not that
                // the job ran in the future, and a negative `age_seconds` would be a number no
                // consumer knows what to do with. Clamping keeps such a run *not* stale, which is
                // the harmless direction: the backlog is still there to contradict it.
                $ageSeconds = max(0, $now->getTimestamp() - $lastRun->getTimestamp());

                // Reformatted rather than echoed back verbatim, so the field is ISO-8601 by
                // construction and a malformed value cannot reach a consumer wearing the shape of a
                // valid one — it has already failed the parse above and left `last_run` null.
                $status['last_run'] = $lastRun->format(\DateTimeInterface::ATOM);
                $status['age_seconds'] = $ageSeconds;
                $status['stale'] = $ageSeconds > self::PRUNING_STALE_AFTER_SECONDS;
            }
        } catch (\Throwable) {
            // Swallowed on purpose; see the docblock. Redis being unreachable is already reported
            // by `checks.redis`, and reporting it twice by way of a 500 would be the failure this
            // method exists to avoid.
        }

        try {
            // The thresholds come from the aggregates' own statics and a single `Clock` reading, so
            // this endpoint and the sweep judge "overdue" by the same rule and the same arithmetic.
            // Recomputing the window here — `now - 7 days` spelled out inline — would be a second
            // copy of a policy that lives on the aggregates, and the day one of them changed, the
            // health check would keep confidently reporting the old one.
            $status['overdue_verification'] = $verificationRequests->countExpiredBefore(
                EmailVerificationRequest::retentionThreshold($now),
            );
            $status['overdue_reset'] = $resetRequests->countExpiredBefore(
                PasswordResetRequest::retentionThreshold($now),
            );
        } catch (\Throwable) {
            // Same reasoning as above: Postgres being down already fails `checks.postgres` and
            // turns the response into a 503. It must not additionally turn it into a 500.
        }

        return $status;
    }

    /**
     * What `muzbar:listing:remind-renewals` has been up to (ADR-0032 plan D9) — **reported, never
     * gated on**, for `challengePruningStatus()`'s reasons, in its stale-by-default, never-throw shape.
     *
     * `overdue` is the signal to trust: live listings due for a reminder for at least
     * `RENEWAL_REMINDERS_OVERDUE_GRACE_SECONDS` and still unreminded — the selection's own predicate
     * with `dueBy` moved back by the grace, so the two cannot disagree. ~0 while healthy; it grows if
     * the job stops or its predicate rots, and no run that does nothing can fake it. The heartbeat
     * shows "never ran" when there is nothing to be overdue.
     *
     * Key order is contract: `stale` first — the external monitor matches
     * `"renewal_reminders":{"stale":true`.
     *
     * @return array{stale: bool, last_run: string|null, age_seconds: int|null, overdue: int|null}
     */
    private function renewalRemindersStatus(RedisClient $redis, ListingRepository $listings, Clock $clock): array
    {
        $status = ['stale' => true, 'last_run' => null, 'age_seconds' => null, 'overdue' => null];

        try {
            $now = $clock->now();
        } catch (\Throwable) {
            return $status;
        }

        try {
            $raw = $redis->get(RemindRenewalsCommand::HEARTBEAT_KEY);
            $lastRun = \is_string($raw) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $raw) : false;

            if (false !== $lastRun) {
                $ageSeconds = max(0, $now->getTimestamp() - $lastRun->getTimestamp());
                $status['stale'] = $ageSeconds > self::RENEWAL_REMINDERS_STALE_AFTER_SECONDS;
                $status['last_run'] = $lastRun->format(\DateTimeInterface::ATOM);
                $status['age_seconds'] = $ageSeconds;
            }
        } catch (\Throwable) {
            // `checks.redis` already reports it; never a 500 from the reporting section.
        }

        try {
            $status['overdue'] = $listings->countDueForRenewalReminder(
                $now,
                Listing::renewalReminderDueBy($now)->modify(\sprintf('-%d seconds', self::RENEWAL_REMINDERS_OVERDUE_GRACE_SECONDS)),
            );
        } catch (\Throwable) {
            // `checks.postgres` already reports it.
        }

        return $status;
    }

    /**
     * Whether a worker is draining the `async` transport — **reported, never gated on**, for the
     * same reason as `challengePruningStatus()`: a stopped worker does not stop this container from
     * serving, and a 503 would restart a healthy web container without restarting the worker.
     *
     * "Due" is the transport's own polling predicate, verbatim (symfony/doctrine-messenger
     * `Transport\Connection::createAvailableMessagesQueryBuilder()`): on the queue, `available_at`
     * reached, and not held by a worker — or held longer than the redeliver timeout, i.e. stranded
     * by a worker killed mid-handle. Age is measured from `available_at`, never `created_at`: a
     * delayed retry cannot be late before it is allowed to run. So `stale` means exactly "a message
     * a worker would take right now has waited more than ten minutes".
     *
     * An empty queue has no age, so a worker crash-looping on boot is invisible here until the
     * first mail is late; `deploy.yml` catches that case at the deploy that causes it.
     *
     * `stale` starts `true` and is only argued down, as in `challengePruningStatus()`: a failed read
     * reports `{stale: true, nulls}` — "could not read" is never "healthy". Key order is contract:
     * the external monitor matches the substring `"messenger":{"stale":true`.
     *
     * @return array{stale: bool, oldest_due_age_seconds: int|null, due: int|null, failed: int|null}
     */
    private function messengerStatus(Connection $db, Clock $clock): array
    {
        $status = [
            'stale' => true,
            'oldest_due_age_seconds' => null,
            'due' => null,
            'failed' => null,
        ];

        try {
            // The transport writes `available_at`/`delivered_at` as UTC wall time into
            // `timestamp without time zone` columns, so both sides of every comparison are UTC.
            $utc = new \DateTimeZone('UTC');
            $now = $clock->now()->setTimezone($utc);
            $redeliverBefore = $now->modify(\sprintf('-%d seconds', self::MESSENGER_REDELIVER_TIMEOUT_SECONDS));

            // One statement over a near-empty table (ack/reject DELETE the row), so no index and
            // no second query. Literals and their source — change them together with messenger.yaml:
            //   messenger_messages — the transport's default `table_name` (no DSN sets it);
            //   'default'          — `async`'s default `queue_name` (its DSN sets none);
            //   'failed'           — `failed`'s DSN: `doctrine://default?queue_name=failed`.
            $row = $db->fetchAssociative(
                <<<'SQL'
                    SELECT MIN(available_at) FILTER (WHERE queue_name = 'default' AND available_at <= :now
                               AND (delivered_at IS NULL OR delivered_at < :redeliver_before)) AS oldest_due,
                           COUNT(*) FILTER (WHERE queue_name = 'default' AND available_at <= :now
                               AND (delivered_at IS NULL OR delivered_at < :redeliver_before)) AS due,
                           COUNT(*) FILTER (WHERE queue_name = 'failed') AS failed
                      FROM messenger_messages
                    SQL,
                [
                    'now' => $now->format('Y-m-d H:i:s'),
                    'redeliver_before' => $redeliverBefore->format('Y-m-d H:i:s'),
                ],
            );

            // pdo_pgsql returns `bigint` counts as PHP ints; anything else is a read we do not
            // understand, which reports as unreadable rather than as a guessed number.
            if (false === $row || !\is_int($row['due']) || !\is_int($row['failed'])) {
                return $status;
            }

            $age = null;
            if (\is_string($row['oldest_due'])) {
                // Parsed as UTC explicitly: the column has no zone, and the default timezone would
                // shift every age by the server's UTC offset.
                $oldestDue = new \DateTimeImmutable($row['oldest_due'], $utc);
                $age = $now->getTimestamp() - $oldestDue->getTimestamp();
            }

            $status = [
                'stale' => null !== $age && $age > self::MESSENGER_STALE_AFTER_SECONDS,
                'oldest_due_age_seconds' => $age,
                'due' => $row['due'],
                'failed' => $row['failed'],
            ];
        } catch (\Throwable) {
            // Swallowed on purpose, as in `challengePruningStatus()`: an unreadable table must not
            // turn the one endpoint that answers while things are wrong into a 500. `$status` is
            // still the stale-by-default shape.
        }

        return $status;
    }

    /**
     * How full the disk under the media volume is — Docker's disk, which also holds PostgreSQL
     * (ADR-0046). **Reported, never gated on**, as in `challengePruningStatus()`: a 503 frees no space.
     *
     * `low` starts `true` and is only argued down: "could not read" is never "enough". Percent only,
     * because the endpoint is public. Key order is contract: the external monitor matches
     * `"disk":{"low":true`.
     *
     * @return array{low: bool, used_percent: int|null}
     */
    private function diskStatus(string $mediaDir): array
    {
        $total = @disk_total_space($mediaDir);
        $free = @disk_free_space($mediaDir);

        if (false === $total || false === $free || $total <= 0) {
            return ['low' => true, 'used_percent' => null];
        }

        $usedPercent = (int) floor(100 * ($total - $free) / $total);

        return ['low' => $usedPercent >= self::DISK_LOW_FROM_PERCENT, 'used_percent' => $usedPercent];
    }

    /**
     * @param callable():mixed $probe
     *
     * @return array{ok: bool, error?: string}
     */
    private function probe(callable $probe): array
    {
        try {
            $probe();

            return ['ok' => true];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }
}
