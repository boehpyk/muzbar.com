<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Application\Listing\Command\SendRenewalReminders;
use App\Application\Listing\Handler\SendRenewalRemindersHandler;
use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\RenewalReminders;
use App\Infrastructure\Listing\Console\RemindRenewalsCommand;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\FrozenClock;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\ClearsRenewalReminderState;
use Predis\ClientInterface as RedisClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Mime\Email;
use Symfony\Component\Yaml\Yaml;

/**
 * listing-renewal-reminder AC-9: the one mail a due listing produces — recipient, headers, subject,
 * both bodies, privacy — through the real handler and the real adapter. Mail is routed `sync` under
 * `APP_ENV=test`, so `MailerAssertionsTrait` sees what a worker would send.
 */
final class RenewalReminderMailTest extends KernelTestCase
{
    use ClearsRenewalReminderState;
    use MailerAssertionsTrait;

    private const string TITLE = 'Fender Precision V';

    private \DateTimeImmutable $now;
    private \DateTimeImmutable $expiresAt;
    private User $ann;
    private User $bob;
    private string $annsListing;
    private string $bobsListing;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clearRenewalReminderState();
        $this->now = ListingFactory::defaultPublishedAt();
        $this->expiresAt = $this->now->modify('+3 days');
        $this->ann = UserFactory::new()->verified()->create();
        $this->bob = UserFactory::new()->verified()->create();
        $category = CategoryFactory::createOne();
        $publishedAt = $this->expiresAt->modify('-30 days');
        $this->annsListing = ListingFactory::new()->inCategory($category)->soldBy($this->ann)->titled(self::TITLE)->published($publishedAt)->create()->id()->toString();
        // Bob's listing is not due: his address and id must not appear anywhere in Ann's mail.
        $this->bobsListing = ListingFactory::new()->inCategory($category)->soldBy($this->bob)->titled('Telecaster')->published($publishedAt->modify('+2 days'))->create()->id()->toString();
    }

    protected function tearDown(): void
    {
        $this->clearRenewalReminderState();

        parent::tearDown();
    }

    private function remind(): Email
    {
        $handler = new SendRenewalRemindersHandler(
            $this->service(ListingRepository::class),
            $this->service(Categories::class),
            $this->service(RenewalReminders::class),
            new FrozenClock($this->now),
        );
        $handler(new SendRenewalReminders(500));

        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(Email::class, $mail);

        return $mail;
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

    private function everythingIn(Email $mail): string
    {
        return $mail->getHeaders()->toString().(string) $mail->getTextBody().(string) $mail->getHtmlBody();
    }

    public function testTheMailGoesToTheSellerAloneWithNoReplyToCcOrBcc(): void
    {
        $mail = $this->remind();

        self::assertSame([$this->ann->email()->toString()], array_map(static fn ($a): string => $a->getAddress(), $mail->getTo()));
        self::assertSame([], $mail->getReplyTo());
        self::assertSame([], $mail->getCc());
        self::assertSame([], $mail->getBcc());
        self::assertFalse($mail->getHeaders()->has('Reply-To'));
    }

    public function testTheSubjectNamesTheTitleAndTheUtcExpiryDate(): void
    {
        $mail = $this->remind();

        self::assertSame(
            \sprintf('Your listing “%s” expires on %s', self::TITLE, $this->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('j F Y')),
            $mail->getSubject(),
        );
    }

    public function testBothPartsCarryTheTitleTheDateTheLifetimeAndTheAbsoluteListingsLink(): void
    {
        $mail = $this->remind();
        $date = $this->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('j F Y');

        foreach (['text' => (string) $mail->getTextBody(), 'html' => (string) $mail->getHtmlBody()] as $part => $body) {
            self::assertStringContainsString(self::TITLE, $body, $part);
            self::assertStringContainsString($date, $body, $part);
            self::assertStringContainsString('30 days', $body, $part);
            self::assertStringContainsString('http://localhost/sell/drafts', $body, $part);
        }
    }

    public function testNeitherPartCarriesAnotherUsersAddressOrIdOrATokenShapedQueryString(): void
    {
        $mail = $this->remind();
        $everything = $this->everythingIn($mail);

        self::assertStringNotContainsString($this->bob->email()->toString(), $everything);
        self::assertStringNotContainsString($this->bob->id()->toString(), $everything);
        self::assertStringNotContainsString($this->bobsListing, $everything);
        self::assertStringNotContainsString($this->annsListing, $everything, 'The link is "Your listings", not a per-listing URL.');
        foreach (['text' => (string) $mail->getTextBody(), 'html' => (string) $mail->getHtmlBody()] as $part => $body) {
            self::assertSame(0, preg_match('#/sell/drafts[?\#/]#', $body), $part.': the link grew a query, fragment or path.');
            self::assertSame(0, preg_match('/[?&](?:token|t|key|auth)=/i', $body), $part);
        }
    }

    /**
     * The reminder channel half has a control; the `app` half guards a future log line only —
     * nothing on the reminder path logs to `app` today, so it cannot fail until something does.
     */
    public function testNoAddressReachesAnyLogRecordOfTheAppOrTheReminderChannel(): void
    {
        $app = new RecordingLogger();
        $channel = new RecordingLogger();
        self::getContainer()->set('monolog.logger', $app);
        $command = new RemindRenewalsCommand(
            new SendRenewalRemindersHandler(
                $this->service(ListingRepository::class),
                $this->service(Categories::class),
                $this->service(RenewalReminders::class),
                new FrozenClock($this->now),
            ),
            $this->service(RedisClient::class),
            new FrozenClock($this->now),
            $channel,
        );

        (new \Symfony\Component\Console\Tester\CommandTester($command))->execute([]);

        self::assertEmailCount(1);
        self::assertGreaterThan(0, $channel->count(), 'Control: the run logged, so the scan below has something to scan.');
        $logged = json_encode([$app->all(), $channel->all()], \JSON_THROW_ON_ERROR);
        foreach ([$this->ann, $this->bob] as $user) {
            self::assertStringNotContainsString($user->email()->toString(), $logged);
        }
    }

    public function testTheMailRoutingIsAsyncOutsideTestAndSyncOnlyInTest(): void
    {
        $config = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/messenger.yaml');
        self::assertIsArray($config);
        $class = 'Symfony\Component\Mailer\Messenger\SendEmailMessage';

        self::assertSame('async', self::routing($config['framework'] ?? null)[$class] ?? null);
        self::assertSame('sync', self::routing(\is_array($config['when@test'] ?? null) ? ($config['when@test']['framework'] ?? null) : null)[$class] ?? null);
    }

    /**
     * @return array<mixed>
     */
    private static function routing(mixed $framework): array
    {
        $messenger = \is_array($framework) ? ($framework['messenger'] ?? null) : null;
        $routing = \is_array($messenger) ? ($messenger['routing'] ?? null) : null;

        return \is_array($routing) ? $routing : [];
    }
}
