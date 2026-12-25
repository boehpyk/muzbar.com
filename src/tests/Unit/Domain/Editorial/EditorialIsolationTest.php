<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial;

use PHPUnit\Framework\TestCase;

/**
 * editorial-articles AC-31 (context isolation) and AC-23's source half (no `|raw`, no autoescape off
 * under `templates/editorial/`). Deptrac enforces layers, not contexts, so these scans are the only
 * proof that Editorial stands alone (ADR-0041 decision 1). Comments are stripped first, and every
 * scan asserts it read more than zero files, so a wrong path cannot pass vacuously. Copied from
 * `DirectoryIsolationTest`.
 */
final class EditorialIsolationTest extends TestCase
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

    public function testEditorialDomainAndApplicationReferenceNoOtherContext(): void
    {
        $offences = [];
        $scanned = 0;

        foreach (['src/Domain/Editorial', 'src/Application/Editorial'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php']) as $path => $code) {
                ++$scanned;
                // `Shared` is the shared kernel (Clock, UuidIdShape), not a bounded context.
                preg_match_all('/App\\\\(?:Domain|Application|Infrastructure)\\\\(?!Editorial\\\\|Shared\\\\)\w+\\\\/', $code, $m);
                foreach ($m[0] as $hit) {
                    $offences[] = $path.': '.$hit;
                }
            }
        }

        self::assertGreaterThan(0, $scanned, 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offences);
    }

    public function testEditorialDomainAndApplicationImportNoFrameworkOrVendor(): void
    {
        $offences = [];
        $scanned = 0;

        foreach (['src/Domain/Editorial', 'src/Application/Editorial'] as $dir) {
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

    public function testEditorialsTablesAreNamedOnlyUnderEditorialInfrastructureAndTheMigration(): void
    {
        $scanned = 0;
        $named = [];

        foreach (['src', 'templates', 'config', 'migrations'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'twig', 'yaml', 'xml']) as $path => $code) {
                ++$scanned;
                if (1 === preg_match('/(?<!\w)editorial_(?:article|gear_brand|gear_model)(?!\w)/', $code)) {
                    $named[] = $path;
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertNotSame([], $named, 'Nothing names the table, so the check below would prove nothing.');
        foreach ($named as $path) {
            self::assertTrue(
                str_starts_with($path, 'src/Infrastructure/Editorial/') || str_starts_with($path, 'migrations/'),
                $path.' names an Editorial table outside Infrastructure/Editorial and the migration.',
            );
        }
    }

    public function testNothingUnderEditorialInfrastructureNamesAnotherContextsTable(): void
    {
        $scanned = 0;
        $offences = [];

        foreach (['src/Infrastructure/Editorial', 'templates/editorial'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'twig', 'xml']) as $path => $code) {
                ++$scanned;
                if (1 === preg_match('/(?<!\w)(?:identity|listing|catalog|directory|notification|search)_\w+/', $code, $m)) {
                    $offences[] = $path.': '.$m[0];
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], $offences, 'Editorial reads no table of another context (ADR-0041 D1).');
    }

    /**
     * Gear names are folded in one place (G-2, ADR-0045). Two halves: no PHP outside `MatchKey` keeps
     * `+` and `#` beside letters, and no SQL strips characters at all (`regexp_replace`, `translate`),
     * which any SQL copy of the key would have to do.
     */
    public function testTheMatchKeyIsFoldedOnlyInItsValueObject(): void
    {
        $folds = [];
        foreach (['src', 'migrations'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'xml']) as $path => $code) {
                if (1 === preg_match('/\\[\^(?=[^\]]*\+)(?=[^\]]*#)(?=[^\]]*\\\\p\{L\})|\b(?:regexp_replace|translate)\s*\(/i', $code)) {
                    $folds[] = $path;
                }
            }
        }

        self::assertSame(['src/Domain/Editorial/ValueObject/MatchKey.php'], $folds);
    }

    public function testNoEditorialTemplateUsesTheRawFilterOrSwitchesAutoescapingOff(): void
    {
        $scanned = 0;
        $offences = [];

        foreach ($this->sourcesUnder('templates/editorial', ['twig']) as $path => $code) {
            ++$scanned;
            if (1 === preg_match('/\|\s*raw\b|autoescape\s+(?:false|\'?html\'?\s*=\s*false)|\{%\s*autoescape\s+false/', $code, $m)) {
                $offences[] = $path.': '.$m[0];
            }
        }

        self::assertGreaterThanOrEqual(6, $scanned, 'Expected show, index, the partial and the three admin templates.');
        self::assertSame([], $offences, 'Every value in editorial/ is Twig-autoescaped, the body only via article_markdown (AC-23).');
    }

    public function testTheBodyIsOutputOnlyThroughTheArticleMarkdownFilter(): void
    {
        $withFilter = [];
        foreach ($this->sourcesUnder('templates/editorial', ['twig']) as $path => $code) {
            if (str_contains($code, 'article_markdown')) {
                $withFilter[] = $path;
            }
            // Title and lede are never passed through the safe filter (mutation (n)).
            self::assertSame(0, preg_match('/(?:title|lede)\s*\|\s*article_markdown/', $code), $path);
        }

        self::assertSame(['templates/editorial/_article.html.twig'], $withFilter);
    }

    public function testTheOnlySafeHtmlFilterInEditorialInfrastructureIsArticleMarkdown(): void
    {
        $scanned = 0;
        $safe = 0;
        foreach ($this->sourcesUnder('src/Infrastructure/Editorial', ['php']) as $code) {
            ++$scanned;
            $safe += substr_count($code, "is_safe: ['html']") + substr_count($code, "'is_safe' => ['html']");
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame(1, $safe);
    }
}
