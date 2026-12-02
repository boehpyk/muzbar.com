<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Port\UserRepository;
use App\Domain\Listing\Entity\Listing;
use App\Infrastructure\Identity\Integration\RelayForListing;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\FlakyRelay;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * seller-contact-relay's fixture (feature-spec, Acceptance criteria): **Ann** (verified,
 * `ann@example.test`) sells the published listing **P** ("Fender Precision V"), a second published
 * listing **P2**, the draft **D** and the withdrawn **W**; **Bob** and **Carol** are verified members
 * with no listings. Everything runs in ONE `KernelBrowser` with `disableReboot()` — the session and
 * the mailer's message log both live and die with it — and every mail is read from the `sync`
 * transport's log (`MailerAssertionsTrait`), which **accumulates across requests**: compare counts,
 * never assume zero.
 *
 * For a `WebTestCase` that uses `ClearsRateLimiters`, `MailerAssertionsTrait`,
 * `ReadsListingPages` and `RegistersAUserWithKnownCredentials`, and has `$client` and `$db`.
 */
trait BuildsTheRelayFixture
{
    private const string PASSWORD = 'a-correct-password-1';
    private const string ANN_EMAIL = 'ann@example.test';
    private const string BOB_EMAIL = 'bob@example.test';
    private const string CAROL_EMAIL = 'carol@example.test';

    private KernelBrowser $client;
    private MovableClock $clock;
    private Connection $db;
    private User $ann;
    private User $bob;
    private User $carol;
    private Listing $published;
    private Listing $otherPublished;
    private Listing $draft;
    private Listing $withdrawn;

    private function buildTheRelayFixture(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        // listing-expiry: a clock the test can move, installed before anything resolves `SystemClock`.
        $this->clock = MovableClock::install(self::getContainer());
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;

        $this->ann = $this->registerUserWithKnownCredentials(self::ANN_EMAIL, self::PASSWORD, verified: true);
        $this->bob = $this->registerUserWithKnownCredentials(self::BOB_EMAIL, self::PASSWORD, verified: true);
        $this->carol = $this->registerUserWithKnownCredentials(self::CAROL_EMAIL, self::PASSWORD, verified: true);

        $leaf = CategoryFactory::createOne();
        $this->published = ListingFactory::new()->soldBy($this->ann)->inCategory($leaf)->titled('Fender Precision V')->published()->create();
        $this->otherPublished = ListingFactory::new()->soldBy($this->ann)->inCategory($leaf)->titled('Gibson Les Paul')->published()->create();
        $this->draft = ListingFactory::new()->soldBy($this->ann)->inCategory($leaf)->titled('A draft')->create();
        $this->withdrawn = ListingFactory::new()->soldBy($this->ann)->inCategory($leaf)->titled('A withdrawn one')->withdrawn()->create();
    }

    // ---------------------------------------------------------------- who is signed in

    private function signInAs(User $user): void
    {
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        self::assertNotNull($token);
        $this->client->request('POST', '/login', [
            '_username' => $user->email()->toString(),
            '_password' => self::PASSWORD,
            '_csrf_token' => $token,
        ]);
        self::assertResponseRedirects();
    }

    // ---------------------------------------------------------------- the contact form

    private function contactPath(Listing|string $listing): string
    {
        return '/listings/'.($listing instanceof Listing ? $listing->id()->toString() : $listing).'/contact';
    }

    /** The form's CSRF token, from a real GET of the contact page (the signed-in member's own session). */
    private function contactToken(Listing|string $listing): string
    {
        $crawler = $this->client->request('GET', $this->contactPath($listing));
        self::assertResponseStatusCodeSame(200);
        $token = $crawler->filter('input[name="form[_token]"]')->attr('value');
        self::assertNotNull($token);

        return $token;
    }

    /** GETs the form for its token, then POSTs `$text` with it (or `$token`, when given). */
    private function postContact(Listing|string $listing, string $text, ?string $token = null): Crawler
    {
        $token ??= $this->contactToken($listing);

        return $this->client->request('POST', $this->contactPath($listing), ['form' => ['text' => $text, '_token' => $token]]);
    }

    /** Bob enquires about P (one mail, to Ann; the mail log is per request, so it is gone by the next one). Returns the enquiry id. */
    private function bobEnquires(): string
    {
        $this->signInAs($this->bob);
        $this->postContact($this->published, 'Is it still available?');
        self::assertResponseStatusCodeSame(303);

        return $this->onlyEnquiryId();
    }

    private function enquiryPath(string $id): string
    {
        return '/enquiries/'.$id;
    }

    // ---------------------------------------------------------------- the database

    private function enquiryCount(): int
    {
        $count = $this->db->fetchOne('SELECT count(*) FROM listing_enquiry');
        self::assertIsInt($count);

        return $count;
    }

    /** @return array<string, mixed>|null the only row, or null when there is none */
    private function onlyEnquiryRow(): ?array
    {
        $rows = $this->db->fetchAllAssociative('SELECT * FROM listing_enquiry');
        self::assertLessThanOrEqual(1, \count($rows));

        return $rows[0] ?? null;
    }

    private function onlyEnquiryId(): string
    {
        $row = $this->onlyEnquiryRow();
        self::assertNotNull($row, 'No enquiry row.');
        self::assertIsString($row['id']);

        return $row['id'];
    }

    // ---------------------------------------------------------------- mail

    /**
     * Swaps the `Relay` for a `FlakyRelay` that passes through until told to `fail()`. Call it at the
     * top of a test: `TestContainer::set()` refuses a service that is already initialised, and a
     * built handler keeps the relay it was built with — so the real adapter is assembled by hand here.
     */
    private function installFlakyRelay(): FlakyRelay
    {
        $container = self::getContainer();
        $users = $container->get(UserRepository::class);
        $mailer = $container->get(MailerInterface::class);
        $urls = $container->get(UrlGeneratorInterface::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(MailerInterface::class, $mailer);
        self::assertInstanceOf(UrlGeneratorInterface::class, $urls);

        $flaky = new FlakyRelay(new RelayForListing($users, $mailer, $urls));
        $container->set(RelayForListing::class, $flaky);

        return $flaky;
    }

    /**
     * The mails the **most recent request** sent: the mailer's message log is reset between requests
     * even under `disableReboot()`, so read it straight after the request that is under test.
     */
    private function mailCount(): int
    {
        return \count(self::getMailerMessages());
    }

    private function lastMail(): Email
    {
        $messages = self::getMailerMessages();
        self::assertNotSame([], $messages, 'No mail was sent.');
        $last = $messages[\count($messages) - 1];
        self::assertInstanceOf(Email::class, $last);

        return $last;
    }

    /** Every header and both bodies of a mail, as one searchable string. */
    private function everythingIn(Email $mail): string
    {
        return $mail->getHeaders()->toString()."\n".$mail->getTextBody()."\n".$mail->getHtmlBody();
    }

    // ---------------------------------------------------------------- limiters

    private function limiter(string $name, string $key): \Symfony\Component\RateLimiter\LimiterInterface
    {
        $factory = self::getContainer()->get('limiter.'.$name);
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);

        return $factory->create($key);
    }

    private function exhaust(string $name, string $key): void
    {
        $limiter = $this->limiter($name, $key);
        $limiter->consume($limiter->consume(0)->getRemainingTokens());
        self::assertSame(0, $limiter->consume(0)->getRemainingTokens(), 'the bucket is empty');
    }

    private function remaining(string $name, string $key): int
    {
        return $this->limiter($name, $key)->consume(0)->getRemainingTokens();
    }

    /**
     * What is left in the three buckets a POST by `$sender` to `$listing` would draw on.
     *
     * @return array{hourly: int, daily: int, listing: int}
     */
    private function remainingTokens(User $sender, Listing|string $listing): array
    {
        $listingId = $listing instanceof Listing ? $listing->id()->toString() : $listing;

        return [
            'hourly' => $this->remaining('seller_contact_sender', $sender->id()->toString()),
            'daily' => $this->remaining('seller_contact_sender_daily', $sender->id()->toString()),
            'listing' => $this->remaining('seller_contact_listing', $listingId),
        ];
    }

    // ---------------------------------------------------------------- the statement recorder

    /**
     * @param array<string, mixed> $parameters
     *
     * @return list<string> every SQL statement the request sent
     */
    private function recordedRequest(string $method, string $path, array $parameters = []): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request($method, $path, $parameters);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return $sql;
    }

    /** @param list<string> $statements */
    private function assertNoWrite(array $statements): void
    {
        self::assertNotSame([], $statements, 'The recorder saw no statement at all, so "no write" would pass vacuously.');
        foreach ($statements as $sql) {
            self::assertDoesNotMatchRegularExpression('/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql);
        }
    }
}
