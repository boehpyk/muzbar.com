<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Domain\Identity\Entity\User;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\BuildsTheValuesTree;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\HandlesListingPhotos;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\ShowsPlacePhotos;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * multi-file-upload AC-13 … AC-16: what `photo_upload_controller.js` relies on, on both edit pages. It
 * proves the server's side of the contract, not the script. Labels, help text, the flash sentences and
 * the rendered form's single upload are `ListingPhotoSellerTest`'s and `PlacePhotoOwnerTest`'s.
 */
final class PhotoUploadContractTest extends WebTestCase
{
    use BuildsImages;
    use BuildsTheValuesTree;
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use HandlesListingPhotos, ShowsPlacePhotos {
        ShowsPlacePhotos::newKey insteadof HandlesListingPhotos;
        ShowsPlacePhotos::writeFiles insteadof HandlesListingPhotos;
        ShowsPlacePhotos::givePhotos insteadof HandlesListingPhotos;
        ShowsPlacePhotos::filesFor insteadof HandlesListingPhotos;
        ShowsPlacePhotos::keysOf insteadof HandlesListingPhotos;
        HandlesListingPhotos::keysOf as listingKeysOf;
    }
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string EMAIL = 'ann@example.com';
    private const string BODY = '[data-photo-upload-target="body"]';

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

    private function owner(): User
    {
        return $this->registerUserWithKnownCredentials(self::EMAIL, self::PASSWORD, verified: true);
    }

    private function signIn(): User
    {
        $user = $this->owner();
        $this->signInThroughTheLoginForm($this->client, self::EMAIL, self::PASSWORD);

        return $user;
    }

    /** @return string the id of a new listing or place of `$owner`, holding `$photos` photos */
    private function subject(string $kind, User $owner, int $photos = 0): string
    {
        $id = 'place' === $kind
            ? DirectoryFactory::new()->ownedBy($owner->id()->toString())->create()->id()->toString()
            : ListingFactory::new()->soldBy($owner)->inCategory($this->electric)->create()->id()->toString();
        $this->setPhotos($kind, $id, $photos);

        return $id;
    }

    private static function editPath(string $kind, string $id): string
    {
        return ('place' === $kind ? '/my-places/' : '/sell/drafts/').$id.'/edit';
    }

    private static function addPath(string $kind, string $id): string
    {
        return ('place' === $kind ? '/my-places/' : '/sell/drafts/').$id.'/photos';
    }

    private static function formName(string $kind): string
    {
        return $kind.'_photo_form';
    }

    private static function upload(string $bytes): UploadedFile
    {
        return new UploadedFile(self::sourceFile($bytes, 'photo.jpg'), 'photo.jpg', 'image/jpeg', null, true);
    }

    /**
     * Sends one file with the values of an already rendered form and follows the 303.
     *
     * @param array<mixed> $values
     */
    private function answerTo(string $kind, string $id, array $values, string $bytes): Crawler
    {
        $this->client->request('POST', self::addPath($kind, $id), $values, [self::formName($kind) => ['file' => self::upload($bytes)]]);
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::editPath($kind, $id));
        $page = $this->client->followRedirect();
        self::assertResponseIsSuccessful();

        return $page;
    }

    /** @return array<mixed> the fields and token of the upload form on a freshly rendered edit page */
    private function renderedForm(string $kind, string $id): array
    {
        $page = $this->client->request('GET', self::editPath($kind, $id));

        return $page->selectButton('Add photo')->form()->getPhpValues();
    }

    /** @return list<string> */
    private function thumbsStored(string $kind, string $id): array
    {
        $keys = 'place' === $kind ? $this->keysOf($id) : $this->listingKeysOf($id);
        $directory = 'place' === $kind ? 'places' : 'listings';

        return array_map(static fn (string $key): string => '/media/'.$directory.'/'.$key.'-thumb.webp', $keys);
    }

    private function setPhotos(string $kind, string $id, int $count): void
    {
        if ('place' === $kind) {
            $this->givePhotos($id, $count);

            return;
        }

        $this->writeKeys($id, array_map(static fn (): string => self::newKey(), 0 === $count ? [] : range(1, $count)));
    }

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        yield 'listing' => ['listing'];
        yield 'place' => ['place'];
    }

    // ---------------------------------------------------------------- AC-13 and the markup the script needs

    #[DataProvider('pages')]
    public function testTheServedFileInputTakesOneFileSoNothingIsLostWithoutJavaScript(string $kind): void
    {
        $id = $this->subject($kind, $this->signIn());

        $page = $this->client->request('GET', self::editPath($kind, $id));

        $input = $page->filter('section.photo-manager input[type="file"]');
        self::assertCount(1, $input);
        self::assertNull($input->attr('multiple'), 'Without the script PHP would keep only the last file.');
        self::assertSame(self::formName($kind).'[file]', $input->attr('name'));
    }

    #[DataProvider('pages')]
    public function testTheHeadingAndTheLiveReportStandOutsideTheSwappedBody(string $kind): void
    {
        $id = $this->subject($kind, $this->signIn(), 1);

        $page = $this->client->request('GET', self::editPath($kind, $id));

        $section = $page->filter('section.photo-manager[data-controller="photo-upload"]');
        self::assertCount(1, $section);
        self::assertCount(1, $page->filter(self::BODY));
        self::assertCount(1, $section->filter(self::BODY));
        self::assertCount(1, $section->filter('h2[tabindex="-1"][data-photo-upload-target="heading"]'));
        self::assertCount(1, $section->filter('[aria-live="polite"] [data-photo-upload-target="progress"]'));
        self::assertCount(1, $section->filter('[aria-live="polite"] ul[data-photo-upload-target="failures"]'));
        $inside = $section->filter(self::BODY);
        self::assertCount(0, $inside->filter('h2, [aria-live], [data-photo-upload-target="progress"], [data-photo-upload-target="failures"]'), 'The swap would take the report with it.');
        self::assertCount(1, $inside->filter('ol img'));
        self::assertCount(1, $inside->filter('form input[type="file"]'));
    }

    // ---------------------------------------------------------------- AC-14 (one answer, one flash)

    /** @return iterable<string, array{string, int, string, string}> page, photos before, outcome flash, bytes */
    public static function answers(): iterable
    {
        foreach (['listing' => 5, 'place' => 10] as $kind => $max) {
            yield $kind.', added' => [$kind, 1, 'success', self::plain(120, 80)];
            yield $kind.', refused file' => [$kind, 1, 'error', 'words'];
            yield $kind.', full' => [$kind, $max, 'error', self::plain(20, 20)];
        }
    }

    #[DataProvider('answers')]
    public function testTheAnswerHasOneFlashAndTheStoredPhotosInTheSwappedBody(string $kind, int $before, string $type, string $bytes): void
    {
        $id = $this->subject($kind, $this->signIn());
        $form = $this->renderedForm($kind, $id);
        // Filled after the page was rendered: a full page has no form, so a full answer meets a stale one.
        $this->setPhotos($kind, $id, $before);

        $page = $this->answerTo($kind, $id, $form, $bytes);

        $flashes = $page->filter('.flash-success, .flash-error');
        self::assertCount(1, $flashes);
        self::assertStringContainsString('flash-'.$type, (string) $flashes->attr('class'));
        $body = $page->filter(self::BODY);
        self::assertCount(1, $body);
        self::assertCount(0, $body->filter('.flash'), 'The flash must survive the swap being of the body only.');
        $stored = $this->thumbsStored($kind, $id);
        self::assertCount('success' === $type ? $before + 1 : $before, $stored);
        self::assertSame($stored, self::sources($body->filter('img')));
        $max = 'place' === $kind ? 10 : 5;
        self::assertCount(\count($stored) < $max ? 1 : 0, $body->filter('input[type="file"]'), 'A file input exactly when there is room.');
    }

    // ---------------------------------------------------------------- AC-15 (one page, a whole sequence)

    public function testFiveUploadsWithOneRenderedPageFillAListing(): void
    {
        $id = $this->subject('listing', $this->signIn());
        $form = $this->renderedForm('listing', $id);

        for ($i = 1; $i <= 5; ++$i) {
            $page = $this->answerTo('listing', $id, $form, self::plain(20, 20));
            self::assertCount(1, $page->filter('.flash-success'), 'Upload '.$i);
            self::assertCount(0, $page->filter('.flash-error'), 'Upload '.$i);
        }

        self::assertCount(5, $this->listingKeysOf($id));
        self::assertCount(0, $page->filter(self::BODY.' input[type="file"]'));
    }

    public function testTenUploadsWithOneRenderedPageFillAPlaceWithoutConflictingWithThemselves(): void
    {
        $id = $this->subject('place', $this->signIn());
        $form = $this->renderedForm('place', $id);
        $version = $this->versionOf($id);

        for ($i = 1; $i <= 10; ++$i) {
            $page = $this->answerTo('place', $id, $form, self::plain(20, 20));
            self::assertCount(1, $page->filter('.flash-success'), 'Upload '.$i);
            self::assertCount(0, $page->filter('.flash-error'), 'Upload '.$i);
        }

        self::assertCount(10, $this->keysOf($id));
        self::assertSame($version + 10, $this->versionOf($id));
        self::assertCount(0, $page->filter(self::BODY.' input[type="file"]'));
    }

    // ---------------------------------------------------------------- AC-16 (signed out)

    #[DataProvider('pages')]
    public function testAnUploadWithoutASessionEndsOnTheLoginPageWithoutTheSwappedBody(string $kind): void
    {
        $id = $this->subject($kind, $this->owner());

        $this->client->request('POST', self::addPath($kind, $id), [], [self::formName($kind) => ['file' => self::upload(self::plain(20, 20))]]);
        $page = $this->client->followRedirect();

        self::assertResponseIsSuccessful();
        self::assertSame('/login', $this->client->getRequest()->getPathInfo());
        self::assertCount(0, $page->filter(self::BODY));
        self::assertSame([], $this->thumbsStored($kind, $id));
    }
}
