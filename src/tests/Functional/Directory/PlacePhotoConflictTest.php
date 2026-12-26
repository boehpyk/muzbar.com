<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Application\Directory\Handler\AddPhotoHandler;
use App\Domain\Directory\Port\PhotoFiles;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\Photo;
use App\Domain\Identity\Entity\User;
use App\Infrastructure\Directory\Media\PlacePhotoFiles;
use App\Infrastructure\Media\MediaStore;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\PlacePhotoRows;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * place-photos AC-19, AC-20 and AC-22 over HTTP. "Another request" commits between this request's load
 * and its flush: a raw statement that bumps `version`, fired on the next flush (MyPlacesTest's
 * `anotherWindowSavesFirst()`).
 */
final class PlacePhotoConflictTest extends WebTestCase
{
    use BuildsImages;
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use PlacePhotoRows;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string RACED_ADD = 'This place was changed at the same moment. Check the photos below and add yours again if it is missing.';
    private const string RACED = 'This place was changed at the same moment. Check the photos below and try again.';
    private const string ADMIN_RACED = 'This place was changed at the same moment. Check it and try again.';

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
        parent::tearDown();
    }

    private function annsPlace(): string
    {
        return DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->published()->create()->id()->toString();
    }

    private function signInAsAnn(): void
    {
        $this->signInThroughTheLoginForm($this->client, 'ann@example.com', self::PASSWORD);
    }

    private function signInAsAda(): void
    {
        $this->registerUserWithKnownCredentials('ada@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'ada@example.com', self::PASSWORD);
    }

    private function onNextFlush(\Closure $otherRequest): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getEventManager()->addEventListener([Events::onFlush], new class($otherRequest) {
            private bool $fired = false;

            public function __construct(private readonly \Closure $act)
            {
            }

            public function onFlush(): void
            {
                if (!$this->fired) {
                    $this->fired = true;
                    ($this->act)();
                }
            }
        });
    }

    private function upload(string $id): void
    {
        $token = $this->client->request('GET', '/my-places/'.$id.'/edit')->filter('input[name="place_photo_form[_token]"]')->attr('value');
        $path = self::sourceFile(self::plain(60, 40), 'photo.jpg');
        $this->client->request('POST', '/my-places/'.$id.'/photos', ['place_photo_form' => ['_token' => $token]], ['place_photo_form' => ['file' => new UploadedFile($path, 'photo.jpg', null, null, true)]]);
    }

    private function post(string $path, string $tokenId): void
    {
        $this->client->request('POST', $path, ['_token' => $this->mintCsrfToken($this->client, $tokenId)]);
    }

    private function flash(): string
    {
        return $this->client->followRedirect()->filter('.flash')->text('');
    }

    private static function logFile(): string
    {
        $dir = self::getContainer()->getParameter('kernel.logs_dir');

        return $dir.'/test.log';
    }

    private static function logSize(): int
    {
        clearstatcache();

        return is_file(self::logFile()) ? (int) filesize(self::logFile()) : 0;
    }

    private function assertNothingLoggedSince(int $offset): void
    {
        self::assertSame('', is_file(self::logFile()) ? (string) file_get_contents(self::logFile(), false, null, $offset) : '');
        self::assertSame([], $this->sentryEvents());
    }

    /** Without this, the "nothing logged" assertions could pass against a log nobody writes. */
    public function testControlAnErrorRecordReachesTheLogFileAndSentry(): void
    {
        $offset = self::logSize();
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(LoggerInterface::class, $logger);

        $logger->error('control-marker-9931');

        self::assertStringContainsString('control-marker-9931', (string) file_get_contents(self::logFile(), false, null, $offset));
        self::assertNotSame([], $this->sentryEvents());
    }

    // ---------------------------------------------------------------- AC-19

    public function testAnOvertakenUploadIsAFlashedRedirectThatLosesNothingAndKeepsItsFiles(): void
    {
        $id = $this->annsPlace();
        $keys = $this->givePhotos($id, 1);
        $this->signInAsAnn();
        $offset = self::logSize();
        $winner = self::newKey();
        self::writeFiles($winner);
        $this->onNextFlush(fn () => $this->writePhotos($id, [...$keys, $winner], bump: true));

        $this->upload($id);

        self::assertResponseRedirects('/my-places/'.$id.'/edit', 303);
        $this->assertNothingLoggedSince($offset);
        self::assertSame([...$keys, $winner], $this->keysOf($id));
        self::assertCount(6, self::placeFiles(), 'The two listed photos, and the upload\'s two files for the sweep.');
        self::assertStringContainsString(self::RACED_ADD, $this->flash());
    }

    public function testWithNinePhotosTwoUploadsInTheWindowEndWithExactlyTen(): void
    {
        $id = $this->annsPlace();
        $keys = $this->givePhotos($id, 9);
        $this->signInAsAnn();
        $winner = self::newKey();
        self::writeFiles($winner);
        $this->onNextFlush(fn () => $this->writePhotos($id, [...$keys, $winner], bump: true));

        $this->upload($id);

        self::assertResponseRedirects('/my-places/'.$id.'/edit', 303);
        self::assertSame([...$keys, $winner], $this->keysOf($id));
    }

    // ---------------------------------------------------------------- AC-20

    /** @return iterable<string, array{string}> */
    public static function writes(): iterable
    {
        yield 'remove' => ['remove'];
        yield 'make cover' => ['cover'];
        yield 'admin removal' => ['admin'];
    }

    #[DataProvider('writes')]
    public function testAnOvertakenPhotoWriteIsAnErrorFlashThatWritesNothingAndDeletesNoFile(string $write): void
    {
        $id = $this->annsPlace();
        $keys = $this->givePhotos($id, 3);
        'admin' === $write ? $this->signInAsAda() : $this->signInAsAnn();
        $offset = self::logSize();
        $this->onNextFlush(fn () => $this->db->executeStatement('UPDATE directory_service_provider SET version = version + 1 WHERE id = ?', [$id]));

        match ($write) {
            'remove' => $this->post('/my-places/'.$id.'/photos/'.$keys[1].'/remove', 'remove-place-photo-'.$keys[1]),
            'cover' => $this->post('/my-places/'.$id.'/photos/'.$keys[1].'/cover', 'cover-place-photo-'.$keys[1]),
            default => $this->post('/admin/places/'.$id.'/photos/'.$keys[1].'/remove', 'remove-place-photo-'.$keys[1]),
        };

        self::assertResponseRedirects('admin' === $write ? '/admin/places/'.$id : '/my-places/'.$id.'/edit', 303);
        $this->assertNothingLoggedSince($offset);
        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
        self::assertStringContainsString('admin' === $write ? self::ADMIN_RACED : self::RACED, $this->flash());
    }

    public function testATakeDownOvertakenByAnUploadIsToldToTryAgainAndTheUploadStays(): void
    {
        $id = $this->annsPlace();
        $this->signInAsAda();
        $offset = self::logSize();
        $key = self::newKey();
        self::writeFiles($key);
        $this->onNextFlush(fn () => $this->writePhotos($id, [$key], bump: true));

        $this->post('/admin/places/'.$id.'/take-down', 'take-down-place-'.$id);

        self::assertResponseRedirects('/admin/places/'.$id, 303);
        $this->assertNothingLoggedSince($offset);
        self::assertSame([$key], $this->keysOf($id));
        self::assertSame('published', $this->db->fetchOne('SELECT status FROM directory_service_provider WHERE id = ?', [$id]));
        self::assertStringContainsString(self::ADMIN_RACED, $this->flash());
    }

    public function testAPlaceFormSaveOvertakenByAPhotoIsA409WithTheTypedInputAndThePhotoStays(): void
    {
        $id = $this->annsPlace();
        $this->signInAsAnn();
        $token = $this->client->request('GET', '/my-places/'.$id.'/edit')->filter('input[name="service_provider_form[_token]"]')->attr('value');
        $offset = self::logSize();
        $key = self::newKey();
        self::writeFiles($key);
        $this->onNextFlush(fn () => $this->writePhotos($id, [$key], bump: true));

        $page = $this->client->request('POST', '/my-places/'.$id.'/edit', ['service_provider_form' => [
            'kind' => 'studio', 'name' => 'Typed While Uploading', 'description' => '', 'address' => 'Gatan 1', 'latitude' => '1', 'longitude' => '1',
            'phone' => '', 'telegram' => '', 'website' => '', 'save' => '', '_token' => $token,
        ]]);

        self::assertResponseStatusCodeSame(409);
        self::assertSame('Typed While Uploading', $page->filter('input[name="service_provider_form[name]"]')->attr('value'));
        self::assertCount(1, $page->filter('input[name="place_photo_form[_token]"]'), 'The Photos section is still there.');
        $this->assertNothingLoggedSince($offset);
        self::assertSame([$key], $this->keysOf($id));
        self::assertSame('Sound Garage', $this->db->fetchOne('SELECT name FROM directory_service_provider WHERE id = ?', [$id]));
    }

    // ---------------------------------------------------------------- AC-22

    /** Runs `$meanwhile` after the real adapter has stored the files, as a slow decode would allow. */
    private function duringDecoding(\Closure $meanwhile): void
    {
        $real = new PlacePhotoFiles(new MediaStore(self::mediaDir(), new NullLogger()), $this->db);
        $repository = self::getContainer()->get(ServiceProviderRepository::class);
        self::assertInstanceOf(ServiceProviderRepository::class, $repository);
        $slow = new class($real, $meanwhile) implements PhotoFiles {
            public function __construct(private readonly PhotoFiles $real, private readonly \Closure $meanwhile)
            {
            }

            public function keep(string $uploadedFile): Photo
            {
                $photo = $this->real->keep($uploadedFile);
                ($this->meanwhile)();

                return $photo;
            }

            public function discard(Photo ...$photos): void
            {
                $this->real->discard(...$photos);
            }
        };
        self::getContainer()->set(AddPhotoHandler::class, new AddPhotoHandler($repository, $slow));
    }

    public function testAPlaceThatFilledUpWhileThePictureWasDecodedSaysAtMostTenAndKeepsNoNewFile(): void
    {
        $id = $this->annsPlace();
        $keys = $this->givePhotos($id, 9);
        $winner = self::newKey();
        $this->duringDecoding(function () use ($id, $keys, $winner): void {
            self::writeFiles($winner);
            $this->writePhotos($id, [...$keys, $winner], bump: true);
        });
        $this->signInAsAnn();

        $this->upload($id);

        self::assertResponseRedirects('/my-places/'.$id.'/edit', 303);
        self::assertSame(self::filesFor($winner, ...$keys), self::placeFiles());
        self::assertStringContainsString('A place can have at most 10 photos. Remove one first.', $this->flash());
    }

    public function testAPlaceErasedWhileThePictureWasDecodedIsA404AndKeepsNoNewFile(): void
    {
        $id = $this->annsPlace();
        $this->duringDecoding(fn () => $this->db->executeStatement('DELETE FROM directory_service_provider WHERE id = ?', [$id]));
        $this->signInAsAnn();

        $this->upload($id);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], self::placeFiles());
    }
}
