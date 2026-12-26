<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Identity\Entity\User;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\ShowsPlacePhotos;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * place-photos AC-12 … AC-15: the gallery and `og:image` on `/places/{id}`, the covers on `/places`,
 * the pages' statement budgets and privacy.
 */
final class PlacePhotoPublicTest extends WebTestCase
{
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use RegistersAUserWithKnownCredentials;
    use ShowsPlacePhotos;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '018f5b2a-0000-7000-8000-00000000dead';
    private const string NAME = 'Garage "><script>alert(1)</script>';
    private const string G = '11.9,57.6,12.1,57.8';

    private KernelBrowser $client;
    private Connection $db;
    private User $ann;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        $this->clearRateLimiterPool();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function place(string $name = 'Sound Garage', string $state = 'published'): string
    {
        return self::placeIn(DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->named($name), $state)->create()->id()->toString();
    }

    private function signIn(string $email, bool $admin = false): void
    {
        if ('ann@example.com' !== $email) {
            $this->registerUserWithKnownCredentials($email, self::PASSWORD, verified: true, admin: $admin);
        }
        $this->client->getCookieJar()->clear();
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);
    }

    /** @return array<string, string> property => content of the `og:image*` tags */
    private static function ogImage(Crawler $page): array
    {
        $tags = [];
        foreach ($page->filter('meta[property^="og:image"]') as $meta) {
            \assert($meta instanceof \DOMElement);
            $tags[$meta->getAttribute('property')] = $meta->getAttribute('content');
        }

        return $tags;
    }

    private static function card(Crawler $page, string $id): Crawler
    {
        $card = $page->filter('li.place-card[data-place-id="'.$id.'"]');
        self::assertCount(1, $card);

        return $card;
    }

    private static function assertCardShowsCover(Crawler $page, string $id, string $key): void
    {
        $card = self::card($page, $id);
        self::assertCount(1, $card->filter('img'));
        $img = $card->filter('h2 a img');
        self::assertCount(1, $img, 'The cover is inside the title link.');
        self::assertSame('/media/places/'.$key.'-thumb.webp', $img->attr('src'));
        self::assertSame('', $img->attr('alt'));
        self::assertSame(['800', '600'], [$img->attr('width'), $img->attr('height')]);
        self::assertSame('lazy', $img->attr('loading'));
    }

    private static function assertCardShowsPlaceholder(Crawler $page, string $id): void
    {
        $card = self::card($page, $id);
        self::assertCount(0, $card->filter('img'));
        $box = $card->filter('h2 a [aria-hidden="true"]');
        self::assertCount(1, $box, 'A card without photos keeps a box, hidden from screen readers.');
        self::assertSame('', trim($box->text()));
        // The size of the box and of a cover come from the one class.
        self::assertSame('place-card-cover', $box->attr('class'));
    }

    /** What `places_map_controller.js` titles the pin with: `card.querySelector('h2').textContent.trim()`. */
    private static function pinTitle(Crawler $page, string $id): string
    {
        $h2 = self::card($page, $id)->filter('h2')->getNode(0);
        self::assertNotNull($h2);

        return trim($h2->textContent);
    }

    // ---------------------------------------------------------------- AC-12 (gallery)

    public function testTheGalleryShowsTheCoverLargeAndTheOthersAsLazyThumbnailsLinkingToTheirLargeFiles(): void
    {
        $id = $this->place(self::NAME);
        $keys = $this->givePhotos($id, 3, 1600, 900);

        $page = $this->client->request('GET', '/places/'.$id);

        self::assertResponseIsSuccessful();
        $images = $page->filter('article.place img');
        self::assertSame(
            ['/media/places/'.$keys[0].'-large.webp', '/media/places/'.$keys[1].'-thumb.webp', '/media/places/'.$keys[2].'-thumb.webp'],
            self::sources($images),
        );
        self::assertSame(
            ['Photo 1 of 3: '.self::NAME, 'Photo 2 of 3: '.self::NAME, 'Photo 3 of 3: '.self::NAME],
            $images->each(static fn (Crawler $i): string => (string) $i->attr('alt')),
        );
        self::assertSame([null, 'lazy', 'lazy'], $images->each(static fn (Crawler $i): ?string => $i->attr('loading')));
        self::assertSame(['1600x900', '1600x900', '1600x900'], $images->each(static fn (Crawler $i): string => $i->attr('width').'x'.$i->attr('height')));
        self::assertSame(
            ['/media/places/'.$keys[1].'-large.webp', '/media/places/'.$keys[2].'-large.webp'],
            $page->filterXPath('//article//a[img]')->each(static fn (Crawler $a): string => (string) $a->attr('href')),
        );
        self::assertStringNotContainsString('<script>alert(1)', (string) $this->client->getResponse()->getContent(), 'The name stays text.');
    }

    public function testWithoutPhotosThereIsNoGalleryMarkupAndNoOgImage(): void
    {
        $page = $this->client->request('GET', '/places/'.$this->place());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('article.place img'));
        self::assertCount(0, $page->filter('.photo-gallery, .photo-gallery-thumbs, .photo-gallery-cover'));
        self::assertSame([], self::ogImage($page));
    }

    // ---------------------------------------------------------------- AC-13 (og:image)

    public function testOgImageIsTheCoversAbsoluteUrlWithItsSizeAndTheName(): void
    {
        $id = $this->place(self::NAME);
        $keys = $this->givePhotos($id, 2, 1200, 1600);

        $page = $this->client->request('GET', 'https://shop.example.test/places/'.$id);

        self::assertSame([
            'og:image' => 'https://shop.example.test/media/places/'.$keys[0].'-large.webp',
            'og:image:width' => '1200',
            'og:image:height' => '1600',
            'og:image:alt' => self::NAME,
        ], self::ogImage($page));
        self::assertCount(1, $page->filter('head meta[property="og:image"]'));
    }

    // ---------------------------------------------------------------- AC-14 (/places)

    public function testACardShowsItsCoverOrAPlaceholderAndThePinTitleStaysExactlyTheName(): void
    {
        $with = $this->place(self::NAME);
        [$cover] = $this->givePhotos($with, 2);
        $without = $this->place('Rock  Bunker & Co');
        $name = $this->db->fetchOne('SELECT name FROM directory_service_provider WHERE id = ?', [$without]);

        $page = $this->client->request('GET', '/places');

        self::assertResponseIsSuccessful();
        self::assertCardShowsCover($page, $with, $cover);
        self::assertCardShowsPlaceholder($page, $without);
        self::assertSame(self::NAME, self::pinTitle($page, $with));
        self::assertSame($name, self::pinTitle($page, $without));
        self::assertStringContainsString(
            "title: card.querySelector('h2')?.textContent.trim() ?? ''",
            (string) file_get_contents(\dirname(__DIR__, 3).'/assets/controllers/places_map_controller.js'),
            'The pin title is still read from the heading.',
        );
    }

    public function testCoversAreThereAfterAMapMoveAndOnPageTwo(): void
    {
        // Oldest published first, so the first two made are on page 2.
        $ids = [];
        for ($i = 0; $i < 22; ++$i) {
            $ids[] = DirectoryFactory::new()->named('Studio '.$i)
                ->with(['point' => GeoPoint::fromInput('57.7', '11.95')])
                ->published(new \DateTimeImmutable('@'.(time() - 10_000 + $i)))
                ->create()->id()->toString();
        }
        [$oldCover] = $this->givePhotos($ids[0], 1);
        [$newCover] = $this->givePhotos($ids[21], 1);

        $two = $this->client->request('GET', '/places?page=2');
        self::assertCount(2, $two->filter('li.place-card'));
        self::assertCardShowsCover($two, $ids[0], $oldCover);
        self::assertCardShowsPlaceholder($two, $ids[1]);

        $moved = $this->client->request('GET', '/places?bbox='.self::G);
        self::assertCardShowsCover($moved, $ids[21], $newCover);
        self::assertCardShowsPlaceholder($moved, $ids[20]);

        $movedTwo = $this->client->request('GET', '/places?bbox='.self::G.'&page=2');
        self::assertCardShowsCover($movedTwo, $ids[0], $oldCover);
    }

    public function testMakeCoverAndRemovingTheFirstPhotoChangeTheCardOnTheNextRequest(): void
    {
        $id = $this->place();
        [$first, $second, $third] = $this->givePhotos($id, 3);
        $this->signIn('ann@example.com');
        self::assertCardShowsCover($this->client->request('GET', '/places'), $id, $first);

        $this->client->request('POST', '/my-places/'.$id.'/photos/'.$third.'/cover', ['_token' => $this->mintCsrfToken($this->client, 'cover-place-photo-'.$third)]);
        self::assertResponseStatusCodeSame(303);
        self::assertCardShowsCover($this->client->request('GET', '/places'), $id, $third);

        $this->client->request('POST', '/my-places/'.$id.'/photos/'.$third.'/remove', ['_token' => $this->mintCsrfToken($this->client, 'remove-place-photo-'.$third)]);
        self::assertResponseStatusCodeSame(303);
        self::assertCardShowsCover($this->client->request('GET', '/places'), $id, $first);
        self::assertSame([$first, $second], $this->keysOf($id));
    }

    // ---------------------------------------------------------------- AC-15 (budgets and privacy)

    public function testEveryPageRunsOnePlaceStatementAndPublicReadsNeverNameTheOwner(): void
    {
        $id = $this->place();
        $this->givePhotos($id, 10);
        $this->givePhotos($this->place('Second'), 10);

        foreach (['/places', '/places?bbox='.self::G, '/places/'.$id] as $path) {
            $sql = $this->placeStatements($path);
            self::assertCount(1, $sql, $path."\n".implode("\n", $sql));
            self::assertStringNotContainsString('owner_id', $sql[0], $path);
        }

        $this->signIn('ann@example.com');
        foreach (['/my-places', '/my-places/'.$id.'/edit'] as $path) {
            $sql = $this->placeStatements($path);
            self::assertCount(1, $sql, $path."\n".implode("\n", $sql));
        }

        $this->signIn('ada@example.com', true);
        $sql = $this->placeStatements('/admin/places/'.$id);
        self::assertCount(1, $sql, implode("\n", $sql));
    }

    public function testPhotosChangeNeitherWhichPlacesAreListedNorTheirOrderNorTheTotal(): void
    {
        $ids = [];
        for ($i = 0; $i < 23; ++$i) {
            $ids[] = DirectoryFactory::new()->named('Studio '.$i)
                ->with(['point' => GeoPoint::fromInput('57.7', '11.95')])
                ->published(new \DateTimeImmutable('@'.(time() - 10_000 + $i)))
                ->create()->id()->toString();
        }
        $paths = ['/places', '/places?page=2', '/places?kind=studio', '/places?bbox='.self::G, '/places?kind=shop'];
        $listing = function (string $path): array {
            $page = $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();

            return [
                $page->filter('li.place-card')->each(static fn (Crawler $c): string => (string) $c->attr('data-place-id')),
                $page->filter('.places-count, .places-empty')->text(),
            ];
        };
        $before = array_map($listing, $paths);
        self::assertCount(20, $before[0][0]);

        foreach ([0, 2, 3, 11, 22] as $n) {
            $this->givePhotos($ids[$n], 3);
        }

        self::assertSame($before, array_map($listing, $paths));
    }

    /** @return iterable<string, array{string}> */
    public static function hiddenStates(): iterable
    {
        foreach (['draft', 'withdrawn', 'taken_down'] as $state) {
            yield $state => [$state];
        }
    }

    #[DataProvider('hiddenStates')]
    public function testAPlaceThatIsNotPublicIsTheSame404AndNoPublicPageNamesItsPhotos(string $state): void
    {
        $id = $this->place('Hidden', $state);
        $keys = $this->givePhotos($id, 2);
        $this->givePhotos($this->place('Live'), 1);

        $unknown = $this->client->request('GET', '/places/'.self::UNKNOWN_ID)->filter('h1')->text();
        self::assertResponseStatusCodeSame(404);
        $page = $this->client->request('GET', '/places/'.$id);
        self::assertResponseStatusCodeSame(404);
        self::assertSame($unknown, $page->filter('h1')->text());
        foreach ($keys as $key) {
            self::assertStringNotContainsString($key, (string) $this->client->getResponse()->getContent());
        }

        foreach (['/places', '/places?bbox='.self::G, '/places?kind=studio'] as $path) {
            $list = $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            self::assertCount(1, $list->filter('li.place-card'), $path.': only the live place.');
            foreach ($keys as $key) {
                self::assertStringNotContainsString($key, (string) $this->client->getResponse()->getContent(), $path);
            }
        }
    }
}
