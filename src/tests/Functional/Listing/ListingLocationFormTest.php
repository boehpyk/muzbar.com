<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Entity\Listing;
use App\Tests\Factory\ListingFactory;
use App\Tests\Support\BuildsTheValuesTree;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Monolog\Handler\TestHandler;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * listing-location AC-10 (the precise pin is nowhere), AC-12 (`/sell`, JS-free), AC-13 (edit: the
 * pre-fill, "save unchanged keeps it", clearing, someone else's listing) and AC-15 (the help text),
 * over HTTP against the real database (DAMA). Ann sells, Bob is another user; the tree is the values
 * tree (Instruments > Guitars > Electric, Instruments > Bass).
 */
final class ListingLocationFormTest extends WebTestCase
{
    use BuildsTheValuesTree;
    use ClearsRateLimiters;
    use ReadsListingPages;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string PIN_LAT = '59.334567';
    private const string PIN_LNG = '18.071234';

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
        $this->buildTheCategories();
    }

    // ---------------------------------------------------------------- helpers

    private function signIn(string $email = 'ann@example.com'): User
    {
        $user = $this->registerUserWithKnownCredentials($email, self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, $email, self::PASSWORD);

        return $user;
    }

    /**
     * @return array<string, string>
     */
    private function validFields(): array
    {
        return [
            'title' => 'Fender Precision V',
            'description' => 'Mint condition',
            'price' => '1234.50',
            'currency' => 'EUR',
            'category' => $this->electric->id()->toString(),
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    private function post(string $path, array $fields, string $tokenFrom = '/sell'): Crawler
    {
        $token = $this->client->request('GET', $tokenFrom)->filter('input[name="listing_form[_token]"]')->attr('value');
        self::assertNotNull($token);
        $fields['_token'] = $token;

        return $this->client->request('POST', $path, ['listing_form' => $fields]);
    }

    /**
     * @return array{float|null, float|null}
     */
    private function storedArea(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT location_latitude, location_longitude FROM listing_listing WHERE id = ?', [$id]);
        self::assertIsArray($row);

        foreach ($row as $value) {
            if (null !== $value && !\is_float($value)) {
                self::fail('A coordinate column must hydrate as float or null.');
            }
        }

        return [$row['location_latitude'], $row['location_longitude']];
    }

    private function onlyListingId(): string
    {
        $ids = $this->db->fetchFirstColumn('SELECT id FROM listing_listing');
        self::assertCount(1, $ids);
        self::assertIsString($ids[0]);

        return $ids[0];
    }

    /**
     * @return list<string>
     */
    private function errorsOn(Crawler $page, string $field): array
    {
        return $page->filter('#listing_form_'.$field)->ancestors()->first()->filter('li')->each(static fn (Crawler $li): string => trim($li->text()));
    }

    private function valueOf(Crawler $page, string $field): string
    {
        return (string) $page->filter('#listing_form_'.$field)->attr('value');
    }

    private function located(User $seller, string $lat, string $lng): Listing
    {
        return ListingFactory::new()->soldBy($seller)->inCategory($this->electric)->locatedAt($lat, $lng)->create();
    }

    // ---------------------------------------------------------------- AC-12

    public function testASellPostWithAPinStoresTheSnappedAreaAndRedirects(): void
    {
        $this->signIn();

        $this->post('/sell', $this->validFields() + ['latitude' => self::PIN_LAT, 'longitude' => self::PIN_LNG]);

        self::assertResponseStatusCodeSame(303);
        self::assertSame([59.35, 18.05], $this->storedArea($this->onlyListingId()));
    }

    public function testASellPostWithBothCoordinatesBlankStoresNoLocation(): void
    {
        $this->signIn();

        $this->post('/sell', $this->validFields() + ['latitude' => '', 'longitude' => '']);

        self::assertResponseStatusCodeSame(303);
        self::assertSame([null, null], $this->storedArea($this->onlyListingId()));
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function refusedPins(): iterable
    {
        $both = 'Enter both latitude and longitude, or leave both empty.';
        $lat = 'Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.';
        $lng = 'Enter a longitude between -180 and 180 in decimal degrees, e.g. 11.947380.';

        yield 'latitude blank' => ['', '18.07', 'latitude', $both];
        yield 'longitude blank' => ['59.33', '', 'longitude', $both];
        yield 'latitude exponent' => ['1e1', '18.07', 'latitude', $lat];
        yield 'latitude out of range' => ['91', '18.07', 'latitude', $lat];
        yield 'longitude out of range' => ['59.33', '181', 'longitude', $lng];
    }

    #[DataProvider('refusedPins')]
    public function testARefusedPinIs422WithTheMessageOnTheNamedFieldAndNothingIsWritten(string $lat, string $lng, string $field, string $message): void
    {
        $this->signIn();

        $page = $this->post('/sell', $this->validFields() + ['latitude' => $lat, 'longitude' => $lng]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([$message], $this->errorsOn($page, $field));
        self::assertSame([], $this->errorsOn($page, 'latitude' === $field ? 'longitude' : 'latitude'));
        self::assertSame($lat, $this->valueOf($page, 'latitude'), 'The typed value re-renders as typed.');
        self::assertSame($lng, $this->valueOf($page, 'longitude'), 'The typed value re-renders as typed.');
        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM listing_listing'));
    }

    public function testBothCoordinatesWrongReportsTheLatitudesMessageOnly(): void
    {
        $this->signIn();

        $page = $this->post('/sell', $this->validFields() + ['latitude' => '91', 'longitude' => '181']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.'], $this->errorsOn($page, 'latitude'));
        self::assertSame([], $this->errorsOn($page, 'longitude'));
    }

    public function testAValidLocationBesideAnotherRefusedFieldReRendersTheTypedPin(): void
    {
        $this->signIn();

        $page = $this->post('/sell', ['title' => 'x'] + $this->validFields() + ['latitude' => self::PIN_LAT, 'longitude' => self::PIN_LNG]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(self::PIN_LAT, $this->valueOf($page, 'latitude'));
        self::assertSame(self::PIN_LNG, $this->valueOf($page, 'longitude'));
        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM listing_listing'));
    }

    // ---------------------------------------------------------------- AC-13

    public function testTheEditPageIsPrefilledWithTheStoredArea(): void
    {
        $ann = $this->signIn();
        $draft = $this->located($ann, self::PIN_LAT, self::PIN_LNG);

        $page = $this->client->request('GET', '/sell/drafts/'.$draft->id()->toString().'/edit');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('59.35', $this->valueOf($page, 'latitude'));
        self::assertSame('18.05', $this->valueOf($page, 'longitude'));
    }

    /**
     * Mutation (l): without the pre-fill a plain save would clear the area (blank = clear). Submits
     * the page's own form, so what is posted is exactly what the page rendered — including a whole
     * degree, which prints as "18", not "18.0".
     *
     * @return iterable<string, array{string, string, float, float}>
     */
    public static function storedAreas(): iterable
    {
        yield 'a snapped pin' => [self::PIN_LAT, self::PIN_LNG, 59.35, 18.05];
        yield 'a whole-degree latitude' => ['18.0', '59.35', 18.0, 59.35];
        yield 'both negative' => ['-33.868', '-70.65', -33.85, -70.65];
        yield 'the zero point' => ['0', '0', 0.0, 0.0];
    }

    #[DataProvider('storedAreas')]
    public function testSavingTheEditPageUnchangedKeepsTheLocation(string $lat, string $lng, float $expectedLat, float $expectedLng): void
    {
        $ann = $this->signIn();
        $draft = $this->located($ann, $lat, $lng);
        $path = '/sell/drafts/'.$draft->id()->toString().'/edit';

        $form = $this->client->request('GET', $path)->selectButton('Save draft')->form();
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(303);
        self::assertSame([$expectedLat, $expectedLng], $this->storedArea($draft->id()->toString()));
    }

    public function testClearingBothInputsOnEditClearsTheLocation(): void
    {
        $ann = $this->signIn();
        $draft = $this->located($ann, self::PIN_LAT, self::PIN_LNG);
        $path = '/sell/drafts/'.$draft->id()->toString().'/edit';

        $this->post($path, $this->validFields() + ['latitude' => '', 'longitude' => ''], $path);

        self::assertResponseStatusCodeSame(303);
        self::assertSame([null, null], $this->storedArea($draft->id()->toString()));
    }

    public function testEditingToANewPinReplacesTheArea(): void
    {
        $ann = $this->signIn();
        $draft = $this->located($ann, self::PIN_LAT, self::PIN_LNG);
        $path = '/sell/drafts/'.$draft->id()->toString().'/edit';

        $this->post($path, $this->validFields() + ['latitude' => '57.699124', 'longitude' => '11.947380'], $path);

        self::assertResponseStatusCodeSame(303);
        self::assertSame([57.7, 11.95], $this->storedArea($draft->id()->toString()));
    }

    public function testARefusedPinOnEditLeavesTheStoredAreaAndReRendersWhatWasTyped(): void
    {
        $ann = $this->signIn();
        $draft = $this->located($ann, self::PIN_LAT, self::PIN_LNG);
        $path = '/sell/drafts/'.$draft->id()->toString().'/edit';

        $page = $this->post($path, $this->validFields() + ['latitude' => '59.33', 'longitude' => ''], $path);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['Enter both latitude and longitude, or leave both empty.'], $this->errorsOn($page, 'longitude'));
        self::assertSame('59.33', $this->valueOf($page, 'latitude'));
        self::assertSame([59.35, 18.05], $this->storedArea($draft->id()->toString()));
    }

    public function testSomeoneElsesDraftIsStillA404ForAnEditWithALocationAndItsAreaDoesNotMove(): void
    {
        $ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
        $draft = $this->located($ann, self::PIN_LAT, self::PIN_LNG);
        $path = '/sell/drafts/'.$draft->id()->toString().'/edit';
        $this->signIn('bob@example.com');

        $this->client->request('GET', $path);
        self::assertResponseStatusCodeSame(404);
        $this->post($path, $this->validFields() + ['latitude' => '57.699124', 'longitude' => '11.947380'], '/sell');

        self::assertResponseStatusCodeSame(404);
        self::assertSame([59.35, 18.05], $this->storedArea($draft->id()->toString()));
    }

    // ---------------------------------------------------------------- AC-15

    public function testTheLocationFieldsetIsMarkedOptionalAndSaysTheRoundingAndWhatBuyersSee(): void
    {
        $ann = $this->signIn();
        $draft = $this->located($ann, self::PIN_LAT, self::PIN_LNG);

        foreach (['/sell', '/sell/drafts/'.$draft->id()->toString().'/edit'] as $path) {
            $page = $this->client->request('GET', $path);

            $fieldset = $page->filter('fieldset.listing-form-location');
            self::assertCount(1, $fieldset, $path);
            self::assertStringContainsString('(optional)', $fieldset->filter('legend')->text(), $path);
            $help = $fieldset->filter('p.listing-form-help')->first()->text();
            self::assertStringContainsString('rounded to about 5 km', $help, $path);
            self::assertStringContainsString('buyers see only that area', $help, $path);
            self::assertCount(1, $fieldset->filter('#listing_form_latitude'), $path);
            self::assertCount(1, $fieldset->filter('#listing_form_longitude'), $path);
            self::assertCount(0, $page->filter('fieldset.listing-form-details fieldset.listing-form-location, fieldset.listing-form-location fieldset.listing-form-details'));
        }
    }

    // ---------------------------------------------------------------- AC-18 (rendered)

    public function testTheRenderedMapWrapperIsLiveIgnoredInsideTheLocationFieldsetAndOutsideDetails(): void
    {
        $ann = $this->signIn();
        $draft = $this->located($ann, self::PIN_LAT, self::PIN_LNG);

        foreach (['/sell', '/sell/drafts/'.$draft->id()->toString().'/edit'] as $path) {
            $page = $this->client->request('GET', $path);

            self::assertCount(1, $page->filter('fieldset.listing-form-location div.pin-picker[data-live-ignore][data-pin-picker-target="map"]'), $path);
            self::assertCount(0, $page->filter('fieldset.listing-form-details fieldset.listing-form-location'), $path);
        }
    }

    // ---------------------------------------------------------------- AC-10

    public function testThePrecisePinIsNowhereInTheRowAndNoLogRecordOfTheRequest(): void
    {
        $this->signIn();

        $this->post('/sell', $this->validFields() + ['latitude' => self::PIN_LAT, 'longitude' => self::PIN_LNG]);
        self::assertResponseStatusCodeSame(303);

        $row = $this->db->fetchOne('SELECT row_to_json(l) FROM listing_listing l');
        self::assertIsString($row);
        self::assertStringContainsString('"location_latitude":59.35', $row, 'The row must hold the area, so the scan below is not vacuous.');
        foreach ([self::PIN_LAT, self::PIN_LNG] as $pin) {
            self::assertStringNotContainsString($pin, $row);
        }

        // Registered by config/packages/test/ only; PHPStan's container is the dev one.
        // @phpstan-ignore symfonyContainer.serviceNotFound
        $handler = self::getContainer()->get(TestHandler::class);
        self::assertInstanceOf(TestHandler::class, $handler);
        $records = $handler->getRecords();
        self::assertNotSame([], $records, 'The recording handler captured nothing, so the scan would prove nothing.');
        foreach ($records as $record) {
            $haystack = $this->flatten($record);
            foreach ([self::PIN_LAT, self::PIN_LNG] as $pin) {
                self::assertStringNotContainsString($pin, $haystack, "A '{$record->channel}' record at {$record->level->getName()} carries the pin: {$record->message}");
            }
        }
    }

    private function flatten(LogRecord $record): string
    {
        $normalise = static function (mixed $value) use (&$normalise): mixed {
            if ($value instanceof \Throwable) {
                $chain = [];
                for ($e = $value; null !== $e; $e = $e->getPrevious()) {
                    $chain[] = $e::class.': '.$e->getMessage();
                }

                return $chain;
            }
            if ($value instanceof \Stringable) {
                return (string) $value;
            }
            if (\is_array($value)) {
                return array_map($normalise, $value);
            }

            return \is_scalar($value) || null === $value ? $value : get_debug_type($value);
        };

        return $record->message.' '.json_encode([$normalise($record->context), $normalise($record->extra)], \JSON_PARTIAL_OUTPUT_ON_ERROR | \JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
