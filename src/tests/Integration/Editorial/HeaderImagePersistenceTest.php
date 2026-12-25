<?php

declare(strict_types=1);

namespace App\Tests\Integration\Editorial;

use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Infrastructure\Editorial\Persistence\Doctrine\DoctrineArticleRepository;
use App\Tests\Factory\ArticleFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** article-header-image T10: the `header_image` column (E-14). */
final class HeaderImagePersistenceTest extends KernelTestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    private EntityManagerInterface $em;
    private DoctrineArticleRepository $repository;
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->db = $em->getConnection();
        $this->repository = new DoctrineArticleRepository($em);
    }

    public function testAHeaderImageRoundTripsAndItsRemovalStoresSqlNull(): void
    {
        $article = ArticleFactory::new()->create();
        $id = $article->id();
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM editorial_article WHERE header_image IS NULL'));
        $article->illustrate(HeaderImage::of(self::KEY, 1600, 1067, AltText::fromString('Röd gitarr "59"')));
        $this->repository->save($article);
        $this->em->clear();

        $loaded = $this->repository->find($id);

        self::assertNotNull($loaded);
        $image = $loaded->headerImage();
        self::assertNotNull($image);
        self::assertSame([self::KEY, 1600, 1067, 'Röd gitarr "59"'], [$image->key(), $image->width(), $image->height(), $image->alt()->toString()]);
        self::assertSame(self::KEY, $this->db->fetchOne("SELECT header_image->>'key' FROM editorial_article"), 'The sweep names this JSON key.');

        $loaded->removeHeaderImage();
        $this->repository->save($loaded);
        $this->em->clear();

        self::assertNull($this->repository->find($id)?->headerImage());
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM editorial_article WHERE header_image IS NULL'));
    }

    /** @return iterable<string, array{string}> */
    public static function corruptRows(): iterable
    {
        $key = self::KEY;
        yield 'no key' => ['{"width":1,"height":1,"alt":"a"}'];
        yield 'a string width' => ['{"key":"'.$key.'","width":"1","height":1,"alt":"a"}'];
        yield 'a bad key' => ['{"key":"../x","width":1,"height":1,"alt":"a"}'];
        yield 'a blank alt' => ['{"key":"'.$key.'","width":1,"height":1,"alt":" "}'];
        yield 'an extra field' => ['{"key":"'.$key.'","width":1,"height":1,"alt":"a","x":1}'];
        yield 'a scalar' => ['5'];
    }

    #[DataProvider('corruptRows')]
    public function testACorruptRowDoesNotHydrate(string $json): void
    {
        $id = ArticleFactory::new()->create()->id();
        $this->db->executeStatement('UPDATE editorial_article SET header_image = ?', [$json]);
        $this->em->clear();

        $this->expectException(ValueNotConvertible::class);

        $this->repository->find($id);
    }
}
