<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Domain\Identity\Entity\User;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\BuildsTheValuesTree;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\ReadsListingPages;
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
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * place-photos AC-4 … AC-11 over HTTP: the owner's Photos section, its three routes, the limit shared
 * with listing photos, the place form and "Your places". Real database, real GD, real files. Ann owns,
 * Bob is another member.
 */
final class PlacePhotoOwnerTest extends WebTestCase
{
    use BuildsImages;
    use BuildsTheValuesTree;
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use ReadsListingPages;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '018f5b2a-0000-7000-8000-00000000dead';
    private const string UNUSABLE = 'Use a JPEG, PNG or WebP photo. Animated pictures are not supported.';
    private const string FULL = 'A place can have at most 10 photos. Remove one first.';
    private const string LIMITED = 'You have added a lot of photos in the last 24 hours. Please try again later.';

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        parent::tearDown();
    }

    // ---------------------------------------------------------------- helpers

    private function user(string $email): User
    {
        return $this->registerUserWithKnownCredentials($email, self::PASSWORD, verified: true);
    }

    private function signIn(string $email = 'ann@example.com'): User
    {
        $user = $this->user($email);
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);

        return $user;
    }

    /** A place with rooms and every contact held, so that "nothing else changes" has something to lose. */
    private function placeOf(User $owner, string $state = 'draft'): string
    {
        $factory = DirectoryFactory::new()->ownedBy($owner->id()->toString())->named('Sound Garage')->withRoomCount(2);
        $factory = match ($state) {
            'draft' => $factory,
            'published' => $factory->published(),
            'withdrawn' => $factory->withdrawn(),
            'taken_down' => $factory->takenDown(),
            default => throw new \LogicException($state),
        };

        return $factory->create()->id()->toString();
    }

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        foreach (['draft', 'published', 'withdrawn', 'taken_down'] as $state) {
            yield $state => [$state];
        }
    }

    /** @return list<string> the keys, cover first; each written as the row stores it, with its two files */
    private function givePhotos(string $placeId, int $count): array
    {
        $dir = self::mediaDir().'/places';
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }
        $photos = [];
        for ($i = 0; $i < $count; ++$i) {
            $key = bin2hex(random_bytes(16));
            foreach (self::filesOf($key) as $name) {
                file_put_contents($dir.'/'.$name, 'x');
            }
            $photos[] = ['key' => $key, 'width' => 1600, 'height' => 1200];
        }
        $this->db->executeStatement('UPDATE directory_service_provider SET photos = ? WHERE id = ?', [json_encode($photos, \JSON_THROW_ON_ERROR), $placeId]);

        return array_column($photos, 'key');
    }

    /** @return list<array{key: string, width: int, height: int}> */
    private function photosOf(string $placeId): array
    {
        $json = $this->row($placeId)['photos'];
        self::assertIsString($json);
        /** @var list<array{key: string, width: int, height: int}> $photos */
        $photos = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return $photos;
    }

    /** @return list<string> */
    private function keysOf(string $placeId): array
    {
        return array_column($this->photosOf($placeId), 'key');
    }

    /** @return list<string> */
    private static function filesFor(string ...$keys): array
    {
        $files = [];
        foreach ($keys as $key) {
            array_push($files, ...self::filesOf($key));
        }
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private static function placeFiles(): array
    {
        clearstatcache();

        return self::storedFiles('places');
    }

    /** @return array<string, mixed> */
    private function row(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM directory_service_provider WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    private function version(string $id): int
    {
        $version = $this->row($id)['version'];
        self::assertIsInt($version);

        return $version;
    }

    /** @return array<string, mixed> everything a photo act must leave alone */
    private function rowWithoutPhotos(string $id): array
    {
        return array_diff_key($this->row($id), ['photos' => 0, 'version' => 0]);
    }

    /** @return list<array<string, mixed>> */
    private function allRows(): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM directory_service_provider ORDER BY id');
    }

    private static function upload(string $bytes, string $name = 'photo.jpg'): UploadedFile
    {
        return new UploadedFile(self::sourceFile($bytes, $name), $name, 'image/jpeg', null, true);
    }

    private static function tooLargeFile(): UploadedFile
    {
        return new UploadedFile(self::sourceFile('x', 'big.jpg'), 'big.jpg', 'image/jpeg', \UPLOAD_ERR_INI_SIZE, true);
    }

    private static function addPath(string $id): string
    {
        return '/my-places/'.$id.'/photos';
    }

    private static function editPath(string $id): string
    {
        return '/my-places/'.$id.'/edit';
    }

    private static function removePath(string $id, string $key): string
    {
        return '/my-places/'.$id.'/photos/'.$key.'/remove';
    }

    private static function coverPath(string $id, string $key): string
    {
        return '/my-places/'.$id.'/photos/'.$key.'/cover';
    }

    private function send(string $id, ?UploadedFile $file, ?string $token = null): void
    {
        $token ??= $this->mintCsrfToken($this->client, 'place_photo_form');
        $this->client->request(
            'POST',
            self::addPath($id),
            ['place_photo_form' => ['add' => '', '_token' => $token]],
            null === $file ? [] : ['place_photo_form' => ['file' => $file]],
        );
    }

    private function press(string $id, string $action, string $key): void
    {
        $token = $this->mintCsrfToken($this->client, $action.'-place-photo-'.$key);
        $this->client->request('POST', 'remove' === $action ? self::removePath($id, $key) : self::coverPath($id, $key), ['_token' => $token]);
    }

    /** The flash of the page the 303 leads to, as `type: text`. The exact location: no fragment. */
    private function flashAfter303(string $id): string
    {
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::editPath($id));
        $flash = $this->client->followRedirect()->filter('p.flash');
        self::assertCount(1, $flash);

        return str_replace('flash flash-', '', (string) $flash->attr('class')).': '.trim($flash->text());
    }

    private function limiter(User $user): LimiterInterface
    {
        $factory = self::getContainer()->get('limiter.photo_upload');
        self::assertInstanceOf(RateLimiterFactory::class, $factory);

        return $factory->create($user->id()->toString());
    }

    // ---------------------------------------------------------------- AC-4 (add)

    #[DataProvider('states')]
    public function testAJpegIsAddedLastWithTwoFilesInEveryState(string $state): void
    {
        $id = $this->placeOf($this->signIn(), $state);
        $keys = $this->givePhotos($id, 2);
        $before = $this->rowWithoutPhotos($id);
        $version = $this->version($id);

        $this->send($id, self::upload(self::plain(120, 80)));

        self::assertSame('success: Photo added.', $this->flashAfter303($id));
        $stored = $this->keysOf($id);
        self::assertCount(3, $stored);
        self::assertSame($keys, \array_slice($stored, 0, 2));
        self::assertSame(['key' => $stored[2], 'width' => 120, 'height' => 80], array_replace(['key' => '', 'width' => 0, 'height' => 0], $this->photosOf($id)[2]));
        self::assertSame(self::filesFor(...$stored), self::placeFiles());
        self::assertSame($before, $this->rowWithoutPhotos($id));
        self::assertSame($version + 1, $this->version($id));

        if ('published' === $state) {
            $public = $this->client->request('GET', '/places/'.$id);
            self::assertGreaterThan(0, $public->filter('article.place img[src="/media/places/'.$stored[2].'-thumb.webp"]')->count(), 'Public at once.');
        }
    }

    public function testTheRenderedFormUploads(): void
    {
        $id = $this->placeOf($this->signIn());

        $form = $this->client->request('GET', self::editPath($id))->selectButton('Add photo')->form();
        self::assertSame('http://localhost'.self::addPath($id), $form->getUri());
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), ['place_photo_form' => ['file' => self::upload(self::plain(120, 80, 'png'), 'a.png')]]);

        self::assertSame('success: Photo added.', $this->flashAfter303($id));
        self::assertCount(1, $this->keysOf($id));
    }

    // ---------------------------------------------------------------- AC-5 (refused, nothing changes)

    /** @return iterable<string, array{string|null, string}> bytes (null: no file), flash */
    public static function refusedFiles(): iterable
    {
        yield 'no file' => [null, 'Choose a photo.'];
        yield 'a text file' => ['words', self::UNUSABLE];
        yield 'an SVG' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>', self::UNUSABLE];
        yield 'a GIF' => [self::plain(20, 20, 'gif'), self::UNUSABLE];
        yield 'an animated WebP' => [self::animatedWebp(), self::UNUSABLE];
        yield 'an unreadable picture' => [substr(self::plain(20, 20, 'png'), 0, 40), self::UNUSABLE];
        yield 'too many pixels' => [self::pngClaiming(5001, 5000), 'The photo has too many pixels. Use one of at most 25 megapixels.'];
    }

    #[DataProvider('refusedFiles')]
    public function testARefusedFileChangesNothingAndLeavesNoFile(?string $bytes, string $flash): void
    {
        $id = $this->placeOf($this->signIn(), 'published');
        $keys = $this->givePhotos($id, 1);
        $before = $this->allRows();

        $this->send($id, null === $bytes ? null : self::upload($bytes));

        self::assertSame('error: '.$flash, $this->flashAfter303($id));
        self::assertSame($before, $this->allRows(), 'The version too.');
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
        self::assertSame([], $this->sentryEvents(), 'A refusal is not logged.');
    }

    /** @return iterable<string, array{bool}> */
    public static function tooLarge(): iterable
    {
        yield 'a file over the upload limit' => [false];
        yield 'a POST over post_max_size, delivered empty' => [true];
    }

    #[DataProvider('tooLarge')]
    public function testATooLargeUploadSaysSoAndNeverCsrf(bool $wholePost): void
    {
        $id = $this->placeOf($this->signIn());
        $before = $this->allRows();

        if ($wholePost) {
            $this->client->request('POST', self::addPath($id), [], [], ['CONTENT_LENGTH' => (string) (13 * 1024 * 1024)]);
        } else {
            $this->send($id, self::tooLargeFile());
        }

        $flash = $this->flashAfter303($id);
        self::assertStringStartsWith('error: ', $flash);
        self::assertStringContainsString('too large', $flash);
        self::assertStringNotContainsString('CSRF', $flash);
        self::assertSame($before, $this->allRows());
        self::assertSame([], self::placeFiles());
        self::assertSame([], $this->sentryEvents());
    }

    public function testAnEleventhPhotoIsRefusedAndAFullPlaceOffersNoUploadForm(): void
    {
        $id = $this->placeOf($this->signIn());
        $keys = $this->givePhotos($id, 10);
        $before = $this->allRows();

        $this->send($id, self::upload(self::plain(20, 20)));

        self::assertSame('error: '.self::FULL, $this->flashAfter303($id));
        self::assertSame($before, $this->allRows());
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
        $section = $this->client->getCrawler()->filter('section.photo-manager');
        self::assertCount(0, $section->filter('input[type="file"]'));
        self::assertStringContainsString(self::FULL, $section->text());
    }

    public function testTheTenthPhotoIsAccepted(): void
    {
        $id = $this->placeOf($this->signIn());
        $this->givePhotos($id, 9);

        $this->send($id, self::upload(self::plain(20, 20)));

        self::assertSame('success: Photo added.', $this->flashAfter303($id));
        self::assertCount(10, $this->keysOf($id));
    }

    public function testABadCsrfTokenOnUploadSaysTheFormsOwnMessage(): void
    {
        $id = $this->placeOf($this->signIn());
        $before = $this->allRows();

        $this->send($id, self::upload(self::plain(20, 20)), 'forged');

        $flash = $this->flashAfter303($id);
        self::assertStringStartsWith('error: ', $flash);
        self::assertStringContainsString('CSRF token is invalid', $flash);
        self::assertSame($before, $this->allRows());
        self::assertSame([], self::placeFiles());
        self::assertSame([], $this->sentryEvents());
    }

    // ---------------------------------------------------------------- AC-6 (remove, make cover)

    #[DataProvider('states')]
    public function testRemoveDeletesBothFilesAndRepeatingItIsTheSameSuccessWithoutAWrite(string $state): void
    {
        $id = $this->placeOf($this->signIn(), $state);
        [$a, $b] = $this->givePhotos($id, 2);
        $before = $this->rowWithoutPhotos($id);
        $version = $this->version($id);

        foreach (['first', 'again'] as $time) {
            $this->press($id, 'remove', $a);

            self::assertSame('success: Photo removed.', $this->flashAfter303($id), $time);
            self::assertSame([$b], $this->keysOf($id));
            self::assertSame(self::filesFor($b), self::placeFiles());
            self::assertSame($version + 1, $this->version($id), $time);
        }
        self::assertSame($before, $this->rowWithoutPhotos($id));
    }

    #[DataProvider('states')]
    public function testMakeCoverChangesTheOrderOnlyAndTouchesNoFile(string $state): void
    {
        $id = $this->placeOf($this->signIn(), $state);
        [$a, $b, $c] = $this->givePhotos($id, 3);
        foreach (self::placeFiles() as $name) {
            touch(self::mediaDir().'/places/'.$name, 1_000_000);
        }
        $before = $this->rowWithoutPhotos($id);
        $version = $this->version($id);

        $this->press($id, 'cover', $c);

        self::assertSame('success: Cover changed.', $this->flashAfter303($id));
        self::assertSame([$c, $a, $b], $this->keysOf($id));
        self::assertSame($version + 1, $this->version($id));
        self::assertSame($before, $this->rowWithoutPhotos($id));
        self::assertSame(self::filesFor($a, $b, $c), self::placeFiles());
        foreach (self::placeFiles() as $name) {
            self::assertSame(1_000_000, filemtime(self::mediaDir().'/places/'.$name));
        }
    }

    public function testAForgedRequestForTheCurrentCoverSucceedsAndWritesNothing(): void
    {
        $id = $this->placeOf($this->signIn());
        [$a] = $this->givePhotos($id, 2);
        $before = $this->allRows();

        $this->press($id, 'cover', $a);

        self::assertSame('success: Cover changed.', $this->flashAfter303($id));
        self::assertSame($before, $this->allRows(), 'The version too.');
    }

    public function testMakingAPhotoThatHasGoneTheCoverSaysSo(): void
    {
        $id = $this->placeOf($this->signIn());
        $this->givePhotos($id, 2);
        $before = $this->allRows();

        $this->press($id, 'cover', bin2hex(random_bytes(16)));

        self::assertSame('error: That photo is no longer there.', $this->flashAfter303($id));
        self::assertSame($before, $this->allRows());
    }

    // ---------------------------------------------------------------- AC-7 (the wall)

    /** @return iterable<string, array{string}> */
    public static function routes(): iterable
    {
        yield 'add' => ['add'];
        yield 'remove' => ['remove'];
        yield 'cover' => ['cover'];
    }

    private static function path(string $route, string $id, string $key): string
    {
        return match ($route) {
            'add' => self::addPath($id),
            'remove' => self::removePath($id, $key),
            default => self::coverPath($id, $key),
        };
    }

    /** A POST with a token that is good for this route (`$valid`) or forged; an upload carries a real picture. */
    private function postRoute(string $route, string $id, string $key, bool $valid): void
    {
        if ('add' === $route) {
            $this->send($id, self::upload(self::plain(20, 20)), $valid ? null : 'forged');

            return;
        }
        $token = $valid ? $this->mintCsrfToken($this->client, $route.'-place-photo-'.$key) : 'forged';
        $this->client->request('POST', self::path($route, $id, $key), ['_token' => $token]);
    }

    #[DataProvider('routes')]
    public function testAnonymousIsSentToLogin(string $route): void
    {
        $id = $this->placeOf($this->user('ann@example.com'), 'published');
        $keys = $this->givePhotos($id, 2);
        $before = $this->allRows();

        $this->client->request('POST', self::path($route, $id, $keys[1]));

        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame($before, $this->allRows());
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    /** @return iterable<string, array{string, bool}> */
    public static function strangers(): iterable
    {
        // The upload form's token is not judged before the ownership; remove and cover judge theirs first.
        yield 'add, forged token' => ['add', false];
        yield 'add, valid token' => ['add', true];
        yield 'remove' => ['remove', true];
        yield 'cover' => ['cover', true];
    }

    #[DataProvider('strangers')]
    public function testSomeoneElseGetsTheSame404AsAnUnknownId(string $route, bool $valid): void
    {
        $theirs = $this->placeOf($this->user('ann@example.com'), 'published');
        $keys = $this->givePhotos($theirs, 2);
        $this->signIn('bob@example.com');
        $before = $this->allRows();

        $bodies = [];
        foreach ([$theirs, self::UNKNOWN_ID] as $id) {
            $this->postRoute($route, $id, $keys[1], $valid);
            self::assertResponseStatusCodeSame(404);
            $posted = $this->client->getRequest()->request->all();
            $form = $posted['place_photo_form'] ?? $posted;
            $token = \is_array($form) && \is_string($form['_token'] ?? null) ? $form['_token'] : 'none';
            $bodies[] = $this->normalised((string) $this->client->getResponse()->getContent(), [$id, $token]);
        }

        self::assertSame($bodies[1], $bodies[0]);
        self::assertSame($before, $this->allRows());
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    #[DataProvider('routes')]
    public function testAMalformedIdIs404(string $route): void
    {
        $this->signIn();

        $this->postRoute($route, 'not-an-id', bin2hex(random_bytes(16)), true);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], self::placeFiles());
    }

    #[DataProvider('routes')]
    public function testGetIs405AndWritesNothing(string $route): void
    {
        $id = $this->placeOf($this->signIn());
        $keys = $this->givePhotos($id, 2);
        $before = $this->allRows();
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', self::path($route, $id, $keys[1]));
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertResponseStatusCodeSame(405);
        self::assertSame([], preg_grep('/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql));
        self::assertSame($before, $this->allRows());
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    /** @return iterable<string, array{string}> */
    public static function buttonRoutes(): iterable
    {
        yield 'remove' => ['remove'];
        yield 'cover' => ['cover'];
    }

    #[DataProvider('buttonRoutes')]
    public function testABadTokenOnRemoveOrCoverIs403ForEveryId(string $route): void
    {
        $mine = $this->placeOf($this->signIn());
        $keys = $this->givePhotos($mine, 2);
        $theirs = $this->placeOf($this->user('bob@example.com'));
        $before = $this->allRows();

        foreach ([$mine, $theirs, self::UNKNOWN_ID, 'not-an-id'] as $id) {
            $this->postRoute($route, $id, $keys[1], false);
            self::assertResponseStatusCodeSame(403, $id);
        }

        self::assertSame($before, $this->allRows());
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    // ---------------------------------------------------------------- AC-8 (the shared limit)

    /** One accepted upload of Ann's on her listing. */
    private function sendToListing(string $listingId, ?UploadedFile $file): void
    {
        $token = $this->mintCsrfToken($this->client, 'listing_photo_form');
        $this->client->request(
            'POST',
            '/sell/drafts/'.$listingId.'/photos',
            ['listing_photo_form' => ['add' => '', '_token' => $token]],
            null === $file ? [] : ['listing_photo_form' => ['file' => $file]],
        );
    }

    private function listingFlash(string $listingId): string
    {
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/sell/drafts/'.$listingId.'/edit');
        $flash = $this->client->followRedirect()->filter('p.flash');
        self::assertCount(1, $flash);

        return str_replace('flash flash-', '', (string) $flash->attr('class')).': '.trim($flash->text());
    }

    private function listingOf(User $seller): string
    {
        $this->buildTheValuesTree();

        return ListingFactory::new()->soldBy($seller)->inCategory($this->electric)->create()->id()->toString();
    }

    private function listingPhotoCount(string $listingId): int
    {
        $count = $this->db->fetchOne('SELECT jsonb_array_length(photos) FROM listing_listing WHERE id = ?', [$listingId]);
        self::assertIsInt($count);

        return $count;
    }

    /** @return iterable<string, array{list<string>}> which pages the 99th and 100th tokens are spent on */
    public static function spendOrders(): iterable
    {
        yield 'listing, then place' => [['listing', 'place']];
        yield 'place, then listing' => [['place', 'listing']];
    }

    /** @param list<string> $order */
    #[DataProvider('spendOrders')]
    public function testListingAndPlaceUploadsShareOneHundredPerMember(array $order): void
    {
        $ann = $this->signIn();
        $place = $this->placeOf($ann);
        $listing = $this->listingOf($ann);
        self::assertTrue($this->limiter($ann)->consume(98)->isAccepted());

        foreach ($order as $page) {
            if ('place' === $page) {
                $this->send($place, self::upload(self::plain(20, 20)));
                self::assertSame('success: Photo added.', $this->flashAfter303($place));
            } else {
                $this->sendToListing($listing, self::upload(self::plain(20, 20)));
                self::assertSame('success: Photo added.', $this->listingFlash($listing));
            }
        }

        // A text file would be refused by the decoder; the limit answers first, on both pages.
        $this->send($place, self::upload('words'));
        self::assertSame('error: '.self::LIMITED, $this->flashAfter303($place));
        $this->sendToListing($listing, self::upload('words'));
        self::assertSame('error: '.self::LIMITED, $this->listingFlash($listing));
        $this->send($place, self::upload(self::plain(20, 20)));
        self::assertSame('error: '.self::LIMITED, $this->flashAfter303($place));
        self::assertCount(1, $this->keysOf($place));
        self::assertSame(1, $this->listingPhotoCount($listing));
        self::assertSame(self::filesFor(...$this->keysOf($place)), self::placeFiles());

        $this->client->getCookieJar()->clear();
        $his = $this->placeOf($this->signIn('bob@example.com'));
        $this->send($his, self::upload(self::plain(20, 20)));
        self::assertSame('success: Photo added.', $this->flashAfter303($his));
    }

    public function testRefusalsThatCostNothingSpendNoToken(): void
    {
        $ann = $this->signIn();
        $id = $this->placeOf($ann);
        $full = $this->placeOf($ann);
        $this->givePhotos($full, 10);
        $theirs = $this->placeOf($this->user('bob@example.com'));
        self::assertTrue($this->limiter($ann)->consume(99)->isAccepted());

        foreach ([self::UNKNOWN_ID, $theirs] as $notMine) {
            $this->send($notMine, self::upload(self::plain(20, 20)));
            self::assertResponseStatusCodeSame(404);
        }
        $this->send($id, self::upload(self::plain(20, 20)), 'forged');
        self::assertStringContainsString('CSRF', $this->flashAfter303($id));
        $this->send($id, null);
        self::assertSame('error: Choose a photo.', $this->flashAfter303($id));
        $this->send($id, self::tooLargeFile());
        self::assertStringContainsString('too large', $this->flashAfter303($id));
        $this->client->request('POST', self::addPath($id), [], [], ['CONTENT_LENGTH' => (string) (13 * 1024 * 1024)]);
        self::assertStringContainsString('too large', $this->flashAfter303($id));
        $this->send($full, self::upload(self::plain(20, 20)));
        self::assertSame('error: '.self::FULL, $this->flashAfter303($full));

        $this->send($id, self::upload(self::plain(20, 20)));
        self::assertSame('success: Photo added.', $this->flashAfter303($id), 'The last token was still there.');
    }

    public function testRemoveAndMakeCoverHaveNoLimit(): void
    {
        $ann = $this->signIn();
        $id = $this->placeOf($ann);
        [$a, $b] = $this->givePhotos($id, 2);
        self::assertTrue($this->limiter($ann)->consume(100)->isAccepted());

        $this->press($id, 'cover', $b);
        self::assertSame('success: Cover changed.', $this->flashAfter303($id));
        $this->press($id, 'remove', $a);
        self::assertSame('success: Photo removed.', $this->flashAfter303($id));
    }

    // ---------------------------------------------------------------- AC-9 (the place form is untouched)

    /** @return iterable<string, array{string, string, int}> state, button, status */
    public static function saves(): iterable
    {
        yield 'save a draft' => ['draft', 'save', 303];
        yield 'save and publish' => ['draft', 'publish', 303];
        yield 'save a published place' => ['published', 'save', 303];
        yield 'save a taken-down place' => ['taken_down', 'save', 303];
        yield 'a 422' => ['draft', 'save', 422];
        yield 'a 409' => ['draft', 'save', 409];
    }

    #[DataProvider('saves')]
    public function testSavingThePlaceFormKeepsThePhotos(string $state, string $button, int $status): void
    {
        $id = $this->placeOf($this->signIn(), $state);
        $keys = $this->givePhotos($id, 2);
        $form = $this->client->request('GET', self::editPath($id))->filter('button[name="service_provider_form['.$button.']"]')->form([
            'service_provider_form[name]' => 422 === $status ? 'a' : 'Another name',
        ]);
        if (409 === $status) {
            $this->anotherWindowSavesFirst($id);
        }

        $page = $this->client->submit($form);

        self::assertResponseStatusCodeSame($status);
        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(303 === $status ? 'Another name' : 'Sound Garage', $this->row($id)['name']);
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
        if ('publish' === $button) {
            self::assertSame('published', $this->row($id)['status']);
        }
        if (303 !== $status) {
            self::assertCount(2, $page->filter('section.photo-manager img'));
            self::assertCount(1, $page->filter('section.photo-manager input[type="file"]'));
        } else {
            self::assertCount(2, $this->client->request('GET', self::editPath($id))->filter('section.photo-manager img'));
        }
    }

    /** `MyPlacesTest`'s technique: a version bump committed between this request's load and its UPDATE. */
    private function anotherWindowSavesFirst(string $id): void
    {
        $db = $this->db;
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getEventManager()->addEventListener([Events::onFlush], new class($db, $id) {
            private bool $fired = false;

            public function __construct(private readonly Connection $db, private readonly string $id)
            {
            }

            public function onFlush(): void
            {
                if ($this->fired) {
                    return;
                }
                $this->fired = true;
                $this->db->executeStatement('UPDATE directory_service_provider SET version = version + 1 WHERE id = ?', [$this->id]);
            }
        });
    }

    public function testThePhotoRoutesKeepEveryFieldTickAndRoom(): void
    {
        $id = $this->placeOf($this->signIn(), 'published');
        $this->db->executeStatement('UPDATE directory_service_provider SET telegram_shown = false WHERE id = ?', [$id]);
        $keys = $this->givePhotos($id, 2);
        $before = $this->rowWithoutPhotos($id);
        self::assertIsString($before['rooms']);
        self::assertStringContainsString('Room 2', $before['rooms']);

        $this->send($id, self::upload(self::plain(20, 20)));
        self::assertSame($before, $this->rowWithoutPhotos($id), 'add');
        $this->press($id, 'cover', $keys[1]);
        self::assertSame($before, $this->rowWithoutPhotos($id), 'cover');
        $this->press($id, 'remove', $keys[0]);
        self::assertSame($before, $this->rowWithoutPhotos($id), 'remove');
    }

    // ---------------------------------------------------------------- AC-10 (accessible, no JavaScript)

    public function testTheSectionIsPlainLabelledFormsWithNamedButtonsAboveThePlaceFormAndBelowTheFlash(): void
    {
        $id = $this->placeOf($this->signIn());
        [$a, $b, $c] = $this->givePhotos($id, 3);

        $this->press($id, 'cover', $a);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::editPath($id), null, 'No fragment jumps past the flash.');
        $page = $this->client->followRedirect();
        $html = (string) $this->client->getResponse()->getContent();

        $section = $page->filter('section.photo-manager');
        self::assertCount(1, $section);
        $flashAt = strpos($html, 'flash-success');
        $sectionAt = strpos($html, 'class="photo-manager"');
        $formAt = strpos($html, 'name="service_provider_form"');
        self::assertNotFalse($flashAt);
        self::assertNotFalse($sectionAt);
        self::assertNotFalse($formAt);
        self::assertLessThan($sectionAt, $flashAt, 'The flash is above the section.');
        self::assertLessThan($formAt, $sectionAt, 'The section is above the place form.');
        self::assertSame(
            ['Photo 1 of 3: Sound Garage', 'Photo 2 of 3: Sound Garage', 'Photo 3 of 3: Sound Garage'],
            $section->filter('img')->each(static fn (Crawler $img): string => (string) $img->attr('alt')),
        );
        self::assertSame(
            ['Remove photo 1', 'Make photo 2 the cover', 'Remove photo 2', 'Make photo 3 the cover', 'Remove photo 3'],
            $section->filter('li button')->each(static fn (Crawler $button): string => trim($button->text())),
            'The cover has no "Make cover" button.',
        );
        self::assertSame(
            [self::removePath($id, $a), self::coverPath($id, $b), self::removePath($id, $b), self::coverPath($id, $c), self::removePath($id, $c)],
            $section->filter('li form[method="post"]')->each(static fn (Crawler $f): string => (string) $f->attr('action')),
        );

        $input = $section->filter('input[type="file"]');
        self::assertCount(1, $input);
        self::assertSame('image/jpeg,image/png,image/webp', $input->attr('accept'));
        self::assertNotSame('', trim($section->filter('label[for="'.$input->attr('id').'"]')->text('')), 'A visible label.');
        $describedBy = (string) $input->attr('aria-describedby');
        self::assertNotSame('', $describedBy);
        $help = $page->filter('[id="'.explode(' ', $describedBy)[0].'"]')->text();
        self::assertStringContainsString('10 MB', $help);
        self::assertStringContainsString('25 megapixels', $help);
    }

    public function testTheSectionAddsNoScript(): void
    {
        $id = $this->placeOf($this->signIn());
        $this->givePhotos($id, 2);
        $scripts = static fn (Crawler $page): array => $page->filter('script, link[rel="modulepreload"]')->each(static fn (Crawler $s): string => $s->outerHtml());

        $new = $scripts($this->client->request('GET', '/my-places/new'));
        $edit = $this->client->request('GET', self::editPath($id));

        self::assertSame($new, $scripts($edit), 'The edit page loads what the new-place page does.');
        // The form theme puts `csrf-protection` on every token input of the site; that one is not added here.
        self::assertSame([], $edit->filter('section.photo-manager script, section.photo-manager [data-controller]:not([data-controller="csrf-protection"]), section.photo-manager [data-action], section.photo-manager [onclick], section.photo-manager [onchange]')->each(static fn (Crawler $n): string => $n->outerHtml()));
    }

    // ---------------------------------------------------------------- AC-11 ("Your places", new place)

    public function testYourPlacesShowsTheCoverThumbnailAndNoImageWithoutPhotos(): void
    {
        $ann = $this->signIn();
        $with = $this->placeOf($ann);
        $this->placeOf($ann);
        [, $b] = $this->givePhotos($with, 2);
        $this->press($with, 'cover', $b);

        $page = $this->client->request('GET', '/my-places');

        $rows = $page->filter('li.place-list-item');
        self::assertCount(2, $rows);
        self::assertCount(1, $page->filter('li.place-list-item img'));
        $img = $rows->reduce(static fn (Crawler $row): bool => 1 === $row->filter('a[href="'.self::editPath($with).'"]')->count())->filter('img');
        self::assertCount(1, $img);
        self::assertSame(
            ['/media/places/'.$b.'-thumb.webp', '', '1600', '1200', 'lazy'],
            [$img->attr('src'), $img->attr('alt'), $img->attr('width'), $img->attr('height'), $img->attr('loading')],
        );
    }

    public function testANewPlaceHasNoUploadFormAndSaysToSaveFirst(): void
    {
        $this->signIn();

        $page = $this->client->request('GET', '/my-places/new');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $page->filter('section.photo-manager, input[type="file"]'));
        self::assertStringContainsString('Save the place first, then add its photos and rooms.', $page->filter('body')->text());
    }
}
