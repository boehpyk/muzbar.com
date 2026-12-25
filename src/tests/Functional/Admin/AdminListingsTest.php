<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Application\Listing\Command\TakeDownListing;
use App\Application\Listing\Handler\TakeDownListingHandler;
use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * admin-moderation over HTTP for listings: AC-1, AC-3, AC-5…AC-11, AC-14, AC-20. Ada is an admin
 * (granted before sign-in). Rows read through DBAL.
 */
final class AdminListingsTest extends WebTestCase
{
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '018f5b2a-0000-7000-8000-00000000dead';

    private KernelBrowser $client;
    private Connection $db;
    private MovableClock $clock;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clock = MovableClock::install(self::getContainer());
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    // ---------------------------------------------------------------- helpers

    private function signInAsAda(): User
    {
        $ada = $this->registerUserWithKnownCredentials('ada@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'ada@example.com', self::PASSWORD);

        return $ada;
    }

    private function listing(string $state = 'published', string $title = 'Fender Precision V'): string
    {
        $factory = ListingFactory::new()->inCategory(CategoryFactory::createOne())->titled($title);
        $factory = match ($state) {
            'draft' => $factory,
            'published' => $factory->published(),
            'expired' => $factory->published(ListingFactory::defaultPublishedAt()->modify('-40 days')),
            'withdrawn' => $factory->withdrawn(),
            'taken_down' => $factory->takenDown(),
            default => throw new \LogicException($state),
        };

        return $factory->create()->id()->toString();
    }

    /** @return array<string, mixed> */
    private function row(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT status, taken_down_at, title FROM listing_listing WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    private function post(string $id, string $action, ?string $token = null): void
    {
        $this->client->request('POST', '/admin/listings/'.$id.'/'.$action, ['_token' => $token ?? $this->mintCsrfToken($this->client, $action.'-listing-'.$id)]);
    }

    /** @return list<string> */
    private function titlesIn(Crawler $page): array
    {
        return $page->filter('main table tbody tr td:first-child')->each(static fn (Crawler $td): string => $td->text());
    }

    /** @return list<string> */
    private function recorded(string $path): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return array_values(array_filter($sql, static fn (string $s): bool => !str_contains($s, 'identity_user')));
    }

    private function flashes(): string
    {
        return $this->client->followRedirect()->filter('main .flash')->text('');
    }

    private function takeDownHandler(): TakeDownListingHandler
    {
        $handler = self::getContainer()->get(TakeDownListingHandler::class);
        self::assertInstanceOf(TakeDownListingHandler::class, $handler);

        return $handler;
    }

    /** The moderator's load, taken now and served from the identity map at the handler's `get()`. */
    private function loadAsTheModerator(string $id): Listing
    {
        $repository = self::getContainer()->get(ListingRepository::class);
        self::assertInstanceOf(ListingRepository::class, $repository);

        return $repository->get(ListingId::fromString($id));
    }

    // ---------------------------------------------------------------- AC-1

    public function testAnonymousVisitorsAreSentToLoginAndAMemberGetsA403OnEveryRoute(): void
    {
        $id = $this->listing();
        $routes = [['GET', '/admin/listings'], ['GET', '/admin/listings/{id}'], ['POST', '/admin/listings/{id}/take-down'], ['POST', '/admin/listings/{id}/reinstate'], ['POST', '/admin/listings/{id}/delete']];

        foreach ($routes as [$method, $path]) {
            $this->client->request($method, str_replace('{id}', $id, $path));
            self::assertResponseRedirects('http://localhost/login', 302, $method.' '.$path);
        }
        $this->registerUserWithKnownCredentials('bob@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'bob@example.com', self::PASSWORD);
        foreach ($routes as [$method, $path]) {
            $this->client->request($method, str_replace('{id}', $id, $path));
            self::assertResponseStatusCodeSame(403, $method.' '.$path);
        }
        self::assertSame('published', $this->row($id)['status']);
    }

    // ---------------------------------------------------------------- AC-3, AC-5

    public function testTheListShowsEveryStatusNewestFirstFlagsExpiredAndIsOneStatement(): void
    {
        $this->signInAsAda();
        $this->listing('draft', 'A draft');
        $this->listing('published', 'B live');
        $this->listing('expired', 'C expired');
        $this->listing('withdrawn', 'D withdrawn');
        $this->listing('taken_down', 'E taken down');

        $page = $this->client->request('GET', '/admin/listings');

        self::assertSame(['E taken down', 'D withdrawn', 'C expired', 'B live', 'A draft'], $this->titlesIn($page));
        $expired = $page->filter('main table tbody tr')->reduce(static fn (Crawler $tr): bool => $tr->filter('.admin-listing-expired')->count() > 0);
        self::assertSame(['C expired'], $expired->each(static fn (Crawler $tr): string => $tr->filter('td')->first()->text()));
        self::assertStringContainsString('Taken down by a moderator', $page->filter('main table')->text());

        $sql = $this->recorded('/admin/listings?status=published&seller=018f5b2a-0000-7000-8000-000000000001&page=3');
        self::assertCount(1, $sql, implode(' | ', $sql));
        self::assertDoesNotMatchRegularExpression('/\bnow\(\)|CURRENT_TIMESTAMP/i', $sql[0]);
    }

    public function testExpiredFollowsTheClockNotTheDatabase(): void
    {
        $this->signInAsAda();
        $this->listing('published', 'Live today');
        $this->clock->at(ListingFactory::defaultPublishedAt()->modify('+31 days'));

        self::assertCount(1, $this->client->request('GET', '/admin/listings')->filter('.admin-listing-expired'));
    }

    public function testStatusAndSellerFiltersCombine(): void
    {
        $this->signInAsAda();
        $ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
        ListingFactory::new()->inCategory(CategoryFactory::createOne())->soldBy($ann)->titled('Ann live')->published()->create();
        ListingFactory::new()->inCategory(CategoryFactory::createOne())->soldBy($ann)->titled('Ann draft')->create();
        $this->listing('published', 'Other live');

        self::assertSame(['Ann live'], $this->titlesIn($this->client->request('GET', '/admin/listings?status=published&seller='.$ann->id()->toString())));
        self::assertSame(['Ann draft', 'Ann live'], $this->titlesIn($this->client->request('GET', '/admin/listings?seller='.$ann->id()->toString())));
    }

    /** @return iterable<string, array{string}> */
    public static function badFilters(): iterable
    {
        yield 'status array' => ['status[]=draft'];
        yield 'unknown status' => ['status=nope'];
        yield 'bad seller' => ['seller=not-a-uuid'];
        yield 'seller array' => ['seller[]=x'];
        yield 'kind array' => ['kind[]=x'];
        yield 'negative page' => ['page=-1'];
        yield 'word page' => ['page=x'];
        yield 'page array' => ['page[]=1'];
    }

    #[DataProvider('badFilters')]
    public function testABadFilterIsDroppedAndThePageRenders(string $query): void
    {
        $this->signInAsAda();
        $this->listing('published', 'One');
        $this->listing('draft', 'Two');

        self::assertCount(2, $this->titlesIn($this->client->request('GET', '/admin/listings?'.$query)));
        self::assertResponseStatusCodeSame(200);
    }

    public function testTwentyOnAPageAndThePagerCarriesTheFilters(): void
    {
        $this->signInAsAda();
        for ($i = 0; $i < 21; ++$i) {
            $this->listing('published', \sprintf('L%02d', $i));
        }

        $first = $this->client->request('GET', '/admin/listings?status=published');
        self::assertCount(20, $this->titlesIn($first));
        self::assertCount(0, $first->filter('nav a[rel="prev"]'));
        $next = $first->filter('nav a[rel="next"]')->attr('href');
        self::assertSame('/admin/listings?status=published&page=2', $next);
        $second = $this->client->request('GET', (string) $next);
        self::assertCount(1, $this->titlesIn($second));
        self::assertSame('/admin/listings?status=published', $second->filter('nav a[rel="prev"]')->attr('href'));
    }

    // ---------------------------------------------------------------- AC-6, AC-7

    public function testTheSellerIdOnTheDetailPageLinksToTheAccount(): void
    {
        $this->signInAsAda();
        $id = $this->listing();
        $seller = $this->db->fetchOne('SELECT seller_id FROM listing_listing WHERE id = ?', [$id]);
        self::assertIsString($seller);

        $page = $this->client->request('GET', '/admin/listings/'.$id);

        self::assertCount(1, $page->filter('main a[href="/admin/users/'.$seller.'"]'));
    }

    public function testTheDetailPageIsAtMostTwoStatementsAndLinksThePublicPageOnlyWhenLive(): void
    {
        $this->signInAsAda();
        $live = $this->listing('published');
        $expired = $this->listing('expired');

        $sql = $this->recorded('/admin/listings/'.$live);
        self::assertLessThanOrEqual(2, \count($sql), implode(' | ', $sql));
        self::assertCount(1, $this->client->request('GET', '/admin/listings/'.$live)->filter('a[href="/listings/'.$live.'"]'));
        self::assertCount(0, $this->client->request('GET', '/admin/listings/'.$expired)->filter('a[href="/listings/'.$expired.'"]'));

        foreach ([self::UNKNOWN_ID, 'not-a-uuid'] as $id) {
            $this->client->request('GET', '/admin/listings/'.$id);
            self::assertResponseStatusCodeSame(404, $id);
        }
    }

    // ---------------------------------------------------------------- AC-8 … AC-10, AC-20

    public function testTakingDownALiveListingHidesItEverywhereAndStampsTheClocksNow(): void
    {
        $this->signInAsAda();
        $id = $this->listing('published');
        $this->client->request('GET', '/listings/'.$id);
        self::assertResponseIsSuccessful();

        $this->post($id, 'take-down');

        self::assertResponseRedirects('/admin/listings/'.$id, 303);
        self::assertSame('Taken down.', $this->flashes());
        $row = $this->row($id);
        self::assertSame('taken_down', $row['status']);
        self::assertIsString($row['taken_down_at']);
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($row['taken_down_at']));
        foreach (['/listings/'.$id, '/listings/'.$id.'/contact'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
        self::assertStringNotContainsString($id, (string) $this->client->request('GET', '/browse')->html());
    }

    /** @return iterable<string, array{string}> */
    public static function wasPublic(): iterable
    {
        yield 'withdrawn' => ['withdrawn'];
        yield 'expired' => ['expired'];
    }

    #[DataProvider('wasPublic')]
    public function testAWithdrawnOrExpiredListingCanBeTakenDown(string $state): void
    {
        $this->signInAsAda();
        $id = $this->listing($state);

        $this->post($id, 'take-down');

        self::assertSame('taken_down', $this->row($id)['status']);
    }

    public function testADraftIsRefusedWithAFlashAndNothingWritten(): void
    {
        $this->signInAsAda();
        $id = $this->listing('draft');

        $this->post($id, 'take-down');

        self::assertSame('Only a listing that was published can be taken down.', $this->flashes());
        self::assertSame(['status' => 'draft', 'taken_down_at' => null, 'title' => 'Fender Precision V'], $this->row($id));
    }

    public function testASecondTakeDownIsTheSameSuccessAndKeepsTheFirstInstant(): void
    {
        $this->signInAsAda();
        $id = $this->listing('taken_down');
        $before = $this->row($id);

        $this->post($id, 'take-down');

        self::assertSame('Taken down.', $this->flashes());
        self::assertSame($before, $this->row($id));
    }

    public function testReinstateGoesToWithdrawnKeepsTheInstantStaysNonPublicAndNoOpsOtherwise(): void
    {
        $this->signInAsAda();
        $id = $this->listing('taken_down');
        $instant = $this->row($id)['taken_down_at'];

        $this->post($id, 'reinstate');

        self::assertSame('Reinstated. The owner can publish it again.', $this->flashes());
        self::assertSame(['status' => 'withdrawn', 'taken_down_at' => $instant, 'title' => 'Fender Precision V'], $this->row($id));
        $this->client->request('GET', '/listings/'.$id);
        self::assertResponseStatusCodeSame(404);

        $this->post($id, 'reinstate');
        self::assertSame('Reinstated. The owner can publish it again.', $this->flashes());
        self::assertSame('withdrawn', $this->row($id)['status']);
    }

    // ---------------------------------------------------------------- AC-11

    public function testABadTokenIsThe403BeforeAnyLookupAndTokensArePerId(): void
    {
        $this->signInAsAda();
        $id = $this->listing('published');
        $other = $this->listing('published');

        foreach (['take-down', 'reinstate', 'delete'] as $action) {
            foreach ([$id, self::UNKNOWN_ID] as $target) {
                $this->post($target, $action, 'wrong');
                self::assertResponseStatusCodeSame(403, $action.' '.$target);
            }
            $this->client->request('GET', '/admin/listings/'.$id.'/'.$action);
            self::assertResponseStatusCodeSame(405, $action);
        }
        $this->post($id, 'take-down', $this->mintCsrfToken($this->client, 'take-down-listing-'.$other));
        self::assertResponseStatusCodeSame(403);
        $this->post(self::UNKNOWN_ID, 'take-down');
        self::assertResponseStatusCodeSame(404);
        self::assertSame('published', $this->row($id)['status']);
    }

    // ---------------------------------------------------------------- AC-14

    /** (a) A seller's edit committed between the moderator's load and write is not reverted (mutation (j)). */
    public function testASellersEditBetweenTheLoadAndTheClaimSurvives(): void
    {
        $id = $this->listing('published');
        $this->loadAsTheModerator($id);
        $this->db->executeStatement("UPDATE listing_listing SET title = 'Seller edit' WHERE id = ?", [$id]);
        $this->db->executeStatement(
            'INSERT INTO listing_attribute_value (listing_id, attribute_id, value_text) VALUES (?, ?, ?)',
            [$id, '018f5b2a-0000-7000-8000-00000000a0a0', 'SN-1'],
        );

        self::assertTrue(($this->takeDownHandler())(new TakeDownListing($id)));

        self::assertSame('taken_down', $this->row($id)['status']);
        self::assertSame('Seller edit', $this->row($id)['title']);
        self::assertEquals(1, $this->db->fetchOne('SELECT count(*) FROM listing_attribute_value WHERE listing_id = ?', [$id]));
    }

    /** (b) A status changed between the load and the claim → nothing written (mutation (k)). */
    public function testAStatusChangedBetweenTheLoadAndTheClaimWritesNothing(): void
    {
        $id = $this->listing('published');
        $this->loadAsTheModerator($id);
        $this->db->executeStatement("UPDATE listing_listing SET status = 'withdrawn' WHERE id = ?", [$id]);

        self::assertFalse(($this->takeDownHandler())(new TakeDownListing($id)));

        self::assertSame(['status' => 'withdrawn', 'taken_down_at' => null, 'title' => 'Fender Precision V'], $this->row($id));
    }

    // ---------------------------------------------------------------- admin-delete-listing

    public function testDeletingAListingFromItsPageRemovesItFromTheWholeSite(): void
    {
        $this->signInAsAda();
        $id = $this->listing('published', 'Canary bass');
        $enquiry = $this->enquiryAbout($id);
        $this->client->request('GET', '/enquiries/'.$enquiry);
        self::assertResponseIsSuccessful();
        foreach (['/browse', '/browse?q=canary'] as $path) {
            self::assertStringContainsString($id, $this->client->request('GET', $path)->html(), $path);
        }

        $this->client->request('GET', '/admin/listings/'.$id);
        $this->client->submitForm('Delete listing', ['confirmation' => 'Canary bass']);

        self::assertResponseRedirects('/admin/listings', 303);
        self::assertEmailCount(0);
        $this->assertTheTitleWasNotLogged();
        self::assertSame('Listing deleted.', $this->flashes());
        foreach (['/listings/'.$id, '/listings/'.$id.'/contact', '/enquiries/'.$enquiry, '/admin/listings/'.$id] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
        }
        foreach (['/browse', '/browse?q=canary'] as $path) {
            self::assertStringNotContainsString($id, $this->client->request('GET', $path)->html(), $path);
            self::assertResponseIsSuccessful($path);
        }

        $this->delete($id, 'Canary bass'); // the second click
        self::assertResponseStatusCodeSame(404);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function wrongConfirmations(): iterable
    {
        yield 'wrong' => [['confirmation' => 'Canary']];
        yield 'missing' => [[]];
        yield 'array' => [['confirmation' => ['Canary bass']]];
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('wrongConfirmations')]
    public function testAWrongConfirmationIsA422ThatSaysSoAndLogsNothingOfTheTitle(array $fields): void
    {
        $this->signInAsAda();
        $id = $this->listing('withdrawn', 'Canary bass');

        $page = $this->client->request('POST', '/admin/listings/'.$id.'/delete', $fields + ['_token' => $this->mintCsrfToken($this->client, 'delete-listing-'.$id)]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame("Type the listing's title to confirm.", $page->filter('#delete-error')->text());
        self::assertSame('delete-error', $page->filter('#delete-confirmation')->attr('aria-describedby'));
        self::assertSame('withdrawn', $this->row($id)['status']);
        $this->assertTheTitleWasNotLogged();
    }

    /** Every `app` record, and every other one that can leave the box (warning and above). */
    private function assertTheTitleWasNotLogged(): void
    {
        // Registered by config/packages/test/ only; PHPStan's container is the dev one.
        // @phpstan-ignore symfonyContainer.serviceNotFound
        $handler = self::getContainer()->get(TestHandler::class);
        self::assertInstanceOf(TestHandler::class, $handler);
        foreach ($handler->getRecords() as $record) {
            if ('app' === $record->channel || $record->level->value >= Level::Warning->value) {
                self::assertStringNotContainsString('Canary', $record->message.print_r($record->context, true));
            }
        }
    }

    public function testThePageWarnsAboutEnquiriesAndReports(): void
    {
        $this->signInAsAda();
        $id = $this->listing();
        $line = fn (): string => $this->client->request('GET', '/admin/listings/'.$id)->filter('.admin-listing-enquiries')->text('');

        self::assertSame('', $line());
        $this->enquiryAbout($id);
        self::assertSame('1 enquiry from buyers will be deleted too.', $line());
        $this->enquiryAbout($id);
        $this->enquiryAbout($id, reported: true);
        self::assertSame('3 enquiries from buyers will be deleted too, including 1 reported as spam. The report will be lost.', $line());
        $this->enquiryAbout($id, reported: true);
        self::assertSame('4 enquiries from buyers will be deleted too, including 2 reported as spam. The reports will be lost.', $line());

        $listingReads = array_filter($this->recorded('/admin/listings/'.$id), static fn (string $sql): bool => str_contains($sql, 'listing_'));
        self::assertCount(1, $listingReads);
    }

    /** AC-8 over HTTP: the seller's request loads the listing, an admin deletes it, then the write arrives. */
    #[DataProvider('sellerActions')]
    public function testASellersLateSaveOfADeletedListingIsA404(string $action): void
    {
        $ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'ann@example.com', self::PASSWORD);
        $listing = ListingFactory::new()->inCategory(CategoryFactory::createOne())->soldBy($ann)->published()->create();
        $id = $listing->id()->toString();
        $token = $this->mintCsrfToken($this->client, $action.'-listing-'.$id);
        $manager = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $manager);
        $manager->clear(); // or the handler would be served the fixture's object and load nothing
        $meanwhile = new class($this->db) {
            public int $deleted = 0;

            public function __construct(private readonly Connection $db)
            {
            }

            public function postLoad(PostLoadEventArgs $event): void
            {
                if ($event->getObject() instanceof Listing) {
                    $this->deleted += (int) $this->db->executeStatement('DELETE FROM listing_listing');
                }
            }
        };
        $manager->getEventManager()->addEventListener('postLoad', $meanwhile);

        $this->client->request('POST', '/sell/drafts/'.$id.'/'.$action, ['_token' => $token]);

        self::assertSame(1, $meanwhile->deleted, 'The handler never loaded the listing, so this proves nothing.');
        self::assertResponseStatusCodeSame(404);
    }

    /** @return iterable<string, array{string}> */
    public static function sellerActions(): iterable
    {
        yield 'withdraw' => ['withdraw'];
        yield 'renew' => ['renew'];
    }

    private function delete(string $id, string $title): void
    {
        $this->client->request('POST', '/admin/listings/'.$id.'/delete', ['_token' => $this->mintCsrfToken($this->client, 'delete-listing-'.$id), 'confirmation' => $title]);
    }

    private function enquiryAbout(string $listing, bool $reported = false): string
    {
        $id = Uuid::v7()->toRfc4122();
        // Ada is the seller of the enquiry row, so `/enquiries/{id}` is hers to see until it is deleted.
        $this->db->executeStatement(
            "INSERT INTO listing_enquiry (id, listing_id, seller_id, buyer_id, sent_at, reported_at)
             SELECT ?, ?, u.id, ?, '2026-12-01 10:00:00+00', ? FROM identity_user u WHERE u.email = 'ada@example.com'",
            [$id, $listing, Uuid::v7()->toRfc4122(), $reported ? '2026-12-02 10:00:00+00' : null],
        );

        return $id;
    }
}
