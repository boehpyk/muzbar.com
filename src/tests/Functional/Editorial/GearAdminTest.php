<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Application\Editorial\Command\AddGearBrand;
use App\Application\Editorial\Command\AddGearModel;
use App\Application\Editorial\Handler\AddGearBrandHandler;
use App\Application\Editorial\Handler\AddGearModelHandler;
use App\Domain\Editorial\Entity\GearBrand;
use App\Domain\Editorial\Exception\GearNameTaken;
use App\Domain\Editorial\ValueObject\GearName;
use App\Infrastructure\Editorial\Persistence\Doctrine\DoctrineGearBrandRepository;
use App\Infrastructure\Editorial\Persistence\Doctrine\DoctrineGearModelRepository;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Support\ActsAsAnAdmin;
use App\Tests\Support\ClearsRateLimiters;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** gear-reference AC-3 … AC-8 over HTTP. */
final class GearAdminTest extends WebTestCase
{
    use ActsAsAnAdmin;
    use ClearsRateLimiters;

    private const string UNKNOWN = '0193a000-0000-7000-8000-00000000dead';

    protected function setUp(): void
    {
        $this->bootClient();
    }

    private function brand(string $name): string
    {
        return self::getContainer()->get(AddGearBrandHandler::class)(new AddGearBrand($name));
    }

    private function model(string $brandId, string $name): string
    {
        return self::getContainer()->get(AddGearModelHandler::class)(new AddGearModel($brandId, $name));
    }

    /** Posts as the page's own forms do; returns the flash of the page it lands on. */
    private function act(string $path, string $name = ''): string
    {
        $token = $this->client->request('GET', '/admin/gear')->filter('main input[name="_token"]')->first()->attr('value');
        $this->client->request('POST', $path, ['_token' => $token, 'name' => $name]);
        self::assertResponseStatusCodeSame(303);

        return $this->flashes();
    }

    /** @return list<string> "name|key" */
    private function rows(string $table): array
    {
        /** @var list<string> $rows */
        $rows = $this->db->fetchFirstColumn("SELECT name || '|' || match_key FROM {$table} ORDER BY id");

        return $rows;
    }

    public function testAddingRefusesANameWhoseKeyIsTakenAndNamesTheStoredSpelling(): void
    {
        $this->signInAsAda();
        self::assertSame('Brand added.', $this->act('/admin/gear', 'Roland'));
        self::assertSame('“Roland” is already in the list.', $this->act('/admin/gear', ' roland '));
        self::assertStringStartsWith('Enter a name of 1–100', $this->act('/admin/gear', '-'));
        self::assertSame(['Roland|roland'], $this->rows('editorial_gear_brand'));

        $roland = $this->db->fetchOne('SELECT id FROM editorial_gear_brand');
        self::assertIsString($roland);
        self::assertSame('Model added.', $this->act("/admin/gear/{$roland}/models", 'SH-200'));
        self::assertSame('“SH-200” is already in the list.', $this->act("/admin/gear/{$roland}/models", 'SH 200'));
        // G-4 is per brand.
        self::assertSame('Model added.', $this->act('/admin/gear/'.$this->brand('Korg').'/models', 'SH-200'));
        self::assertSame(['SH-200|sh200', 'SH-200|sh200'], $this->rows('editorial_gear_model'));
    }

    public function testRenamingKeepsTheIdMovesTheKeyAndRefusesAnotherRowsKey(): void
    {
        $this->signInAsAda();
        $roland = $this->brand('Roland');
        $sh = $this->model($roland, 'SH-200');
        $this->model($roland, 'Juno-60');

        self::assertSame('Model renamed.', $this->act("/admin/gear/{$roland}/models/{$sh}/rename", 'SH 200'));
        self::assertSame('Model renamed.', $this->act("/admin/gear/{$roland}/models/{$sh}/rename", 'SH-201'));
        self::assertSame('“Juno-60” is already in the list.', $this->act("/admin/gear/{$roland}/models/{$sh}/rename", 'juno 60'));
        self::assertSame(['SH-201|sh201', 'Juno-60|juno60'], $this->rows('editorial_gear_model'));
        self::assertSame($sh, $this->db->fetchOne("SELECT id FROM editorial_gear_model WHERE name = 'SH-201'"));

        $this->brand('Korg');
        self::assertSame('Brand renamed.', $this->act("/admin/gear/{$roland}/rename", 'ROLAND'));
        self::assertSame('Brand renamed.', $this->act("/admin/gear/{$roland}/rename", 'Roland Corp'));
        self::assertSame('“Korg” is already in the list.', $this->act("/admin/gear/{$roland}/rename", 'KORG'));
        self::assertSame(['Roland Corp|rolandcorp', 'Korg|korg'], $this->rows('editorial_gear_brand'));
    }

    public function testABrandWithModelsIsNotDeleted(): void
    {
        $this->signInAsAda();
        $roland = $this->brand('Roland');
        $sh = $this->model($roland, 'SH-200');

        self::assertSame("Delete this brand's models first.", $this->act("/admin/gear/{$roland}/delete"));
        self::assertSame('Model deleted.', $this->act("/admin/gear/{$roland}/models/{$sh}/delete"));
        self::assertSame('Brand deleted.', $this->act("/admin/gear/{$roland}/delete"));
        self::assertSame(0, $this->rowsIn('editorial_gear_brand') + $this->rowsIn('editorial_gear_model'));
    }

    public function testARaceLostAtTheIndexIsTheSameRefusal(): void
    {
        $this->brand('Roland');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $repository = new DoctrineGearBrandRepository($em);

        // Straight to save(), as if the pre-check had run before the other row was committed.
        $this->expectExceptionObject(GearNameTaken::by(GearName::fromString('ROLAND')));
        $repository->save(GearBrand::add($repository->nextIdentity(), GearName::fromString('ROLAND')));
    }

    public function testARaceLostAtTheModelIndexIsTheSameRefusal(): void
    {
        $roland = $this->brand('Roland');
        $this->model($roland, 'SH-200');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $repository = new DoctrineGearModelRepository($em);
        $brand = $em->find(GearBrand::class, $roland);
        self::assertInstanceOf(GearBrand::class, $brand);

        $this->expectExceptionObject(GearNameTaken::by(GearName::fromString('sh 200')));
        $repository->save($brand->newModel($repository->nextIdentity(), GearName::fromString('sh 200')));
    }

    public function testAnotherBrandsModelIsA404AndUntouched(): void
    {
        $this->signInAsAda();
        $korg = $this->brand('Korg');
        $sh = $this->model($this->brand('Roland'), 'SH-200');
        $token = $this->client->request('GET', '/admin/gear')->filter('main input[name="_token"]')->first()->attr('value');

        foreach (['rename', 'delete'] as $action) {
            $this->client->request('POST', "/admin/gear/{$korg}/models/{$sh}/{$action}", ['_token' => $token, 'name' => 'X1']);
            self::assertResponseStatusCodeSame(404, $action);
        }
        self::assertSame(['SH-200|sh200'], $this->rows('editorial_gear_model'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function routes(): iterable
    {
        $id = self::UNKNOWN;
        yield 'index' => ['GET', '/admin/gear'];
        yield 'unmatched' => ['GET', '/admin/gear/unmatched'];
        yield 'show' => ['GET', "/admin/gear/{$id}"];
        yield 'add' => ['POST', '/admin/gear'];
        yield 'rename' => ['POST', "/admin/gear/{$id}/rename"];
        yield 'delete' => ['POST', "/admin/gear/{$id}/delete"];
        yield 'add model' => ['POST', "/admin/gear/{$id}/models"];
        yield 'rename model' => ['POST', "/admin/gear/{$id}/models/{$id}/rename"];
        yield 'delete model' => ['POST', "/admin/gear/{$id}/models/{$id}/delete"];
    }

    #[DataProvider('routes')]
    public function testOnlyAnAdminWithATokenGetsIn(string $method, string $path): void
    {
        $this->client->request($method, $path);
        self::assertResponseRedirects('/login');

        $this->registerUserWithKnownCredentials('bob@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'bob@example.com', self::PASSWORD);
        $this->client->request($method, $path);
        self::assertResponseStatusCodeSame(403);

        if ('POST' === $method) {
            $this->client->request('GET', '/logout');
            $this->client->getCookieJar()->clear();
            $this->signInAsAda();
            $this->client->request('POST', $path, ['_token' => 'wrong', 'name' => 'Roland']);
            self::assertResponseStatusCodeSame(403, 'The token comes before the lookup.');
            self::assertSame(0, $this->rowsIn('editorial_gear_brand'));

            if (str_contains($path, self::UNKNOWN)) {
                $token = $this->client->request('GET', '/admin/gear')->filter('main input[name="_token"]')->first()->attr('value');
                $this->client->request('POST', $path, ['_token' => $token, 'name' => 'Roland']);
                self::assertResponseStatusCodeSame(404);
            }
        }
    }

    public function testThePagesListAToZWithinTheirStatementBudgetsAndWriteNothing(): void
    {
        $this->signInAsAda();
        $this->brand('Yamaha');
        $korg = $this->brand('korg');
        $this->model($korg, 'Volca');
        $this->model($korg, 'electribe');

        $index = $this->recorded('/admin/gear');
        self::assertCount(1, $index);
        self::assertSame(['korg 2', 'Yamaha 0'], $this->client->getCrawler()->filter('main tbody tr')->each(static fn ($tr) => implode(' ', $tr->filter('td')->each(static fn ($td) => $td->text()))));
        self::assertSelectorExists('nav[aria-label="Admin"] a[href="/admin/gear"][aria-current="page"]');

        $show = $this->recorded("/admin/gear/{$korg}");
        self::assertLessThanOrEqual(2, \count($show));
        self::assertSame(['electribe', 'Volca'], $this->client->getCrawler()->filter('.gear-models input[name="name"]')->each(static fn ($i) => $i->attr('value')));

        foreach ([...$index, ...$show, ...$this->recorded('/admin/gear/unmatched')] as $sql) {
            self::assertMatchesRegularExpression('/^\s*SELECT/i', $sql);
        }

        $this->client->request('GET', '/admin/gear/'.self::UNKNOWN);
        self::assertResponseStatusCodeSame(404);
    }

    public function testTheUnmatchedPageListsActiveBrandOptionsWithNoGearBrandOfTheSameKey(): void
    {
        $this->signInAsAda();
        $root = CategoryFactory::createOne(['name' => \App\Domain\Catalog\ValueObject\CategoryName::fromString('Instruments')]);
        AttributeFactory::new()->inCategory($root)->coded('brand')->choice(['Fender', 'Hughes&Kettner', 'Gone', 'Zoom'])->create();
        AttributeFactory::new()->inCategory($root)->coded('model')->text()->create();
        // One root without either and one without a model: each is named, though Instruments has both.
        CategoryFactory::createOne(['name' => \App\Domain\Catalog\ValueObject\CategoryName::fromString('Lighting')]);
        $sound = CategoryFactory::createOne(['name' => \App\Domain\Catalog\ValueObject\CategoryName::fromString('Sound')]);
        AttributeFactory::new()->inCategory($sound)->coded('brand')->choice(['fender'])->create();
        $this->db->executeStatement("UPDATE catalog_attribute_option SET archived_at = now() WHERE label = 'Gone'");
        $fender = $this->brand('FENDER');
        $this->brand('Hughes & Kettner');

        $sql = $this->recorded('/admin/gear/unmatched');
        self::assertLessThanOrEqual(2, \count($sql));
        self::assertSame([
            '“Lighting” has no active choice attribute “brand” and no text attribute “model”, so its listings get no model suggestions and are not linked with articles.',
            '“Sound” has no active text attribute “model”, so its listings get no model suggestions and are not linked with articles.',
        ], $this->client->getCrawler()->filter('.gear-missing')->each(static fn ($p) => $p->text()));
        self::assertSame(['Zoom Instruments'], $this->unmatched());

        $this->act("/admin/gear/{$fender}/rename", 'Fender USA');
        $this->client->request('GET', '/admin/gear/unmatched');
        self::assertSame(['Fender Instruments', 'Zoom Instruments', 'fender Sound'], $this->unmatched());
    }

    /** @return list<string> */
    private function unmatched(): array
    {
        return $this->client->getCrawler()->filter('.gear-unmatched tbody tr')->each(static fn ($tr) => implode(' ', $tr->filter('td')->each(static fn ($td) => $td->text())));
    }
}
