<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Domain\Identity\Entity\User;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheValuesTree;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\HandlesListingPhotos;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Routing\RouterInterface;

/**
 * listing-photos AC-13 … AC-16: the public gallery and `og:image`, the pages' statement budgets and
 * privacy, and the moderator's photos on `/admin/listings/{id}`.
 */
final class ListingPhotoPublicTest extends WebTestCase
{
    use BuildsTheValuesTree;
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use HandlesListingPhotos;
    use MintsCsrfTokens;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '018f5b2a-0000-7000-8000-00000000dead';
    private const string TITLE = 'Bass "><script>alert(1)</script>';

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
        $this->buildTheValuesTree();
        $this->ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function listing(string $state = 'published', string $title = 'Fender Precision V'): string
    {
        $details = [
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
        ];

        return self::inState(ListingFactory::new()->soldBy($this->ann)->inCategory($this->electric)->titled($title)->withValues($details), $state)->create()->id()->toString();
    }

    private function signIn(string $email, bool $admin = false): void
    {
        if ('ann@example.com' !== $email) {
            $this->registerUserWithKnownCredentials($email, self::PASSWORD, verified: true, admin: $admin);
        }
        $this->client->getCookieJar()->clear();
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);
    }

    /** @return list<string> the statements of a GET, the signed-in user's own reads apart */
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
        self::assertResponseIsSuccessful();

        return array_values(array_filter($sql, static fn (string $s): bool => !str_contains($s, 'identity_user')));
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

    // ---------------------------------------------------------------- AC-13 (gallery)

    public function testTheGalleryShowsTheCoverLargeAndTheOthersAsLazyThumbnailsLinkingToTheirLargeFiles(): void
    {
        $id = $this->listing(title: self::TITLE);
        $keys = [self::newKey(), self::newKey(), self::newKey()];
        $this->writeKeys($id, $keys, 1600, 900);

        $page = $this->client->request('GET', '/listings/'.$id);

        self::assertResponseIsSuccessful();
        $images = $page->filter('article.listing img');
        self::assertSame(
            array_map(static fn (string $src): string => '/media/listings/'.$src.'.webp', [$keys[0].'-large', $keys[1].'-thumb', $keys[2].'-thumb']),
            $images->each(static fn (Crawler $i): string => (string) $i->attr('src')),
        );
        self::assertSame(
            ['Photo 1 of 3: '.self::TITLE, 'Photo 2 of 3: '.self::TITLE, 'Photo 3 of 3: '.self::TITLE],
            $images->each(static fn (Crawler $i): string => (string) $i->attr('alt')),
        );
        self::assertSame([null, 'lazy', 'lazy'], $images->each(static fn (Crawler $i): ?string => $i->attr('loading')));
        self::assertSame(['1600x900', '1600x900', '1600x900'], $images->each(static fn (Crawler $i): string => $i->attr('width').'x'.$i->attr('height')));
        self::assertSame(
            ['/media/listings/'.$keys[1].'-large.webp', '/media/listings/'.$keys[2].'-large.webp'],
            $page->filterXPath('//article//a[img]')->each(static fn (Crawler $a): string => (string) $a->attr('href')),
        );
        self::assertStringNotContainsString('<script>alert(1)', (string) $this->client->getResponse()->getContent(), 'The title stays text.');
    }

    public function testWithoutPhotosThereIsNoGalleryMarkupAndNoOgImage(): void
    {
        $page = $this->client->request('GET', '/listings/'.$this->listing());

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('article.listing img'));
        self::assertCount(0, $page->filter('.photo-gallery, .photo-gallery-thumbs, .photo-gallery-cover'));
        self::assertSame([], self::ogImage($page));
    }

    public function testTheListingArticleIsTheSameForEveryViewer(): void
    {
        $id = $this->listing();
        $this->givePhotos($id, 3);
        $article = function () use ($id): string {
            $node = $this->client->request('GET', '/listings/'.$id)->filter('article.listing');
            self::assertCount(1, $node);

            // CSRF tokens differ per session.
            return (string) preg_replace('/(name="[^"]*_token[^"]*"[^>]*value=")[^"]*"/', '$1"', $node->outerHtml());
        };
        $anonymous = $article();

        $this->signIn('ann@example.com');
        $asSeller = $article();
        $this->signIn('ada@example.com', true);
        $asAdmin = $article();

        self::assertSame($anonymous, $asSeller);
        self::assertSame($anonymous, $asAdmin);
    }

    // ---------------------------------------------------------------- AC-14 (og:image)

    public function testOgImageIsTheCoversAbsoluteUrlOnTheRequestsSchemeAndHost(): void
    {
        $id = $this->listing(title: self::TITLE);
        $keys = [self::newKey(), self::newKey()];
        $this->writeKeys($id, $keys, 1200, 1600);

        $page = $this->client->request('GET', 'https://shop.example.test/listings/'.$id);

        self::assertSame([
            'og:image' => 'https://shop.example.test/media/listings/'.$keys[0].'-large.webp',
            'og:image:width' => '1200',
            'og:image:height' => '1600',
            'og:image:alt' => self::TITLE,
        ], self::ogImage($page));
        self::assertCount(1, $page->filter('head meta[property="og:image"]'));
    }

    // ---------------------------------------------------------------- AC-15 (budgets and privacy)

    public function testPhotosAddNoStatementToAnyPageAndThePublicReadNeverSelectsTheSeller(): void
    {
        $with = $this->listing();
        $this->givePhotos($with, 5);
        $without = $this->listing();

        $public = $this->recorded('/listings/'.$with);
        self::assertSame(\count($this->recorded('/listings/'.$without)), \count($public));
        self::assertNotSame([], $public);
        foreach ($public as $statement) {
            if (1 === preg_match('/^\s*SELECT\b(.*?)\bFROM listing_listing\b/s', $statement, $m)) {
                self::assertStringNotContainsString('seller_id', $m[1]);
            }
        }

        $this->signIn('ann@example.com');
        $edit = $this->recorded('/sell/drafts/'.$with.'/edit');
        self::assertSame(\count($this->recorded('/sell/drafts/'.$without.'/edit')), \count($edit));
        self::assertLessThanOrEqual(5, \count($edit), implode("\n", $edit));

        $this->signIn('ada@example.com', true);
        $admin = $this->recorded('/admin/listings/'.$with);
        self::assertSame(\count($this->recorded('/admin/listings/'.$without)), \count($admin));
        self::assertLessThanOrEqual(2, \count($admin), implode("\n", $admin));
    }

    /** @return iterable<string, array{string}> */
    public static function hiddenStates(): iterable
    {
        foreach (['draft', 'expired', 'withdrawn', 'taken_down'] as $state) {
            yield $state => [$state];
        }
    }

    #[DataProvider('hiddenStates')]
    public function testAListingThatIsNotPublicIsTheSame404AndNoPublicPageNamesItsPhotos(string $state): void
    {
        $id = $this->listing($state);
        $keys = $this->givePhotos($id, 2);
        $this->listing(); // a live one, so the public pages are not empty

        $this->client->request('GET', '/listings/'.$id);
        self::assertResponseStatusCodeSame(404);
        foreach ($keys as $key) {
            self::assertStringNotContainsString($key, (string) $this->client->getResponse()->getContent());
        }

        foreach (['/browse', '/browse?category='.$this->electric->id()->toString()] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful();
            foreach ($keys as $key) {
                self::assertStringNotContainsString($key, (string) $this->client->getResponse()->getContent(), $path);
            }
        }
    }

    // ---------------------------------------------------------------- AC-16 (admin)

    private function removeAsAdmin(string $id, string $key, ?string $token = null): void
    {
        $this->client->request('POST', '/admin/listings/'.$id.'/photos/'.$key.'/remove', ['_token' => $token ?? $this->mintCsrfToken($this->client, 'remove-listing-photo-'.$key)]);
    }

    /** @return array<string, mixed> */
    private function row(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT status, taken_down_at, title, published_at, expires_at FROM listing_listing WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    #[DataProvider('states')]
    public function testAdaSeesThePhotosInEveryStatusAndRemovesOne(string $state): void
    {
        $id = $this->listing($state);
        [$first, $second] = $this->givePhotos($id, 2);
        $before = $this->row($id);
        $this->signIn('ada@example.com', true);

        $page = $this->client->request('GET', '/admin/listings/'.$id);
        self::assertSame(
            ['/media/listings/'.$first.'-thumb.webp', '/media/listings/'.$second.'-thumb.webp'],
            $page->filter('main img')->each(static fn (Crawler $i): string => (string) $i->attr('src')),
        );
        self::assertSame(['Remove photo 1', 'Remove photo 2'], $page->filter('.admin-listing-photos button')->each(static fn (Crawler $b): string => trim($b->text())));

        foreach (['first', 'again'] as $time) {
            // The real button the first time; the same POST again afterwards.
            'first' === $time ? $this->client->submit($page->selectButton('Remove photo 1')->form()) : $this->removeAsAdmin($id, $first);

            self::assertResponseStatusCodeSame(303);
            self::assertResponseRedirects('/admin/listings/'.$id);
            self::assertSame('Photo removed.', trim($this->client->followRedirect()->filter('main .flash-success')->text()), $time);
            self::assertSame([$second], $this->keysOf($id));
            self::assertSame(self::filesFor($second), self::listingFiles());
            self::assertSame($before, $this->row($id));
        }
    }

    public function testTheAdminRouteIsBehindTheWall(): void
    {
        $id = $this->listing();
        $keys = $this->givePhotos($id, 2);

        $this->client->request('POST', '/admin/listings/'.$id.'/photos/'.$keys[0].'/remove');
        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));

        // The seller is a member like any other here.
        $this->signIn('bob@example.com');
        $this->removeAsAdmin($id, $keys[0]);
        self::assertResponseStatusCodeSame(403);

        $this->signIn('ada@example.com', true);
        $this->removeAsAdmin($id, $keys[0], 'forged');
        self::assertResponseStatusCodeSame(403);
        $this->removeAsAdmin(self::UNKNOWN_ID, $keys[0]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/listings/'.$id.'/photos/'.$keys[0].'/remove');
        self::assertResponseStatusCodeSame(405);

        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
    }

    public function testThereIsNoAdminRouteToAddOrReorder(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);
        $paths = [];
        foreach ($router->getRouteCollection() as $route) {
            if (str_starts_with($route->getPath(), '/admin/listings') && str_contains($route->getPath(), 'photo')) {
                $paths[] = $route->getPath();
            }
        }

        self::assertSame(['/admin/listings/{id}/photos/{key}/remove'], $paths);
    }
}
