<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * admin-moderation over HTTP for places: AC-1…AC-4, AC-6…AC-13, AC-16…AC-19 (places side), AC-21.
 * Ada is an admin (granted before sign-in), Ann a place owner, Bob a member. Rows read through DBAL.
 */
final class AdminPlacesTest extends WebTestCase
{
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';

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

    private function signInAsAda(): void
    {
        $this->registerUserWithKnownCredentials('ada@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'ada@example.com', self::PASSWORD);
    }

    private function place(string $state = 'published', string $name = 'Sound Garage', ?string $owner = null, ProviderKind $kind = ProviderKind::Studio): string
    {
        $factory = DirectoryFactory::new()->named($name)->with(['kind' => $kind]);
        if (null !== $owner) {
            $factory = $factory->ownedBy($owner);
        }
        $factory = match ($state) {
            'draft' => $factory,
            'published' => $factory->published(),
            'withdrawn' => $factory->withdrawn(),
            'taken_down' => $factory->takenDown(),
            default => throw new \LogicException($state),
        };

        return $factory->create()->id()->toString();
    }

    /** @return array<string, mixed> */
    private function row(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT status, taken_down_at, version, name FROM directory_service_provider WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    private function post(string $id, string $action, ?string $token = null): void
    {
        $this->client->request('POST', '/admin/places/'.$id.'/'.$action, ['_token' => $token ?? $this->mintCsrfToken($this->client, $action.'-place-'.$id)]);
    }

    /** @return list<string> */
    private function namesIn(Crawler $page): array
    {
        return $page->filter('main table tbody tr td:first-child')->each(static fn (Crawler $td): string => $td->text());
    }

    /** @return list<string> every statement the request sent, without the per-request user refresh */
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

    // ---------------------------------------------------------------- AC-1

    /** @return list<array{string, string}> */
    private static function routes(): array
    {
        return [
            ['GET', '/admin/places'],
            ['GET', '/admin/places/{id}'],
            ['POST', '/admin/places/{id}/take-down'],
            ['POST', '/admin/places/{id}/reinstate'],
        ];
    }

    public function testAnonymousVisitorsAreSentToLoginAndAMemberGetsA403OnEveryRoute(): void
    {
        $id = $this->place();

        foreach (self::routes() as [$method, $path]) {
            $this->client->request($method, str_replace('{id}', $id, $path));
            self::assertResponseRedirects('http://localhost/login', 302, $method.' '.$path);
        }

        $this->registerUserWithKnownCredentials('bob@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'bob@example.com', self::PASSWORD);
        foreach (self::routes() as [$method, $path]) {
            $this->client->request($method, str_replace('{id}', $id, $path));
            self::assertResponseStatusCodeSame(403, $method.' '.$path);
        }
        self::assertSame('published', $this->row($id)['status']);
    }

    // ---------------------------------------------------------------- AC-2, AC-3

    public function testTheListShowsEveryStatusNewestFirstInOneStatement(): void
    {
        $this->signInAsAda();
        $this->place('draft', 'A draft');
        $this->place('published', 'B published');
        $this->place('withdrawn', 'C withdrawn');
        $this->place('taken_down', 'D taken down');

        $page = $this->client->request('GET', '/admin/places');

        self::assertResponseIsSuccessful();
        self::assertSame(['D taken down', 'C withdrawn', 'B published', 'A draft'], $this->namesIn($page));
        self::assertStringContainsString('Taken down by a moderator', $page->filter('main table')->text());
        self::assertStringNotContainsString('taken_down', $page->filter('main table')->text());
        self::assertStringContainsString('4 places', $page->filter('main')->text());

        $sql = $this->recorded('/admin/places?status=published&owner=0193a000-0000-7000-8000-000000000001&kind=shop&page=2');
        self::assertCount(1, $sql, implode(' | ', $sql));
        self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/i', $sql[0]);
    }

    public function testKindStatusAndOwnerFiltersCombine(): void
    {
        $this->signInAsAda();
        $ann = '0193a000-0000-7000-8000-0000000000a1';
        $this->place('published', 'Ann studio', $ann);
        $this->place('published', 'Ann shop', $ann, ProviderKind::Shop);
        $this->place('withdrawn', 'Ann withdrawn shop', $ann, ProviderKind::Shop);
        $this->place('published', 'Other shop', null, ProviderKind::Shop);

        self::assertSame(['Ann shop'], $this->namesIn($this->client->request('GET', '/admin/places?kind=shop&status=published&owner='.$ann)));
        self::assertSame(['Other shop', 'Ann withdrawn shop', 'Ann shop'], $this->namesIn($this->client->request('GET', '/admin/places?kind=shop')));
    }

    /** @return iterable<string, array{string}> */
    public static function badFilters(): iterable
    {
        yield 'kind array' => ['kind[]=x'];
        yield 'unknown kind' => ['kind=nope'];
        yield 'status array' => ['status[]=published'];
        yield 'unknown status' => ['status=nope'];
        yield 'bad owner' => ['owner=not-a-uuid'];
        yield 'owner array' => ['owner[]=x'];
        yield 'negative page' => ['page=-1'];
        yield 'word page' => ['page=x'];
        yield 'page array' => ['page[]=1'];
        yield 'huge page' => ['page=10001'];
    }

    #[DataProvider('badFilters')]
    public function testABadFilterIsDroppedAndThePageRenders(string $query): void
    {
        $this->signInAsAda();
        $this->place('published', 'One');
        $this->place('draft', 'Two');

        $page = $this->client->request('GET', '/admin/places?'.$query);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(2, $this->namesIn($page));
    }

    public function testTwentyOnAPageAndThePagerCarriesTheFilters(): void
    {
        $this->signInAsAda();
        for ($i = 0; $i < 21; ++$i) {
            $this->place('published', \sprintf('P%02d', $i));
        }

        $first = $this->client->request('GET', '/admin/places?status=published');
        self::assertCount(20, $this->namesIn($first));
        $next = $first->filter('nav a[rel="next"]')->attr('href');
        self::assertSame('/admin/places?status=published&page=2', $next);
        $second = $this->client->request('GET', (string) $next);
        self::assertSame(['P00'], $this->namesIn($second));
        self::assertSame('/admin/places?status=published', $second->filter('nav a[rel="prev"]')->attr('href'));
        self::assertCount(0, $second->filter('nav a[rel="next"]'));
    }

    // ---------------------------------------------------------------- AC-4

    public function testTheMenuMarksExactlyOneCurrentItem(): void
    {
        $this->signInAsAda();
        $id = $this->place();

        $cases = [
            '/admin/places' => 'All places',
            '/admin/places?kind=studio' => 'Studio',
            '/admin/places?kind=rehearsal_space' => 'Rehearsal space',
            '/admin/places?kind=shop' => 'Shop',
            '/admin/places/'.$id => 'All places',
            '/admin/listings' => 'All listings',
        ];
        foreach ($cases as $path => $label) {
            $current = $this->client->request('GET', $path)->filter('nav[aria-label="Admin"] [aria-current="page"]');
            self::assertCount(1, $current, $path);
            self::assertSame($label, $current->text(), $path);
        }
    }

    // ---------------------------------------------------------------- AC-6, AC-7, AC-12

    public function testTheOwnerIdOnTheDetailPageLinksToTheAccount(): void
    {
        $this->signInAsAda();
        $owner = '0193a000-0000-7000-8000-0000000000a1';
        $id = $this->place('published', 'Linked', $owner);

        $page = $this->client->request('GET', '/admin/places/'.$id);

        self::assertCount(1, $page->filter('main a[href="/admin/users/'.$owner.'"]'));
    }

    public function testTheDetailPageIsOneStatementAndLinksThePublicPageOnlyWhenPublished(): void
    {
        $this->signInAsAda();
        $published = $this->place('published');
        $withdrawn = $this->place('withdrawn');

        $sql = $this->recorded('/admin/places/'.$published);
        self::assertCount(1, $sql, implode(' | ', $sql));
        $page = $this->client->request('GET', '/admin/places/'.$published);
        self::assertCount(1, $page->filter('a[href="/places/'.$published.'"]'));
        self::assertCount(0, $this->client->request('GET', '/admin/places/'.$withdrawn)->filter('a[href="/places/'.$withdrawn.'"]'));

        foreach ([self::UNKNOWN_ID, 'not-a-uuid'] as $id) {
            $this->client->request('GET', '/admin/places/'.$id);
            self::assertResponseStatusCodeSame(404, $id);
        }
    }

    public function testAnUnshownHandleNeverReachesTheAdminPage(): void
    {
        $this->signInAsAda();
        $id = DirectoryFactory::new()
            ->withContacts(PhoneNumber::fromInput('+46 31 999 88 77'), false, TelegramHandle::fromInput('@shownhandle'), true, null, false)
            ->published()->create()->id()->toString();

        $html = (string) $this->client->request('GET', '/admin/places/'.$id)->html();

        self::assertStringNotContainsString('46319998877', str_replace(' ', '', $html));
        self::assertStringContainsString('@shownhandle', $html);
        self::assertStringNotContainsString('@example.com', $html);
    }

    // ---------------------------------------------------------------- AC-8 … AC-10

    public function testTakingDownAPublishedPlaceHidesItAndStampsTheClocksNow(): void
    {
        $this->signInAsAda();
        $id = $this->place('published');

        $this->post($id, 'take-down');

        self::assertResponseRedirects('/admin/places/'.$id, 303);
        self::assertSame('Taken down.', $this->flashes());
        $row = $this->row($id);
        self::assertSame('taken_down', $row['status']);
        self::assertIsString($row['taken_down_at']);
        self::assertEquals($this->clock->now(), new \DateTimeImmutable($row['taken_down_at']));
        $this->client->request('GET', '/places/'.$id);
        self::assertResponseStatusCodeSame(404);
        self::assertStringNotContainsString($id, (string) $this->client->request('GET', '/places')->html());
    }

    public function testAWithdrawnPlaceCanBeTakenDown(): void
    {
        $this->signInAsAda();
        $id = $this->place('withdrawn');

        $this->post($id, 'take-down');

        self::assertSame('taken_down', $this->row($id)['status']);
    }

    public function testADraftIsRefusedWithAFlashAndNothingWritten(): void
    {
        $this->signInAsAda();
        $id = $this->place('draft');
        $before = $this->row($id);

        $this->post($id, 'take-down');

        self::assertResponseRedirects('/admin/places/'.$id, 303);
        self::assertSame('Only a place that was published can be taken down.', $this->flashes());
        self::assertSame($before, $this->row($id));
    }

    public function testASecondTakeDownIsTheSameSuccessAndKeepsTheFirstInstant(): void
    {
        $this->signInAsAda();
        $id = $this->place('taken_down');
        $before = $this->row($id);

        $this->post($id, 'take-down');

        self::assertSame('Taken down.', $this->flashes());
        self::assertSame($before, $this->row($id));
    }

    public function testReinstateGoesToWithdrawnKeepsTheInstantAndStaysNonPublic(): void
    {
        $this->signInAsAda();
        $id = $this->place('taken_down');
        $instant = $this->row($id)['taken_down_at'];

        $this->post($id, 'reinstate');

        self::assertSame('Reinstated. The owner can publish it again.', $this->flashes());
        self::assertSame('withdrawn', $this->row($id)['status']);
        self::assertSame($instant, $this->row($id)['taken_down_at']);
        $this->client->request('GET', '/places/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testReinstatingAPublishedPlaceIsANoOpSuccess(): void
    {
        $this->signInAsAda();
        $id = $this->place('published');
        $before = $this->row($id);

        $this->post($id, 'reinstate');

        self::assertSame('Reinstated. The owner can publish it again.', $this->flashes());
        self::assertSame($before, $this->row($id));
    }

    public function testTheDetailPageOffersTheRightButton(): void
    {
        $this->signInAsAda();

        foreach (['draft' => [0, 0], 'published' => [1, 0], 'withdrawn' => [1, 0], 'taken_down' => [0, 1]] as $state => [$takeDown, $reinstate]) {
            $id = $this->place($state);
            $page = $this->client->request('GET', '/admin/places/'.$id);
            self::assertCount($takeDown, $page->filter('form[action$="/take-down"]'), $state);
            self::assertCount($reinstate, $page->filter('form[action$="/reinstate"]'), $state);
        }
    }

    // ---------------------------------------------------------------- AC-11

    public function testABadTokenIsTheSame403ForAKnownAnUnknownAndAMalformedIdAndWritesNothing(): void
    {
        $this->signInAsAda();
        $id = $this->place('published');
        $other = $this->place('published', 'Other');

        foreach (['take-down', 'reinstate'] as $action) {
            foreach ([$id, self::UNKNOWN_ID] as $target) {
                $this->post($target, $action, 'wrong');
                self::assertResponseStatusCodeSame(403, $action.' '.$target);
            }
            $this->client->request('POST', '/admin/places/not-a-uuid/'.$action, ['_token' => 'wrong']);
            self::assertResponseStatusCodeSame(404, 'a malformed id never reaches the controller (route requirement)');
        }
        $this->post($id, 'take-down', $this->mintCsrfToken($this->client, 'take-down-place-'.$other));
        self::assertResponseStatusCodeSame(403, 'Tokens are per id.');
        self::assertSame('published', $this->row($id)['status']);
    }

    public function testAnUnknownIdWithAValidTokenIsA404AndGetIsA405(): void
    {
        $this->signInAsAda();
        $id = $this->place('published');

        $this->post(self::UNKNOWN_ID, 'take-down');
        self::assertResponseStatusCodeSame(404);
        foreach (['take-down', 'reinstate'] as $action) {
            $this->client->request('GET', '/admin/places/'.$id.'/'.$action);
            self::assertResponseStatusCodeSame(405, $action);
        }
    }

    // ---------------------------------------------------------------- AC-13

    /**
     * Each door that flushes a place under the `version` needs its own answer (ADR-0036): deleting
     * the catch on either action must fail its own case (mutation (m)).
     *
     * @return iterable<string, array{string, string}>
     */
    public static function overtakableActions(): iterable
    {
        yield 'take down' => ['take-down', 'published'];
        yield 'reinstate' => ['reinstate', 'taken_down'];
    }

    #[DataProvider('overtakableActions')]
    public function testAnOvertakenModerationIsAFlashedRedirectThatWritesNothingAndReportsNothing(string $action, string $state): void
    {
        $this->signInAsAda();
        $id = $this->place($state);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $db = $this->db;
        $em->getEventManager()->addEventListener([Events::onFlush], new class($db, $id) {
            private bool $fired = false;

            public function __construct(private readonly Connection $db, private readonly string $id)
            {
            }

            public function onFlush(): void
            {
                if (!$this->fired) {
                    $this->fired = true;
                    $this->db->executeStatement("UPDATE directory_service_provider SET name = 'Saved first', version = version + 1 WHERE id = ?", [$this->id]);
                }
            }
        });

        $this->post($id, $action);

        self::assertResponseRedirects('/admin/places/'.$id, 303);
        self::assertSame([], $this->sentryEvents());
        $row = $this->row($id);
        self::assertSame($state, $row['status']);
        self::assertSame('Saved first', $row['name']);
        self::assertSame('This place was changed at the same moment. Check it and try again.', $this->flashes());
    }
}
