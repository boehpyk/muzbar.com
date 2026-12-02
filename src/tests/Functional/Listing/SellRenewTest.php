<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Application\Catalog\Command\ArchiveAttributeOption;
use App\Application\Catalog\Command\DefineAttribute;
use App\Application\Catalog\Handler\ArchiveAttributeOptionHandler;
use App\Application\Catalog\Handler\DefineAttributeHandler;
use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Entity\Listing;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheValuesTree;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Uid\Uuid;

/**
 * listing-expiry AC-18 … AC-20 over HTTP against the real database (DAMA): "Your listings" with its
 * expiry labels and Renew button, the renew action, and its refusals. Ann is the seller, Bob the
 * other user. The listings are published at `t` = `ListingFactory::defaultPublishedAt()` (an hour ago,
 * so live with ~30 days left under the real clock) or earlier, and the `MovableClock` stands at the
 * real now unless a test moves it. One `KernelBrowser` per test with `disableReboot()`, so recorded
 * Sentry events survive the request.
 */
final class SellRenewTest extends WebTestCase
{
    use BuildsTheValuesTree;
    use ClearsRateLimiters;
    use ReadsListingPages;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string NOT_PUBLISHED = 'Only a published listing can be renewed.';
    private const string NEEDS_UPDATING = 'This listing needs updating before it can be renewed. Edit it, save, then renew.';
    private const int DAY = 86400;

    private KernelBrowser $client;
    private MovableClock $clock;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clock = MovableClock::install(self::getContainer());
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->buildTheValuesTree();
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
     * @return array<string, string> "complete D": condition = Used, brand = Fender
     */
    private function completeDetails(): array
    {
        return [
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
        ];
    }

    private function t(): \DateTimeImmutable
    {
        return ListingFactory::defaultPublishedAt();
    }

    private function publishedOf(User $seller, string $title = 'Fender Precision V', ?\DateTimeImmutable $at = null): Listing
    {
        return ListingFactory::new()->soldBy($seller)->inCategory($this->electric)->titled($title)->withValues($this->completeDetails())->published($at)->create();
    }

    private function draftOf(User $seller, string $title = 'Fender Precision V'): Listing
    {
        return ListingFactory::new()->soldBy($seller)->inCategory($this->electric)->titled($title)->create();
    }

    private function withdrawnOf(User $seller, string $title = 'Fender Precision V'): Listing
    {
        return ListingFactory::new()->soldBy($seller)->inCategory($this->electric)->titled($title)->withValues($this->completeDetails())->withdrawn()->create();
    }

    private function renewPath(Listing|string $listing): string
    {
        return '/sell/drafts/'.($listing instanceof Listing ? $listing->id()->toString() : $listing).'/renew';
    }

    private function tokenFor(Listing|string $listing): string
    {
        $id = $listing instanceof Listing ? $listing->id()->toString() : $listing;
        $this->client->request('GET', '/sell/drafts');

        return $this->mintToken($this->client, 'renew-listing-'.$id);
    }

    private function epoch(Listing $listing, string $column): ?int
    {
        $value = $this->db->fetchOne(\sprintf('SELECT extract(epoch FROM %s)::bigint FROM listing_listing WHERE id = ?', $column), [$listing->id()->toString()]);

        return \is_int($value) || \is_string($value) ? (int) $value : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM listing_listing ORDER BY id');
    }

    private function assertNothingReportedToSentry(): void
    {
        self::assertSame([], $this->sentryEvents(), 'A user error must not be logged at error (AC-20).');
    }

    // ---------------------------------------------------------------- AC-18

    /**
     * @return array<string, array{status: string, expiry: string, renew: bool, view: bool}> by title
     */
    private function rowsOfThePage(Crawler $page): array
    {
        $out = [];
        foreach ($page->filter('li.draft') as $node) {
            $li = new Crawler($node);
            $out[trim($li->filter('.draft-title')->text())] = [
                'status' => trim($li->filter('.draft-status')->text()),
                'expiry' => $li->filter('.draft-expiry')->count() > 0 ? trim($li->filter('.draft-expiry')->text()) : '',
                'renew' => $li->filter('form.draft-renew')->count() > 0,
                'view' => $li->filter('a.draft-view')->count() > 0,
            ];
        }

        return $out;
    }

    public function testYourListingsLabelsEachStatusAndOffersRenewOnlyOnPublishedOnesAndViewOnlyOnLiveOnes(): void
    {
        $ann = $this->signIn('ann@example.com');
        $this->draftOf($ann, 'Draft one');
        $this->publishedOf($ann, 'Live one');
        $this->publishedOf($ann, 'Expired one', $this->t()->modify('-31 days'));
        $this->withdrawnOf($ann, 'Withdrawn one');

        $page = $this->client->request('GET', '/sell/drafts');

        self::assertResponseStatusCodeSame(200);
        $expected = [
            'Draft one' => ['status' => 'Draft', 'expiry' => '', 'renew' => false, 'view' => false],
            'Live one' => ['status' => 'Published', 'expiry' => 'Expires on '.$this->t()->modify('+30 days')->format('j F Y'), 'renew' => true, 'view' => true],
            'Expired one' => ['status' => 'Expired', 'expiry' => 'Expired on '.$this->t()->modify('-1 day')->format('j F Y'), 'renew' => true, 'view' => false],
            'Withdrawn one' => ['status' => 'Withdrawn', 'expiry' => '', 'renew' => false, 'view' => false],
        ];
        $actual = $this->rowsOfThePage($page);
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
    }

    public function testTheLiveAndTheExpiredListingSwitchAtTheExpirySecond(): void
    {
        $ann = $this->signIn('ann@example.com');
        $listing = $this->publishedOf($ann, 'Boundary');
        $expiresAt = $listing->expiresAt();
        self::assertNotNull($expiresAt);

        $this->clock->at($expiresAt);
        $atExpiry = $this->rowsOfThePage($this->client->request('GET', '/sell/drafts'));
        $this->clock->at($expiresAt->modify('+1 second'));
        $after = $this->rowsOfThePage($this->client->request('GET', '/sell/drafts'));

        self::assertSame('Published', $atExpiry['Boundary']['status']);
        self::assertTrue($atExpiry['Boundary']['view']);
        self::assertSame('Expired', $after['Boundary']['status']);
        self::assertFalse($after['Boundary']['view']);
        self::assertTrue($after['Boundary']['renew']);
    }

    /** A published row the backfill missed is hidden by `findPublished()`, so "Your listings" must not call it live. */
    public function testAPublishedRowWithNoExpiryReadsExpiredLikeThePublicPageHidesIt(): void
    {
        $ann = $this->signIn('ann@example.com');
        $listing = $this->publishedOf($ann, 'No expiry');
        $this->db->executeStatement('UPDATE listing_listing SET expires_at = NULL WHERE id = :id', ['id' => $listing->id()->toString()]);

        $rows = $this->rowsOfThePage($this->client->request('GET', '/sell/drafts'));
        $this->client->request('GET', '/listings/'.$listing->id()->toString());

        self::assertResponseStatusCodeSame(404);
        self::assertSame('Expired', $rows['No expiry']['status']);
        self::assertFalse($rows['No expiry']['view']);
        self::assertTrue($rows['No expiry']['renew']);
    }

    public function testEachRenewButtonIsAPostFormToItsOwnRouteWithItsOwnToken(): void
    {
        $ann = $this->signIn('ann@example.com');
        $live = $this->publishedOf($ann, 'Live one');
        $expired = $this->publishedOf($ann, 'Expired one', $this->t()->modify('-31 days'));

        $page = $this->client->request('GET', '/sell/drafts');

        $tokens = [];
        foreach ([$live, $expired] as $listing) {
            $form = $page->filter(\sprintf('form.draft-renew[action="%s"]', $this->renewPath($listing)));
            self::assertCount(1, $form);
            self::assertSame('post', strtolower((string) $form->attr('method')));
            self::assertSame('Renew', trim($form->filter('button')->text()));
            $tokens[$listing->id()->toString()] = (string) $form->filter('input[name="_token"]')->attr('value');
        }
        // A token is only good for its own id (`renew-listing-<id>`): crossed over, it is a 403.
        $this->client->request('POST', $this->renewPath($expired), ['_token' => $tokens[$live->id()->toString()]]);
        self::assertResponseStatusCodeSame(403);
        $this->client->request('POST', $this->renewPath($expired), ['_token' => $tokens[$expired->id()->toString()]]);
        self::assertResponseStatusCodeSame(303);
    }

    public function testThePageStillIssuesOneQueryOnListingsAndOneOnCategoriesWhateverTheMix(): void
    {
        $ann = $this->signIn('ann@example.com');
        $this->draftOf($ann);
        $this->publishedOf($ann, 'Live one');
        $this->publishedOf($ann, 'Expired one', $this->t()->modify('-31 days'));
        $this->withdrawnOf($ann);
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', '/sell/drafts');
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertResponseStatusCodeSame(200);
        self::assertCount(4, $this->client->getCrawler()->filter('li.draft'));
        self::assertCount(1, array_filter($sql, static fn (string $q): bool => str_contains($q, 'listing_listing')), "Queries:\n".implode("\n", $sql));
        self::assertCount(1, array_filter($sql, static fn (string $q): bool => str_contains($q, 'catalog_category')), "Queries:\n".implode("\n", $sql));
    }

    // ---------------------------------------------------------------- AC-19

    public function testRenewingAnExpiredListingExtendsFromNowKeepsPublishedAtAndPutsItBackInSearch(): void
    {
        $ann = $this->signIn('ann@example.com');
        $listing = $this->publishedOf($ann);
        $now = $this->t()->modify('+40 days');
        $this->clock->at($now);
        $this->client->request('GET', '/listings/'.$listing->id()->toString());
        self::assertResponseStatusCodeSame(404, 'The listing is not expired yet.');
        $token = $this->tokenFor($listing);

        $this->client->request('POST', $this->renewPath($listing), ['_token' => $token]);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/sell/drafts');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Renewed. It is public until '.$now->modify('+30 days')->format('j F Y').'.');
        self::assertSame($now->getTimestamp() + 30 * self::DAY, $this->epoch($listing, 'expires_at'));
        self::assertSame($this->t()->getTimestamp(), $this->epoch($listing, 'published_at'));
        $this->client->request('GET', '/listings/'.$listing->id()->toString());
        self::assertResponseStatusCodeSame(200);
        $this->client->request('GET', '/browse');
        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('/listings/'.$listing->id()->toString(), (string) $this->client->getResponse()->getContent());
        $this->assertNothingReportedToSentry();
    }

    public function testRenewingEarlyExtendsFromNowNotFromTheCurrentExpiry(): void
    {
        $ann = $this->signIn('ann@example.com');
        $listing = $this->publishedOf($ann);
        $now = $this->t()->modify('+5 days');
        $this->clock->at($now);

        $this->client->request('POST', $this->renewPath($listing), ['_token' => $this->tokenFor($listing)]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame($now->getTimestamp() + 30 * self::DAY, $this->epoch($listing, 'expires_at'));
    }

    public function testADoubleSubmitIsTheSameSuccessAtMostASecondLater(): void
    {
        $ann = $this->signIn('ann@example.com');
        $listing = $this->publishedOf($ann);
        $now = $this->t()->modify('+40 days');
        $this->clock->at($now);
        $token = $this->tokenFor($listing);

        $this->client->request('POST', $this->renewPath($listing), ['_token' => $token]);
        self::assertResponseRedirects('/sell/drafts');
        $first = $this->epoch($listing, 'expires_at');
        $this->clock->at($now->modify('+1 second'));
        $this->client->request('POST', $this->renewPath($listing), ['_token' => $token]);

        self::assertResponseRedirects('/sell/drafts');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-success', 'Renewed.');
        self::assertSame($first + 1, $this->epoch($listing, 'expires_at'));
        $this->assertNothingReportedToSentry();
    }

    // ---------------------------------------------------------------- AC-20

    public function testABadOrMissingTokenIs403ForEveryIdOwnedOrNotAndChangesNothing(): void
    {
        $ann = $this->signIn('ann@example.com');
        $bob = $this->user('bob@example.com');
        $mine = $this->publishedOf($ann);
        $theirs = $this->publishedOf($bob);
        $before = $this->rows();

        foreach ([
            'my listing' => $mine->id()->toString(),
            'someone else\'s' => $theirs->id()->toString(),
            'an unknown id' => Uuid::v7()->toRfc4122(),
            'a malformed id' => 'not-a-uuid',
        ] as $label => $id) {
            foreach (['a wrong token' => ['_token' => 'not-the-token'], 'no token' => []] as $how => $parameters) {
                $this->client->request('POST', $this->renewPath($id), $parameters);

                self::assertResponseStatusCodeSame(403, $label.' with '.$how);
            }
        }

        self::assertSame($before, $this->rows());
        $this->assertNothingReportedToSentry();
    }

    public function testATokenMintedForAnotherListingIsRefused(): void
    {
        $ann = $this->signIn('ann@example.com');
        $first = $this->publishedOf($ann, 'First');
        $second = $this->publishedOf($ann, 'Second');
        $before = $this->rows();

        $this->client->request('POST', $this->renewPath($second), ['_token' => $this->tokenFor($first)]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame($before, $this->rows());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function everyStatus(): iterable
    {
        yield 'draft' => ['draft'];
        yield 'live' => ['live'];
        yield 'expired' => ['expired'];
        yield 'withdrawn' => ['withdrawn'];
    }

    #[DataProvider('everyStatus')]
    public function testBobsValidTokenForAnnsListingAnUnknownIdAndAMalformedIdAreOneIdentical404(string $status): void
    {
        $ann = $this->user('ann@example.com');
        $listing = match ($status) {
            'draft' => $this->draftOf($ann),
            'live' => $this->publishedOf($ann),
            'expired' => $this->publishedOf($ann, 'Expired', $this->t()->modify('-31 days')),
            default => $this->withdrawnOf($ann),
        };
        $this->signIn('bob@example.com');
        $unknown = Uuid::v7()->toRfc4122();
        $tokens = [
            $listing->id()->toString() => $this->tokenFor($listing),
            $unknown => $this->tokenFor($unknown),
            'not-a-uuid' => $this->tokenFor('not-a-uuid'),
        ];
        $before = $this->rows();
        $ids = [$listing->id()->toString(), $unknown, 'not-a-uuid', ...array_values($tokens)];

        $bodies = [];
        foreach ($tokens as $id => $token) {
            $this->client->request('POST', $this->renewPath((string) $id), ['_token' => $token]);
            self::assertResponseStatusCodeSame(404, $id);
            $bodies[] = $this->normalised((string) $this->client->getResponse()->getContent(), $ids);
        }

        self::assertCount(1, array_unique($bodies), 'The 404 bodies differ, so one of them leaks that the listing exists.');
        self::assertSame($before, $this->rows(), 'Bob changed Ann\'s listing.');
        $this->assertNothingReportedToSentry();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notPublished(): iterable
    {
        yield 'draft' => ['draft'];
        yield 'withdrawn' => ['withdrawn'];
    }

    #[DataProvider('notPublished')]
    public function testRenewingADraftOrAWithdrawnListingIsAnErrorFlashAndNothingIsWritten(string $status): void
    {
        $ann = $this->signIn('ann@example.com');
        $listing = 'draft' === $status ? $this->draftOf($ann) : $this->withdrawnOf($ann);
        $token = $this->tokenFor($listing);
        $before = $this->rows();

        $this->client->request('POST', $this->renewPath($listing), ['_token' => $token]);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/sell/drafts');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', self::NOT_PUBLISHED);
        self::assertSame($before, $this->rows());
        $this->assertNothingReportedToSentry();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function theGateRefusals(): iterable
    {
        yield 'a required attribute without a value' => ['incomplete'];
        yield 'a stored option that was archived' => ['stale'];
        yield 'a category that does not exist' => ['unknown-category'];
        yield 'a category that became a branch' => ['branch'];
    }

    #[DataProvider('theGateRefusals')]
    public function testARenewTheGateRefusesIsAnErrorFlashPointingAtTheEditPageAndNothingIsWritten(string $case): void
    {
        $ann = $this->signIn('ann@example.com');
        $listing = match ($case) {
            'incomplete', 'stale' => $this->publishedOf($ann, 'Gated', $this->t()->modify('-31 days')),
            'unknown-category' => ListingFactory::new()->soldBy($ann)->published($this->t()->modify('-31 days'))->create(),
            default => ListingFactory::new()->soldBy($ann)->inCategory($this->bass)->withValues([$this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used')])->published($this->t()->modify('-31 days'))->create(),
        };
        match ($case) {
            'incomplete' => $this->service(DefineAttributeHandler::class)(new DefineAttribute($this->instruments->id()->toString(), 'text', 'Colour', 'colour', true)),
            'stale' => $this->service(ArchiveAttributeOptionHandler::class)(new ArchiveAttributeOption($this->brand->id()->toString(), $this->optionIdOf($this->brand, 'Fender'))),
            'branch' => CategoryFactory::new()->childOf($this->bass)->create(),
            default => null,
        };
        $token = $this->tokenFor($listing);
        $before = $this->rows();

        $this->client->request('POST', $this->renewPath($listing), ['_token' => $token]);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/sell/drafts');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash-error', self::NEEDS_UPDATING);
        self::assertSame($before, $this->rows());
        $this->assertNothingReportedToSentry();
    }

    public function testAGetOnTheRenewUrlIs405AndChangesNothing(): void
    {
        $ann = $this->signIn('ann@example.com');
        $listing = $this->publishedOf($ann);
        $before = $this->rows();

        $this->client->request('GET', $this->renewPath($listing));

        self::assertResponseStatusCodeSame(405);
        self::assertSame($before, $this->rows());
    }

    public function testAnAnonymousPostGoesToTheFirewallEntryPointAndChangesNothing(): void
    {
        $ann = $this->user('ann@example.com');
        $listing = $this->publishedOf($ann);
        $before = $this->rows();

        $this->client->request('POST', $this->renewPath($listing), ['_token' => 'whatever']);

        self::assertResponseStatusCodeSame(302);
        self::assertSame('/login', parse_url((string) $this->client->getResponse()->headers->get('Location'), \PHP_URL_PATH));
        self::assertSame($before, $this->rows());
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
}
