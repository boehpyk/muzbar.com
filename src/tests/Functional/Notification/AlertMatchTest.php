<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Application\Notification\Command\MatchSearchAlerts;
use App\Application\Notification\Handler\MatchSearchAlertsHandler;
use App\Domain\Catalog\Entity\Attribute;
use App\Domain\Catalog\Entity\Category;
use App\Domain\Catalog\ValueObject\CategoryName;
use App\Domain\Catalog\ValueObject\CategorySlug;
use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Port\UserRepository;
use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Port\Subscribers;
use App\Domain\Notification\ValueObject\MatchedListing;
use App\Infrastructure\Identity\Integration\SubscribersForNotification;
use App\Infrastructure\Notification\Http\UnsubscribeLinks;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheAlertFixture;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * search-alert-match AC-7 … AC-13 and AC-16, end to end: the real `/sell`, edit, withdraw and renew
 * pages, the real Catalog handlers, the real match handler and mail adapter. Under `APP_ENV=test`
 * `MatchSearchAlerts` and `SendEmailMessage` are routed `sync`, so a publish POST runs the match and
 * "sends" the mail inline, after the publish's commit.
 *
 * Ann and Bob are the fixture's members; **Bob sells**, so every alert that should fire is somebody
 * else's. A listing "L" is Bob's Basses listing "Jazz Bass", Fender, 5 strings, EUR 500.00.
 */
final class AlertMatchTest extends WebTestCase
{
    use BuildsTheAlertFixture;
    use ClearsRateLimiters;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;

    private const string SUBJECT = 'New on muzbar';

    private Category $acoustics;

    /** @var list<Email> every alert mail seen so far — the mailer's own log is reset by each later request */
    private array $harvested = [];

    protected function setUp(): void
    {
        $this->buildTheAlertFixture();
        $this->acoustics = CategoryFactory::new(['name' => CategoryName::fromString('Acoustics'), 'slug' => CategorySlug::fromString('acoustics')])->childOf($this->guitars)->create();
    }

    protected function tearDown(): void
    {
        $this->clearRateLimiterPool();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function member(): User
    {
        return UserFactory::new()->verified()->create();
    }

    /**
     * @return array<string, string> Fender, 5 strings
     */
    private function lDetails(): array
    {
        return [$this->brand->id()->toString() => $this->option($this->brand, 'Fender'), $this->strings->id()->toString() => '5'];
    }

    /**
     * @param array<string, string> $details
     *
     * @return array<string, string|array<string, string>>
     */
    private function fields(string $title, Category $category, array $details, string $price = '500.00', string $currency = 'EUR'): array
    {
        $fields = ['title' => $title, 'description' => 'Mint condition', 'price' => $price, 'currency' => $currency, 'category' => $category->id()->toString()];
        if ([] !== $details) {
            $fields['attributes'] = $details;
        }

        return $fields;
    }

    /**
     * `POST /sell` as `$seller` with `$action` (`save` | `publish`); returns the new listing's id.
     *
     * @param array<string, string> $details
     */
    private function sell(User $seller, string $title, string $action, ?Category $category = null, array $details = [], string $price = '500.00', string $latitude = '', string $longitude = ''): string
    {
        $category ??= $this->basses;
        $this->signInAs($seller);
        $token = $this->client->request('GET', '/sell')->filter('input[name="listing_form[_token]"]')->attr('value');
        self::assertNotNull($token);
        $this->client->request('POST', '/sell', [
            'listing_form' => $this->fields($title, $category, $details, $price) + ['latitude' => $latitude, 'longitude' => $longitude, 'details_for' => $category->id()->toString(), '_token' => $token],
            'action' => $action,
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->alertMails();

        return $this->listingIdTitled($title);
    }

    /**
     * Posts the edit form of `$listing` as `$seller`, with the same fields the page would carry.
     *
     * @param array<string, string> $details
     */
    private function edit(User $seller, string $listing, string $title, string $action, array $details, string $price = '500.00'): void
    {
        $this->signInAs($seller);
        $path = '/sell/drafts/'.$listing.'/edit';
        $token = $this->client->request('GET', $path)->filter('input[name="listing_form[_token]"]')->attr('value');
        self::assertNotNull($token);
        $this->client->request('POST', $path, [
            'listing_form' => $this->fields($title, $this->basses, $details, $price) + ['_token' => $token],
            'action' => $action,
        ]);
        self::assertResponseStatusCodeSame(303);
        $this->alertMails();
    }

    private function withdraw(User $seller, string $listing): void
    {
        $this->signInAs($seller);
        $this->client->request('GET', '/sell/drafts/'.$listing.'/edit');
        $this->client->request('POST', '/sell/drafts/'.$listing.'/withdraw', ['_token' => $this->mintToken($this->client, 'withdraw-listing-'.$listing)]);
        self::assertResponseStatusCodeSame(303);
        $this->alertMails();
    }

    private function renew(User $seller, string $listing): void
    {
        $this->signInAs($seller);
        $this->client->request('GET', '/sell/drafts');
        $this->client->request('POST', '/sell/drafts/'.$listing.'/renew', ['_token' => $this->mintToken($this->client, 'renew-listing-'.$listing)]);
        self::assertResponseStatusCodeSame(303);
        $this->alertMails();
    }

    private function listingIdTitled(string $title): string
    {
        $id = $this->db->fetchOne('SELECT id FROM listing_listing WHERE title = ? ORDER BY id DESC LIMIT 1', [$title]);
        self::assertIsString($id, 'No listing titled '.$title);

        return $id;
    }

    /**
     * The mailer's message log is reset by every request, so each helper harvests right after the
     * request that may have sent. Identity, not equality: the same object is never counted twice.
     *
     * @return list<Email> every alert mail sent so far
     */
    private function alertMails(): array
    {
        foreach (self::getMailerMessages() as $message) {
            if ($message instanceof Email && str_starts_with((string) $message->getSubject(), self::SUBJECT) && !\in_array($message, $this->harvested, true)) {
                $this->harvested[] = $message;
            }
        }

        return $this->harvested;
    }

    private function mailsTo(User $user): int
    {
        return \count(array_filter($this->alertMails(), static fn (Email $m): bool => $m->getTo()[0]->getAddress() === $user->email()->toString()));
    }

    private function notices(): int
    {
        $count = $this->db->fetchOne('SELECT count(*) FROM notification_alert_notice');
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @return array<string, mixed>
     */
    private function basses(): array
    {
        return ['category' => $this->basses->id()->toString()];
    }

    private function runMatch(string $listing, User $seller): void
    {
        $this->handler(MatchSearchAlertsHandler::class)(new MatchSearchAlerts($listing, $seller->id()->toString()));
        $this->alertMails();
    }

    // ---------------------------------------------------------------- AC-7: what fires

    public function testSaveAndPublishOnSellMailsTheMatchingSubscriberOnce(): void
    {
        $this->holdAlert($this->ann, $this->basses());

        $this->sell($this->bob, 'Jazz Bass', 'publish');

        self::assertSame(1, $this->mailsTo($this->ann));
        self::assertCount(1, $this->alertMails());
    }

    public function testSaveAndPublishOnTheEditPageMailsOnceAndSavingADraftMailsNothing(): void
    {
        $this->holdAlert($this->ann, $this->basses());
        $draft = $this->sell($this->bob, 'Jazz Bass', 'save');
        self::assertSame(0, $this->mailsTo($this->ann), 'A saved draft is not public.');

        $this->edit($this->bob, $draft, 'Jazz Bass', 'save', $this->lDetails());
        self::assertSame(0, $this->mailsTo($this->ann), 'Revising a draft is not a publish.');

        $this->edit($this->bob, $draft, 'Jazz Bass', 'publish', $this->lDetails());

        self::assertSame(1, $this->mailsTo($this->ann));
    }

    public function testRevisingAPublishedListingARenewAndANoOpPublishMailNothing(): void
    {
        $this->holdAlert($this->ann, $this->basses());
        $listing = $this->sell($this->bob, 'Jazz Bass', 'publish');
        self::assertSame(1, $this->mailsTo($this->ann));
        $carol = $this->member();
        $this->holdAlert($carol, ['category' => $this->basses->id()->toString(), 'price' => ['currency' => 'EUR', 'min' => '900']]);

        $this->edit($this->bob, $listing, 'Jazz Bass, price down', 'save', $this->lDetails(), '950.00');
        $this->renew($this->bob, $listing);
        $this->edit($this->bob, $listing, 'Jazz Bass, price down', 'publish', $this->lDetails(), '950.00');

        self::assertSame(1, $this->mailsTo($this->ann), 'No second mail for Ann.');
        self::assertSame(0, $this->mailsTo($carol), 'A price edit, a renew and a no-op publish create no event, so Carol (price ≥ 900) is never told.');
    }

    // ---------------------------------------------------------------- AC-8: what matches, and parity with /browse

    /**
     * @return iterable<string, array{string, bool}> a case name (resolved by `queryFor()`) and whether L matches it
     */
    public static function criteriaCases(): iterable
    {
        yield 'the listing\'s category' => ['basses', true];
        yield 'an ancestor category' => ['guitars', true];
        yield 'a sibling category' => ['acoustics', false];
        yield 'an unrelated root' => ['keys', false];
        yield 'text that is in the title' => ['text-hit', true];
        yield 'text that is not' => ['text-miss', false];
        yield 'a choice facet it has' => ['brand-fender', true];
        yield 'a choice facet it does not have' => ['brand-squier', false];
        yield 'a range it is inside' => ['strings-in', true];
        yield 'a range it is outside' => ['strings-out', false];
        yield 'a price inside, in its currency' => ['price-in', true];
        yield 'a price outside, in its currency' => ['price-out', false];
        yield 'a price inside the number but in another currency' => ['price-usd', false];
    }

    /**
     * @return array<string, mixed>
     */
    private function queryFor(string $case): array
    {
        $basses = $this->basses->id()->toString();

        return match ($case) {
            'basses' => ['category' => $basses],
            'guitars' => ['category' => $this->guitars->id()->toString()],
            'acoustics' => ['category' => $this->acoustics->id()->toString()],
            'keys' => ['category' => $this->keys->id()->toString()],
            'text-hit' => ['q' => 'jazz'],
            'text-miss' => ['q' => 'harpsichord'],
            'brand-fender' => ['category' => $basses, 'f' => [$this->brand->id()->toString() => [$this->option($this->brand, 'Fender')]]],
            'brand-squier' => ['category' => $basses, 'f' => [$this->brand->id()->toString() => [$this->option($this->brand, 'Squier')]]],
            'strings-in' => ['category' => $basses, 'r' => [$this->strings->id()->toString() => ['min' => '4', 'max' => '6']]],
            'strings-out' => ['category' => $basses, 'r' => [$this->strings->id()->toString() => ['min' => '7', 'max' => '8']]],
            'price-in' => ['category' => $basses, 'price' => ['currency' => 'EUR', 'max' => '800']],
            'price-out' => ['category' => $basses, 'price' => ['currency' => 'EUR', 'max' => '400']],
            'price-usd' => ['category' => $basses, 'price' => ['currency' => 'USD', 'max' => '800']],
            default => self::fail('Unknown case '.$case),
        };
    }

    public function testEachAlertIsMailedExactlyWhenTheListingIsOnItsBrowsePage(): void
    {
        $subscribers = [];
        foreach (self::criteriaCases() as $name => [$case]) {
            $subscribers[$case] = $this->member();
            $this->holdAlert($subscribers[$case], $this->queryFor($case));
        }

        $listing = $this->sell($this->bob, 'Jazz Bass', 'publish', $this->basses, $this->lDetails());

        $this->client->getCookieJar()->clear();
        foreach (self::criteriaCases() as $name => [$case, $expected]) {
            self::assertSame($expected ? 1 : 0, $this->mailsTo($subscribers[$case]), 'Mail for: '.$name);

            $page = $this->browse($this->queryFor($case));
            self::assertResponseStatusCodeSame(200);
            self::assertSame($expected, $page->filter('a[href="/listings/'.$listing.'"]')->count() > 0, 'The /browse page disagrees with the alert for: '.$name);
        }
    }

    // ---------------------------------------------------------------- search-near AC-21, AC-22

    public function testANearAlertIsMailedOnlyForListingsInsideItsRadius(): void
    {
        $near = $this->member();
        $this->holdAlert($near, $this->basses() + ['near' => ['lat' => '59.35', 'lng' => '18.05', 'km' => '25']]);

        $this->sell($this->bob, 'Bass far away', 'publish', $this->basses, $this->lDetails(), '500.00', '59.60', '18.05');
        $this->sell($this->bob, 'Bass with no location', 'publish', $this->basses, $this->lDetails());
        self::assertSame(0, $this->mailsTo($near), '≈ 27.8 km, and no location: nothing.');
        self::assertSame(0, $this->notices());

        $this->sell($this->bob, 'Bass nearby', 'publish', $this->basses, $this->lDetails(), '500.00', '59.50', '18.05');
        self::assertSame(1, $this->mailsTo($near), '≈ 16.7 km: once.');
    }

    public function testAnAlertWithAForgedRadiusMatchesNothing(): void
    {
        $this->holdAlert($this->ann, $this->basses() + ['near' => ['lat' => '59.35', 'lng' => '18.05', 'km' => '7']]);

        $this->sell($this->bob, 'Bass at the centre', 'publish', $this->basses, $this->lDetails(), '500.00', '59.35', '18.05');

        self::assertSame(0, $this->mailsTo($this->ann), 'Dormant (N-9): its surviving query, Basses alone, would match.');
        self::assertSame(0, $this->notices());
    }

    // ---------------------------------------------------------------- AC-9: dormant matches nothing

    private function finish(): Attribute
    {
        return AttributeFactory::new()->inCategory($this->basses)->coded('finish')->labelled('Finish')->choice(['Red', 'Blue'])->create();
    }

    public function testAnAlertWhoseOptionWasArchivedIsMailedNothingUntilTheOptionIsRestored(): void
    {
        $finish = $this->finish();
        $this->holdAlert($this->ann, ['category' => $this->basses->id()->toString(), 'f' => [
            $this->brand->id()->toString() => [$this->option($this->brand, 'Fender')],
            $finish->id()->toString() => [$this->option($finish, 'Red')],
        ]]);
        $this->archiveOption($finish, 'Red');

        $blue = $this->sell($this->bob, 'Fender in blue', 'publish', $this->basses, [$this->brand->id()->toString() => $this->option($this->brand, 'Fender'), $finish->id()->toString() => $this->option($finish, 'Blue')]);

        self::assertSame(0, $this->mailsTo($this->ann), 'Its surviving query (Brand = Fender) would match, but a paused alert matches nothing.');
        self::assertSame(0, $this->notices());

        $this->restoreOption($finish, 'Red');
        $this->sell($this->bob, 'Fender in red', 'publish', $this->basses, [$this->brand->id()->toString() => $this->option($this->brand, 'Fender'), $finish->id()->toString() => $this->option($finish, 'Red')]);

        self::assertSame(1, $this->mailsTo($this->ann), 'Restored: the alert is in force again for later publishes.');
        self::assertNotSame($blue, $this->listingIdTitled('Fender in red'));
    }

    public function testAnAlertWhoseAttributeLeftTheLineageIsMailedNothingUntilTheMoveIsUndone(): void
    {
        $this->holdAlert($this->ann, ['category' => $this->basses->id()->toString(), 'f' => [$this->bodyWood->id()->toString() => [$this->option($this->bodyWood, 'Alder')]]]);
        $this->move($this->basses, $this->keys);

        $this->sell($this->bob, 'Bass under keys', 'publish');
        self::assertSame(0, $this->mailsTo($this->ann), 'Body wood is no longer inherited, so the alert is paused.');

        $this->move($this->basses, $this->guitars);
        $this->sell($this->bob, 'Bass back home', 'publish', $this->basses, [$this->bodyWood->id()->toString() => $this->option($this->bodyWood, 'Alder')]);

        self::assertSame(1, $this->mailsTo($this->ann));
    }

    // ---------------------------------------------------------------- AC-10: own listing

    public function testAnAlertIsNeverMailedAboutItsOwnListingAndCostsNoStatementBeyondTheLoad(): void
    {
        $this->holdAlert($this->bob, $this->basses());
        $listing = ListingFactory::new()->inCategory($this->basses)->soldBy($this->bob)->titled('Bobs own bass')->published()->create()->id()->toString();

        $statements = $this->recorded(fn () => $this->runMatch($listing, $this->bob));

        self::assertSame(0, $this->mailsTo($this->bob));
        self::assertSame(0, $this->notices());
        self::assertCount(1, $statements, 'Only "load the alerts": an own-listing alert asks Search nothing (N-10).');
    }

    public function testPublishingYourOwnListingMailsYouNothing(): void
    {
        $this->holdAlert($this->bob, $this->basses());

        $this->sell($this->bob, 'Jazz Bass', 'publish');

        self::assertSame(0, $this->mailsTo($this->bob));
    }

    // ---------------------------------------------------------------- AC-11: live at match time

    public function testAListingWithdrawnBeforeTheHandlerRunsMailsNothingAndLeavesNoNotice(): void
    {
        $this->holdAlert($this->ann, $this->basses());
        $listing = ListingFactory::new()->inCategory($this->basses)->soldBy($this->bob)->titled('Jazz Bass')->published()->create()->id()->toString();
        $this->withdraw($this->bob, $listing);

        $this->runMatch($listing, $this->bob);

        self::assertSame(0, $this->mailsTo($this->ann));
        self::assertSame(0, $this->notices());
    }

    public function testAListingThatExpiredBeforeTheHandlerRunsMailsNothingAndLeavesNoNotice(): void
    {
        $this->holdAlert($this->ann, $this->basses());
        $listing = ListingFactory::new()->inCategory($this->basses)->soldBy($this->bob)->titled('Jazz Bass')->published()->create()->id()->toString();
        $expiresAt = $this->db->fetchOne('SELECT expires_at FROM listing_listing WHERE id = ?', [$listing]);
        self::assertIsString($expiresAt);

        $this->clock->at(new \DateTimeImmutable($expiresAt));
        $this->runMatch($listing, $this->bob);
        self::assertSame(1, $this->mailsTo($this->ann), 'Live AT the expiry second: still a match (control).');
        $this->db->executeStatement('DELETE FROM notification_alert_notice');

        $this->clock->at((new \DateTimeImmutable($expiresAt))->modify('+1 second'));
        $this->runMatch($listing, $this->bob);

        self::assertSame(1, $this->mailsTo($this->ann), 'No second mail one second past expiry.');
        self::assertSame(0, $this->notices());
    }

    // ---------------------------------------------------------------- AC-12: one notice per member per listing

    public function testTwoAlertsOfOneMemberMailOnceAndTwoMembersMailOneEach(): void
    {
        $carol = $this->registerUserWithKnownCredentials('carol@example.test', self::PASSWORD, verified: true);
        $this->holdAlert($this->ann, $this->basses());
        $this->holdAlert($this->ann, ['q' => 'jazz']);
        $this->holdAlert($carol, $this->basses());

        $this->sell($this->bob, 'Jazz Bass', 'publish');

        self::assertSame(1, $this->mailsTo($this->ann), 'Two overlapping alerts, one mail (N-11 is per member).');
        self::assertSame(1, $this->mailsTo($carol));
        self::assertSame(2, $this->notices());
    }

    public function testTheSameMessageHandledTwiceMailsOnceAndKeepsOneLedgerRow(): void
    {
        $this->holdAlert($this->ann, $this->basses());
        $listing = $this->sell($this->bob, 'Jazz Bass', 'publish');
        self::assertSame(1, $this->mailsTo($this->ann));

        $this->runMatch($listing, $this->bob);

        self::assertSame(1, $this->mailsTo($this->ann));
        self::assertSame(1, $this->notices());
    }

    public function testRePublishingAfterAWithdrawMailsOnlyWhoWasNotToldYet(): void
    {
        $carol = $this->registerUserWithKnownCredentials('carol@example.test', self::PASSWORD, verified: true);
        $this->holdAlert($this->ann, $this->basses());
        $listing = $this->sell($this->bob, 'Jazz Bass', 'publish', $this->basses, $this->lDetails());
        self::assertSame(1, $this->mailsTo($this->ann));
        $this->withdraw($this->bob, $listing);
        $this->holdAlert($carol, $this->basses());

        $this->edit($this->bob, $listing, 'Jazz Bass', 'publish', $this->lDetails());

        self::assertSame(1, $this->mailsTo($this->ann), 'Ann was told once, ever.');
        self::assertSame(1, $this->mailsTo($carol), 'Carol subscribed in between: her first notice.');
    }

    // ---------------------------------------------------------------- AC-13: claim, then mail, one transaction

    public function testAFailingMailRollsTheClaimBackAndALaterRunWithTheRealAdapterMailsOnce(): void
    {
        $container = self::getContainer();
        $links = $container->get(UnsubscribeLinks::class);
        $users = $container->get(UserRepository::class);
        $mailer = $container->get(MailerInterface::class);
        $urls = $container->get('router');
        self::assertInstanceOf(UnsubscribeLinks::class, $links);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(MailerInterface::class, $mailer);
        self::assertInstanceOf(UrlGeneratorInterface::class, $urls);
        $real = new SubscribersForNotification($users, $mailer, $urls, $links);

        $flaky = new class($real) implements Subscribers {
            public bool $failing = true;

            public function __construct(private readonly Subscribers $real)
            {
            }

            public function tell(SearchAlert $alert, MatchedListing $listing): void
            {
                if ($this->failing) {
                    throw new \RuntimeException('the relay is down');
                }

                $this->real->tell($alert, $listing);
            }
        };
        $container->set(SubscribersForNotification::class, $flaky);
        $this->holdAlert($this->ann, $this->basses());

        $listing = $this->sell($this->bob, 'Jazz Bass', 'publish');

        self::assertSame('published', $this->db->fetchOne('SELECT status FROM listing_listing WHERE id = ?', [$listing]), 'The publish still succeeded (303 asserted by sell()); the listener swallowed the failure.');
        self::assertSame(0, $this->notices(), 'No ledger row survives a failed mail (the claim rolled back).');
        self::assertSame(0, $this->mailsTo($this->ann));

        $flaky->failing = false;
        $this->runMatch($listing, $this->bob);

        self::assertSame(1, $this->mailsTo($this->ann));
        self::assertSame(1, $this->notices(), 'A ledger row exists iff a mail was queued.');
    }

    // ---------------------------------------------------------------- AC-16: statement budget of one run

    /**
     * @param callable(): void $work
     *
     * @return list<string>
     */
    private function recorded(callable $work): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $work();
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        return $statements;
    }

    private function lListing(): string
    {
        return ListingFactory::new()->inCategory($this->basses)->soldBy($this->bob)->titled('Jazz Bass')->published()->create()->id()->toString();
    }

    public function testADormantAlertCostsAtMostTwoStatements(): void
    {
        $finish = $this->finish();
        $this->holdAlert($this->member(), ['category' => $this->basses->id()->toString(), 'f' => [$finish->id()->toString() => [$this->option($finish, 'Red')]]]);
        $this->archiveOption($finish, 'Red');
        $listing = $this->lListing();

        $statements = $this->recorded(fn () => $this->runMatch($listing, $this->bob));

        self::assertLessThanOrEqual(1 + 2, \count($statements), implode("\n", $statements));
        self::assertCount(0, $this->alertMails());
    }

    public function testAnActiveAlertWithoutAHitCostsAtMostFiveStatements(): void
    {
        $this->holdAlert($this->member(), ['category' => $this->keys->id()->toString()]);
        $listing = $this->lListing();

        $statements = $this->recorded(fn () => $this->runMatch($listing, $this->bob));

        self::assertLessThanOrEqual(1 + 5, \count($statements), implode("\n", $statements));
    }

    public function testAMixedRunStaysWithinTheBudgetOfItsKinds(): void
    {
        $finish = $this->finish();
        $this->holdAlert($this->bob, $this->basses()); // own
        $this->holdAlert($this->member(), ['category' => $this->basses->id()->toString(), 'f' => [$finish->id()->toString() => [$this->option($finish, 'Red')]]]); // dormant
        $this->archiveOption($finish, 'Red');
        $this->holdAlert($this->member(), ['category' => $this->keys->id()->toString()]); // no hit
        $this->holdAlert($this->member(), ['q' => 'harpsichord']); // no hit
        $hitA = $this->member();
        $hitB = $this->member();
        $this->holdAlert($hitA, $this->basses()); // hit
        $this->holdAlert($hitB, ['q' => 'jazz']); // hit
        $listing = $this->lListing();

        $statements = $this->recorded(fn () => $this->runMatch($listing, $this->bob));

        self::assertLessThanOrEqual(1 + 0 + 2 + 5 + 5 + 8 + 8, \count($statements), implode("\n", $statements));
        self::assertSame(1, $this->mailsTo($hitA));
        self::assertSame(1, $this->mailsTo($hitB));
        self::assertCount(2, $this->alertMails());
    }
}
