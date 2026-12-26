<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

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
use Symfony\Component\Routing\RouterInterface;

/**
 * place-photos AC-17: the moderator's photos on `/admin/places/{id}` — see them in every status,
 * remove one, and nothing else.
 */
final class PlacePhotoAdminTest extends WebTestCase
{
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use RegistersAUserWithKnownCredentials;
    use ShowsPlacePhotos;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '018f5b2a-0000-7000-8000-00000000dead';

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

    private function place(string $state = 'published'): string
    {
        return self::placeIn(DirectoryFactory::new()->ownedBy($this->ann->id()->toString()), $state)->create()->id()->toString();
    }

    private function signIn(string $email, bool $admin): void
    {
        $this->registerUserWithKnownCredentials($email, self::PASSWORD, verified: true, admin: $admin);
        $this->client->getCookieJar()->clear();
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);
    }

    private function removeAsAdmin(string $id, string $key, ?string $token = null): void
    {
        $this->client->request('POST', '/admin/places/'.$id.'/photos/'.$key.'/remove', ['_token' => $token ?? $this->mintCsrfToken($this->client, 'remove-place-photo-'.$key)]);
    }

    /** @return array<string, mixed> */
    private function row(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT status, taken_down_at, published_at, name, rooms FROM directory_service_provider WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    // ---------------------------------------------------------------- AC-17

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        foreach (['draft', 'published', 'withdrawn', 'taken_down'] as $state) {
            yield $state => [$state];
        }
    }

    #[DataProvider('states')]
    public function testAdaSeesThePhotosInEveryStatusAndRemovesOne(string $state): void
    {
        $id = $this->place($state);
        [$first, $second] = $this->givePhotos($id, 2);
        $before = $this->row($id);
        $this->signIn('ada@example.com', true);

        $page = $this->client->request('GET', '/admin/places/'.$id);
        self::assertSame(
            ['/media/places/'.$first.'-thumb.webp', '/media/places/'.$second.'-thumb.webp'],
            self::sources($page->filter('main img')),
        );
        self::assertSame(['Remove photo 1', 'Remove photo 2'], $page->filter('.admin-place-photos button')->each(static fn (Crawler $b): string => trim($b->text())));

        foreach (['first', 'again'] as $time) {
            // The real button the first time; the same POST again afterwards.
            'first' === $time ? $this->client->submit($page->selectButton('Remove photo 1')->form()) : $this->removeAsAdmin($id, $first);

            self::assertResponseStatusCodeSame(303);
            self::assertResponseRedirects('/admin/places/'.$id);
            $after = $this->client->followRedirect();
            self::assertSame('Photo removed.', trim($after->filter('main .flash-success')->text()), $time);
            self::assertSame(['/media/places/'.$second.'-thumb.webp'], self::sources($after->filter('main img')), 'The next photo is the cover.');
            self::assertSame([$second], $this->keysOf($id));
            self::assertSame(self::filesFor($second), self::placeFiles());
            self::assertSame($before, $this->row($id));
        }
    }

    public function testTheAdminRouteIsBehindTheWall(): void
    {
        $id = $this->place();
        $keys = $this->givePhotos($id, 2);

        $this->client->request('POST', '/admin/places/'.$id.'/photos/'.$keys[0].'/remove');
        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));

        $this->signIn('bob@example.com', false);
        $this->removeAsAdmin($id, $keys[0]);
        self::assertResponseStatusCodeSame(403);

        $this->signIn('ada@example.com', true);
        $this->removeAsAdmin($id, $keys[0], 'forged');
        self::assertResponseStatusCodeSame(403);
        $this->removeAsAdmin(self::UNKNOWN_ID, $keys[0]);
        self::assertResponseStatusCodeSame(404);
        $this->removeAsAdmin('not-a-uuid', $keys[0]);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/places/'.$id.'/photos/'.$keys[0].'/remove');
        self::assertResponseStatusCodeSame(405);

        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    public function testAnotherPlacesKeyRemovesNothing(): void
    {
        $id = $this->place();
        $mine = $this->givePhotos($id, 1);
        $other = $this->place();
        $theirs = $this->givePhotos($other, 1);
        $this->signIn('ada@example.com', true);

        $this->removeAsAdmin($id, $theirs[0]);

        self::assertResponseRedirects('/admin/places/'.$id);
        self::assertSame($mine, $this->keysOf($id));
        self::assertSame($theirs, $this->keysOf($other));
        self::assertSame(self::filesFor($mine[0], $theirs[0]), self::placeFiles());
    }

    public function testTakeDownKeepsTheFilesAndThePageSaysSo(): void
    {
        $id = $this->place();
        $keys = $this->givePhotos($id, 2);
        $this->signIn('ada@example.com', true);

        $page = $this->client->request('GET', '/admin/places/'.$id);
        self::assertStringContainsString('keeps the files', $page->filter('.admin-place-photos')->text());
        $this->client->submit($page->selectButton('Take down')->form());

        self::assertResponseStatusCodeSame(303);
        self::assertSame('taken_down', $this->row($id)['status']);
        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    public function testThereIsNoAdminRouteToAddOrReorder(): void
    {
        $router = self::getContainer()->get(RouterInterface::class);
        self::assertInstanceOf(RouterInterface::class, $router);
        $paths = [];
        foreach ($router->getRouteCollection() as $route) {
            if (str_starts_with($route->getPath(), '/admin/places') && str_contains($route->getPath(), 'photo')) {
                $paths[] = $route->getPath();
            }
        }

        self::assertSame(['/admin/places/{id}/photos/{key}/remove'], $paths);
    }
}
