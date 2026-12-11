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

    /** listing-location AC-5 (mutation (g)): Listing's `Location` copies `GeoPoint`'s grammar byte for byte and imports nothing of Directory. */
    public function testLocationCopiesGeoPointsGrammarAndLengthAndImportsNothingFromDirectory(): void
    {
        $geoPoint = (string) file_get_contents(self::root().'/src/Domain/Directory/ValueObject/GeoPoint.php');
        $location = (string) file_get_contents(self::root().'/src/Domain/Listing/ValueObject/Location.php');
        $pattern = "#preg_match\\('/(\\^[^/]+\\$)/D'#";

        if (1 !== preg_match($pattern, $geoPoint, $g) || 1 !== preg_match($pattern, $location, $l)) {
            self::fail('No decimal pattern found in GeoPoint.php or Location.php: the scan cannot pin the copy.');
        }
        self::assertSame($g[1], $l[1], 'Location must use GeoPoint\'s decimal pattern verbatim (the one picker judges both).');

        $length = '/MAX_INPUT_LENGTH\s*=\s*(\d+)/';
        if (1 !== preg_match($length, $geoPoint, $gl) || 1 !== preg_match($length, $location, $ll)) {
            self::fail('No MAX_INPUT_LENGTH found in GeoPoint.php or Location.php.');
        }
        self::assertSame($gl[1], $ll[1]);

        self::assertSame(0, preg_match('/App\\\\Domain\\\\Directory/', $location), 'ADR-0019 d.1: never import another context.');
    }

    /** listing-location AC-17, mutation (o): after both writes, a bubbling `change` goes to each input, announced under the `writing` flag. */
    public function testSetPinAnnouncesBothWritesAsABubblingChangeUnderTheWritingFlag(): void
    {
        $code = $this->code();

        self::assertSame(1, substr_count($code, "dispatchEvent(new Event('change', { bubbles: true }))"), 'One dispatch, a bubbling change.');
        self::assertSame(1, preg_match('/for \(const target of \[this\.latitudeTarget, this\.longitudeTarget\]\) \{\s*target\.dispatchEvent\(/', $code), 'Both inputs are announced.');
        self::assertSame(1, preg_match('/this\.writing = true;\s*try \{\s*for \(const target of .*?\}\s*\} finally \{\s*this\.writing = false;\s*\}/s', $code), 'The announcement sits in try/finally under the flag: a throw must not leave sync() muted.');

        $setPin = strpos($code, 'setPin(latlng) {');
        $lastWrite = strrpos($code, 'longitudeTarget.value =');
        $dispatch = strpos($code, 'dispatchEvent(');
        self::assertNotFalse($setPin);
        self::assertNotFalse($lastWrite);
        self::assertNotFalse($dispatch);
        self::assertGreaterThan($lastWrite, $dispatch, 'Announce after both inputs hold the new values.');
        self::assertGreaterThan($setPin, $lastWrite);
    }

    /** listing-location AC-17, mutation (p): `sync()` ignores the picker's own event before anything else, so a click never pans. */
    public function testSyncReturnsFirstWhileTheControllerIsWriting(): void
    {
        self::assertSame(1, preg_match('/\bsync\(\) \{\s*if \(this\.writing\) \{\s*return;\s*\}/', $this->code()), 'The writing guard must be the first statement of sync().');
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
