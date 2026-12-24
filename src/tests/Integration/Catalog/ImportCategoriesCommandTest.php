<?php

declare(strict_types=1);

namespace App\Tests\Integration\Catalog;

use App\Application\Catalog\Command\CreateCategory;
use App\Application\Catalog\Handler\CreateCategoryHandler;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class ImportCategoriesCommandTest extends KernelTestCase
{
    private const string HEADER = "\xEF\xBB\xBFlegacy_id,parent_id,level,name,slug,action,note\n";

    private string $file;
    private string $display = '';

    protected function setUp(): void
    {
        self::bootKernel();
        $this->file = (string) tempnam(sys_get_temp_dir(), 'categories');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        parent::tearDown();
    }

    public function testItAddsTheTreeUnderExistingCategoriesAndASecondRunAddsNothing(): void
    {
        self::getContainer()->get(CreateCategoryHandler::class)(new CreateCategory('My Instruments', 'instruments', null));

        // Children first, an indented name, a dropped row, and one slug under two parents.
        $csv = "35,34,3,\"        Electric, Guitars\",electric,import\n34,32,2,    Guitars,guitars,import\n"
            ."32,,1,Instruments,instruments,import\n41,32,2,Keyboards,keyboards,import\n"
            ."42,41,3,Electric,electric,import\n99,32,2,Junk,junk,drop\n";

        self::assertSame(0, $this->import($csv, dryRun: true));
        self::assertStringContainsString('4 added, 1 already there', $this->display);
        self::assertSame(['My Instruments'], $this->tree());

        $expected = [
            'My Instruments',
            'My Instruments > Guitars',
            'My Instruments > Guitars > Electric, Guitars',
            'My Instruments > Keyboards',
            'My Instruments > Keyboards > Electric',
        ];
        self::assertSame(0, $this->import($csv));
        self::assertSame($expected, $this->tree());

        self::assertSame(0, $this->import($csv));
        self::assertStringContainsString('0 added, 5 already there', $this->display);
        self::assertSame($expected, $this->tree());
    }

    /** The first row is good every time, so whatever fails after it must take it back. */
    #[DataProvider('badRows')]
    public function testAnythingBadWritesNothing(string $rows, string $reason): void
    {
        self::assertSame(1, $this->import("1,,1,Good,good,import\n".$rows));
        self::assertStringContainsString($reason, (string) preg_replace('/\s+/', ' ', $this->display));
        self::assertStringContainsString('Nothing was written', $this->display);
        self::assertSame([], $this->tree());
    }

    /** @return iterable<string, array{string, string}> */
    public static function badRows(): iterable
    {
        yield 'unknown parent' => ["2,9,2,Child,child,import\n", 'circular for legacy_id 2'];
        yield 'dropped parent' => ["2,,1,Parent,parent,drop\n3,2,2,Child,child,import\n", 'circular for legacy_id 3'];
        yield 'cycle' => ["2,3,2,A,a,import\n3,2,2,B,b,import\n", 'circular for legacy_id 2, 3'];
        yield 'same slug twice' => ["2,,1,Other,good,import\n", 'same parent and slug'];
        yield 'repeated id' => ["1,,1,Other,other,import\n", 'legacy_id is empty or repeated'];
        yield 'unknown action' => ["2,,1,Other,other,review\n", 'unknown action "review"'];
        yield 'bad slug' => ["2,1,2,Other,no spaces,import\n", 'legacy_id 2'];
        yield 'five levels, refused by the handler' => ["2,1,2,B,b,import\n3,2,3,C,c,import\n4,3,4,D,d,import\n5,4,5,E,e,import\n", 'legacy_id 5'];
        yield 'unclosed quote after the action' => ["2,,1,Other,other,import,\"oops\n3,,1,Third,third,import,\n", 'unclosed quote'];
    }

    private function import(string $rows, bool $dryRun = false): int
    {
        self::assertNotNull(self::$kernel);
        file_put_contents($this->file, self::HEADER.$rows);
        $tester = new CommandTester((new Application(self::$kernel))->find('muzbar:catalog:import-categories'));
        $exit = $tester->execute(['file' => $this->file, '--dry-run' => $dryRun]);
        $this->display = $tester->getDisplay();

        return $exit;
    }

    /** @return list<mixed> */
    private function tree(): array
    {
        return self::getContainer()->get(Connection::class)->fetchFirstColumn(
            "WITH RECURSIVE t (id, path) AS (
                SELECT id, name::text FROM catalog_category WHERE parent_id IS NULL
                UNION ALL SELECT c.id, t.path || ' > ' || c.name FROM catalog_category c JOIN t ON c.parent_id = t.id
            ) SELECT path FROM t ORDER BY path COLLATE \"C\"",
        );
    }
}
