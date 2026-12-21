<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Application\Listing\Command\RenewListing;
use App\Application\Listing\Command\SendRenewalReminders;
use App\Application\Listing\Handler\RenewListingHandler;
use App\Application\Listing\Handler\SendRenewalRemindersHandler;
use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\RenewalReminders;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\FrozenClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Fixture\RecordingRenewalReminders;
use App\Tests\Fixture\StaleReadListingRepository;
use App\Tests\Support\BuildsTheValuesTree;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Mime\Email;

/**
 * listing-renewal-reminder AC-6 (the run), AC-7's rollback half and AC-8 (the race between
 * selection and claim), through the real handler, repository and mail adapter against `muzbar_test`.
 * Mail is routed `sync` under `APP_ENV=test`, so `MailerAssertionsTrait` sees it.
 */
final class SendRenewalRemindersHandlerTest extends KernelTestCase
{
    use BuildsTheValuesTree;
    use MailerAssertionsTrait;

    private Connection $db;
    private EntityManagerInterface $em;
    private User $ann;
    private User $bob;
    private \DateTimeImmutable $now;
    private Listing $p;
    private Listing $q;
    private Listing $r;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(Connection::class, $db);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        [$this->db, $this->em] = [$db, $em];
        $this->buildTheValuesTree();
        $this->ann = UserFactory::new()->verified()->create();
        $this->bob = UserFactory::new()->verified()->create();
        // The run's "now": a whole second, relative to the real now so no fixture goes stale.
        $this->now = ListingFactory::yesterdayAt('10:00:00');
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /** @return array<string, string> */
    private function details(): array
    {
        return [
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
            $this->serial->id()->toString() => 'SN-1',
        ];
    }

    /** A listing of `$seller` published so that it expires `$expiresIn` seconds after `$this->now`. */
    private function expiringIn(User $seller, int $expiresIn, string $title): Listing
    {
        return ListingFactory::new()->inCategory($this->electric)->soldBy($seller)->titled($title)->withValues($this->details())
            ->published($this->now->modify(\sprintf('%+d seconds -30 days', $expiresIn)))->create();
    }

    private function handler(?RenewalReminders $reminders = null, ?ListingRepository $listings = null): SendRenewalRemindersHandler
    {
        return new SendRenewalRemindersHandler(
            $listings ?? $this->service(ListingRepository::class),
            $this->service(Categories::class),
            $reminders ?? $this->service(RenewalReminders::class),
            new FrozenClock($this->now),
        );
    }

    /** P due, Q not yet due, R due but already reminded, S expired, T a draft — all with values. */
    private function buildTheFixture(): void
    {
        $this->p = $this->expiringIn($this->ann, 3 * 86400, 'Precision P');
        $this->q = $this->expiringIn($this->bob, 3 * 86400 + 1, 'Telecaster Q');
        $this->r = $this->expiringIn($this->ann, 3 * 86400, 'Jazz R');
        $this->db->executeStatement('UPDATE listing_listing SET renewal_reminded_for = expires_at WHERE id = ?', [$this->r->id()->toString()]);
        $this->expiringIn($this->ann, -1, 'Strat S');
        ListingFactory::new()->inCategory($this->electric)->soldBy($this->ann)->titled('Les Paul T')->withValues($this->details())->create();
    }

    private function mark(Listing $listing): ?string
    {
        $mark = $this->db->fetchOne("SELECT to_char(renewal_reminded_for AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') FROM listing_listing WHERE id = ?", [$listing->id()->toString()]);

        return \is_string($mark) ? $mark : null;
    }

    private function expiry(Listing $listing): string
    {
        $expiry = $this->db->fetchOne("SELECT to_char(expires_at AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS') FROM listing_listing WHERE id = ?", [$listing->id()->toString()]);
        self::assertIsString($expiry);

        return $expiry;
    }

    private function lastMailSubject(): string
    {
        $mail = self::getMailerMessages()[\count(self::getMailerMessages()) - 1] ?? null;
        self::assertInstanceOf(Email::class, $mail);

        return (string) $mail->getSubject();
    }

    // ---------------------------------------------------------------- AC-6

    public function testARunMailsOnlyTheDueListingMarksItAndReportsIt(): void
    {
        $this->buildTheFixture();

        $run = ($this->handler())(new SendRenewalReminders(500));

        self::assertSame(1, $run->reminded);
        self::assertSame(0, $run->skipped);
        self::assertFalse($run->truncated);
        self::assertEmailCount(1);
        self::assertEmailAddressContains(self::getMailerMessage(0) ?? self::fail('No mail.'), 'To', $this->ann->email()->toString());
        self::assertStringContainsString('Precision P', $this->lastMailSubject());
        self::assertSame($this->expiry($this->p), $this->mark($this->p));
        self::assertNull($this->mark($this->q), 'Not yet due.');
    }

    public function testARunTouchesAttributeValuesOnlyByReading(): void
    {
        $this->buildTheFixture();
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            ($this->handler())(new SendRenewalReminders(500));
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertNotSame([], $statements, 'Control: the recorder saw the run.');
        foreach ($statements as $sql) {
            if (str_contains($sql, 'listing_attribute_value')) {
                self::assertStringStartsWith('SELECT', ltrim($sql), 'A reminder wrote attribute values: '.$sql);
            }
        }
    }

    /** admin-moderation AC-20: a taken-down listing is never due — it is not published. */
    public function testATakenDownListingIsNotSelected(): void
    {
        $listing = $this->expiringIn($this->ann, 3 * 86400, 'Precision P');
        $real = $this->service(ListingRepository::class);
        self::assertCount(1, $real->dueForRenewalReminder($this->now, Listing::renewalReminderDueBy($this->now), 500), 'Control: due while published.');
        $this->db->executeStatement("UPDATE listing_listing SET status = 'taken_down' WHERE id = ?", [$listing->id()->toString()]);

        self::assertSame([], $real->dueForRenewalReminder($this->now, Listing::renewalReminderDueBy($this->now), 500));
    }

    public function testRunningAgainAtTheSameInstantMailsNothing(): void
    {
        $this->buildTheFixture();
        ($this->handler())(new SendRenewalReminders(500));

        $second = ($this->handler())(new SendRenewalReminders(500));

        self::assertSame(0, $second->reminded);
        self::assertSame(0, $second->skipped);
        self::assertEmailCount(1);
    }

    public function testOneSecondLaterTheNextListingBecomesDueAndIsMailed(): void
    {
        $this->buildTheFixture();
        ($this->handler())(new SendRenewalReminders(500));
        $this->now = $this->now->modify('+1 second');

        $run = ($this->handler())(new SendRenewalReminders(500));

        self::assertSame(1, $run->reminded);
        self::assertEmailCount(2);
        self::assertEmailAddressContains(self::getMailerMessage(1) ?? self::fail('No mail.'), 'To', $this->bob->email()->toString());
        self::assertStringContainsString('Telecaster Q', $this->lastMailSubject());
    }

    public function testARenewedListingIsRemindedAgainWhenItsNewPeriodIsDue(): void
    {
        $this->buildTheFixture();
        ($this->handler())(new SendRenewalReminders(500));
        self::assertEmailCount(1);

        $renewAt = $this->now->modify('+1 hour');
        (new RenewListingHandler($this->service(ListingRepository::class), $this->service(Categories::class), new FrozenClock($renewAt)))(
            new RenewListing($this->p->id()->toString(), $this->ann->id()->toString()),
        );
        $this->em->clear();

        $this->now = $renewAt->modify('+27 days -1 second');
        ($this->handler())(new SendRenewalReminders(500));
        self::assertEmailCount(1);

        $this->now = $renewAt->modify('+27 days');
        $run = ($this->handler())(new SendRenewalReminders(500));

        self::assertSame(1, $run->reminded);
        self::assertEmailCount(2);
        self::assertStringContainsString('Precision P', $this->lastMailSubject());
        self::assertSame($this->expiry($this->p), $this->mark($this->p));
    }

    public function testALimitReportsTruncationAndTheNextRunContinues(): void
    {
        $first = $this->expiringIn($this->ann, 100, 'First');
        $second = $this->expiringIn($this->bob, 200, 'Second');

        $run = ($this->handler())(new SendRenewalReminders(1));

        self::assertSame(1, $run->reminded);
        self::assertTrue($run->truncated);
        self::assertNotNull($this->mark($first));
        self::assertNull($this->mark($second));

        $next = ($this->handler())(new SendRenewalReminders(1));

        self::assertSame(1, $next->reminded);
        self::assertNotNull($this->mark($second));
    }

    // ---------------------------------------------------------------- AC-8

    public function testAListingRenewedBetweenSelectionAndItsTurnIsSkippedWithoutMail(): void
    {
        $listing = $this->expiringIn($this->ann, 3 * 86400, 'Precision P');
        $real = $this->service(ListingRepository::class);
        // The selection saw the row due; the seller then renews through the real handler; the run
        // loads it fresh at its turn and the aggregate refuses (AC-8: the selection is stubbed to
        // still return it, so this exercises the handler's "not due on a fresh load" skip).
        $selected = $real->dueForRenewalReminder($this->now, Listing::renewalReminderDueBy($this->now), 500);
        self::assertCount(1, $selected, 'Control: the listing was due when selected.');
        (new RenewListingHandler($real, $this->service(Categories::class), new FrozenClock($this->now)))(
            new RenewListing($listing->id()->toString(), $this->ann->id()->toString()),
        );
        $this->em->clear();
        $fresh = $real->get($listing->id());
        $this->em->clear();
        // "Stale" here is only the selection: get() hands back the renewed copy, loaded after the renew.
        $listings = new StaleReadListingRepository($real, $fresh);

        $run = ($this->handler(null, $listings))(new SendRenewalReminders(500));

        self::assertSame(0, $run->reminded);
        self::assertSame(1, $run->skipped);
        self::assertEmailCount(0);
        self::assertNull($this->mark($listing));
    }

    public function testAListingRenewedAfterTheAggregateDecidedIsRefusedByTheClaimAndNotMailed(): void
    {
        $listing = $this->expiringIn($this->ann, 3 * 86400, 'Precision P');
        $this->em->clear();
        $stale = $this->service(ListingRepository::class)->get($listing->id());
        $this->em->clear();
        $this->db->executeStatement("UPDATE listing_listing SET expires_at = expires_at + interval '30 days' WHERE id = ?", [$listing->id()->toString()]);
        $listings = new StaleReadListingRepository($this->service(ListingRepository::class), $stale);

        $run = ($this->handler(null, $listings))(new SendRenewalReminders(500));

        self::assertSame(0, $run->reminded);
        self::assertSame(1, $run->skipped);
        self::assertEmailCount(0);
        self::assertNull($this->mark($listing));
    }

    public function testAListingWithdrawnAfterTheAggregateDecidedIsRefusedByTheClaimAndNotMailed(): void
    {
        $listing = $this->expiringIn($this->ann, 3 * 86400, 'Precision P');
        $this->em->clear();
        $stale = $this->service(ListingRepository::class)->get($listing->id());
        $this->em->clear();
        $this->db->executeStatement("UPDATE listing_listing SET status = 'withdrawn' WHERE id = ?", [$listing->id()->toString()]);
        $listings = new StaleReadListingRepository($this->service(ListingRepository::class), $stale);

        $run = ($this->handler(null, $listings))(new SendRenewalReminders(500));

        self::assertSame(1, $run->skipped);
        self::assertEmailCount(0);
        self::assertNull($this->mark($listing));
    }

    // ---------------------------------------------------------------- AC-7 (rollback)

    public function testAFailingMailRollsTheClaimBackAbortsTheRunAndTheNextHealthyRunMailsIt(): void
    {
        $listing = $this->expiringIn($this->ann, 3 * 86400, 'Precision P');

        try {
            ($this->handler(RecordingRenewalReminders::failing()))(new SendRenewalReminders(500));
            self::fail('The run swallowed the mail failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('The mail port is down.', $e->getMessage());
        }

        self::assertNull($this->mark($listing), 'The claim was not rolled back.');
        self::assertEmailCount(0);

        $run = ($this->handler())(new SendRenewalReminders(500));

        self::assertSame(1, $run->reminded);
        self::assertEmailCount(1);
        self::assertSame($this->expiry($listing), $this->mark($listing));
    }
}
