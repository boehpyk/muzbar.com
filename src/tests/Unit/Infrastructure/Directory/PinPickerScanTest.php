<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Directory;

use PHPUnit\Framework\TestCase;

/**
 * directory-pin-picker AC-7 … AC-13: source scans of the `pin-picker` controller and its build guards.
 * Comments are stripped first (the docblock names forbidden tokens to forbid them), and every scan
 * asserts it read something, so a wrong path cannot pass vacuously. `PlacesMapScanTest`'s template
 * and asset scan covers this file for the tile host too.
 */
final class PinPickerScanTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }

    private function raw(): string
    {
        return (string) file_get_contents(self::root().'/assets/controllers/pin_picker_controller.js');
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
        $this->code();
        self::assertSame(1, preg_match("#^/\\* stimulusFetch: 'lazy' \\*/#", $this->raw()), 'The loader reads the marker only at the very start.');
    }

    public function testTilesComeFromOurCacheAndPinsAreDivIcons(): void
    {
        $code = $this->code();

        self::assertStringContainsString('/tiles/{z}/{x}/{y}.png', $code);
        self::assertStringContainsString('openstreetmap.org/copyright', $code);
        self::assertSame(0, preg_match('/tile\.openstreetmap\.org/', $code));
        self::assertStringContainsString('L.divIcon', $code);
        self::assertSame(0, preg_match('/Icon\.Default|marker-icon/', $code), 'Its image URLs 404 under AssetMapper.');
    }

    public function testEveryInputWriteIsSixDecimalsOfAWrappedPoint(): void
    {
        $code = $this->code();

        $writes = preg_match_all('/\.value\s*=(?!=)([^;]*);/', $code, $m);
        self::assertGreaterThanOrEqual(2, $writes, 'Both inputs are written.');
        foreach ($m[1] as $rhs) {
            self::assertMatchesRegularExpression('/\.toFixed\(6\)\s*$/', $rhs, 'An input write that is not toFixed(6): '.$rhs);
        }
        self::assertSame(0, preg_match('/valueAsNumber|setAttribute\(\s*[\'"]value/', $code), 'Those setters print with JS\'s own number rule — `5e-7`.');
        self::assertStringContainsString('.wrap()', $code);
        self::assertSame(0, preg_match('/toString\(|String\(|`/', $code), 'No String()/toString()/template literal: `5e-7` is refused.');
    }

    public function testTheControllerMakesNoRequestAndNeverSubmits(): void
    {
        self::assertSame(0, preg_match('/fetch\(|XMLHttpRequest|sendBeacon|\.submit\(|requestSubmit|localStorage|sessionStorage|geolocation|umami/i', $this->code()));
    }

    public function testTheControllerListensForNoKeystrokeEvent(): void
    {
        $code = $this->code();

        self::assertSame(0, preg_match('/[\'"]input[\'"]/', $code), 'No listener for the input event.');
        self::assertSame(0, preg_match('/\binput->/', $code));
        self::assertSame(0, preg_match('/key(up|down|press)/i', $code));
    }

    public function testTheValidPairIsGeoPointsGrammarAndRanges(): void
    {
        $geoPoint = (string) file_get_contents(self::root().'/src/Domain/Directory/ValueObject/GeoPoint.php');
        if (1 !== preg_match("#preg_match\\('/(\\^[^/]+\\$)/D'#", $geoPoint, $m)) {
            self::fail('No decimal pattern found in GeoPoint.php: the scan cannot pin the copy.');
        }

        $code = $this->code();
        self::assertStringContainsString('/'.$m[1].'/', $code, 'The controller must use GeoPoint\'s pattern verbatim — change both together.');
        if (1 !== preg_match('/MAX_INPUT_LENGTH = (\d+)/', $geoPoint, $len)) {
            self::fail('No MAX_INPUT_LENGTH found in GeoPoint.php.');
        }
        self::assertStringContainsString('MAX_INPUT_LENGTH = '.$len[1].';', $code);
        self::assertSame(1, preg_match('/!DECIMAL\.test\(trimmed\)/', $code), 'The pattern must be what decides, not a constant beside the decision.');
        self::assertSame(1, preg_match('/trimmed\.length > MAX_INPUT_LENGTH/', $code));
        self::assertSame(0, preg_match('/isFinite|Number\(/', $code), 'Number() accepts 1e1 and 0x1A: the pin would show a point Save refuses.');
        self::assertSame(1, preg_match('/latitudeTarget\.value,\s*90\)/', $code));
        self::assertSame(1, preg_match('/longitudeTarget\.value,\s*180\)/', $code));
        self::assertStringContainsString('value < -bound || value > bound', $code, 'GeoPoint\'s ranges are inclusive: a typed 90 or 180 shows a pin.');
    }

    public function testTheImageListsTheControllerAndTheDeployFetchesIt(): void
    {
        $repo = \dirname(self::root());
        if (!is_file($repo.'/docker/php/Dockerfile') || !is_file($repo.'/.github/workflows/deploy.yml')) {
            self::markTestSkipped('The Dockerfile and deploy.yml are outside the dev container; CI (a repository checkout) reads them.');
        }

        self::assertStringContainsString('public/assets/controllers/pin_picker_controller-*.js', (string) file_get_contents($repo.'/docker/php/Dockerfile'));
        self::assertStringContainsString("'/assets/controllers/pin_picker_controller-[A-Za-z0-9_-]*\\.js:javascript'", (string) file_get_contents($repo.'/.github/workflows/deploy.yml'));
    }
}
