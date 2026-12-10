<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Directory;

use PHPUnit\Framework\TestCase;

/**
 * directory-map AC-18: source scans of the `places-map` controller and of everything that could name
 * the tile server. Comments are stripped first (a docblock that names a forbidden token to forbid it
 * is documentation), and every scan asserts it read something, so a wrong path cannot pass vacuously.
 */
final class PlacesMapScanTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }

    private function raw(): string
    {
        return (string) file_get_contents(self::root().'/assets/controllers/places_map_controller.js');
    }

    /** The controller's code: block and line comments gone (a `//` right after a colon is a URL, not a comment). */
    private function code(): string
    {
        return preg_replace(['#/\*.*?\*/#s', '#(?<!:)//[^\n]*#'], '', $this->raw()) ?? '';
    }

    public function testTheControllerIsLazyAndTheMarkerIsTheFirstThingInTheFile(): void
    {
        self::assertGreaterThan(1000, \strlen($this->code()), 'The scan read (almost) nothing.');
        self::assertSame(1, preg_match("#^/\\* stimulusFetch: 'lazy' \\*/#", $this->raw()), 'The loader reads the marker only at the very start.');
    }

    public function testTheControllerListensForNoKeystrokeEvent(): void
    {
        $code = $this->code();

        self::assertSame(0, preg_match('/[\'"]input[\'"]/', $code), 'No listener for the input event.');
        self::assertSame(0, preg_match('/\binput->/', $code));
        self::assertSame(0, preg_match('/[\'"]key(up|down|press)[\'"]/', $code));
    }

    public function testPinsAreDivIconsNeverLeafletsDefaultImageIcon(): void
    {
        $code = $this->code();

        self::assertSame(0, preg_match('/Icon\.Default|marker-icon/', $code), 'Its image URLs 404 under AssetMapper.');
        self::assertStringContainsString('L.divIcon', $code);
    }

    public function testTheControllerNamesOurTileCacheAndTheAttributionLinkButNotTheTileServer(): void
    {
        $code = $this->code();

        self::assertStringContainsString('/tiles/{z}/{x}/{y}.png', $code);
        self::assertStringContainsString('openstreetmap.org/copyright', $code);
        self::assertSame(0, preg_match('/tile\.openstreetmap\.org/', $code));
    }

    public function testTheControllerHasOneRequestPathAndNoHeaderGames(): void
    {
        $code = $this->code();

        self::assertSame(1, substr_count($code, 'fetch('), 'One request path (ADR-0028 d.6).');
        self::assertSame(0, preg_match('#/_components|XMLHttpRequest|X-Requested-With|setInterval|localStorage|sessionStorage|umami#i', $code));
    }

    public function testNoTemplateOrAppAssetNamesTheTileServer(): void
    {
        $scanned = 0;
        $offenders = [];
        foreach (['templates', 'assets'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root().'/'.$dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if (!$file instanceof \SplFileInfo || !$file->isFile() || str_contains($file->getPathname(), '/assets/vendor/') || !\in_array($file->getExtension(), ['twig', 'js', 'css', 'scss'], true)) {
                    continue;
                }
                ++$scanned;
                // Twig comments and JS comments may name it to forbid it.
                $source = (string) file_get_contents($file->getPathname());
                $source = preg_replace(['/\{#.*?#\}/s', '#/\*.*?\*/#s'], '', $source) ?? '';
                if (str_contains($source, 'tile.openstreetmap.org')) {
                    $offenders[] = $file->getPathname();
                }
            }
        }

        self::assertGreaterThan(10, $scanned, 'The scan found (almost) no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offenders);
    }
}
