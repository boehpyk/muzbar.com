<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Media;

use PHPUnit\Framework\TestCase;

/**
 * article-header-image AC-26: the shared image base knows no context — neither a namespace nor a
 * table of one (ADR-0046). `EditorialIsolationTest`'s shape: comments stripped, more than zero files.
 */
final class MediaIsolationTest extends TestCase
{
    public function testInfrastructureMediaNamesNoContextAndNoContextsTable(): void
    {
        $scanned = 0;
        $offences = [];
        $root = \dirname(__DIR__, 4).'/src/Infrastructure/Media';

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || 'php' !== $file->getExtension()) {
                continue;
            }
            ++$scanned;
            $code = '';
            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                $code .= \is_array($token) ? (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
            }
            preg_match_all('/\b(?:Catalog|Listing|Directory|Identity|Billing|Notification|Search|Editorial)\\\\|(?<!\w)(?:catalog|listing|directory|identity|billing|notification|search|editorial)_\w+/', $code, $m);
            foreach ($m[0] as $hit) {
                $offences[] = $file->getFilename().': '.$hit;
            }
        }

        self::assertGreaterThan(0, $scanned, 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offences);
    }
}
