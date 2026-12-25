<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** article-header-image AC-15 … AC-17. Rows only: a public page never reads the files. */
final class PublicArticleImageTest extends WebTestCase
{
    use ClearsRateLimiters;

    private const string KEY = '0123456789abcdef0123456789abcdef';
    private const array OG = ['og:image', 'og:image:width', 'og:image:height', 'og:image:alt'];

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
    }

    /** @return list<string> */
    private function recorded(string $path): array
    {
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $pdo = $db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }
        self::assertResponseStatusCodeSame(200);

        return $sql;
    }

    public function testAListCardHasTheThumbnailAndOneWithoutAPictureHasNoImageAtAll(): void
    {
        ArticleFactory::new()->titled('With')->slugged('with')->illustrated(self::KEY, 'A "red" guitar')->published()->create();
        ArticleFactory::new()->titled('Without')->slugged('without')->published(new \DateTimeImmutable('@'.(time() - 86400)))->create();

        self::assertCount(1, $this->recorded('/news'), 'Still one statement.');
        $cards = $this->client->getCrawler()->filter('li.article-list-item');

        $img = $cards->eq(0)->filter('img');
        self::assertCount(1, $img);
        self::assertSame('/media/articles/'.self::KEY.'-thumb.webp', $img->attr('src'));
        self::assertSame('A "red" guitar', $img->attr('alt'));
        self::assertSame('1600', $img->attr('width'));
        self::assertSame('1067', $img->attr('height'));
        self::assertSame('lazy', $img->attr('loading'));
        self::assertCount(0, $cards->eq(1)->filter('img'));
    }

    public function testTheArticlePageShowsTheLargePictureAndItsOpenGraphTagsAbsoluteOnTheRequestsHost(): void
    {
        ArticleFactory::new()->slugged('store')->illustrated(self::KEY, 'A red guitar', 1600, 900)->published()->create();

        $page = $this->client->request('GET', '/news/store', server: ['HTTPS' => 'on', 'HTTP_HOST' => 'muzbar.example']);

        $img = $page->filter('article.article img.article-image');
        self::assertCount(1, $img);
        self::assertSame('/media/articles/'.self::KEY.'-large.webp', $img->attr('src'));
        self::assertSame(['A red guitar', '1600', '900', null], [$img->attr('alt'), $img->attr('width'), $img->attr('height'), $img->attr('loading')]);
        $og = array_map(static fn (string $p): ?string => $page->filter('meta[property="'.$p.'"]')->attr('content'), self::OG);
        self::assertSame(['https://muzbar.example/media/articles/'.self::KEY.'-large.webp', '1600', '900', 'A red guitar'], $og);
    }

    public function testWithoutAPictureThereIsNoImageAndNoImageTag(): void
    {
        ArticleFactory::new()->slugged('store')->published()->create();

        $page = $this->client->request('GET', '/news/store');

        self::assertResponseStatusCodeSame(200);
        self::assertCount(0, $page->filter('article.article img'));
        foreach (self::OG as $property) {
            self::assertCount(0, $page->filter('meta[property="'.$property.'"]'), $property);
        }
    }

    public function testTheArticlePageStaysOneStatementAndAtMostFourWithSubjects(): void
    {
        ArticleFactory::new()->slugged('plain')->illustrated(self::KEY)->published()->create();
        ArticleFactory::new()->slugged('gear')->illustrated(self::KEY)->about(['0193a000-0000-7000-8000-0000000000b1'], ['0193a000-0000-7000-8000-0000000000c1'])->published()->create();

        self::assertCount(1, $this->recorded('/news/plain'));
        self::assertLessThanOrEqual(4, \count($this->recorded('/news/gear')));
    }

    public function testADraftAndAnUnpublishedArticleStay404AndNoPublicPageNamesTheirPicture(): void
    {
        $draft = str_repeat('a', 32);
        $down = str_repeat('b', 32);
        foreach ([ArticleKind::News, ArticleKind::General, ArticleKind::Brand, ArticleKind::Model] as $i => $kind) {
            ArticleFactory::new()->ofKind($kind)->slugged('draft-'.$i)->illustrated($draft)->create();
            ArticleFactory::new()->ofKind($kind)->slugged('down-'.$i)->illustrated($down)->unpublished()->create();
            ArticleFactory::new()->ofKind($kind)->slugged('up-'.$i)->published()->create();
        }

        foreach (['/news/draft-0', '/news/down-0'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404, $path);
            $body = (string) $this->client->getResponse()->getContent();
            self::assertStringNotContainsString($draft.'-', $body);
            self::assertStringNotContainsString($down.'-', $body);
        }
        foreach (['/', '/browse', '/news', '/articles', '/brands', '/models', '/news/up-0', '/articles/up-1', '/brands/up-2', '/models/up-3'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, $path);
            self::assertStringNotContainsString('/media/', (string) $this->client->getResponse()->getContent(), $path);
        }
    }
}
