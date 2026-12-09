<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory;

use PHPUnit\Framework\TestCase;

/**
 * directory-provider-profile AC-25 (context isolation) and AC-24's source half (no `|raw` in
 * `directory/` templates). Deptrac enforces layers, not contexts, so these scans are the only proof
 * that Directory stands alone (ADR-0036 D1). Comments are stripped first (a docblock that names a
 * forbidden token to forbid it is documentation), and every scan asserts it read more than zero
 * files, so a wrong path cannot pass vacuously. Copied from `NotificationIsolationTest`.
 */
final class DirectoryIsolationTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }

    /**
     * @param list<string> $extensions
     *
     * @return array<string, string> path relative to the project root => source without comments
     */
    private function sourcesUnder(string $dir, array $extensions): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root().'/'.$dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !\in_array($file->getExtension(), $extensions, true)) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $relative = substr($file->getPathname(), \strlen(self::root()) + 1);

            $files[$relative] = match ($file->getExtension()) {
                'php' => self::withoutPhpComments($source),
                'twig' => preg_replace('/\{#.*?#\}/s', '', $source) ?? '',
                'xml' => preg_replace('/<!--.*?-->/s', '', $source) ?? '',
                default => $source,
            };
        }

        return $files;
    }

    private static function withoutPhpComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= \is_array($token) ? (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
        }

        return $code;
    }

    public function testDirectoryDomainAndApplicationReferenceNoOtherContext(): void
    {
        $offences = [];
        $scanned = 0;

        foreach (['src/Domain/Directory', 'src/Application/Directory'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php']) as $path => $code) {
                ++$scanned;
                // `Shared` is the shared kernel (Clock, UuidIdShape), not a bounded context.
                preg_match_all('/App\\\\(?:Domain|Application|Infrastructure)\\\\(?!Directory\\\\|Shared\\\\)\w+\\\\/', $code, $m);
                foreach ($m[0] as $hit) {
                    $offences[] = $path.': '.$hit;
                }
            }
        }

        self::assertGreaterThan(0, $scanned, 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offences);
    }

    public function testDirectoryDomainAndApplicationImportNoFrameworkOrVendor(): void
    {
        $offences = [];
        $scanned = 0;

        foreach (['src/Domain/Directory', 'src/Application/Directory'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php']) as $path => $code) {
                ++$scanned;
                preg_match_all('/^use (?!App\\\\)[A-Za-z]\w*\\\\[^;]+;/m', $code, $m);
                foreach ($m[0] as $hit) {
                    $offences[] = $path.': '.$hit;
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], $offences);
    }

    public function testTheProviderTableIsNamedOnlyUnderDirectoryInfrastructureAndTheMigration(): void
    {
        $scanned = 0;
        $named = [];

        foreach (['src', 'templates', 'config', 'migrations'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'twig', 'yaml', 'xml']) as $path => $code) {
                ++$scanned;
                if (1 === preg_match('/(?<!\w)directory_service_provider(?!\w)/', $code)) {
                    $named[] = $path;
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertNotSame([], $named, 'Nothing names the table, so the check below would prove nothing.');
        foreach ($named as $path) {
            self::assertTrue(
                str_starts_with($path, 'src/Infrastructure/Directory/') || str_starts_with($path, 'migrations/'),
                $path.' names directory_service_provider outside Infrastructure/Directory and the migration.',
            );
        }
    }

    public function testNothingUnderDirectoryInfrastructureNamesAnotherContextsTable(): void
    {
        $scanned = 0;
        $offences = [];

        foreach (['src/Infrastructure/Directory', 'templates/directory'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'twig', 'xml']) as $path => $code) {
                ++$scanned;
                if (1 === preg_match('/(?<!\w)(?:identity|listing|catalog|notification)_\w+/', $code, $m)) {
                    $offences[] = $path.': '.$m[0];
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], $offences, 'Directory reads no table of another context (ADR-0036 D1).');
    }

    public function testNoDirectoryTemplateUsesTheRawFilterOrSwitchesAutoescapingOff(): void
    {
        $scanned = 0;
        $offences = [];

        foreach ($this->sourcesUnder('templates/directory', ['twig']) as $path => $code) {
            ++$scanned;
            if (1 === preg_match('/\|\s*raw\b|autoescape\s+(?:false|\'?html\'?\s*=\s*false)|\{%\s*autoescape\s+false/', $code, $m)) {
                $offences[] = $path.': '.$m[0];
            }
        }

        self::assertGreaterThanOrEqual(3, $scanned, 'Expected show, mine and form templates.');
        self::assertSame([], $offences, 'Every value in directory/ is Twig-autoescaped (AC-24).');
    }

    /** directory-rooms-equipment AC-29: the scans above reach the room files and Directory's own Price and Currency. */
    public function testTheScansReachTheRoomFilesAndDirectorysOwnPriceAndCurrency(): void
    {
        $domain = array_keys($this->sourcesUnder('src/Domain/Directory', ['php']));
        $application = array_keys($this->sourcesUnder('src/Application/Directory', ['php']));
        $templates = array_keys($this->sourcesUnder('templates/directory', ['twig']));

        foreach (['Entity/Room.php', 'ValueObject/Price.php', 'ValueObject/Currency.php', 'ValueObject/RoomName.php', 'Exception/InvalidPrice.php'] as $file) {
            self::assertContains('src/Domain/Directory/'.$file, $domain);
        }
        self::assertContains('src/Application/Directory/Handler/AddRoomHandler.php', $application);
        self::assertContains('templates/directory/room_form.html.twig', $templates);
        self::assertContains('templates/directory/_room_spec.html.twig', $templates);
        self::assertContains('templates/directory/show.html.twig', $templates);
    }
}
