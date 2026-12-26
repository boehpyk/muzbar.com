<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Media;

use App\Infrastructure\Media\MediaStore;
use PHPUnit\Framework\TestCase;

/**
 * multi-file-upload AC-12, AC-17, AC-19: source scans of the `photo-upload` controller and its build
 * guards. Comments are stripped first, and every scan asserts it read something.
 */
final class PhotoUploadScanTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }

    private function raw(): string
    {
        return (string) file_get_contents(self::root().'/assets/controllers/photo_upload_controller.js');
    }

    /** The controller's code: block and line comments gone (a `//` right after a colon is a URL, not a comment). */
    private function code(): string
    {
        $code = preg_replace(['#/\*.*?\*/#s', '#(?<!:)//[^\n]*#'], '', $this->raw()) ?? '';
        self::assertGreaterThan(1000, \strlen($code), 'The scan read (almost) nothing.');

        return $code;
    }

    public function testTheControllerIsLazyAndTheMarkerIsTheFirstThingInTheFile(): void
    {
        self::assertSame(1, preg_match("#^/\\* stimulusFetch: 'lazy' \\*/#", $this->raw()), 'The loader reads the marker only at the very start.');
    }

    public function testTheControllerNeverWritesHtmlFromAString(): void
    {
        self::assertSame(0, preg_match('/innerHTML|insertAdjacentHTML|outerHTML/', $this->code()), 'A file name is untrusted.');
    }

    public function testTheSizeTheControllerComparesWithIsMediaStores(): void
    {
        $code = $this->code();

        if (1 !== preg_match('/\bconst MAX_BYTES = (\d+(?:\s*\*\s*\d+)*);/', $code, $m)) {
            self::fail('No `const MAX_BYTES = …;` product of integers in the controller.');
        }
        self::assertSame(MediaStore::MAX_BYTES, array_product(array_map(intval(...), explode('*', $m[1]))));
        self::assertStringContainsString('file.size > MAX_BYTES', $code, 'The pinned constant must be the one compared with.');
    }

    public function testTheImageListsTheControllerAndTheDeployFetchesIt(): void
    {
        $repo = \dirname(self::root());
        if (!is_file($repo.'/docker/php/Dockerfile') || !is_file($repo.'/.github/workflows/deploy.yml')) {
            self::markTestSkipped('The Dockerfile and deploy.yml are outside the dev container; CI (a repository checkout) reads them.');
        }

        self::assertStringContainsString('public/assets/controllers/photo_upload_controller-*.js', (string) file_get_contents($repo.'/docker/php/Dockerfile'));
        self::assertStringContainsString("'/assets/controllers/photo_upload_controller-[A-Za-z0-9_-]*\\.js:javascript'", (string) file_get_contents($repo.'/.github/workflows/deploy.yml'));
    }
}
