<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Infrastructure\Editorial\Media\BodyPictures;
use App\Infrastructure\Media\MediaStore;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * article-body-images AC-1, AC-6, AC-8 … AC-11, AC-21 and AC-22 over HTTP: real database, real GD,
 * real files under `var/media-test/`, and the markup `article_picture_controller.js` reads. Uploads
 * stay tiny, because CI's PHP has the stock 2 MB limit.
 */
final class ArticleBodyPictureTest extends WebTestCase
{
    use BuildsImages;
    use ClearsMediaDir;
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string ROUTE = '/admin/articles/pictures';
    private const string FORM = 'article_body_picture_form';
    private const string UNUSABLE = 'Use a JPEG, PNG or WebP picture. Animated pictures are not supported.';
    private const string RULE = 'Describe the picture in 1–200 characters, on one line.';
    private const string SNIPPET = 'input[readonly][data-article-picture-snippet]';
    private const string REFUSAL = 'p[data-article-picture-refusal]';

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

    private static function upload(string $bytes, string $name = 'photo.jpg'): UploadedFile
    {
        // Test mode: the pathname reaches the form as an accepted upload.
        return new UploadedFile(self::sourceFile($bytes, $name), $name, 'image/jpeg', null, true);
    }

    private function token(): string
    {
        return (string) $this->client->request('GET', '/admin/articles/new')->filter('input[name="'.self::FORM.'[_token]"]')->attr('value');
    }

    private function send(?UploadedFile $file, string $alt = 'A red guitar', ?string $token = null): Crawler
    {
        return $this->client->request(
            'POST',
            self::ROUTE,
            [self::FORM => ['alt' => $alt, 'add' => '', '_token' => $token ?? $this->token()]],
            null === $file ? [] : [self::FORM => ['file' => $file]],
        );
    }

    /** Uploads a 120×80 picture and returns the snippet the server wrote. */
    private function snippetFor(string $alt = 'A red guitar'): string
    {
        $page = $this->send(self::upload(self::plain(120, 80)), $alt);
        self::assertResponseStatusCodeSame(200);

        return (string) $page->filter(self::SNIPPET)->attr('value');
    }

    private static function pathIn(string $snippet): string
    {
        if (1 !== preg_match('#\((/media/article-body/[0-9a-f]{32}-large\.webp)\)$#D', $snippet, $m)) {
            self::fail('No body picture in: '.$snippet);
        }

        return $m[1];
    }

    /**
     * Every file under the media directory, whatever its directory, the scratch inputs apart.
     *
     * @return list<string>
     */
    private static function everyStoredFile(): array
    {
        $files = [];
        foreach ((array) glob(self::mediaDir().'/*') as $directory) {
            $name = basename((string) $directory);
            if ('_src' !== $name) {
                foreach (self::storedFiles($name) as $file) {
                    $files[] = $name.'/'.$file;
                }
            }
        }

        return $files;
    }

    /** @return array<string, string> every table of the schema, its whole content as one string */
    private function everyRow(): array
    {
        $rows = [];
        foreach ($this->db->fetchFirstColumn("SELECT tablename FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename") as $table) {
            self::assertIsString($table);
            $content = $this->db->fetchOne(\sprintf("SELECT coalesce(string_agg(t::text, E'\\n' ORDER BY t::text), '') FROM \"%s\" t", $table));
            self::assertIsString($content);
            $rows[$table] = $content;
        }
        self::assertArrayHasKey('editorial_article', $rows);

        return $rows;
    }

    private function assertRefused(Crawler $page, ?string $sentence): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertCount(1, $page->filter(self::REFUSAL));
        if (null !== $sentence) {
            self::assertSame($sentence, trim($page->filter(self::REFUSAL)->text()));
        }
        self::assertCount(0, $page->filter('[data-article-picture-snippet]'), 'Never both.');
        self::assertSame([], self::everyStoredFile());
    }

    private function article(string $slug, string $text, bool $published = true): string
    {
        $factory = ArticleFactory::new()->slugged($slug)->titled('Story '.$slug)->withText($text);

        return ($published ? $factory->published() : $factory)->create()->id()->toString();
    }

    private function reviseText(string $id, string $slug, string $text): void
    {
        $edit = '/admin/articles/'.$id.'/edit';
        $token = (string) $this->client->request('GET', $edit)->filter('input[name="article_form[_token]"]')->attr('value');
        $this->client->request('POST', $edit, ['article_form' => ['title' => 'Story '.$slug, 'slug' => $slug, 'lede' => 'A lede.', 'text' => $text, 'save' => '', '_token' => $token]]);
        self::assertResponseStatusCodeSame(303);
    }

    private function picturesOn(string $slug): int
    {
        $page = $this->client->request('GET', '/news/'.$slug);
        self::assertResponseStatusCodeSame(200);

        return $page->filter('.article-body img[src^="/media/article-body/"]')->count();
    }

    // ---------------------------------------------------------------- AC-6, AC-1

    /** @return iterable<string, array{string}> */
    public static function formats(): iterable
    {
        yield 'JPEG' => ['jpeg'];
        yield 'PNG' => ['png'];
        yield 'WebP' => ['webp'];
    }

    #[DataProvider('formats')]
    public function testAnUploadStoresTwoFilesAnswersWithTheSnippetAndChangesNoRow(string $format): void
    {
        $this->signIn();
        $this->article('store', 'Text.');
        $token = $this->token();
        $before = $this->everyRow();

        $page = $this->send(self::upload(self::plain(120, 80, $format)), 'A red guitar', $token);

        self::assertResponseStatusCodeSame(200);
        self::assertCount(1, $page->filter(self::SNIPPET));
        self::assertCount(0, $page->filter('[data-article-picture-refusal]'), 'Never both.');
        $snippet = (string) $page->filter(self::SNIPPET)->attr('value');
        $path = self::pathIn($snippet);
        self::assertSame('![A red guitar]('.$path.')', $snippet);
        self::assertCount(1, $page->filter('img[src="'.$path.'"][alt="A red guitar"]'));
        $large = basename($path);
        self::assertSame(
            ['article-body/'.$large, 'article-body/'.str_replace('-large', '-thumb', $large)],
            self::everyStoredFile(),
        );
        self::assertSame($before, $this->everyRow());
    }

    public function testThePictureShowsOnThePublicPageAndInTheAdminPreview(): void
    {
        $this->signIn();
        $snippet = $this->snippetFor();
        $id = $this->article('store', $snippet);
        $img = '<img src="'.self::pathIn($snippet).'" alt="A red guitar" width="120" height="80" loading="lazy">';

        foreach (['/news/store' => '.article-body', '/admin/articles/'.$id.'/edit' => '.article-preview .article-body'] as $url => $body) {
            $page = $this->client->request('GET', $url);
            self::assertResponseStatusCodeSame(200);
            self::assertSame('<p>'.$img.'</p>', trim($page->filter($body)->html()), $url);
        }
    }

    public function testAMissingFileLeavesTheAltTextOnAPageThatWorks(): void
    {
        $this->article('store', '![A red guitar](/media/article-body/'.str_repeat('a', 32).'-large.webp)');

        $page = $this->client->request('GET', '/news/store');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('<p>A red guitar</p>', trim($page->filter('.article-body')->html()));
    }

    // ---------------------------------------------------------------- AC-8

    /** @return iterable<string, array{string|null, string, string}> bytes, description, sentence */
    public static function refusals(): iterable
    {
        $good = self::plain(20, 20);
        yield 'no file' => [null, 'A red guitar', 'Choose a picture.'];
        yield 'words claiming to be a JPEG' => ['words', 'A red guitar', self::UNUSABLE];
        yield 'a GIF' => [self::plain(20, 20, 'gif'), 'A red guitar', self::UNUSABLE];
        yield 'an animated WebP' => [self::animatedWebp(), 'A red guitar', self::UNUSABLE];
        yield 'an unreadable picture' => [substr(self::plain(20, 20, 'png'), 0, 40), 'A red guitar', self::UNUSABLE];
        yield 'too many pixels' => [self::pngClaiming(5001, 5000), 'A red guitar', 'The picture has too many pixels. Use one of at most 25 megapixels.'];
        yield 'an empty description' => [$good, '', 'Describe the picture.'];
        yield 'a blank description' => [$good, '   ', 'Describe the picture.'];
        yield '201 characters' => [$good, str_repeat('é', 201), self::RULE];
        yield 'a line break' => [$good, "one\ntwo", self::RULE];
        yield 'a tab' => [$good, "one\ttwo", self::RULE];
        yield 'a NUL' => [$good, "one\0two", self::RULE];
    }

    #[DataProvider('refusals')]
    public function testARefusalIs422WithOneSentenceAndStoresNothing(?string $bytes, string $alt, string $sentence): void
    {
        $this->signIn();

        $this->assertRefused($this->send(null === $bytes ? null : self::upload($bytes), $alt), $sentence);
    }

    public function testExactly200CharactersAreAccepted(): void
    {
        $this->signIn();

        $this->snippetFor(str_repeat('é', 200));

        self::assertCount(2, self::storedFiles('article-body'));
    }

    public function testAPostWithoutTheFormsFieldsAsksForAPicture(): void
    {
        $this->signIn();

        $this->assertRefused($this->client->request('POST', self::ROUTE), 'Choose a picture.');
    }

    public function testAFileOverPhpsUploadLimitIsRefusedAsTooLarge(): void
    {
        $this->signIn();
        $limit = (int) UploadedFile::getMaxFilesize();

        $page = $this->send(self::upload(str_repeat('x', $limit + 1)));

        $this->assertRefused($page, null);
        self::assertStringContainsString('too large', $page->filter(self::REFUSAL)->text());
    }

    /** Over HTTP, PHP's own limit answers first: the 10 MB sentence is asked of the adapter itself. */
    public function testOverTenMegabytesIsRefusedInTheHeaderImagesWords(): void
    {
        $pictures = new BodyPictures(new MediaStore(self::mediaDir(), new RecordingLogger()));

        try {
            $pictures->keep(self::sourceFile(str_pad(self::plain(10, 10), 10 * 1024 * 1024 + 1, "\0")));
            self::fail('Accepted.');
        } catch (InvalidHeaderImage $e) {
            self::assertSame('The picture is too large. Use a file of at most 10 MB.', $e->getMessage());
        }

        self::assertSame([], self::everyStoredFile());
    }

    public function testAPostOverPostMaxSizeIsTooLargeAndNotACsrfError(): void
    {
        $this->signIn();

        // PHP delivers such a request with no fields and no files.
        $page = $this->client->request('POST', self::ROUTE, server: [
            'CONTENT_TYPE' => 'multipart/form-data; boundary=x',
            'CONTENT_LENGTH' => (string) (64 * 1024 * 1024),
        ]);

        $this->assertRefused($page, null);
        self::assertStringContainsString('too large', $page->filter(self::REFUSAL)->text());
        self::assertStringNotContainsString('CSRF', $page->filter('body')->text());
    }

    public function testABadCsrfTokenIsRefusedInTheFormsWords(): void
    {
        $this->signIn();

        $page = $this->send(self::upload(self::plain(20, 20)), 'A red guitar', 'forged');

        $this->assertRefused($page, null);
        self::assertStringContainsString('CSRF token is invalid', $page->filter(self::REFUSAL)->text());
    }

    // ---------------------------------------------------------------- AC-9

    /** @return iterable<string, array{string}> */
    public static function unusableFiles(): iterable
    {
        yield 'unreadable' => ['words'];
        yield 'too many pixels' => [self::pngClaiming(5001, 5000)];
    }

    #[DataProvider('unusableFiles')]
    public function testABadDescriptionIsRefusedBeforeTheFileIsLookedAt(string $bytes): void
    {
        $this->signIn();

        $this->assertRefused($this->send(self::upload($bytes), '   '), 'Describe the picture.');
    }

    // ---------------------------------------------------------------- AC-10

    public function testAnonymousIsSentToLoginWhichCarriesNeitherMark(): void
    {
        $token = $this->mintCsrfToken($this->client, self::FORM);

        $this->send(self::upload(self::plain(20, 20)), 'A red guitar', $token);

        self::assertResponseStatusCodeSame(302);
        self::assertStringEndsWith('/login', (string) $this->client->getResponse()->headers->get('Location'));
        self::assertSame([], self::everyStoredFile());
        $login = $this->client->followRedirect();
        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $login->filter('[data-article-picture-snippet], [data-article-picture-refusal]'));
    }

    public function testAMemberIsForbiddenEvenWithAGoodRequest(): void
    {
        $this->signIn('bob@example.com', false);
        $token = $this->mintCsrfToken($this->client, self::FORM);

        $this->send(self::upload(self::plain(20, 20)), 'A red guitar', $token);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], self::everyStoredFile());
    }

    public function testGetIs405(): void
    {
        $this->signIn();

        $this->client->request('GET', self::ROUTE);

        self::assertResponseStatusCodeSame(405);
        self::assertSame([], self::everyStoredFile());
    }

    // ---------------------------------------------------------------- AC-11, the script's markup

    private function assertPictureForm(Crawler $page): void
    {
        $form = $page->filter('form[name="'.self::FORM.'"]');
        self::assertCount(1, $form);
        self::assertSame(self::ROUTE, $form->attr('action'));
        self::assertSame('post', $form->attr('method'));
        self::assertSame('multipart/form-data', $form->attr('enctype'));
        self::assertSame('_blank', $form->attr('target'));
        self::assertSame('submit->article-picture#add', $form->attr('data-action'));
        foreach (['file', 'alt'] as $field) {
            $id = self::FORM.'_'.$field;
            self::assertCount(1, $form->filter('#'.$id.'[name="'.self::FORM.'['.$field.']"][required]'), $field);
            self::assertNotSame('', trim($form->filter('label[for="'.$id.'"]')->text()), $field);
        }
        self::assertCount(1, $form->filter('input[type="file"]#'.self::FORM.'_file'));
        self::assertCount(1, $form->filter('input[type="hidden"][name="'.self::FORM.'[_token]"]'));
        self::assertCount(1, $form->filter('button[type="submit"]'));
        self::assertCount(1, $form->filter('p[role="status"][data-article-picture-target="status"]'));

        // One wrapper around both forms, neither inside the other.
        $wrapper = $page->filter('div[data-controller="article-picture"]');
        self::assertCount(1, $wrapper);
        self::assertCount(1, $wrapper->filter('form[name="'.self::FORM.'"]'));
        self::assertCount(1, $wrapper->filter('form[name="article_form"] #article_form_text[data-article-picture-target="text"]'));
        self::assertCount(0, $page->filter('form[name="article_form"] input[type="file"]'), 'Saving an article sends no file.');
        self::assertCount(0, $page->filter('form[name="article_form"] [name^="'.self::FORM.'"]'));
        self::assertNull($page->filter('form[name="article_form"]')->attr('target'));
    }

    public function testTheFormIsOnTheNewAndTheEditPageAndSurvivesEveryRefusal(): void
    {
        $this->signIn();
        $id = $this->article('store', 'Text.', published: false);
        $edit = '/admin/articles/'.$id.'/edit';

        $new = $this->client->request('GET', '/admin/articles/new');
        $this->assertPictureForm($new);

        $token = (string) $new->filter('input[name="article_form[_token]"]')->attr('value');
        $this->assertPictureForm($this->client->request('POST', '/admin/articles/new', ['article_form' => ['title' => '', '_token' => $token, 'save' => '']]));
        self::assertResponseStatusCodeSame(422);

        $page = $this->client->request('GET', $edit);
        $this->assertPictureForm($page);

        $token = (string) $page->filter('input[name="article_form[_token]"]')->attr('value');
        $this->assertPictureForm($this->client->request('POST', $edit, ['article_form' => ['title' => '', '_token' => $token, 'save' => '']]));
        self::assertResponseStatusCodeSame(422);

        $token = (string) $page->filter('input[name="article_image_form[_token]"]')->attr('value');
        $this->assertPictureForm($this->client->request('POST', '/admin/articles/'.$id.'/image', ['article_image_form' => ['alt' => 'x', 'save' => '', '_token' => $token]]));
        self::assertResponseStatusCodeSame(422);
    }

    // ---------------------------------------------------------------- AC-21

    public function testAPictureStaysOnDiskWhateverTheArticlesDo(): void
    {
        $this->signIn();
        $snippet = $this->snippetFor();
        $files = self::everyStoredFile();
        self::assertCount(2, $files);
        $one = $this->article('one', $snippet);
        $this->article('two', $snippet);
        $draft = $this->article('draft', $snippet, published: false);
        self::assertSame([1, 1], [$this->picturesOn('one'), $this->picturesOn('two')]);

        $this->reviseText($one, 'one', 'No picture now.');
        self::assertSame(0, $this->picturesOn('one'));
        self::assertSame(1, $this->picturesOn('two'));
        self::assertSame($files, self::everyStoredFile());

        $token = $this->mintCsrfToken($this->client, 'delete-article-'.$draft);
        $this->client->request('POST', '/admin/articles/'.$draft.'/delete', ['_token' => $token]);
        self::assertResponseStatusCodeSame(303);
        self::assertFalse($this->db->fetchOne('SELECT 1 FROM editorial_article WHERE id = ?', [$draft]));
        self::assertSame($files, self::everyStoredFile());

        $this->reviseText($one, 'one', $snippet);
        self::assertSame(1, $this->picturesOn('one'));
    }

    // ---------------------------------------------------------------- AC-22

    /** @return list<string> */
    private function statementsOf(string $url, int $pictures): array
    {
        $this->client->request('GET', $url); // warm up
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $page = $this->client->request('GET', $url);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }
        self::assertResponseStatusCodeSame(200);
        self::assertCount($pictures, $page->filter('.article-body img'));

        return $sql;
    }

    public function testBodyPicturesAddNoStatementToAnArticlePage(): void
    {
        $this->signIn();
        $snippet = $this->snippetFor();
        $this->article('plain', 'Text.');
        $this->article('pictured', "Text.\n\n".$snippet."\n\n".$snippet);
        $this->client->getCookieJar()->clear();

        $without = $this->statementsOf('/news/plain', 0);
        $with = $this->statementsOf('/news/pictured', 2);

        self::assertNotSame([], $without);
        self::assertSame($without, $with);
    }
}
