<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Application\Listing\Command\ChangeSellerContacts;
use App\Application\Listing\Handler\ChangeSellerContactsHandler;
use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Entity\SellerProfile;
use App\Domain\Listing\Port\SellerProfileRepository;
use App\Domain\Listing\ValueObject\SellerId;
use App\Infrastructure\Listing\Persistence\Doctrine\DoctrineSellerProfileRepository;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * `/profile` — moved here from Identity's `ProfilePageTest` when ADR-0015's placeholder got content
 * (seller-contact-handles). Keeps that test's anonymous-redirect and no-email/no-role cases, and adds
 * AC-8 … AC-12, AC-21 and the first-save race (plan D9). Ann is the signed-in seller, Bob another user.
 */
final class SellerProfilePageTest extends WebTestCase
{
    use ClearsRateLimiters;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string PHONE_ERROR = 'Enter the number with its country code, using digits, spaces or hyphens — e.g. +46 70 123 45 67.';
    private const string TELEGRAM_ERROR = 'Enter a Telegram username: 5–32 letters, digits or underscores, starting with a letter — e.g. @bassmax.';

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    // ---------------------------------------------------------------- helpers

    private function user(string $email): User
    {
        return $this->registerUserWithKnownCredentials($email, self::PASSWORD, verified: true);
    }

    private function signIn(string $email): User
    {
        $user = $this->user($email);
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);

        return $user;
    }

    /**
     * GETs the form for its token, then POSTs `$fields` with it. A checkbox is ticked by being present.
     *
     * @param array<string, string> $fields
     */
    private function submit(array $fields, ?string $token = null): Crawler
    {
        $page = $this->client->request('GET', '/profile');
        $csrf = $page->filter('input[name="form[_token]"]')->attr('value');
        self::assertNotNull($csrf, 'The form renders no CSRF token.');

        return $this->client->request('POST', '/profile', ['form' => $fields + ['_token' => $token ?? $csrf]]);
    }

    /** An empty `<input>` renders no `value` attribute, so "empty" is `''`, not null. */
    private function valueOf(Crawler $page, string $field): string
    {
        return $page->filter('input[name="form['.$field.']"]')->attr('value') ?? '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function rowOf(User $user): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM listing_seller_profile WHERE seller_id = ?', [$user->id()->toString()]);

        return false === $row ? null : $row;
    }

    private function rowCount(): int
    {
        $count = $this->db->fetchOne('SELECT count(*) FROM listing_seller_profile');
        self::assertIsInt($count);

        return $count;
    }

    private function storeFor(User $user, string $phone, bool $showPhone, string $telegram, bool $showTelegram): void
    {
        $handler = self::getContainer()->get(ChangeSellerContactsHandler::class);
        self::assertInstanceOf(ChangeSellerContactsHandler::class, $handler);
        $handler(new ChangeSellerContacts($user->id()->toString(), $phone, $showPhone, $telegram, $showTelegram));
    }

    /**
     * @return list<string> every SQL statement the request sent
     */
    private function recorded(string $method, string $path): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request($method, $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return $sql;
    }

    private function logFile(): string
    {
        $dir = self::getContainer()->getParameter('kernel.logs_dir');

        return $dir.'/test.log';
    }

    private function logSize(): int
    {
        clearstatcache(true, $this->logFile());

        return is_file($this->logFile()) ? (int) filesize($this->logFile()) : 0;
    }

    private function logSince(int $offset): string
    {
        return is_file($this->logFile()) ? (string) file_get_contents($this->logFile(), false, null, $offset) : '';
    }

    // ---------------------------------------------------------------- the placeholder's tests, kept

    public function testAnAnonymousVisitorIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/profile');

        self::assertResponseRedirects('/login');
    }

    public function testASignedInUserSeesTheProfileHeading(): void
    {
        $this->signIn('profile-page@example.com');

        $crawler = $this->client->request('GET', '/profile');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Your seller profile', trim($crawler->filter('h1')->text()));
    }

    public function testThePageRendersNoEmailAndNoRole(): void
    {
        $this->signIn('profile-privacy@example.com');

        $crawler = $this->client->request('GET', '/profile');

        $body = $crawler->filter('body')->outerHtml();
        self::assertStringNotContainsString('profile-privacy@example.com', $body);
        self::assertStringNotContainsString('@', $body);
        self::assertStringNotContainsString('ROLE_', $body);
    }

    public function testTheDefaultLandingPageAfterSignInIsStillAccount(): void
    {
        $this->user('profile-default@example.com');
        $crawler = $this->client->request('GET', '/login');
        $this->client->request('POST', '/login', [
            '_username' => 'profile-default@example.com',
            '_password' => self::PASSWORD,
            '_csrf_token' => $crawler->filter('input[name="_csrf_token"]')->attr('value'),
        ]);

        self::assertResponseRedirects('/account');
    }

    // ---------------------------------------------------------------- AC-8

    public function testSavingBothChannelsStoresTheCanonicalFormsAndRedirectsWithAFlash(): void
    {
        $ann = $this->signIn('ann@example.com');

        $this->submit(['phone' => '+46 70 123 45 67', 'show_phone' => '1', 'telegram' => '@BassMax', 'show_telegram' => '1']);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/profile');
        $row = $this->rowOf($ann);
        self::assertNotNull($row);
        self::assertSame('+46701234567', $row['phone']);
        self::assertTrue($row['phone_shown']);
        self::assertSame('BassMax', $row['telegram']);
        self::assertTrue($row['telegram_shown']);
        $followed = $this->client->followRedirect();
        self::assertStringContainsString('Profile saved.', $followed->filter('body')->text());
    }

    public function testASecondSaveUpdatesTheSameRow(): void
    {
        $ann = $this->signIn('ann@example.com');
        $this->submit(['phone' => '+46 70 123 45 67', 'show_phone' => '1', 'telegram' => 'bassmax']);

        $this->submit(['phone' => '+1 202 555 0123', 'telegram' => 'other_one', 'show_telegram' => '1']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->rowCount());
        $row = $this->rowOf($ann);
        self::assertNotNull($row);
        self::assertSame('+12025550123', $row['phone']);
        self::assertFalse($row['phone_shown']);
        self::assertSame('other_one', $row['telegram']);
        self::assertTrue($row['telegram_shown']);
    }

    public function testBlankFieldsStoreNullAndClearWhatWasThere(): void
    {
        $ann = $this->signIn('ann@example.com');
        $this->submit(['phone' => '+46 70 123 45 67', 'show_phone' => '1', 'telegram' => 'bassmax', 'show_telegram' => '1']);

        $this->submit(['phone' => '', 'telegram' => '   ']);

        self::assertResponseStatusCodeSame(303);
        $row = $this->rowOf($ann);
        self::assertNotNull($row);
        self::assertNull($row['phone']);
        self::assertNull($row['telegram']);
        self::assertFalse($row['phone_shown']);
        self::assertFalse($row['telegram_shown']);
    }

    public function testTheStatusLinesDescribeWhatIsStoredNotWhatWasTyped(): void
    {
        $this->signIn('ann@example.com');
        $this->submit(['phone' => '+46 70 123 45 67', 'show_phone' => '1']);

        $page = $this->client->followRedirect();

        $statuses = $page->filter('p.profile-channel-status')->each(static fn (Crawler $n): string => trim($n->text()));
        self::assertSame(['Shown on your published listings', 'Not shown'], $statuses);
    }

    // ---------------------------------------------------------------- AC-9

    /**
     * @return iterable<string, array{array<string, string>, int, string}> fields, the index of the
     *                                                                     `.profile-channel` that must hold the error, the message
     */
    public static function refusals(): iterable
    {
        yield 'invalid phone' => [['phone' => '0701234567', 'telegram' => 'bassmax'], 0, self::PHONE_ERROR];
        yield 'invalid telegram' => [['phone' => '+46 70 123 45 67', 'telegram' => 'bass__max'], 1, self::TELEGRAM_ERROR];
        yield 'phone shown while blank' => [['phone' => '', 'show_phone' => '1', 'telegram' => 'bassmax'], 0, 'Enter a phone number to show it.'];
        yield 'telegram shown while blank' => [['phone' => '+46 70 123 45 67', 'telegram' => '', 'show_telegram' => '1'], 1, 'Enter a Telegram username to show it.'];
        yield 'both invalid: the phone one is reported' => [['phone' => '12', 'telegram' => 'no'], 0, self::PHONE_ERROR];
        yield 'invalid telegram and phone shown blank: the telegram parse comes first' => [['phone' => '', 'show_phone' => '1', 'telegram' => 'no'], 1, self::TELEGRAM_ERROR];
        yield 'trailing newline in the phone' => [['phone' => "+46701234567\n"], 0, self::PHONE_ERROR];
    }

    /**
     * @param array<string, string> $fields
     */
    #[DataProvider('refusals')]
    public function testARefusalIs422WithTheInputIntactTheErrorOnItsFieldAndNothingWritten(array $fields, int $channel, string $message): void
    {
        $ann = $this->signIn('ann@example.com');

        $page = $this->submit($fields);

        self::assertResponseStatusCodeSame(422);
        $channels = $page->filter('div.profile-channel');
        self::assertCount(2, $channels);
        self::assertStringContainsString($message, preg_replace('/\s+/', ' ', $channels->eq($channel)->text()) ?? '');
        self::assertStringNotContainsString($message, $channels->eq(1 - $channel)->text(), 'The error is on the other field too.');
        self::assertSame($fields['phone'] ?? '', $this->valueOf($page, 'phone'));
        self::assertSame($fields['telegram'] ?? '', $this->valueOf($page, 'telegram'));
        self::assertSame(isset($fields['show_phone']), null !== $page->filter('input[name="form[show_phone]"]')->attr('checked'));
        self::assertSame(isset($fields['show_telegram']), null !== $page->filter('input[name="form[show_telegram]"]')->attr('checked'));
        self::assertNull($this->rowOf($ann));
    }

    /** The form's own trim would strip the NUL and launder the value (`trim: false` is the guard); the page can't echo a NUL back, so the input-intact check is skipped. */
    public function testANulAfterAValidHandleIsRefusedNotLaundered(): void
    {
        $ann = $this->signIn('ann@example.com');

        $page = $this->submit(['telegram' => "bassmax\0"]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::TELEGRAM_ERROR, preg_replace('/\s+/', ' ', $page->filter('div.profile-channel')->eq(1)->text()) ?? '');
        self::assertNull($this->rowOf($ann));
    }

    public function testARefusalLeavesAnExistingRowByteIdentical(): void
    {
        $ann = $this->signIn('ann@example.com');
        $this->storeFor($ann, '+46 70 123 45 67', true, 'bassmax', true);
        $before = $this->rowOf($ann);

        $this->submit(['phone' => 'garbage', 'show_phone' => '1', 'telegram' => 'other_one', 'show_telegram' => '1']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->rowOf($ann));
    }

    // ---------------------------------------------------------------- AC-10

    public function testASellerIdInTheBodyChangesNothingAboutWhoseRowIsWritten(): void
    {
        $ann = $this->user('ann@example.com');
        $this->storeFor($ann, '+46 70 123 45 67', true, 'annhandle', true);
        $annBefore = $this->rowOf($ann);
        $bob = $this->signIn('bob@example.com');

        $page = $this->client->request('GET', '/profile');
        $token = (string) $page->filter('input[name="form[_token]"]')->attr('value');
        $this->client->request('POST', '/profile', [
            'seller_id' => $ann->id()->toString(),
            'sellerId' => $ann->id()->toString(),
            'form' => [
                'seller_id' => $ann->id()->toString(),
                'sellerId' => $ann->id()->toString(),
                'phone' => '+12025550123',
                'show_phone' => '1',
                '_token' => $token,
            ],
        ]);

        self::assertResponseStatusCodeSame(303);
        $bobRow = $this->rowOf($bob);
        self::assertNotNull($bobRow);
        self::assertSame('+12025550123', $bobRow['phone']);
        self::assertSame($annBefore, $this->rowOf($ann), 'Ann\'s row changed: the seller id came from the request.');
        self::assertSame(2, $this->rowCount());
    }

    public function testAnAnonymousPostIsRedirectedToLoginAndWritesNothing(): void
    {
        $this->client->request('POST', '/profile', ['form' => ['phone' => '+12025550123', 'show_phone' => '1']]);

        self::assertResponseRedirects('/login');
        self::assertSame(0, $this->rowCount());
    }

    // ---------------------------------------------------------------- AC-11

    public function testTheGetPrefillsWhatWasStoredAndTheTicks(): void
    {
        $ann = $this->signIn('ann@example.com');
        $this->storeFor($ann, '+46 70 123 45 67', true, 'BassMax', false);

        $page = $this->client->request('GET', '/profile');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('+46701234567', $this->valueOf($page, 'phone'));
        self::assertSame('BassMax', $this->valueOf($page, 'telegram'));
        self::assertNotNull($page->filter('input[name="form[show_phone]"]')->attr('checked'));
        self::assertNull($page->filter('input[name="form[show_telegram]"]')->attr('checked'));
    }

    public function testASellerWithNoRowSeesAnEmptyFormAndTheGetCreatesNone(): void
    {
        $bob = $this->signIn('bob@example.com');

        $page = $this->client->request('GET', '/profile');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('', $this->valueOf($page, 'phone'));
        self::assertSame('', $this->valueOf($page, 'telegram'));
        self::assertNull($page->filter('input[name="form[show_phone]"]')->attr('checked'));
        self::assertNull($page->filter('input[name="form[show_telegram]"]')->attr('checked'));
        self::assertNull($this->rowOf($bob));
        self::assertSame(0, $this->rowCount());
    }

    public function testTheGetIssuesOneStatementAgainstTheProfileTableAndNoneAgainstListings(): void
    {
        $ann = $this->signIn('ann@example.com');
        $this->storeFor($ann, '+46 70 123 45 67', true, 'bassmax', true);

        $sql = $this->recorded('GET', '/profile');

        self::assertResponseStatusCodeSame(200);
        self::assertNotSame([], $sql, 'The recorder saw nothing, so the counts prove nothing.');
        self::assertCount(1, array_filter($sql, static fn (string $q): bool => str_contains($q, 'listing_seller_profile')), "Statements:\n".implode("\n", $sql));
        self::assertSame([], array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'listing_listing'))), "Statements:\n".implode("\n", $sql));
    }

    // ---------------------------------------------------------------- AC-12

    public function testAPostWithoutATokenIs422WithTheCsrfErrorAndWritesNothing(): void
    {
        $ann = $this->signIn('ann@example.com');
        $this->client->request('GET', '/profile');

        $page = $this->client->request('POST', '/profile', ['form' => ['phone' => '+46 70 123 45 67', 'show_phone' => '1']]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('CSRF token is invalid', $page->filter('body')->text());
        self::assertNull($this->rowOf($ann));
    }

    public function testAPostWithAWrongTokenIs422WithTheCsrfErrorAndWritesNothing(): void
    {
        $ann = $this->signIn('ann@example.com');

        $page = $this->submit(['phone' => '+46 70 123 45 67', 'show_phone' => '1'], 'not-the-token');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('CSRF token is invalid', $page->filter('body')->text());
        self::assertNull($this->rowOf($ann));
    }

    // ---------------------------------------------------------------- AC-21

    /**
     * What the "silence" tests below read: whether the file grows when something IS logged at error.
     * Without this, an unreadable path would make every silence assertion pass.
     */
    public function testControlAnErrorRecordReachesTheLogFileAndTheSentryTransport(): void
    {
        $offset = $this->logSize();
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(\Psr\Log\LoggerInterface::class, $logger);

        $logger->error('control-marker-7731');

        self::assertStringContainsString('control-marker-7731', $this->logSince($offset));
        self::assertNotSame([], $this->sentryEvents());
    }

    public function testSavingAndEveryKindOfRefusalLogsNothingAndReportsNothing(): void
    {
        $this->signIn('ann@example.com');
        $this->client->request('GET', '/profile');
        $offset = $this->logSize();
        $refused = [
            ['phone' => '0702223344', 'telegram' => 'refusedmarker1'],
            ['phone' => '', 'show_phone' => '1', 'telegram' => 'refusedmarker2'],
            ['phone' => '+46 70 999 88 77', 'telegram' => 'bad__marker3'],
        ];

        foreach ($refused as $fields) {
            $this->submit($fields);
            self::assertResponseStatusCodeSame(422);
        }
        $this->submit(['phone' => '+46 70 555 44 33', 'show_phone' => '1', 'telegram' => 'savedmarker4', 'show_telegram' => '1']);
        self::assertResponseStatusCodeSame(303);
        $this->submit(['phone' => '+46 70 555 44 33'], 'wrong-token');
        self::assertResponseStatusCodeSame(422);

        self::assertSame([], $this->sentryEvents());
        $log = $this->logSince($offset);
        foreach (['0702223344', '702223344', 'refusedmarker', 'bad__marker3', '46709998877', '70 999 88 77', '46705554433', '705554433', 'savedmarker4'] as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
        self::assertSame('', $log, 'Nothing is logged at error on a refusal or a save.');
    }

    // ---------------------------------------------------------------- the first-save race (plan D9)

    /**
     * The loser of two simultaneous first saves: both read "no profile", the other window commits its
     * INSERT, then this one INSERTs and dies on the primary key (SQLSTATE 23505). A second connection
     * cannot be raced deterministically inside DAMA's one transaction, so the "other window" is the
     * repository double's `find()`: it plants the winner's row with raw SQL and answers "no profile",
     * exactly what the loser's read returned. The handler then starts a new profile and the real
     * adapter's `save()` hits the real primary key.
     */
    public function testALostFirstSaveRaceIs409WithTheSubmittedInputAndTheWinnersRowSurvives(): void
    {
        $ann = $this->signIn('ann@example.com');
        $db = $this->db;
        $annId = $ann->id()->toString();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $real = new DoctrineSellerProfileRepository($manager);
        $planted = false;
        $double = new class($real, static function () use ($db, $annId, &$planted): void {
            $db->executeStatement(
                "INSERT INTO listing_seller_profile (seller_id, phone, phone_shown, telegram, telegram_shown) VALUES (?, '+12025550123', true, NULL, false)",
                [$annId],
            );
            $planted = true;
        }) implements SellerProfileRepository {
            public function __construct(private readonly DoctrineSellerProfileRepository $real, private readonly \Closure $otherWindowCommits)
            {
            }

            public function find(SellerId $seller): ?SellerProfile
            {
                ($this->otherWindowCommits)();

                return null;
            }

            public function save(SellerProfile $profile): void
            {
                $this->real->save($profile);
            }
        };
        self::getContainer()->set(ChangeSellerContactsHandler::class, new ChangeSellerContactsHandler($double));
        $page = $this->client->request('GET', '/profile');
        $token = (string) $page->filter('input[name="form[_token]"]')->attr('value');

        $page = $this->client->request('POST', '/profile', ['form' => [
            'phone' => '+46 70 123 45 67',
            'show_phone' => '1',
            'telegram' => 'bassmax',
            '_token' => $token,
        ]]);

        self::assertTrue($planted, 'The double never ran, so no race happened.');
        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString('Your profile was just saved in another window. Check it and save again.', $page->filter('body')->text());
        self::assertSame('+46 70 123 45 67', $this->valueOf($page, 'phone'));
        self::assertSame('bassmax', $this->valueOf($page, 'telegram'));
        self::assertNotNull($page->filter('input[name="form[show_phone]"]')->attr('checked'));
        self::assertSame(
            ['Shown on your published listings', 'Not shown'],
            $page->filter('.profile-channel-status')->each(static fn (Crawler $line): string => trim($line->text())),
            'The status lines describe the winner\'s row the message asks the seller to check.',
        );
        $row = $this->db->fetchAssociative('SELECT * FROM listing_seller_profile WHERE seller_id = ?', [$annId]);
        self::assertIsArray($row);
        self::assertSame('+12025550123', $row['phone'], 'The winner\'s row must be untouched by the loser.');
        self::assertNull($row['telegram']);
        self::assertSame([], $this->sentryEvents(), 'A lost race is a user-visible retry, not an error.');
        self::assertFalse($manager->isOpen(), 'D9\'s premise: the unique violation closed the EntityManager, so the 409 must re-render without it.');
    }

    /**
     * Two tabs: this one read "phone stored, not shown"; another tab then ticked "show" and
     * committed; this one now saves "phone cleared, not shown". A flush would UPDATE only `phone`
     * (`phone_shown` did not change from what this tab read) and leave `phone_shown = true` over a
     * NULL phone — a stored row breaking L-18. Each save writes the whole decision instead.
     */
    public function testAConcurrentSaveFromAnotherTabCannotMergeIntoARowThatBreaksL18(): void
    {
        $ann = $this->user('ann@example.com');
        $this->storeFor($ann, '+46 70 123 45 67', false, '', false);
        $db = $this->db;
        $annId = $ann->id()->toString();
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $manager->clear();
        $real = new DoctrineSellerProfileRepository($manager);
        $ticked = false;
        $double = new class($real, static function () use ($db, $annId, &$ticked): void {
            $db->executeStatement('UPDATE listing_seller_profile SET phone_shown = true WHERE seller_id = ?', [$annId]);
            $ticked = true;
        }) implements SellerProfileRepository {
            public function __construct(private readonly DoctrineSellerProfileRepository $real, private readonly \Closure $otherTabCommits)
            {
            }

            public function find(SellerId $seller): ?SellerProfile
            {
                $profile = $this->real->find($seller);
                ($this->otherTabCommits)();

                return $profile;
            }

            public function save(SellerProfile $profile): void
            {
                $this->real->save($profile);
            }
        };

        (new ChangeSellerContactsHandler($double))(new ChangeSellerContacts($annId, '', false, '', false));

        self::assertTrue($ticked, 'The double never ran, so no race happened.');
        $row = $this->rowOf($ann);
        self::assertIsArray($row);
        self::assertNull($row['phone']);
        self::assertFalse($row['phone_shown'], 'The save must write its whole decision, not a column diff (L-18).');
    }
}
