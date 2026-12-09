<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Domain\Directory\ValueObject\WebsiteUrl;
use App\Domain\Identity\Entity\User;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * directory-provider-profile AC-20 … AC-24: the public page `GET /places/{id}`. Ann owns the places,
 * Bob is another member; the fixture place is the spec's valid input, published, every handle held.
 */
final class PublicPlaceTest extends WebTestCase
{
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';

    private KernelBrowser $client;
    private Connection $db;
    private User $ann;
    private User $bob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
        $this->bob = $this->registerUserWithKnownCredentials('bob@example.com', self::PASSWORD, verified: true);
    }

    // ---------------------------------------------------------------- helpers

    private function annsFactory(): DirectoryFactory
    {
        return DirectoryFactory::new()->ownedBy($this->ann->id()->toString());
    }

    private function published(): string
    {
        return $this->annsFactory()->published()->create()->id()->toString();
    }

    private function signInAs(User $user): void
    {
        $this->client->restart();
        $this->signInThroughTheLoginForm($this->client, $user->email()->toString(), self::PASSWORD);
    }

    /**
     * @return list<string> every SQL statement the GET sent, without the per-request user refresh
     */
    private function recordedGet(string $path): array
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

    /** @return list<string> the link texts under "Contact" */
    private function channels(Crawler $page): array
    {
        return $page->filter('section.place-contact ul.place-contact-channels li')->each(static fn (Crawler $n): string => trim($n->text()));
    }

    // ---------------------------------------------------------------- AC-20

    public function testAnAnonymousVisitorSeesTheWholePlaceAndItsShownChannels(): void
    {
        $id = $this->published();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Sound Garage', trim($page->filter('article.place h1')->text()));
        self::assertStringContainsString('Sound Garage', $page->filter('title')->text());
        self::assertSame('Studio', trim($page->filter('article.place p.place-kind')->text()));
        self::assertSame('Första Långgatan 12, Göteborg', trim($page->filter('article.place p.place-address')->text()));
        self::assertSame('57.699124, 11.94738', trim(explode('Open in', $page->filter('article.place p.place-point')->text())[0], " \n,"));
        $description = $page->filter('article.place div.place-description')->html();
        self::assertMatchesRegularExpression('~Two rooms\.<br\s*/?>\s*Backlined\.~', $description);
        self::assertCount(1, $page->filter('a[href="tel:+46311234567"]'));
        $telegram = $page->filter('a[href="https://t.me/soundgarage"]');
        self::assertCount(1, $telegram);
        self::assertSame('@soundgarage', trim($telegram->text()));
        $website = $page->filter('a[href="https://soundgarage.se/book"]');
        self::assertCount(1, $website);
        self::assertSame('nofollow ugc noopener', $website->attr('rel'));
        $osm = $page->filter('a:contains("Open in OpenStreetMap")');
        self::assertCount(1, $osm);
        self::assertStringContainsString('mlat=57.699124&mlon=11.94738', (string) $osm->attr('href'));
        self::assertStringContainsString('muzbar does not verify them', $page->filter('article.place')->text());
    }

    public function testEverythingOnThePageIsInsideThePlaceArticle(): void
    {
        $id = $this->published();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertCount(1, $page->filter('article.place'));
        self::assertCount(1, $page->filter('article.place h1'));
        self::assertCount(1, $page->filter('article.place section.place-contact'));
    }

    public function testABlankOrUnshownChannelRendersNoLinkAndNoEmptyLabel(): void
    {
        $id = $this->annsFactory()
            ->withContacts(PhoneNumber::fromInput('+46311234567'), false, null, false, WebsiteUrl::fromInput('soundgarage.se'), true)
            ->published()->create()->id()->toString();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertSame(['https://soundgarage.se'], $this->channels($page));
        self::assertCount(0, $page->filter('a[href^="tel:"]'));
        self::assertCount(0, $page->filter('a[href*="t.me"]'));
    }

    public function testWithNoChannelShownThePageSaysSo(): void
    {
        $id = $this->annsFactory()
            ->withContacts(PhoneNumber::fromInput('+46311234567'), false, TelegramHandle::fromInput('soundgarage'), false, WebsiteUrl::fromInput('soundgarage.se'), false)
            ->published()->create()->id()->toString();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertSame([], $this->channels($page));
        self::assertStringContainsString("This place hasn't shared a way to contact it yet.", $page->filter('section.place-contact')->text());
    }

    public function testAPlaceWithNoChannelsAtAllSaysSoToo(): void
    {
        $id = $this->annsFactory()->withContacts(null, false, null, false, null, false)->published()->create()->id()->toString();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertStringContainsString("This place hasn't shared a way to contact it yet.", $page->filter('section.place-contact')->text());
    }

    // ---------------------------------------------------------------- AC-20a

    /**
     * @return iterable<string, array{string, string}> the one shown channel, the link it alone renders
     */
    public static function singleChannels(): iterable
    {
        yield 'phone alone' => ['phone', 'tel:+46311234567'];
        yield 'telegram alone' => ['telegram', 'https://t.me/soundgarage'];
        yield 'website alone' => ['website', 'https://soundgarage.se/book'];
    }

    #[DataProvider('singleChannels')]
    public function testEachChannelIsGatedByItsOwnTickAndNoOtherChannels(string $shown, string $href): void
    {
        $id = $this->annsFactory()
            ->withContacts(PhoneNumber::fromInput('+46311234567'), 'phone' === $shown, TelegramHandle::fromInput('soundgarage'), 'telegram' === $shown, WebsiteUrl::fromInput('https://soundgarage.se/book'), 'website' === $shown)
            ->published()->create()->id()->toString();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertCount(1, $page->filter('section.place-contact ul.place-contact-channels li'), 'Exactly one channel is shown.');
        self::assertCount(1, $page->filter('section.place-contact a[href="'.$href.'"]'));
    }

    public function testAnUnshownPhoneIsNowhereInTheHtmlAndTheConsentIsDecidedInTheSql(): void
    {
        $id = $this->annsFactory()
            ->withContacts(PhoneNumber::fromInput('+46311234567'), false, TelegramHandle::fromInput('soundgarage'), true, WebsiteUrl::fromInput('https://soundgarage.se/book'), true)
            ->published()->create()->id()->toString();

        $sql = $this->recordedGet('/places/'.$id);
        $html = (string) $this->client->getResponse()->getContent();

        self::assertResponseStatusCodeSame(200);
        foreach (['+46311234567', '46311234567', '311234567'] as $phone) {
            self::assertStringNotContainsString($phone, $html);
        }
        $reads = array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'directory_service_provider')));
        self::assertCount(1, $reads);
        $statement = $reads[0];
        foreach (['phone', 'telegram', 'website'] as $channel) {
            self::assertMatchesRegularExpression('/CASE WHEN '.$channel.'_shown THEN '.$channel.' END/', $statement);
        }
        $rest = preg_replace('/CASE WHEN (phone|telegram|website)_shown THEN \1 END(?: AS \1)?/', '', $statement) ?? '';
        self::assertDoesNotMatchRegularExpression('/\b(?:phone|telegram|website)\b/', $rest, 'A handle column is named outside its CASE.');
    }

    public function testUntickingHidesTheChannelOnTheNextViewKeepsTheHandleAndTickingShowsItAgainWithoutRetyping(): void
    {
        $id = $this->published();
        $this->signInAs($this->ann);
        $form = static fn (array $extra): array => [
            'kind' => 'studio', 'name' => 'Sound Garage', 'description' => '', 'address' => 'Gatan 1', 'latitude' => '57.699124', 'longitude' => '11.94738',
            'phone' => '+46 31 123 45 67', 'telegram' => '@soundgarage', 'website' => 'https://soundgarage.se/book', 'save' => '',
        ] + $extra;
        $save = function (array $fields) use ($id): void {
            $page = $this->client->request('GET', '/my-places/'.$id.'/edit');
            $token = $page->filter('input[name="service_provider_form[_token]"]')->attr('value');
            $this->client->request('POST', '/my-places/'.$id.'/edit', ['service_provider_form' => $fields + ['_token' => $token]]);
            self::assertResponseRedirects('/my-places');
        };

        $save($form(['show_phone' => '1', 'show_website' => '1']));
        $page = $this->client->request('GET', '/places/'.$id);
        self::assertCount(0, $page->filter('a[href*="t.me"]'));
        self::assertSame('soundgarage', $this->db->fetchOne('SELECT telegram FROM directory_service_provider WHERE id = ?', [$id]), 'The handle is kept.');

        $edit = $this->client->request('GET', '/my-places/'.$id.'/edit');
        self::assertSame('soundgarage', ltrim((string) $edit->filter('input[name="service_provider_form[telegram]"]')->attr('value'), '@'), 'The form prefills the kept handle.');
        $save($form(['show_phone' => '1', 'show_website' => '1', 'show_telegram' => '1']));
        $page = $this->client->request('GET', '/places/'.$id);
        self::assertCount(1, $page->filter('a[href="https://t.me/soundgarage"]'));
    }

    // ---------------------------------------------------------------- AC-21

    /**
     * @return list<string> the paths the one 404 must answer, besides draft and withdrawn
     */
    private function notPublicPaths(): array
    {
        $draft = $this->annsFactory()->create()->id()->toString();
        $withdrawn = $this->annsFactory()->withdrawn()->create()->id()->toString();

        return ['/places/'.$draft, '/places/'.$withdrawn, '/places/'.self::UNKNOWN_ID, '/places/not-a-uuid', '/places/%20', '/places/'.str_repeat('a', 37)];
    }

    public function testDraftWithdrawnUnknownAndMalformedAreOneIdentical404ForEveryone(): void
    {
        $paths = $this->notPublicPaths();
        $ids = array_map(static fn (string $p): string => substr($p, \strlen('/places/')), $paths);
        $headings = [];

        foreach (['anonymous' => null, 'Bob' => $this->bob, 'Ann' => $this->ann] as $who => $member) {
            if (null !== $member) {
                $this->signInAs($member);
            }
            $bodies = [];
            foreach ($paths as $path) {
                $page = $this->client->request('GET', $path);
                self::assertResponseStatusCodeSame(404, $who.' '.$path);
                // The debug trace shows `%20` decoded, as `' '`: not an id the generic normaliser can find.
                $bodies[$path] = $this->normalised(str_replace("__invoke(' ')", "__invoke('ID')", (string) $this->client->getResponse()->getContent()), $ids);
                $headings[$who][$path] = trim($page->filter('h1')->text());
            }
            self::assertCount(1, array_unique($bodies), $who.' sees different 404s for different non-public ids.');
        }

        self::assertCount(1, array_unique(array_merge(...array_values($headings))), 'The 404 differs between viewers.');
    }

    public function testAMalformedIdIssuesNoStatementAndAnUnknownOneIssuesOne(): void
    {
        foreach (['/places/not-a-uuid', '/places/%20', '/places/'.str_repeat('a', 37), '/places/0193a000-0000-7000-8000-00000000dead%0A'] as $path) {
            self::assertSame([], $this->recordedGet($path), $path);
            self::assertResponseStatusCodeSame(404);
        }

        self::assertCount(1, $this->recordedGet('/places/'.self::UNKNOWN_ID));
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheRouteHasNoRequirementsSoNoRouteLevel404CanDiffer(): void
    {
        $router = self::getContainer()->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        $route = $router->getRouteCollection()->get('app_place_show');

        self::assertNotNull($route);
        self::assertSame([], $route->getRequirements());
    }

    public function testAnOwnersPlaceIsPublicOnlyWhilePublishedAndTheOwnerGetsNoPreview(): void
    {
        $draft = $this->annsFactory()->create()->id()->toString();
        $this->signInAs($this->ann);

        $this->client->request('GET', '/places/'.$draft);

        self::assertResponseStatusCodeSame(404);
    }

    // ---------------------------------------------------------------- AC-22 / AC-23

    public function testNoStatementNamesOwnerIdOrSelectsStarForTheAnonymousOrTheOwnersView(): void
    {
        $id = $this->published();

        foreach ([null, $this->ann] as $viewer) {
            if (null !== $viewer) {
                $this->signInAs($viewer);
            }
            $sql = $this->recordedGet('/places/'.$id);
            self::assertResponseStatusCodeSame(200);
            $onPlaces = array_values(array_filter($sql, static fn (string $q): bool => str_contains($q, 'directory_service_provider')));
            self::assertNotSame([], $onPlaces, 'The recorder saw no place query, so "never owner_id" would pass vacuously.');
            foreach ($sql as $query) {
                self::assertStringNotContainsString('owner_id', $query);
                self::assertDoesNotMatchRegularExpression('/SELECT\s+(?:DISTINCT\s+)?(?:\w+\.)?\*/i', $query);
            }
        }
    }

    public function testThePageContainsNothingFromTheOwnersAccount(): void
    {
        $id = $this->published();
        $account = $this->db->fetchAssociative('SELECT * FROM identity_user WHERE id = ?', [$this->ann->id()->toString()]);
        self::assertIsArray($account);
        $secrets = ['ann@example.com', $this->ann->id()->toString()];
        foreach ($account as $value) {
            if (\is_string($value) && \strlen($value) >= 4) {
                $secrets[] = $value;
            }
        }
        self::assertGreaterThan(3, \count($secrets), 'The account row gave nothing to look for: the scan below would prove nothing.');

        foreach ([null, $this->ann] as $viewer) {
            if (null !== $viewer) {
                $this->signInAs($viewer);
            }
            $this->client->request('GET', '/places/'.$id);
            $html = (string) $this->client->getResponse()->getContent();
            self::assertResponseStatusCodeSame(200);
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $html);
            }
        }
    }

    public function testThePublicPageIsExactlyOneStatement(): void
    {
        $id = $this->published();

        self::assertCount(1, $this->recordedGet('/places/'.$id), 'anonymous');
        self::assertResponseStatusCodeSame(200);

        $this->signInAs($this->bob);
        self::assertCount(1, $this->recordedGet('/places/'.$id), 'signed in');
        self::assertResponseStatusCodeSame(200);
    }

    // ---------------------------------------------------------------- AC-24

    public function testTheNameAndDescriptionAreEscapedAndTheWebsiteIsTheCanonicalHrefEscaped(): void
    {
        $id = $this->annsFactory()
            ->with([
                'name' => ProviderName::fromString('<script>alert(1)</script> Rooms'),
                'description' => ProviderDescription::fromString("<img src=x onerror=alert(2)>\nline two"),
                'website' => WebsiteUrl::fromInput('https://x.se/?a=1&b=2'),
            ])
            ->published()->create()->id()->toString();

        $page = $this->client->request('GET', '/places/'.$id);
        $html = (string) $this->client->getResponse()->getContent();

        self::assertSame('<script>alert(1)</script> Rooms', trim($page->filter('h1')->text()));
        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html);
        self::assertSame('https://x.se/?a=1&b=2', $page->filter('a[rel="nofollow ugc noopener"]')->attr('href'));
        self::assertStringContainsString('https://x.se/?a=1&amp;b=2', $html);
    }

    // ---------------------------------------------------------------- directory-rooms-equipment AC-26 … AC-28

    private const string LIVE = '0193a000-0000-7000-8000-0000000000b1';
    private const string BOOTH = '0193a000-0000-7000-8000-0000000000b2';

    /** @return list<array{name: string, id?: string, area?: string, capacity?: string, rate?: string, currency?: string, equipment?: string}> */
    private function twoRooms(): array
    {
        return [
            ['id' => self::LIVE, 'name' => 'Live room', 'area' => '25', 'capacity' => '5', 'rate' => '250', 'currency' => 'SEK', 'equipment' => "Yamaha Stage Custom kit\nAmpeg SVT bass rig\n2× Marshall JCM800"],
            ['id' => self::BOOTH, 'name' => 'Booth'],
        ];
    }

    private function publishedWithRooms(): string
    {
        return $this->annsFactory()->withRooms($this->twoRooms())->published()->create()->id()->toString();
    }

    public function testTheRoomsSectionListsEachRoomInOrderWithItsSpecLineAndEquipmentLines(): void
    {
        $id = $this->publishedWithRooms();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $page->filter('article.place section.place-rooms'));
        self::assertSame('Rooms', trim($page->filter('section.place-rooms > h2')->text()));
        $rooms = $page->filter('section.place-rooms div.place-room');
        self::assertCount(2, $rooms);
        self::assertSame(['Live room', 'Booth'], $rooms->filter('h3')->each(static fn (Crawler $n): string => trim($n->text())));

        $live = $rooms->eq(0);
        self::assertSame('25 m² · up to 5 people · 250.00 SEK / hour', trim($live->filter('p.place-room-spec')->text()));
        self::assertMatchesRegularExpression(
            '~Yamaha Stage Custom kit<br\s*/?>\s*Ampeg SVT bass rig<br\s*/?>\s*2× Marshall JCM800~',
            $live->filter('div.place-room-equipment')->html(),
        );

        $booth = $rooms->eq(1);
        self::assertCount(0, $booth->filter('p.place-room-spec'), 'A name-only room has no spec line.');
        self::assertCount(0, $booth->filter('div.place-room-equipment'), 'No empty equipment block.');
        self::assertSame('Booth', trim($booth->text()), 'No empty labels around the name.');
    }

    public function testASpecLineOmitsWhatIsBlankAndSaysOnePersonInTheSingular(): void
    {
        $id = $this->annsFactory()->withRooms([
            ['name' => 'Solo', 'capacity' => '1'],
            ['name' => 'Rate only', 'rate' => '12.5', 'currency' => 'USD'],
            ['name' => 'Size only', 'area' => '9'],
        ])->published()->create()->id()->toString();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertSame(
            ['up to 1 person', '12.50 USD / hour', '9 m²'],
            $page->filter('div.place-room p.place-room-spec')->each(static fn (Crawler $n): string => trim($n->text())),
        );
    }

    public function testAPlaceWithNoRoomsRendersNoRoomsSection(): void
    {
        $id = $this->published();

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $page->filter('section.place-rooms'));
        self::assertStringNotContainsString('Rooms', $page->filter('article.place')->text());
    }

    public function testEquipmentAndRoomNamesAreEscaped(): void
    {
        $id = $this->annsFactory()->withRooms([
            ['name' => '<b>Loud</b> room', 'equipment' => "<script>alert(1)</script>\n<img src=x onerror=alert(2)>"],
        ])->published()->create()->id()->toString();

        $page = $this->client->request('GET', '/places/'.$id);
        $html = (string) $this->client->getResponse()->getContent();

        self::assertStringNotContainsString('<script>alert(1)', $html);
        self::assertStringNotContainsString('<img src=x', $html);
        self::assertStringNotContainsString('<b>Loud', $html);
        self::assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
        self::assertSame('<b>Loud</b> room', trim($page->filter('div.place-room h3')->text()));
        self::assertStringContainsString('&lt;img src=x onerror=alert(2)&gt;', $html);
        self::assertMatchesRegularExpression('~alert\(1\)&lt;/script&gt;<br\s*/?>\s*&lt;img~', $html, 'Line breaks are kept and the text stays escaped.');
    }

    public function testThePageWithRoomsIsStillExactlyOneStatementWithNoOwnerIdAndNoSelectStar(): void
    {
        $id = $this->publishedWithRooms();

        foreach ([null, $this->ann] as $viewer) {
            if (null !== $viewer) {
                $this->signInAs($viewer);
            }
            $sql = $this->recordedGet('/places/'.$id);

            self::assertResponseStatusCodeSame(200);
            self::assertCount(1, $sql, 'Rooms ride the same row: '.implode(' | ', $sql));
            self::assertStringContainsString('rooms', $sql[0]);
            self::assertStringNotContainsString('owner_id', $sql[0]);
            self::assertDoesNotMatchRegularExpression('/SELECT\s+(?:DISTINCT\s+)?(?:\w+\.)?\*/i', $sql[0]);
            self::assertStringContainsString("status = 'published'", $sql[0], 'The status filter is in the one statement that reads the rooms.');
        }
    }

    public function testDraftAndWithdrawnPlacesWithRoomsGiveTheSame404AsAnUnknownOne(): void
    {
        $draft = $this->annsFactory()->withRooms($this->twoRooms())->create()->id()->toString();
        $withdrawn = $this->annsFactory()->withRooms($this->twoRooms())->withdrawn()->create()->id()->toString();
        $ids = [$draft, $withdrawn, self::UNKNOWN_ID, 'not-a-uuid'];
        $bodies = [];

        foreach ($ids as $id) {
            $page = $this->client->request('GET', '/places/'.$id);
            self::assertResponseStatusCodeSame(404, $id);
            // Not a scan of the raw body: the test-env debug 404 embeds the test's own call trace.
            self::assertCount(0, $page->filter('section.place-rooms, div.place-room'), $id);
            $bodies[$id] = $this->normalised((string) $this->client->getResponse()->getContent(), $ids);
        }

        self::assertCount(1, array_unique($bodies), 'A place with rooms is not a different 404.');
    }

    public function testAnOwnersRevisionAndRemovalOfARoomShowOnTheNextPublicView(): void
    {
        $id = $this->publishedWithRooms();
        $this->signInAs($this->ann);

        $edit = $this->client->request('GET', '/my-places/'.$id.'/rooms/'.self::LIVE.'/edit');
        $token = $edit->filter('input[name="room_form[_token]"]')->attr('value');
        $this->client->request('POST', '/my-places/'.$id.'/rooms/'.self::LIVE.'/edit', ['room_form' => ['name' => 'Big live room', 'area' => '40', 'capacity' => '8', 'rate' => '300', 'currency' => 'EUR', 'equipment' => 'Just a kit', 'save' => '', '_token' => $token]]);
        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);

        $page = $this->client->request('GET', '/places/'.$id);
        self::assertSame(['Big live room', 'Booth'], $page->filter('div.place-room h3')->each(static fn (Crawler $n): string => trim($n->text())));
        self::assertSame('40 m² · up to 8 people · 300.00 EUR / hour', trim($page->filter('p.place-room-spec')->text()));
        self::assertStringNotContainsString('Ampeg', (string) $this->client->getResponse()->getContent());

        $this->client->request('POST', '/my-places/'.$id.'/rooms/'.self::LIVE.'/remove', ['_token' => $this->mintCsrfToken($this->client, 'remove-room-'.self::LIVE)]);
        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);

        $page = $this->client->request('GET', '/places/'.$id);
        self::assertSame(['Booth'], $page->filter('div.place-room h3')->each(static fn (Crawler $n): string => trim($n->text())));
    }
}
