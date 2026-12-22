<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Identity;

use PHPUnit\Framework\TestCase;

/**
 * identity-erasure AC-10. Identity orchestrates an erasure across every context and must still know
 * none of them (ADR-0044 d.1). Deptrac enforces layers, not contexts. Copied from
 * `EditorialIsolationTest`.
 */
final class IdentityIsolationTest extends TestCase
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

    public function testIdentityDomainAndApplicationReferenceNoOtherContext(): void
    {
        $scanned = 0;
        $offences = [];
        foreach (['src/Domain/Identity', 'src/Application/Identity'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php']) as $path => $code) {
                ++$scanned;
                preg_match_all('/App\\\\(?:Domain|Application|Infrastructure)\\\\(?!Identity\\\\|Shared\\\\)\w+\\\\/', $code, $m);
                foreach ($m[0] as $hit) {
                    $offences[] = $path.': '.$hit;
                }
            }
        }

        self::assertGreaterThan(0, $scanned, 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offences);
    }

    public function testNoIdentityCodeRunsSqlOnAnotherContextsTable(): void
    {
        self::assertSame([], $this->foreignTablesIn('src/Infrastructure/Identity', 'identity'));
    }

    public function testEachHolderNamesOnlyItsOwnContextsTables(): void
    {
        foreach (['Listing' => 'listing', 'Directory' => 'directory', 'Notification' => 'notification'] as $context => $prefix) {
            self::assertSame([], $this->foreignTablesIn('src/Infrastructure/'.$context.'/Integration', $prefix));
        }
    }

    /** @return list<string> tables of another context named in SQL position */
    private function foreignTablesIn(string $dir, string $own): array
    {
        $files = $this->sourcesUnder($dir, ['php']);
        self::assertNotSame([], $files, $dir);
        $foreign = implode('|', array_diff(['identity', 'listing', 'catalog', 'directory', 'notification', 'search', 'editorial'], [$own]));
        $offences = [];
        foreach ($files as $path => $code) {
            preg_match_all('/\b(?:FROM|JOIN|INTO|UPDATE)\s+(?:'.$foreign.')_\w+/', $code, $m);
            foreach ($m[0] as $hit) {
                $offences[] = $path.': '.$hit;
            }
        }

        return $offences;
    }
}
