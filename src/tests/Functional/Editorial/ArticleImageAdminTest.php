<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Infrastructure\Editorial\Persistence\Doctrine\DoctrineArticleRepository;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Fixture\RacingArticleRepository;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Uid\Uuid;

/**
 * article-header-image AC-9 … AC-14 and AC-18 over HTTP: real database, real GD, real files under
 * `var/media-test/`. Uploads stay tiny, because CI's PHP has the stock 2 MB limit.
 */
final class ArticleImageAdminTest extends WebTestCase
{
    use BuildsImages;
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';
    private const string UNUSABLE = 'Use a JPEG, PNG or WebP picture. Animated pictures are not supported.';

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

    private function signIn(string $email = 'ada@example.com', bool $admin = true): void
    {
        $this->registerUserWithKnownCredentials($email, self::PASSWORD, verified: true, admin: $admin);
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);
    }

    private static function editPath(string $id): string
    {
        return '/admin/articles/'.$id.'/edit';
    }

    private static function upload(string $bytes, string $name = 'photo.jpg', string $claimedType = 'image/jpeg'): UploadedFile
    {
        // Test mode: the pathname reaches the form as an accepted upload.
        return new UploadedFile(self::sourceFile($bytes, $name), $name, $claimedType, null, true);
    }

    private function send(string $id, ?UploadedFile $file, string $alt = 'A red guitar'): Crawler
    {
        $token = (string) $this->client->request('GET', self::editPath($id))->filter('input[name="article_image_form[_token]"]')->attr('value');

        return $this->client->request(
            'POST',
            '/admin/articles/'.$id.'/image',
            ['article_image_form' => ['alt' => $alt, 'save' => '', '_token' => $token]],
            null === $file ? [] : ['article_image_form' => ['file' => $file]],
        );
    }

    private function remove(string $id): void
    {
        $page = $this->client->request('GET', self::editPath($id));
        $this->client->submit($page->selectButton('Remove picture')->form());
    }

    /** @return array{key: string, width: int, height: int, alt: string}|null */
    private function image(string $id): ?array
    {
        $json = $this->db->fetchOne('SELECT header_image FROM editorial_article WHERE id = ?', [$id]);
        if (!\is_string($json)) {
            return null;
        }

        /** @var array{key: string, width: int, height: int, alt: string} $image */
        $image = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return $image;
    }

    private function keyOf(string $id): string
    {
        $image = $this->image($id);
        self::assertNotNull($image, 'No picture stored.');

        return $image['key'];
    }

    /** @return list<array<string, mixed>> */
    private function table(): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM editorial_article ORDER BY id');
    }

    private function rowText(Crawler $page, string $field): string
    {
        $widget = $page->filter('[id="article_image_form_'.$field.'"]');
        self::assertCount(1, $widget, 'No widget for '.$field);

        return (string) preg_replace('/\s+/', ' ', $widget->ancestors()->first()->text());
    }

    /** @return iterable<string, array{string}> */
    public static function statuses(): iterable
    {
        yield 'draft' => ['draft'];
        yield 'published' => ['published'];
        yield 'unpublished' => ['unpublished'];
    }

    private function article(string $status = 'draft'): string
    {
        $factory = ArticleFactory::new()->slugged('store');
        $factory = match ($status) {
            'published' => $factory->published(),
            'unpublished' => $factory->unpublished(),
            default => $factory,
        };

        return $factory->create()->id()->toString();
    }

    private function publicSource(): ?string
    {
        $page = $this->client->request('GET', '/news/store');
        $img = $page->filter('article.article img');

        return 0 === $img->count() ? null : $img->attr('src');
    }

    // ---------------------------------------------------------------- AC-9

    #[DataProvider('statuses')]
    public function testSetReplaceRedescribeAndRemove(string $status): void
    {
        $this->signIn();
        $id = $this->article($status);
        $before = $this->table();
        $published = 'published' === $status;

        $this->send($id, self::upload(self::plain(120, 80)));
        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects(self::editPath($id));
        $first = $this->keyOf($id);
        self::assertSame(['key' => $first, 'alt' => 'A red guitar', 'width' => 120, 'height' => 80], array_replace(['key' => '', 'alt' => '', 'width' => 0, 'height' => 0], (array) $this->image($id)));
        self::assertSame(self::filesOf($first), self::storedFiles());
        $preview = $this->client->followRedirect()->filter('img[src="/media/articles/'.$first.'-thumb.webp"]');
        self::assertCount(1, $preview);
        self::assertSame($published ? '/media/articles/'.$first.'-large.webp' : null, $this->publicSource());

        $this->send($id, self::upload(self::plain(60, 90, 'png'), 'other.png', 'image/png'));
        self::assertResponseStatusCodeSame(303);
        $second = $this->keyOf($id);
        self::assertNotSame($first, $second);
        self::assertSame(self::filesOf($second), self::storedFiles(), 'The first two files are gone.');
        self::assertSame($published ? '/media/articles/'.$second.'-large.webp' : null, $this->publicSource());

        $large = self::mediaDir().'/articles/'.$second.'-large.webp';
        touch($large, 1_000_000);
        $this->send($id, null, 'Another description');
        self::assertResponseStatusCodeSame(303);
        self::assertSame($second, $this->keyOf($id));
        self::assertSame('Another description', $this->image($id)['alt'] ?? null);
        clearstatcache();
        self::assertSame(self::filesOf($second), self::storedFiles());
        self::assertSame(1_000_000, filemtime($large), 'No file was touched.');

        $this->remove($id);
        self::assertResponseStatusCodeSame(303);
        self::assertNull($this->image($id));
        self::assertSame([], self::storedFiles());
        self::assertNull($this->publicSource());

        // E-15: everything but the picture is as it was.
        self::assertSame($before, $this->table());
    }

    public function testTheContentDecidesNotTheClientsNameOrType(): void
    {
        $this->signIn();
        $id = $this->article();

        $this->send($id, self::upload(self::plain(20, 20, 'png'), 'notes.txt', 'text/plain'));

        self::assertResponseStatusCodeSame(303);
        self::assertSame(self::filesOf($this->keyOf($id)), self::storedFiles());
    }

    // ---------------------------------------------------------------- AC-10

    /** @return iterable<string, array{string|null, string, string, string}> bytes, alt, field, message */
    public static function refusals(): iterable
    {
        yield 'no file and no current picture' => [null, 'A red guitar', 'file', 'Choose a picture.'];
        yield 'blank alt text' => [self::plain(20, 20), '   ', 'alt', 'Describe the picture.'];
        yield 'a text file claiming to be a JPEG' => ['words', 'A red guitar', 'file', self::UNUSABLE];
        yield 'a GIF' => [self::plain(20, 20, 'gif'), 'A red guitar', 'file', self::UNUSABLE];
        yield 'an animated WebP' => [self::animatedWebp(), 'A red guitar', 'file', self::UNUSABLE];
        yield 'an unreadable picture' => [substr(self::plain(20, 20, 'png'), 0, 40), 'A red guitar', 'file', self::UNUSABLE];
        yield 'too many pixels' => [self::pngClaiming(5001, 5000), 'A red guitar', 'file', '25 megapixels'];
    }

    #[DataProvider('refusals')]
    public function testARefusalIs422OnItsFieldKeepsTheAltTextAndChangesNothing(?string $bytes, string $alt, string $field, string $message): void
    {
        $this->signIn();
        $id = $this->article();
        $before = $this->table();

        $page = $this->send($id, null === $bytes ? null : self::upload($bytes), $alt);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($message, $this->rowText($page, $field));
        self::assertSame($alt, $page->filter('#article_image_form_alt')->attr('value'));
        self::assertSame($before, $this->table());
        self::assertSame([], self::storedFiles());
    }

    public function testARefusedReplacementKeepsTheCurrentPicture(): void
    {
        $this->signIn();
        $id = $this->article();
        $this->send($id, self::upload(self::plain(30, 20)));
        $key = $this->keyOf($id);

        $page = $this->send($id, self::upload('words'), 'New words');

        self::assertResponseStatusCodeSame(422);
        self::assertSame($key, $this->keyOf($id));
        self::assertSame(self::filesOf($key), self::storedFiles());
        self::assertCount(1, $page->filter('img[src="/media/articles/'.$key.'-thumb.webp"]'));
    }

    public function testAFileOverPhpsUploadLimitIs422OnTheFileField(): void
    {
        $this->signIn();
        $id = $this->article();
        $limit = (int) UploadedFile::getMaxFilesize();

        $page = $this->send($id, self::upload(str_repeat('x', $limit + 1)));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('too large', $this->rowText($page, 'file'));
        self::assertSame([], self::storedFiles());
    }

    // ---------------------------------------------------------------- AC-11

    public function testAPostOverPostMaxSizeIs422TooLargeAndNotACsrfError(): void
    {
        $this->signIn();
        $id = $this->article();

        // PHP delivers such a request with no fields and no files.
        $page = $this->client->request('POST', '/admin/articles/'.$id.'/image', server: [
            'CONTENT_TYPE' => 'multipart/form-data; boundary=x',
            'CONTENT_LENGTH' => (string) (64 * 1024 * 1024),
        ]);

        self::assertResponseStatusCodeSame(422);
        $text = $page->filter('body')->text();
        self::assertStringContainsString('too large', $text);
        self::assertStringNotContainsString('CSRF', $text);
    }

    // ---------------------------------------------------------------- AC-12

    private function saveArticle(string $id, string $slug, string $button = 'save'): Crawler
    {
        $token = (string) $this->client->request('GET', self::editPath($id))->filter('input[name="article_form[_token]"]')->attr('value');

        return $this->client->request('POST', self::editPath($id), ['article_form' => ['title' => 'Revised', 'slug' => $slug, 'lede' => 'A lede.', 'text' => 'Text.', $button => '', '_token' => $token]]);
    }

    public function testSavingAndPublishingTheArticleKeepsThePictureAndItsFormHasNoFileInput(): void
    {
        $this->signIn();
        $id = $this->article();
        $this->send($id, self::upload(self::plain(30, 20)));
        $image = $this->image($id);

        foreach (['save', 'publish'] as $button) {
            $this->saveArticle($id, 'store', $button);
            self::assertResponseStatusCodeSame(303);
            self::assertSame($image, $this->image($id), $button);
        }

        $page = $this->client->request('GET', self::editPath($id));
        $articleForm = $page->filterXPath('//form[.//*[@id="article_form_title"]]');
        self::assertCount(1, $articleForm);
        self::assertCount(0, $articleForm->filter('input[type="file"]'));
        self::assertCount(2, $page->filter('input[type="file"]'), 'The header image and a picture for the text.');
        self::assertCount(1, $page->filter('form[name="article_image_form"] input[type="file"]'), 'The header image has its own form.');
        self::assertCount(1, $page->filter('form[name="article_body_picture_form"] input[type="file"]'), 'A picture for the text has its own form.');
    }

    public function testASlugTakenAtTheUniqueIndexStillShowsTheCurrentPicture(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::getContainer()->set(DoctrineArticleRepository::class, new RacingArticleRepository(new DoctrineArticleRepository($em), function (): void {
            $this->db->executeStatement(
                "INSERT INTO editorial_article (id, kind, title, slug, lede, text, subjects, status) VALUES (?, 'news', 'Other', 'taken', 'L', 'T', '{\"brands\": [], \"models\": []}', 'draft')",
                [Uuid::v7()->toRfc4122()],
            );
        }));

        $this->signIn();
        $id = $this->article();
        $this->send($id, self::upload(self::plain(30, 20)));
        $key = $this->keyOf($id);

        $page = $this->saveArticle($id, 'taken');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('already used', $page->filter('body')->text());
        self::assertCount(1, $page->filter('img[src="/media/articles/'.$key.'-thumb.webp"]'));
    }

    // ---------------------------------------------------------------- AC-13

    /** @return iterable<string, array{string}> */
    public static function newRoutes(): iterable
    {
        yield 'upload' => ['/image'];
        yield 'remove' => ['/image/remove'];
    }

    /** An article with a picture on disk, set up without a session. */
    private function illustrated(): string
    {
        $key = str_repeat('a', 32);
        mkdir(self::mediaDir().'/articles', 0o755, true);
        foreach (self::filesOf($key) as $name) {
            file_put_contents(self::mediaDir().'/articles/'.$name, 'x');
        }

        return ArticleFactory::new()->illustrated($key)->create()->id()->toString();
    }

    private function assertUntouched(string $id): void
    {
        self::assertSame(str_repeat('a', 32), $this->keyOf($id));
        self::assertSame(self::filesOf(str_repeat('a', 32)), self::storedFiles());
    }

    #[DataProvider('newRoutes')]
    public function testAnonymousIsSentToLogin(string $route): void
    {
        $id = $this->illustrated();

        $this->client->request('POST', '/admin/articles/'.$id.$route);

        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
        $this->assertUntouched($id);
    }

    #[DataProvider('newRoutes')]
    public function testAMemberIsForbidden(string $route): void
    {
        $id = $this->illustrated();
        $this->signIn('bob@example.com', false);
        $token = $this->mintCsrfToken($this->client, 'remove-article-image-'.$id);

        $this->client->request('POST', '/admin/articles/'.$id.$route, ['_token' => $token]);

        self::assertResponseStatusCodeSame(403);
        $this->assertUntouched($id);
    }

    public function testABadCsrfTokenIs422OnUploadAnd403OnRemoveAndChangesNothing(): void
    {
        $this->signIn();
        $id = $this->illustrated();

        $this->client->request('POST', '/admin/articles/'.$id.'/image', ['article_image_form' => ['alt' => 'x', '_token' => 'forged']], ['article_image_form' => ['file' => self::upload(self::plain(20, 20))]]);
        self::assertResponseStatusCodeSame(422);
        $this->assertUntouched($id);

        $this->client->request('POST', '/admin/articles/'.$id.'/image/remove', ['_token' => 'forged']);
        self::assertResponseStatusCodeSame(403);
        $this->assertUntouched($id);
    }

    #[DataProvider('newRoutes')]
    public function testAnUnknownIdIs404(string $route): void
    {
        $this->signIn();
        $token = $this->mintCsrfToken($this->client, 'remove-article-image-'.self::UNKNOWN_ID);

        $this->client->request('POST', '/admin/articles/'.self::UNKNOWN_ID.$route, ['_token' => $token]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame([], self::storedFiles());
    }

    #[DataProvider('newRoutes')]
    public function testGetIs405(string $route): void
    {
        $this->signIn();
        $id = $this->illustrated();

        $this->client->request('GET', '/admin/articles/'.$id.$route);

        self::assertResponseStatusCodeSame(405);
        $this->assertUntouched($id);
    }

    public function testNoGetWritesARowOrAFile(): void
    {
        $this->signIn();
        $id = $this->illustrated();
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            foreach (['/edit', '/image', '/image/remove'] as $route) {
                $this->client->request('GET', '/admin/articles/'.$id.$route);
            }
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertSame([], preg_grep('/^\s*(INSERT|UPDATE|DELETE)\b/i', $sql));
        $this->assertUntouched($id);
    }

    // ---------------------------------------------------------------- AC-14

    #[DataProvider('statuses')]
    public function testDeletingADraftDeletesItsFilesAndARefusedDeleteDeletesNothing(string $status): void
    {
        $this->signIn();
        $id = $this->article($status);
        $this->send($id, self::upload(self::plain(30, 20)));
        $key = $this->keyOf($id);
        $token = $this->mintCsrfToken($this->client, 'delete-article-'.$id);

        $this->client->request('POST', '/admin/articles/'.$id.'/delete', ['_token' => $token]);

        self::assertResponseStatusCodeSame(303);
        $draft = 'draft' === $status;
        self::assertSame($draft ? [] : self::filesOf($key), self::storedFiles());
        self::assertCount($draft ? 0 : 1, $this->table());
    }

    // ---------------------------------------------------------------- AC-18, failure contract

    public function testAnOldFileThatCannotBeDeletedStillSucceedsWithOneWarning(): void
    {
        $logger = new RecordingLogger();
        self::getContainer()->set('monolog.logger.media', $logger);
        $this->signIn();
        $id = $this->article();
        $this->send($id, self::upload(self::plain(30, 20)));
        $old = $this->keyOf($id);
        // The tests run as root, which `chmod` does not stop: `unlink()` cannot remove a directory.
        $stuck = self::mediaDir().'/articles/'.$old.'-large.webp';
        unlink($stuck);
        mkdir($stuck.'/inside', 0o755, true);

        $this->send($id, self::upload(self::plain(40, 20)));

        self::assertResponseStatusCodeSame(303);
        $new = $this->keyOf($id);
        self::assertNotSame($old, $new);
        self::assertDirectoryExists($stuck);
        self::assertFileDoesNotExist(self::mediaDir().'/articles/'.$old.'-thumb.webp');
        self::assertSame(['warning'], array_column($logger->all(), 'level'));
    }

    public function testAVolumeThatCannotBeWrittenIs500ReportedAndLeavesTheArticleUnchanged(): void
    {
        $this->signIn();
        $id = $this->article();
        $before = $this->table();
        // A file where the directory should be: nothing can be written under it.
        mkdir(self::mediaDir(), 0o755, true);
        file_put_contents(self::mediaDir().'/articles', 'not a directory');

        $this->send($id, self::upload(self::plain(30, 20)));

        self::assertResponseStatusCodeSame(500);
        self::assertSame($before, $this->table());
        self::assertNotSame([], $this->sentryEvents());
    }
}
