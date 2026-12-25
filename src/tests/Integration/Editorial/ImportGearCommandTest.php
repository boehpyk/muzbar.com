<?php

declare(strict_types=1);

namespace App\Tests\Integration\Editorial;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** gear-reference AC-9: atomic, re-runnable, and the dry run is the real run undone. */
final class ImportGearCommandTest extends KernelTestCase
{
    private const string CSV = "\xEF\xBB\xBF\"brand\",\"model\",\"action\",\"note\"\nRoland,,import,\nRoland,SH-200,import,\"a, b\"\nroland,SH 200,import,\nKorg,SH-200,import,\nKorg,junk,drop,\nMoog,,import,\n";

    private Connection $db;
    private string $file;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->file = (string) tempnam(sys_get_temp_dir(), 'gear');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
        parent::tearDown();
    }

    public function testItAddsWhatIsMissingAndKeepsStoredSpellings(): void
    {
        self::assertStringContainsString('3 brands and 2 models added', $this->import(self::CSV, dryRun: true));
        self::assertSame([], $this->gear());

        self::assertStringContainsString('3 brands and 2 models added', $this->import(self::CSV));
        self::assertSame(['Korg > SH-200', 'Moog', 'Roland > SH-200'], $this->gear());

        self::assertStringContainsString('0 brands and 0 models added', $this->import(self::CSV));
        self::assertStringContainsString('0 brands and 1 models added', $this->import("brand,model,action\nROLAND,sh200,import\nROLAND,Juno-60,import\n"));
        self::assertSame(['Korg > SH-200', 'Moog', 'Roland > Juno-60', 'Roland > SH-200'], $this->gear());
    }

    public function testOneBadRowRefusesTheWholeFile(): void
    {
        self::assertStringContainsString('Row 3: Enter a name', $this->import("brand,model,action\nRoland,SH-200,import\nRoland,-,import\n", 1));
        self::assertStringContainsString('Row 3: unknown action "review"', $this->import("brand,model,action\nRoland,SH-200,import\nRoland,Juno,review\n", 1));
        self::assertStringContainsString('Row 3: a cell contains a line break', $this->import("brand,model,action,note\nRoland,SH-200,import,\nRoland,Juno,import,\"oops\nKorg,M1,import,\n", 1));
        self::assertStringContainsString('The header lacks: model', $this->import("brand,action\nRoland,import\n", 1));
        self::assertStringContainsString('No row to import', $this->import("brand,model,action\n", 1));
        self::assertSame([], $this->gear());
    }

    private function import(string $csv, int $exit = 0, bool $dryRun = false): string
    {
        self::assertNotNull(self::$kernel);
        file_put_contents($this->file, $csv);
        $tester = new CommandTester((new Application(self::$kernel))->find('muzbar:editorial:import-gear'));
        self::assertSame($exit, $tester->execute(['file' => $this->file, '--dry-run' => $dryRun]), $tester->getDisplay());

        return (string) preg_replace('/\s+/', ' ', $tester->getDisplay());
    }

    /** @return list<mixed> */
    private function gear(): array
    {
        return $this->db->fetchFirstColumn("SELECT concat_ws(' > ', b.name, m.name) FROM editorial_gear_brand b LEFT JOIN editorial_gear_model m ON m.brand_id = b.id ORDER BY 1");
    }
}
