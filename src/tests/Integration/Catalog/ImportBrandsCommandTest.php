<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Application\Catalog\Command\CreateCategory;
use App\Application\Catalog\Command\DefineAttribute;
use App\Application\Catalog\Handler\CreateCategoryHandler;
use App\Application\Catalog\Handler\DefineAttributeHandler;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportBrandsCommandTest extends KernelTestCase
{
    private Connection $db;
    private string $instruments;
    private string $file;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->instruments = $this->category(null, 'Instruments', 'instruments');
        $this->file = (string) tempnam(sys_get_temp_dir(), 'brands');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        parent::tearDown();
    }

    public function testTheFirstRunDefinesAnOptionalBrandAndALaterRunAddsOnlyWhatIsMissing(): void
    {
        // A BOM, a cell ending in a backslash, two spellings of one key, merges and drops.
        $csv = "\xEF\xBB\xBFlegacy_id,label,action,note\n"
            ."1,TECH 21,import,\n2,Tech 21,import,\n3,Fender,import,\"CoolZ\\\"\n"
            ."4,Fender,merge,\n5,Fu,drop,\n6,,drop,\n7,Рифей,merge,\n8,dbx,import,\n";

        self::assertSame(0, $this->import($csv, dryRun: true));
        self::assertSame([], $this->brands());

        self::assertSame(0, $this->import($csv));
        self::assertSame(['dbx', 'Fender', 'Tech 21', 'Рифей'], $this->brands());
        self::assertFalse($this->db->fetchOne("SELECT is_required FROM catalog_attribute WHERE code = 'brand'"));

        // An archived name stays reserved (C-29): not missing, and not restored.
        $this->db->executeStatement("UPDATE catalog_attribute_option SET archived_at = now() WHERE label = 'Fender'");
        self::assertSame(0, $this->import($csv."9,Akai,import,\n", dryRun: true));
        self::assertSame(['dbx', 'Fender', 'Tech 21', 'Рифей'], $this->brands());

        self::assertSame(0, $this->import($csv."9,Akai,import,\n10,FENDER,import,\n"));
        self::assertSame(['dbx', 'Fender', 'Tech 21', 'Рифей', 'Akai'], $this->brands());
    }

    public function testABadRowOrHeaderWritesNothing(): void
    {
        self::assertSame(1, $this->import("label,action\nFender,import\nGibson,review\n"));
        self::assertSame(1, $this->import("label,action\nFender,import\n,import\n"));
        self::assertSame(1, $this->import("name,action\nFender,import\n"));
        self::assertSame(1, $this->import("label,action,note\nFender,import,\"oops\nGibson,import,\n"));
        self::assertSame([], $this->brands());
    }

    public function testABrandAlreadyDefinedOnASubcategoryIsRefused(): void
    {
        $guitars = $this->category($this->instruments, 'Guitars', 'guitars');
        self::getContainer()->get(DefineAttributeHandler::class)(
            new DefineAttribute($guitars, 'choice', 'Brand', 'brand', false, optionLabels: ['Gibson']),
        );

        self::assertSame(1, $this->import("label,action\nFender,import\n"));
        self::assertSame(['Gibson'], $this->brands());
    }

    public function testAnArchivedBrandAttributeIsRefused(): void
    {
        self::assertSame(0, $this->import("label,action\nFender,import\n"));
        $this->db->executeStatement("UPDATE catalog_attribute SET archived_at = now() WHERE code = 'brand'");

        self::assertSame(1, $this->import("label,action\nGibson,import\n"));
        self::assertSame(['Fender'], $this->brands());
    }

    private function import(string $csv, bool $dryRun = false): int
    {
        self::assertNotNull(self::$kernel);
        file_put_contents($this->file, $csv);

        return (new CommandTester((new Application(self::$kernel))->find('muzbar:catalog:import-brands')))
            ->execute(['category' => 'instruments', 'file' => $this->file, '--dry-run' => $dryRun]);
    }

    /** @return list<mixed> */
    private function brands(): array
    {
        return $this->db->fetchFirstColumn('SELECT label FROM catalog_attribute_option ORDER BY id');
    }

    private function category(?string $parent, string $name, string $slug): string
    {
        return self::getContainer()->get(CreateCategoryHandler::class)(new CreateCategory($name, $slug, $parent))->toString();
    }
}
