<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * directory-pin-picker AC-1 … AC-6: the place form carries the `pin-picker` wiring, the coordinate
 * inputs keep every attribute they had, and the JS-free write path is unchanged — including the
 * controller's `toFixed(6)` shape. The controller itself is `PinPickerScanTest` and the hand-checks.
 */
final class PinPickerFormTest extends WebTestCase
{
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string LATITUDE_ERROR = 'Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.';

    private KernelBrowser $client;
    private Connection $db;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'ann@example.com', self::PASSWORD);
    }

    /** @return array<string, string> */
    private function valid(string $latitude = '57.708900', string $longitude = '11.974600'): array
    {
        return [
            'kind' => 'studio',
            'name' => 'Sound Garage',
            'description' => 'Two rooms.',
            'address' => 'Första Långgatan 12, Göteborg',
            'latitude' => $latitude,
            'longitude' => $longitude,
        ];
    }

    /** @param array<string, string> $fields */
    private function create(array $fields): Crawler
    {
        $page = $this->client->request('GET', '/my-places/new');
        $csrf = $page->filter('input[name="service_provider_form[_token]"]')->attr('value');
        self::assertNotNull($csrf);

        return $this->client->request('POST', '/my-places/new', ['service_provider_form' => $fields + ['save' => '', '_token' => $csrf]]);
    }

    private function rows(): int
    {
        $count = $this->db->fetchOne('SELECT count(*) FROM directory_service_provider');
        self::assertIsInt($count);

        return $count;
    }

    /** AC-1's wiring, on any rendering of the form; returns the fieldset. */
    private function assertWired(Crawler $page): Crawler
    {
        $fieldset = $page->filter('fieldset[data-controller="pin-picker"]');
        self::assertCount(1, $fieldset);
        self::assertSame(
            ['lat' => 59.3293, 'lng' => 18.0686, 'zoom' => 11],
            json_decode((string) $fieldset->attr('data-pin-picker-default-value'), true, flags: \JSON_THROW_ON_ERROR),
        );

        $order = $fieldset->filter('[data-pin-picker-target]')->each(
            static fn (Crawler $node): string => (string) $node->attr('data-pin-picker-target'),
        );
        self::assertSame(['latitude', 'longitude', 'map'], $order, 'Inputs first (the accessible path), then exactly one map.');

        self::assertSame('service_provider_form_latitude', $fieldset->filter('[data-pin-picker-target="latitude"]')->attr('id'));
        self::assertSame('service_provider_form_longitude', $fieldset->filter('[data-pin-picker-target="longitude"]')->attr('id'));
        self::assertNotNull($fieldset->filter('[data-pin-picker-target="map"]')->attr('hidden'), 'The map is hidden until Leaflet loads.');
        self::assertCount(1, $fieldset->filter('[data-pin-picker-target="map"] .pin-picker-map'));

        return $fieldset;
    }

    /** AC-2: the target attributes were added to the type's `attr`, not swapped in for it. */
    private function assertInputsUnchanged(Crawler $page): void
    {
        foreach (['latitude' => '90', 'longitude' => '180'] as $field => $bound) {
            $input = $page->filter('#service_provider_form_'.$field);
            self::assertCount(1, $input);
            self::assertSame('service_provider_form['.$field.']', $input->attr('name'));
            self::assertSame('number', $input->attr('type'));
            self::assertSame('any', $input->attr('step'));
            self::assertSame('decimal', $input->attr('inputmode'));
            self::assertSame('-'.$bound, $input->attr('min'));
            self::assertSame($bound, $input->attr('max'));
            self::assertSame('change->pin-picker#sync', $input->attr('data-action'));
        }
    }

    public function testTheNewFormIsWiredAndItsInputsAreEmptyAndUnchanged(): void
    {
        $page = $this->client->request('GET', '/my-places/new');

        self::assertResponseIsSuccessful();
        $fieldset = $this->assertWired($page);
        self::assertSame('', (string) $fieldset->filter('#service_provider_form_latitude')->attr('value'));
        self::assertSame('', (string) $fieldset->filter('#service_provider_form_longitude')->attr('value'));
        $this->assertInputsUnchanged($page);
    }

    public function testTheControllersFixedPointShapeSavesAndTheEditPageIsWiredOnTheStoredPoint(): void
    {
        $this->create($this->valid());

        self::assertResponseStatusCodeSame(303);
        $row = $this->db->fetchAssociative('SELECT id, latitude, longitude FROM directory_service_provider');
        self::assertIsArray($row);
        self::assertSame(57.7089, $row['latitude']);
        self::assertSame(11.9746, $row['longitude']);

        self::assertIsString($row['id']);
        $page = $this->client->request('GET', '/my-places/'.$row['id'].'/edit');
        self::assertResponseIsSuccessful();
        $fieldset = $this->assertWired($page);
        self::assertSame('57.7089', $fieldset->filter('#service_provider_form_latitude')->attr('value'));
        self::assertSame('11.9746', $fieldset->filter('#service_provider_form_longitude')->attr('value'));
        $this->assertInputsUnchanged($page);
    }

    public function testARefusedPostStillRendersThePickerWithTheTypedTextAndWritesNothing(): void
    {
        $page = $this->create($this->valid('57,7'));

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::LATITUDE_ERROR, $page->filter('fieldset.place-form-point')->text());
        $fieldset = $this->assertWired($page);
        self::assertSame('57,7', $fieldset->filter('#service_provider_form_latitude')->attr('value'));
        self::assertSame(0, $this->rows());
    }

    public function testThePickerIsOnlyOnThePlaceFormAndThePlacesMapIsNotOnIt(): void
    {
        $places = $this->client->request('GET', '/places');
        self::assertResponseIsSuccessful();
        self::assertCount(0, $places->filter('[data-controller~="pin-picker"]'));
        self::assertCount(1, $places->filter('[data-controller~="places-map"]'), 'The /places check must look at a page that has a map.');

        $form = $this->client->request('GET', '/my-places/new');
        self::assertCount(0, $form->filter('[data-controller~="places-map"]'));
    }
}
