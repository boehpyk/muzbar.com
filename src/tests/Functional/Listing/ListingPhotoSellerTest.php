<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\ValueObject\CategoryId;
use App\Domain\Listing\ValueObject\CategoryStatus;
use App\Infrastructure\Catalog\Integration\CategoriesForListing;
use App\Infrastructure\Catalog\Persistence\Doctrine\PostgresCategoryTreeLock;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\BuildsTheValuesTree;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\HandlesListingPhotos;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * listing-photos AC-4 … AC-12 over HTTP: the seller's Photos section, its three routes, the limit, the
 * main form, the "Add photos" link and "Your listings". Real database, real GD, real files. Ann sells,
 * Bob is another member.
 */
final class ListingPhotoSellerTest extends WebTestCase
{
    use BuildsImages;
    use BuildsTheValuesTree;
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use HandlesListingPhotos;
    use MintsCsrfTokens;
    use ReadsListingPages;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '018f5b2a-0000-7000-8000-00000000dead';
    private const string UNUSABLE = 'Use a JPEG, PNG or WebP photo. Animated pictures are not supported.';
    private const string FULL = 'A listing can have at most 5 photos. Remove one first.';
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
        $this->buildTheValuesTree();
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

    /** @return array<string, string> */
    private function completeDetails(): array
    {
        return [
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
        ];
    }

    private function listingOf(User $seller, string $state = 'draft'): Listing
    {
        return self::inState(ListingFactory::new()->soldBy($seller)->inCategory($this->electric)->withValues($this->completeDetails()), $state)->create();
    }

    private static function upload(string $bytes, string $name = 'photo.jpg'): UploadedFile
    {
        return new UploadedFile(self::sourceFile($bytes, $name), $name, 'image/jpeg', null, true);
    }

    private static function addPath(string $id): string
    {
        return '/sell/drafts/'.$id.'/photos';
    }

    private static function editPath(string $id): string
    {
        return '/sell/drafts/'.$id.'/edit';
    }

    private static function removePath(string $id, string $key): string
    {
        return '/sell/drafts/'.$id.'/photos/'.$key.'/remove';
    }

    private static function coverPath(string $id, string $key): string
    {
        return '/sell/drafts/'.$id.'/photos/'.$key.'/cover';
    }

    private function send(string $id, ?UploadedFile $file, ?string $token = null): void
    {
        $token ??= $this->mintCsrfToken($this->client, 'listing_photo_form');
        $this->client->request(
            'POST',
            self::addPath($id),
            ['listing_photo_form' => ['add' => '', '_token' => $token]],
            null === $file ? [] : ['listing_photo_form' => ['file' => $file]],
        );
    }

    private function press(string $id, string $action, string $key): void
    {
        $token = $this->mintCsrfToken($this->client, ('remove' === $action ? 'remove' : 'cover').'-listing-photo-'.$key);
        $this->client->request('POST', 'remove' === $action ? self::removePath($id, $key) : self::coverPath($id, $key), ['_token' => $token]);
    }

    /** The flash of the page the 303 leads to, as `[type, text]`. */
    private function flashAfter303(string $id): string
    {
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::editPath($id));
        $page = $this->client->followRedirect();
        $flash = $page->filter('p.flash');
        self::assertCount(1, $flash);

        return str_replace('flash flash-', '', (string) $flash->attr('class')).': '.trim($flash->text());
    }

    private function limiter(User $user): \Symfony\Component\RateLimiter\LimiterInterface
    {
        $factory = self::getContainer()->get('limiter.listing_photo_upload');
        self::assertInstanceOf(RateLimiterFactory::class, $factory);

        return $factory->create($user->id()->toString());
    }

    /** @return array<string, mixed> */
    private function row(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM listing_listing WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /** @return array{list<array<string, mixed>>, list<array<string, mixed>>} */
    private function tables(): array
    {
        return [
            $this->db->fetchAllAssociative('SELECT * FROM listing_listing ORDER BY id'),
            $this->db->fetchAllAssociative('SELECT * FROM listing_attribute_value ORDER BY listing_id, attribute_id'),
        ];
    }

    /** @return array{list<array<string, mixed>>, list<array<string, mixed>>} */
    private function tablesWithoutPhotos(): array
    {
        [$listings, $values] = $this->tables();

        return [array_map(static fn (array $row): array => array_diff_key($row, ['photos' => 0]), $listings), $values];
    }

    // ---------------------------------------------------------------- AC-4 (add)

    #[DataProvider('states')]
    public function testAJpegIsAddedLastWithTwoFilesInEveryState(string $state): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann, $state)->id()->toString();
        $keys = $this->givePhotos($id, 2);
        $before = $this->row($id);

        $this->send($id, self::upload(self::plain(120, 80)));

        self::assertSame('success: Photo added.', $this->flashAfter303($id));
        $stored = $this->keysOf($id);
        self::assertCount(3, $stored);
        self::assertSame($keys, \array_slice($stored, 0, 2));
        self::assertSame(self::filesFor(...$stored), self::listingFiles());
        self::assertSame(array_diff_key($before, ['photos' => 0]), array_diff_key($this->row($id), ['photos' => 0]));

        if ('published' === $state) {
            $public = $this->client->request('GET', '/listings/'.$id);
            self::assertCount(1, $public->filter('article.listing img[src="/media/listings/'.$stored[2].'-thumb.webp"]'), 'Public at once.');
        }
    }

    public function testTheRenderedFormUploads(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();

        $page = $this->client->request('GET', self::editPath($id));
        $form = $page->selectButton('Add photo')->form();
        self::assertSame('http://localhost'.self::addPath($id), $form->getUri());
        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), ['listing_photo_form' => ['file' => self::upload(self::plain(120, 80, 'png'), 'a.png')]]);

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

    private function assertRefused(string $id, string $flash, ?string $contains = null): void
    {
        $actual = $this->flashAfter303($id);
        if (null === $contains) {
            self::assertSame('error: '.$flash, $actual);
        } else {
            self::assertStringStartsWith('error: ', $actual);
            self::assertStringContainsString($contains, $actual);
        }
        self::assertSame([], $this->sentryEvents(), 'A refusal is not logged.');
    }

    #[DataProvider('refusedFiles')]
    public function testARefusedFileChangesNothingAndLeavesNoFile(?string $bytes, string $flash): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        $keys = $this->givePhotos($id, 1);
        $before = $this->tables();

        $this->send($id, null === $bytes ? null : self::upload($bytes));

        $this->assertRefused($id, $flash);
        self::assertSame($before, $this->tables());
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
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
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        $before = $this->tables();

        if ($wholePost) {
            $this->client->request('POST', self::addPath($id), [], [], ['CONTENT_LENGTH' => (string) (13 * 1024 * 1024)]);
        } else {
            $this->send($id, new UploadedFile(self::sourceFile('x', 'big.jpg'), 'big.jpg', 'image/jpeg', \UPLOAD_ERR_INI_SIZE, true));
        }

        self::assertResponseStatusCodeSame(303);
        $flash = $this->flashAfter303($id);
        self::assertStringStartsWith('error: ', $flash);
        self::assertStringContainsString('too large', $flash);
        self::assertStringNotContainsString('CSRF', $flash);
        self::assertSame($before, $this->tables());
        self::assertSame([], self::listingFiles());
    }

    public function testASixthPhotoIsRefused(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        $keys = $this->givePhotos($id, 5);
        $before = $this->tables();

        $this->send($id, self::upload(self::plain(20, 20)));

        $this->assertRefused($id, self::FULL);
        self::assertSame($before, $this->tables());
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
    }

    public function testABadCsrfTokenSaysTheFormsOwnMessage(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        $before = $this->tables();

        $this->send($id, self::upload(self::plain(20, 20)), 'forged');

        $this->assertRefused($id, '', 'CSRF token is invalid');
        self::assertSame($before, $this->tables());
        self::assertSame([], self::listingFiles());
    }

    // ---------------------------------------------------------------- AC-19, failure contract (changed while the picture was processed)

    /**
     * Runs `$meanwhile` after the controller's first check and before the handler's locked read: the
     * other request that committed while this picture was being processed.
     */
    private function commitMeanwhile(\Closure $meanwhile): void
    {
        // A second instance: fetching the service would initialise it, and it could not be replaced.
        $lock = self::getContainer()->get(PostgresCategoryTreeLock::class);
        self::assertInstanceOf(PostgresCategoryTreeLock::class, $lock);
        $real = new CategoriesForListing($lock, $this->db);
        self::getContainer()->set(CategoriesForListing::class, new class($real, $meanwhile) implements Categories {
            public function __construct(private Categories $inner, private \Closure $meanwhile)
            {
            }

            public function holdSteady(\Closure $work): mixed
            {
                ($this->meanwhile)();

                return $this->inner->holdSteady($work);
            }

            public function statusOf(CategoryId $id): CategoryStatus
            {
                return $this->inner->statusOf($id);
            }

            public function schemaOf(CategoryId $id): \App\Domain\Listing\ValueObject\AttributeSchema
            {
                return $this->inner->schemaOf($id);
            }
        });
    }

    public function testAListingThatFilledUpWhileThePictureWasProcessedSaysAtMostFiveAndKeepsNoFile(): void
    {
        $id = '';
        $winner = self::newKey();
        $keys = [];
        $this->commitMeanwhile(function () use (&$id, &$keys, $winner): void {
            self::writeFiles($winner);
            $this->writeKeys($id, [...$keys, $winner]);
        });
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        $keys = $this->givePhotos($id, 4);

        $this->send($id, self::upload(self::plain(20, 20)));
        $this->client->followRedirect();

        self::assertStringContainsString(self::FULL, $this->client->getCrawler()->filter('p.flash-error')->text(''));
        self::assertSame([...$keys, $winner], $this->keysOf($id));
        self::assertSame(self::filesFor($winner, ...$keys), self::listingFiles());
    }

    public function testAListingDeletedWhileThePictureWasProcessedIsA404AndKeepsNoFile(): void
    {
        $id = '';
        $this->commitMeanwhile(function () use (&$id): void {
            $this->db->executeStatement('DELETE FROM listing_attribute_value WHERE listing_id = ?', [$id]);
            $this->db->executeStatement('DELETE FROM listing_listing WHERE id = ?', [$id]);
        });
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();

        $this->send($id, self::upload(self::plain(20, 20)));

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], self::listingFiles());
    }

    // ---------------------------------------------------------------- AC-6 (remove, make cover)

    public function testRemoveDeletesBothFilesAndRepeatingItIsTheSameSuccess(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        [$a, $b] = $this->givePhotos($id, 2);

        foreach (['first', 'again'] as $time) {
            $this->press($id, 'remove', $a);

            self::assertSame('success: Photo removed.', $this->flashAfter303($id), $time);
            self::assertSame([$b], $this->keysOf($id));
            self::assertSame(self::filesFor($b), self::listingFiles());
        }
    }

    public function testMakeCoverChangesTheOrderOnlyAndTouchesNoFile(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        [$a, $b, $c] = $this->givePhotos($id, 3);
        foreach (self::listingFiles() as $name) {
            touch(self::mediaDir().'/listings/'.$name, 1_000_000);
        }

        $this->press($id, 'cover', $c);

        self::assertSame('success: Cover changed.', $this->flashAfter303($id));
        self::assertSame([$c, $a, $b], $this->keysOf($id));
        self::assertSame(self::filesFor($a, $b, $c), self::listingFiles());
        foreach (self::listingFiles() as $name) {
            self::assertSame(1_000_000, filemtime(self::mediaDir().'/listings/'.$name));
        }
    }

    public function testMakingAPhotoThatHasGoneTheCoverSaysSo(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        $keys = $this->givePhotos($id, 2);

        $this->press($id, 'cover', self::newKey());

        self::assertSame('error: That photo is no longer there.', $this->flashAfter303($id));
        self::assertSame($keys, $this->keysOf($id));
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

    /** A POST with a token that is good for this route (`$valid`) or forged. */
    private function postRoute(string $route, string $id, string $key, bool $valid): void
    {
        $token = $valid ? $this->mintCsrfToken($this->client, 'add' === $route ? 'listing_photo_form' : $route.'-listing-photo-'.$key) : 'forged';
        $this->client->request('POST', self::path($route, $id, $key), 'add' === $route ? ['listing_photo_form' => ['_token' => $token]] : ['_token' => $token]);
    }

    #[DataProvider('routes')]
    public function testAnonymousIsSentToLogin(string $route): void
    {
        $id = $this->listingOf($this->user('ann@example.com'))->id()->toString();
        [$key] = $this->givePhotos($id, 1);

        $this->client->request('POST', self::path($route, $id, $key));

        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame([$key], $this->keysOf($id));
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
        $theirs = $this->listingOf($this->user('ann@example.com'))->id()->toString();
        $keys = $this->givePhotos($theirs, 2);
        $this->signIn('bob@example.com');
        $before = $this->tables();

        $bodies = [];
        foreach ([$theirs, self::UNKNOWN_ID] as $id) {
            $this->postRoute($route, $id, $keys[1], $valid);
            self::assertResponseStatusCodeSame(404);
            $token = $this->client->getRequest()->request->all()['listing_photo_form'] ?? $this->client->getRequest()->request->all();
            $bodies[] = $this->normalised((string) $this->client->getResponse()->getContent(), [$id, \is_array($token) && \is_string($token['_token'] ?? null) ? $token['_token'] : 'none']);
        }

        self::assertSame($bodies[1], $bodies[0]);
        self::assertSame($before, $this->tables());
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
    }

    #[DataProvider('routes')]
    public function testAMalformedIdIs404(string $route): void
    {
        $this->signIn();

        $this->postRoute($route, 'not-an-id', self::newKey(), true);

        self::assertResponseStatusCodeSame(404);
    }

    #[DataProvider('routes')]
    public function testGetIs405(string $route): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        $keys = $this->givePhotos($id, 2);
        $before = $this->tables();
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
        self::assertSame($before, $this->tables());
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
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
        $ann = $this->signIn();
        $mine = $this->listingOf($ann)->id()->toString();
        $keys = $this->givePhotos($mine, 2);
        $theirs = $this->listingOf($this->user('bob@example.com'))->id()->toString();

        foreach ([$mine, $theirs, self::UNKNOWN_ID, 'not-an-id'] as $id) {
            $this->postRoute($route, $id, $keys[1], false);
            self::assertResponseStatusCodeSame(403, $id);
        }

        self::assertSame($keys, $this->keysOf($mine));
    }

    // ---------------------------------------------------------------- AC-8 (the limit)

    public function testThe101stAcceptedAttemptIsRefusedBeforeAnyDecodingAndOthersAreNotAffected(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        self::assertTrue($this->limiter($ann)->consume(99)->isAccepted());

        $this->send($id, self::upload(self::plain(20, 20)));
        self::assertSame('success: Photo added.', $this->flashAfter303($id), 'The 100th is accepted.');

        // A text file would be refused by the decoder; the limit answers first.
        $this->send($id, self::upload('words'));
        self::assertSame('error: '.self::LIMITED, $this->flashAfter303($id));
        $this->send($id, self::upload(self::plain(20, 20)));
        self::assertSame('error: '.self::LIMITED, $this->flashAfter303($id));
        self::assertCount(1, $this->keysOf($id));

        $this->client->getCookieJar()->clear();
        $bob = $this->signIn('bob@example.com');
        $his = $this->listingOf($bob)->id()->toString();
        $this->send($his, self::upload(self::plain(20, 20)));
        self::assertSame('success: Photo added.', $this->flashAfter303($his));
    }

    public function testRefusalsThatCostNothingSpendNoToken(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        $full = $this->listingOf($ann)->id()->toString();
        $this->givePhotos($full, 5);
        self::assertTrue($this->limiter($ann)->consume(99)->isAccepted());

        $this->send(self::UNKNOWN_ID, self::upload(self::plain(20, 20)));
        self::assertResponseStatusCodeSame(404);
        $this->send($id, self::upload(self::plain(20, 20)), 'forged');
        self::assertStringContainsString('CSRF', $this->flashAfter303($id));
        $this->send($id, null);
        self::assertSame('error: Choose a photo.', $this->flashAfter303($id));
        $this->send($id, new UploadedFile(self::sourceFile('x', 'big.jpg'), 'big.jpg', 'image/jpeg', \UPLOAD_ERR_INI_SIZE, true));
        self::assertStringContainsString('too large', $this->flashAfter303($id));
        $this->send($full, self::upload(self::plain(20, 20)));
        self::assertSame('error: '.self::FULL, $this->flashAfter303($full));

        $this->send($id, self::upload(self::plain(20, 20)));
        self::assertSame('success: Photo added.', $this->flashAfter303($id), 'The last token was still there.');
    }

    public function testRemoveAndMakeCoverHaveNoLimit(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        [$a, $b] = $this->givePhotos($id, 2);
        self::assertTrue($this->limiter($ann)->consume(100)->isAccepted());

        $this->press($id, 'cover', $b);
        self::assertSame('success: Cover changed.', $this->flashAfter303($id));
        $this->press($id, 'remove', $a);
        self::assertSame('success: Photo removed.', $this->flashAfter303($id));
    }

    // ---------------------------------------------------------------- AC-9 (the main form is untouched)

    /** @return iterable<string, array{string, string, int}> state, button, status */
    public static function saves(): iterable
    {
        yield 'save a draft' => ['draft', 'Save draft', 303];
        yield 'save and publish' => ['draft', 'Save and publish', 303];
        yield 'save a published listing' => ['published', 'Save changes', 303];
        yield 'a 422' => ['draft', 'Save draft', 422];
    }

    #[DataProvider('saves')]
    public function testSavingTheListingFormKeepsThePhotos(string $state, string $button, int $status): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann, $state)->id()->toString();
        $keys = $this->givePhotos($id, 2);

        $page = $this->client->request('GET', self::editPath($id));
        $this->client->submit($page->selectButton($button)->form(['listing_form[title]' => 422 === $status ? '' : 'Another title']));

        self::assertResponseStatusCodeSame($status);
        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(422 === $status ? 'Fender Precision V' : 'Another title', $this->row($id)['title']);
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
    }

    public function testThePhotoRoutesKeepTitleDetailsAndLocation(): void
    {
        $ann = $this->signIn();
        $id = ListingFactory::new()->soldBy($ann)->inCategory($this->electric)->locatedAt('52.52', '13.40')->withValues($this->completeDetails())->published()->create()->id()->toString();
        $keys = $this->givePhotos($id, 2);
        $before = $this->tablesWithoutPhotos();

        $this->send($id, self::upload(self::plain(20, 20)));
        self::assertSame($before, $this->tablesWithoutPhotos(), 'add');
        $this->press($id, 'cover', $keys[1]);
        self::assertSame($before, $this->tablesWithoutPhotos(), 'cover');
        $this->press($id, 'remove', $keys[0]);
        self::assertSame($before, $this->tablesWithoutPhotos(), 'remove');
    }

    // ---------------------------------------------------------------- AC-10 (accessible, no JavaScript)

    public function testTheSectionIsPlainLabelledFormsWithNamedButtonsBelowTheFlash(): void
    {
        $ann = $this->signIn();
        $id = $this->listingOf($ann)->id()->toString();
        [$a, $b, $c] = $this->givePhotos($id, 3);

        $this->press($id, 'cover', $a);
        self::assertResponseStatusCodeSame(303);
        $page = $this->client->followRedirect();
        $html = (string) $this->client->getResponse()->getContent();

        $section = $page->filter('section.listing-photos');
        self::assertCount(1, $section);
        self::assertNotFalse(strpos($html, 'flash-success'));
        self::assertLessThan(strpos($html, 'class="listing-photos"'), strpos($html, 'flash-success'), 'The flash is above the section.');
        self::assertSame(
            ['Photo 1 of 3: Fender Precision V', 'Photo 2 of 3: Fender Precision V', 'Photo 3 of 3: Fender Precision V'],
            $section->filter('img')->each(static fn (Crawler $img): string => (string) $img->attr('alt')),
        );

        $buttons = $section->filter('li button')->each(static fn (Crawler $b): string => trim($b->text()));
        self::assertSame(['Remove photo 1', 'Make photo 2 the cover', 'Remove photo 2', 'Make photo 3 the cover', 'Remove photo 3'], $buttons, 'The cover has no "Make cover" button.');
        self::assertSame(
            [self::removePath($id, $a), self::coverPath($id, $b), self::removePath($id, $b), self::coverPath($id, $c), self::removePath($id, $c)],
            $section->filter('li form[method="post"]')->each(static fn (Crawler $f): string => (string) $f->attr('action')),
        );

        $input = $section->filter('input[type="file"]');
        self::assertCount(1, $input);
        self::assertCount(1, $section->filter('label[for="'.$input->attr('id').'"]'));
        $describedBy = (string) $input->attr('aria-describedby');
        self::assertNotSame('', $describedBy);
        $help = $page->filter('[id="'.explode(' ', $describedBy)[0].'"]')->text();
        self::assertStringContainsString('10 MB', $help);
        self::assertStringContainsString('25 megapixels', $help);
    }

    // ---------------------------------------------------------------- AC-11 (after publishing)

    /** Publishes from `/sell` or from the edit page; returns the listing's id, the redirect not yet followed. */
    private function publish(string $from, User $seller, int $photos = 0): string
    {
        if ('edit' === $from) {
            $id = $this->listingOf($seller)->id()->toString();
            $this->givePhotos($id, $photos);
            $page = $this->client->request('GET', self::editPath($id));
            $this->client->submit($page->selectButton('Save and publish')->form());
        } else {
            $token = $this->client->request('GET', '/sell')->filter('input[name="listing_form[_token]"]')->attr('value');
            $this->client->request('POST', '/sell', [
                'action' => 'publish',
                'listing_form' => ['title' => 'Fender Precision V', 'description' => '', 'price' => '10.00', 'currency' => 'EUR', 'category' => $this->electric->id()->toString(), 'attributes' => $this->completeDetails(), 'details_for' => $this->electric->id()->toString(), '_token' => $token],
            ]);
            $id = $this->db->fetchOne('SELECT id FROM listing_listing ORDER BY id DESC LIMIT 1');
            self::assertIsString($id);
        }
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/listings/'.$id);
        self::assertSame('published', $this->row($id)['status']);

        return $id;
    }

    private function addPhotosLinks(Crawler $page, string $id): int
    {
        return $page->selectLink('Add photos')->reduce(static fn (Crawler $a): bool => self::editPath($id) === $a->attr('href'))->count();
    }

    /** @return iterable<string, array{string}> */
    public static function publishedFrom(): iterable
    {
        yield 'from /sell' => ['sell'];
        yield 'from the edit page' => ['edit'];
    }

    #[DataProvider('publishedFrom')]
    public function testPublishingWithoutPhotosOffersAddPhotosOnce(string $from): void
    {
        $id = $this->publish($from, $this->signIn());

        $page = $this->client->followRedirect();
        self::assertSame(1, $this->addPhotosLinks($page, $id));
        self::assertCount(0, $page->filter('article.listing a[href="'.self::editPath($id).'"]'));

        self::assertSame(0, $this->addPhotosLinks($this->client->request('GET', '/listings/'.$id), $id), 'Reloading.');
    }

    /** The link travels as a flash of its own type: no other page prints it, nor eats it. */
    #[DataProvider('publishedFrom')]
    public function testAnotherPageInBetweenNeitherPrintsTheIdNorLosesTheLink(string $from): void
    {
        $id = $this->publish($from, $this->signIn());

        foreach (['/browse', '/sell/drafts'] as $other) {
            $page = $this->client->request('GET', $other);
            self::assertResponseIsSuccessful();
            foreach ($page->filter('.flash')->each(static fn (Crawler $p): string => $p->outerHtml()) as $flash) {
                self::assertStringNotContainsString($id, $flash, $other);
            }
            self::assertCount(0, $page->filter('.flash-add-photos'), $other);
        }

        self::assertSame(1, $this->addPhotosLinks($this->client->request('GET', '/listings/'.$id), $id));
    }

    public function testAnAdminPageDoesNotPrintTheIdEither(): void
    {
        $ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'ann@example.com', self::PASSWORD);
        $id = $this->publish('sell', $ann);

        $page = $this->client->request('GET', '/admin/listings');

        self::assertResponseIsSuccessful();
        foreach ($page->filter('.flash')->each(static fn (Crawler $p): string => $p->outerHtml()) as $flash) {
            self::assertStringNotContainsString($id, $flash);
        }
        self::assertSame(1, $this->addPhotosLinks($this->client->request('GET', '/listings/'.$id), $id));
    }

    public function testPublishingWithPhotosOffersNoLink(): void
    {
        $id = $this->publish('edit', $this->signIn(), photos: 1);

        self::assertSame(0, $this->addPhotosLinks($this->client->followRedirect(), $id));
    }

    public function testAnotherVisitorSeesNoLink(): void
    {
        $id = $this->publish('sell', $this->signIn());

        $this->client->getCookieJar()->clear();
        self::assertSame(0, $this->addPhotosLinks($this->client->request('GET', '/listings/'.$id), $id));
        $this->signIn('bob@example.com');
        self::assertSame(0, $this->addPhotosLinks($this->client->request('GET', '/listings/'.$id), $id));
    }

    // ---------------------------------------------------------------- AC-12 ("Your listings")

    public function testYourListingsShowsTheCoverThumbnailInTwoStatements(): void
    {
        $ann = $this->signIn();
        $with = $this->listingOf($ann, 'published')->id()->toString();
        $keys = [self::newKey(), self::newKey()];
        $this->writeKeys($with, $keys, 640, 480);
        $without = $this->listingOf($ann)->id()->toString();
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $page = $this->client->request('GET', '/sell/drafts');
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        $rows = $page->filter('li.draft');
        self::assertCount(2, $rows);
        $row = static fn (string $id): Crawler => $rows->reduce(static fn (Crawler $li): bool => $li->filter('a[href="/sell/drafts/'.$id.'/edit"]')->count() > 0);
        $img = $row($with)->filter('img');
        self::assertCount(1, $img);
        self::assertSame(
            ['/media/listings/'.$keys[0].'-thumb.webp', '', '640', '480', 'lazy'],
            [$img->attr('src'), $img->attr('alt'), $img->attr('width'), $img->attr('height'), $img->attr('loading')],
        );
        self::assertCount(0, $row($without)->filter('img'));
        self::assertCount(2, array_filter($sql, static fn (string $q): bool => !str_contains($q, 'identity_user')), implode("\n", $sql));
    }
}
