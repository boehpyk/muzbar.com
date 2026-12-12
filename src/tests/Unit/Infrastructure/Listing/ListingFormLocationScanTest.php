<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Listing;

use PHPUnit\Framework\TestCase;

/**
 * listing-location AC-18, mutation (q): inside a Live Component the pin picker's map wrapper must be
 * `data-live-ignore` (a morph would otherwise re-apply `hidden` and strip Leaflet's DOM), and the
 * location fieldset must sit outside the Details fieldset (its `aria-busy` dimming). Twig comments
 * are stripped first — the template's own comment names the attribute it explains.
 */
final class ListingFormLocationScanTest extends TestCase
{
    private function template(): string
    {
        $raw = (string) file_get_contents(\dirname(__DIR__, 4).'/templates/listing/components/ListingForm.html.twig');
        $code = preg_replace('/\{#.*?#\}/s', '', $raw) ?? '';
        self::assertGreaterThan(1000, \strlen($code), 'The scan read (almost) nothing.');

        return $code;
    }

    public function testTheMapWrapperCarriesDataLiveIgnore(): void
    {
        $template = $this->template();

        if (1 !== preg_match('/<div\b[^>]*\bclass="pin-picker"[^>]*>/', $template, $m)) {
            self::fail('No map wrapper found.');
        }
        self::assertMatchesRegularExpression('/\sdata-live-ignore(\s|=|>)/', $m[0]);
        self::assertStringContainsString('data-pin-picker-target="map"', $m[0]);
    }

    public function testTheMapWrapperIsInsideTheLocationFieldset(): void
    {
        $template = $this->template();

        if (1 !== preg_match('/<fieldset class="listing-form-location".*?<\/fieldset>/s', $template, $m)) {
            self::fail('No location fieldset found.');
        }
        self::assertStringContainsString('class="pin-picker"', $m[0]);
        self::assertStringContainsString('data-live-ignore', $m[0]);
    }

    public function testTheLocationFieldsetIsAfterAndOutsideTheDetailsFieldset(): void
    {
        $template = $this->template();

        $detailsOpen = strpos($template, '<fieldset class="listing-form-details"');
        $detailsClose = strpos($template, '</fieldset>', (int) $detailsOpen);
        $locationOpen = strpos($template, '<fieldset class="listing-form-location"');
        self::assertNotFalse($detailsOpen);
        self::assertNotFalse($detailsClose);
        self::assertNotFalse($locationOpen);
        self::assertGreaterThan($detailsClose, $locationOpen, 'The location fieldset must follow the Details fieldset, not sit inside it.');
    }
}
