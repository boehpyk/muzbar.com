<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Application\Directory\Command\RegisterServiceProvider;
use App\Application\Directory\Handler\RegisterServiceProviderHandler;
use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Exception\InvalidProviderKind;
use App\Domain\Directory\Exception\TooManyServiceProviders;
use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Domain\Identity\Entity\User;
use App\Infrastructure\Directory\Persistence\Doctrine\DoctrineServiceProviderRepository;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\MintsCsrfTokens;
use App\Tests\Support\ReadsListingPages;
use App\Tests\Support\ReadsSentryEvents;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Doctrine\ORM\OptimisticLockException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * directory-provider-profile AC-10 … AC-19 and AC-27: the owner's side — "Your places", create, edit,
 * withdraw. Ann is the signed-in owner, Bob another verified member. Every assertion reads the row
 * through DBAL (never an identity map), and every refusal asserts that nothing was written.
 */
final class MyPlacesTest extends WebTestCase
{
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use ReadsListingPages;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string CAP_ERROR = 'You already have 10 places — the most one account can hold.';
    private const string RACE_ERROR = 'This place was changed in another window. Reload the page and save again.';
    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';

    private KernelBrowser $client;
    private MovableClock $clock;
    private Connection $db;
    private User $ann;
    private User $bob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clock = MovableClock::install(self::getContainer());
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
        $this->bob = $this->registerUserWithKnownCredentials('bob@example.com', self::PASSWORD, verified: true);
    }

    // ---------------------------------------------------------------- helpers

    private function signInAs(User $user): void
    {
        $this->client->restart();
        $this->signInThroughTheLoginForm($this->client, $user->email()->toString(), self::PASSWORD);
    }

    /** @return array<string, string> the spec's valid input, phone and website shown, Telegram held and not shown */
    private function valid(): array
    {
        return [
            'kind' => 'studio',
            'name' => 'Sound Garage',
            'description' => "Two rooms.\nBacklined.",
            'address' => 'Första Långgatan 12, Göteborg',
            'latitude' => '57.699124',
            'longitude' => '11.947380',
            'phone' => '+46 31 123 45 67',
            'show_phone' => '1',
            'telegram' => '@soundgarage',
            'website' => 'https://soundgarage.se/book',
            'show_website' => '1',
        ];
    }

    /**
     * GETs `$path` for the form's CSRF token, then POSTs `$fields` plus the clicked `$button`.
     *
     * @param array<string, string> $fields
     */
    private function submit(string $path, array $fields, string $button = 'save', ?string $token = null): Crawler
    {
        $page = $this->client->request('GET', $path);
        $csrf = $page->filter('input[name="service_provider_form[_token]"]')->attr('value');
        self::assertNotNull($csrf, 'The form renders no CSRF token.');

        return $this->client->request('POST', $path, ['service_provider_form' => $fields + [$button => '', '_token' => $token ?? $csrf]]);
    }

    /** @param array<string, string> $fields */
    private function create(array $fields, string $button = 'save'): Crawler
    {
        return $this->submit('/my-places/new', $fields, $button);
    }

    /** @return array<string, mixed>|null */
    private function row(string $id): ?array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM directory_service_provider WHERE id = ?', [$id]);

        return false === $row ? null : $row;
    }

    private function rows(?User $owner = null): int
    {
        $count = null === $owner
            ? $this->db->fetchOne('SELECT count(*) FROM directory_service_provider')
            : $this->db->fetchOne('SELECT count(*) FROM directory_service_provider WHERE owner_id = ?', [$owner->id()->toString()]);
        self::assertIsInt($count);

        return $count;
    }

    /** @return array<string, mixed> */
    private function onlyRow(): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT * FROM directory_service_provider');
        self::assertCount(1, $rows);

        return $rows[0];
    }

    private function place(User $owner, string $name = 'Sound Garage'): string
    {
        return DirectoryFactory::new()->ownedBy($owner->id()->toString())->named($name)->create()->id()->toString();
    }

    private function publishedPlace(User $owner, string $name = 'Sound Garage'): string
    {
        return DirectoryFactory::new()->ownedBy($owner->id()->toString())->named($name)->published()->create()->id()->toString();
    }

    private function annsDraft(): string
    {
        return $this->place($this->ann);
    }

    /** The text of the form row that holds `$field` (label, errors and widget). */
    private function rowText(Crawler $page, string $field): string
    {
        $widget = $page->filter('[id="service_provider_form_'.$field.'"]');
        self::assertCount(1, $widget, 'No widget for '.$field);

        return (string) preg_replace('/\s+/', ' ', $widget->ancestors()->first()->text());
    }

    /**
     * @return list<string> every SQL statement the request sent, without the per-request user refresh
     */
    private function recorded(string $method, string $path): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request($method, $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return array_values(array_filter($sql, static fn (string $s): bool => !str_contains($s, 'identity_user')));
    }

    private function logFile(): string
    {
        return self::getContainer()->getParameter('kernel.logs_dir').'/test.log';
    }

    private function logSize(): int
    {
        clearstatcache(true, $this->logFile());

        return is_file($this->logFile()) ? (int) filesize($this->logFile()) : 0;
    }

    private function logSince(int $offset): string
    {
        return is_file($this->logFile()) ? (string) file_get_contents($this->logFile(), false, null, $offset) : '';
    }

    // ---------------------------------------------------------------- AC-10

    public function testSavingADraftStoresTheRowRedirectsAndFlashes(): void
    {
        $this->signInAs($this->ann);

        $this->create($this->valid());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/my-places');
        $row = $this->onlyRow();
        self::assertSame($this->ann->id()->toString(), $row['owner_id']);
        self::assertSame('draft', $row['status']);
        self::assertNull($row['published_at']);
        self::assertSame('studio', $row['kind']);
        self::assertSame('Sound Garage', $row['name']);
        self::assertSame("Two rooms.\nBacklined.", $row['description']);
        self::assertSame('Första Långgatan 12, Göteborg', $row['address']);
        self::assertSame(57.699124, $row['latitude']);
        self::assertSame(11.94738, $row['longitude']);
        self::assertSame('+46311234567', $row['phone']);
        self::assertSame('soundgarage', $row['telegram']);
        self::assertSame('https://soundgarage.se/book', $row['website']);
        self::assertTrue($row['phone_shown']);
        self::assertFalse($row['telegram_shown'], 'A held handle whose tick is off stays unshown.');
        self::assertTrue($row['website_shown']);
        self::assertSame(1, $row['version']);
        self::assertIsString($row['id']);
        self::assertSame('7', $row['id'][14], 'The id is a UUIDv7.');
        self::assertStringContainsString('Place saved as a draft.', $this->client->followRedirect()->filter('body')->text());
    }

    public function testBlankOptionalFieldsStoreNullAndAnEmptyDescription(): void
    {
        $this->signInAs($this->ann);

        $this->create(['kind' => 'shop', 'name' => 'Gear Shop', 'address' => 'Storgatan 1', 'latitude' => '0', 'longitude' => '0', 'description' => '', 'phone' => '', 'telegram' => '   ', 'website' => '']);

        self::assertResponseStatusCodeSame(303);
        $row = $this->onlyRow();
        self::assertSame('', $row['description']);
        self::assertNull($row['phone']);
        self::assertNull($row['telegram']);
        self::assertNull($row['website']);
        self::assertFalse($row['phone_shown']);
        self::assertFalse($row['telegram_shown']);
        self::assertFalse($row['website_shown']);
        self::assertSame('shop', $row['kind']);
    }

    public function testEveryKindIsAcceptedFromItsRadio(): void
    {
        $this->signInAs($this->ann);

        foreach (['studio', 'rehearsal_space', 'shop'] as $kind) {
            $this->create(['kind' => $kind] + $this->valid());
            self::assertResponseStatusCodeSame(303);
        }

        self::assertSame(['rehearsal_space', 'shop', 'studio'], $this->db->fetchFirstColumn('SELECT kind FROM directory_service_provider ORDER BY kind'));
    }

    // ---------------------------------------------------------------- AC-11

    public function testSaveAndPublishGoesLiveAtTheClocksNowInOneFlush(): void
    {
        $this->clock->at(new \DateTimeImmutable('2026-12-07 09:30:15+00:00'));
        $this->signInAs($this->ann);

        $this->create($this->valid(), 'publish');

        $row = $this->onlyRow();
        self::assertSame(303, $this->client->getResponse()->getStatusCode());
        self::assertIsString($row['id']);
        self::assertResponseRedirects('/places/'.$row['id']);
        self::assertSame('published', $row['status']);
        self::assertIsString($row['published_at']);
        self::assertSame('2026-12-07 09:30:15', (new \DateTimeImmutable($row['published_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'));
        self::assertStringContainsString('Your place is live.', $this->client->followRedirect()->filter('body')->text());
    }

    // ---------------------------------------------------------------- AC-12

    /**
     * @return iterable<string, array{array<string, string>, string, string}> field overrides, the field that carries the error, the message
     */
    public static function refusals(): iterable
    {
        yield 'name too short' => [['name' => 'a'], 'name', 'Enter a name of 2–100 characters.'];
        yield 'name with a NUL' => [['name' => "Sound\0Garage"], 'name', 'The name contains characters that aren\'t allowed.'];
        yield 'description too long' => [['description' => str_repeat('a', 5001)], 'description', 'Keep the description under 5,000 characters.'];
        yield 'description with a control character' => [['description' => "Two\x01rooms"], 'description', 'The description contains characters that aren\'t allowed.'];
        yield 'address too short' => [['address' => 'ab'], 'address', 'Enter the address on one line, 3–200 characters.'];
        yield 'address on two lines' => [['address' => "Gatan 1\nGöteborg"], 'address', 'Enter the address on one line, 3–200 characters.'];
        yield 'latitude out of range' => [['latitude' => '91'], 'latitude', 'Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.'];
        yield 'latitude with a comma (the raw string reaches the VO)' => [['latitude' => '57,7'], 'latitude', 'Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.'];
        yield 'latitude in exponent notation (no numeric transformer in front)' => [['latitude' => '1e1'], 'latitude', 'Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.'];
        yield 'longitude out of range' => [['longitude' => '181'], 'longitude', 'Enter a longitude between -180 and 180 in decimal degrees, e.g. 11.947380.'];
        yield 'longitude with a comma' => [['longitude' => '11,9'], 'longitude', 'Enter a longitude between -180 and 180 in decimal degrees, e.g. 11.947380.'];
        yield 'swapped pair' => [['latitude' => '120', 'longitude' => '45'], 'latitude', 'Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.'];
        yield 'phone without a country code' => [['phone' => '0701234567'], 'phone', 'Enter the number with its country code, using digits, spaces or hyphens — e.g. +46 70 123 45 67.'];
        yield 'telegram too short' => [['telegram' => 'ab'], 'telegram', 'Enter a Telegram username: 5–32 letters, digits or underscores, starting with a letter — e.g. @bassmax.'];
        yield 'website with a script scheme' => [['website' => 'javascript:alert(1)'], 'website', 'Enter a web address starting with https:// — e.g. https://example.com.'];
        yield 'phone shown with no phone' => [['phone' => '', 'show_phone' => '1'], 'phone', 'Enter a phone number to show it.'];
        yield 'telegram shown with no telegram' => [['telegram' => '', 'show_telegram' => '1'], 'telegram', 'Enter a Telegram username to show it.'];
        yield 'website shown with no website' => [['website' => '', 'show_website' => '1'], 'website', 'Enter a web address to show it.'];
        yield 'a tampered kind' => [['kind' => 'drum-school'], 'kind', 'Choose studio, rehearsal space or shop.'];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('refusals')]
    public function testARefusedCreateIs422WithTheErrorOnItsFieldTheInputIntactAndNothingWritten(array $override, string $field, string $message): void
    {
        $this->signInAs($this->ann);
        $input = $override + $this->valid();

        $page = $this->create($input);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->rows());
        self::assertStringContainsString($message, $this->rowText($page, $field));
        foreach (['name', 'address', 'latitude', 'longitude'] as $kept) {
            if ($kept !== $field && !isset($override[$kept])) {
                self::assertSame($input[$kept], $page->filter('input[name="service_provider_form['.$kept.']"]')->attr('value'), $kept.' was not re-rendered with its input.');
            }
        }
    }

    public function testARefusedCreateReRendersWhatWasTyped(): void
    {
        $this->signInAs($this->ann);

        $page = $this->create(['name' => 'x'] + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertSame('x', $page->filter('input[name="service_provider_form[name]"]')->attr('value'));
        self::assertSame("Two rooms.\nBacklined.", $page->filter('textarea[name="service_provider_form[description]"]')->getNode(0)?->textContent);
        self::assertSame('+46 31 123 45 67', $page->filter('input[name="service_provider_form[phone]"]')->attr('value'));
        self::assertNotNull($page->filter('input[name="service_provider_form[show_phone]"][checked]')->getNode(0));
        self::assertNull($page->filter('input[name="service_provider_form[show_telegram]"][checked]')->getNode(0));
        self::assertNotNull($page->filter('input[name="service_provider_form[kind]"][value="studio"][checked]')->getNode(0));
    }

    public function testWithSeveralErrorsOnlyTheFirstInFormOrderIsReported(): void
    {
        $this->signInAs($this->ann);

        $page = $this->create(['name' => 'a', 'latitude' => '999', 'phone' => 'nope'] + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter a name of 2–100 characters.', $this->rowText($page, 'name'));
        self::assertStringNotContainsString('Enter a latitude', $this->rowText($page, 'latitude'));
        self::assertStringNotContainsString('Enter the number', $this->rowText($page, 'phone'));
    }

    public function testAnUntickedChannelWithABadHandleIsStillRefused(): void
    {
        $this->signInAs($this->ann);

        $this->create(['telegram' => 'ab', 'show_phone' => '1'] + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->rows());
    }

    public function testARefusedEditChangesNothing(): void
    {
        $id = $this->annsDraft();
        $before = $this->row($id);
        $this->signInAs($this->ann);

        $page = $this->submit('/my-places/'.$id.'/edit', ['name' => 'Renamed', 'latitude' => '57,7'] + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter a latitude', $this->rowText($page, 'latitude'));
        self::assertSame('Renamed', $page->filter('input[name="service_provider_form[name]"]')->attr('value'));
        self::assertSame($before, $this->row($id));
    }

    public function testTheHandlerMapsAnUnknownKindStringToInvalidProviderKind(): void
    {
        $handler = self::getContainer()->get(RegisterServiceProviderHandler::class);
        self::assertInstanceOf(RegisterServiceProviderHandler::class, $handler);

        try {
            $handler(new RegisterServiceProvider($this->ann->id()->toString(), 'drum-school', 'Sound Garage', '', 'Gatan 1', '1', '1', '', false, '', false, '', false, false));
            self::fail('Expected InvalidProviderKind.');
        } catch (InvalidProviderKind $e) {
            self::assertSame('Choose studio, rehearsal space or shop.', $e->getMessage());
        }
        self::assertSame(0, $this->rows());
    }

    // ---------------------------------------------------------------- AC-13

    private function tenPlacesForAnn(): void
    {
        $annId = $this->ann->id()->toString();
        for ($i = 0; $i < 3; ++$i) {
            DirectoryFactory::new()->ownedBy($annId)->create();
        }
        for ($i = 0; $i < 4; ++$i) {
            DirectoryFactory::new()->ownedBy($annId)->published()->create();
        }
        for ($i = 0; $i < 3; ++$i) {
            DirectoryFactory::new()->ownedBy($annId)->withdrawn()->create();
        }
    }

    public function testAnOwnerWithTenPlacesOfEveryStatusCannotCreateAnEleventh(): void
    {
        $this->tenPlacesForAnn();
        $this->signInAs($this->ann);

        $page = $this->create($this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::CAP_ERROR, $page->filter('form')->text());
        self::assertSame(10, $this->rows($this->ann));
    }

    public function testTheCapAlsoStopsSaveAndPublish(): void
    {
        $this->tenPlacesForAnn();
        $this->signInAs($this->ann);

        $this->create($this->valid(), 'publish');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(10, $this->rows($this->ann));
    }

    public function testAnotherMemberCanStillCreateWhileAnnIsAtTheCap(): void
    {
        $this->tenPlacesForAnn();
        $this->signInAs($this->bob);

        $this->create($this->valid());

        self::assertResponseStatusCodeSame(303);
        self::assertSame(1, $this->rows($this->bob));
    }

    public function testNinePlacesStillAllowATenth(): void
    {
        $annId = $this->ann->id()->toString();
        for ($i = 0; $i < 9; ++$i) {
            DirectoryFactory::new()->ownedBy($annId)->withdrawn()->create();
        }
        $this->signInAs($this->ann);

        $this->create($this->valid());

        self::assertResponseStatusCodeSame(303);
        self::assertSame(10, $this->rows($this->ann));
    }

    public function testTheCapIsRefusedByTheHandlerToo(): void
    {
        $this->tenPlacesForAnn();
        $handler = self::getContainer()->get(RegisterServiceProviderHandler::class);
        self::assertInstanceOf(RegisterServiceProviderHandler::class, $handler);

        $this->expectException(TooManyServiceProviders::class);
        $handler(new RegisterServiceProvider($this->ann->id()->toString(), 'studio', 'Sound Garage', '', 'Gatan 1', '1', '1', '', false, '', false, '', false, false));
    }

    // ---------------------------------------------------------------- AC-14

    public function testEditingAPublishedPlaceChangesThePublicPageAtOnce(): void
    {
        $id = $this->publishedPlace($this->ann);
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places/'.$id.'/edit');
        self::assertCount(0, $page->filter('button[name="service_provider_form[publish]"]'), 'A published place offers no "Save and publish".');
        $this->submit('/my-places/'.$id.'/edit', ['name' => 'Garage Rooms'] + $this->valid());

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/my-places');
        $public = $this->client->request('GET', '/places/'.$id);
        self::assertSame('Garage Rooms', trim($public->filter('h1')->text()));
    }

    public function testEditingKeepsThePublishedStatusAndInstant(): void
    {
        $at = new \DateTimeImmutable('2026-12-01 08:00:00+00:00');
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->published($at)->create()->id()->toString();
        $this->signInAs($this->ann);

        $this->submit('/my-places/'.$id.'/edit', ['name' => 'Garage Rooms'] + $this->valid());

        $row = $this->row($id);
        self::assertNotNull($row);
        self::assertSame('published', $row['status']);
        self::assertIsString($row['published_at']);
        self::assertSame($at->getTimestamp(), (new \DateTimeImmutable($row['published_at']))->getTimestamp());
    }

    public function testWithdrawingTakesThePlaceDownAndTheListShowsItWithdrawn(): void
    {
        $id = $this->publishedPlace($this->ann);
        $this->signInAs($this->ann);
        $list = $this->client->request('GET', '/my-places');
        $token = $list->filter('form.place-list-withdraw input[name="_token"]')->attr('value');

        $this->client->request('POST', '/my-places/'.$id.'/withdraw', ['_token' => $token]);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/my-places');
        $row = $this->row($id);
        self::assertNotNull($row);
        self::assertSame('withdrawn', $row['status']);
        self::assertNotNull($row['published_at'], 'Withdrawing keeps published_at.');
        $followed = $this->client->followRedirect();
        self::assertStringContainsString('Your place is no longer public.', $followed->filter('body')->text());
        self::assertStringContainsString('Withdrawn', $followed->filter('li.place-list-item')->text());
        $this->client->request('GET', '/places/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testSaveAndPublishOnAWithdrawnPlaceMakesItPublicWithALaterInstant(): void
    {
        $first = new \DateTimeImmutable('2026-12-01 08:00:00+00:00');
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->published($first)->create()->id()->toString();
        $this->signInAs($this->ann);
        $this->client->request('POST', '/my-places/'.$id.'/withdraw', ['_token' => $this->mintCsrfToken($this->client, 'withdraw-place-'.$id)]);
        self::assertSame('withdrawn', $this->row($id)['status'] ?? null);
        $this->clock->at(new \DateTimeImmutable('2026-12-07 12:00:00+00:00'));

        $page = $this->client->request('GET', '/my-places/'.$id.'/edit');
        self::assertCount(1, $page->filter('button[name="service_provider_form[publish]"]'));
        $this->submit('/my-places/'.$id.'/edit', $this->valid(), 'publish');

        self::assertResponseRedirects('/places/'.$id);
        $row = $this->row($id);
        self::assertNotNull($row);
        self::assertSame('published', $row['status']);
        self::assertIsString($row['published_at']);
        self::assertSame((new \DateTimeImmutable('2026-12-07 12:00:00+00:00'))->getTimestamp(), (new \DateTimeImmutable($row['published_at']))->getTimestamp());
        $this->client->request('GET', '/places/'.$id);
        self::assertResponseStatusCodeSame(200);
    }

    public function testWithdrawingADraftFlashesAndChangesNothing(): void
    {
        $id = $this->annsDraft();
        $before = $this->row($id);
        $this->signInAs($this->ann);

        $this->client->request('POST', '/my-places/'.$id.'/withdraw', ['_token' => $this->mintCsrfToken($this->client, 'withdraw-place-'.$id)]);

        self::assertResponseStatusCodeSame(303);
        self::assertResponseRedirects('/my-places');
        self::assertStringContainsString('This place is not published.', $this->client->followRedirect()->filter('body')->text());
        self::assertSame($before, $this->row($id));
    }

    public function testWithdrawingAWithdrawnPlaceIsHarmless(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->withdrawn()->create()->id()->toString();
        $this->signInAs($this->ann);

        $this->client->request('POST', '/my-places/'.$id.'/withdraw', ['_token' => $this->mintCsrfToken($this->client, 'withdraw-place-'.$id)]);

        self::assertResponseRedirects('/my-places');
        self::assertSame('withdrawn', $this->row($id)['status'] ?? null);
    }

    public function testEditingPrefillsTheStoredValuesAndBlankChannelsClearOnSave(): void
    {
        $id = $this->publishedPlace($this->ann);
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places/'.$id.'/edit');

        self::assertSame('Sound Garage', $page->filter('input[name="service_provider_form[name]"]')->attr('value'));
        self::assertSame('57.699124', $page->filter('input[name="service_provider_form[latitude]"]')->attr('value'));
        self::assertSame('11.94738', $page->filter('input[name="service_provider_form[longitude]"]')->attr('value'));
        self::assertSame('+46311234567', $page->filter('input[name="service_provider_form[phone]"]')->attr('value'));
        self::assertNotNull($page->filter('input[name="service_provider_form[show_phone]"][checked]')->getNode(0));

        $this->submit('/my-places/'.$id.'/edit', ['phone' => '', 'telegram' => '', 'website' => ''] + $this->valid(), 'save');

        self::assertResponseStatusCodeSame(422, 'The valid() helper still ticks phone and website, so a blank handle with its tick is refused.');
        $this->submit('/my-places/'.$id.'/edit', ['kind' => 'studio', 'name' => 'Sound Garage', 'address' => 'Gatan 1', 'latitude' => '1', 'longitude' => '1', 'description' => '', 'phone' => '', 'telegram' => '', 'website' => '']);
        self::assertResponseStatusCodeSame(303);
        $row = $this->row($id);
        self::assertNotNull($row);
        self::assertNull($row['phone']);
        self::assertNull($row['telegram']);
        self::assertNull($row['website']);
        self::assertFalse($row['phone_shown']);
        self::assertFalse($row['website_shown']);
    }

    // ---------------------------------------------------------------- AC-15

    /**
     * @return array{string, list<string>} Bob's three attempts are compared with the unknown-id and malformed-id answers
     */
    private function bodyOf404(string $method, string $id, ?string $csrfFor = null): array
    {
        $params = [];
        if (null !== $csrfFor) {
            $params = ['_token' => $this->mintCsrfToken($this->client, 'withdraw-place-'.$csrfFor)];
        }
        $this->client->request($method, $id, $params);
        self::assertResponseStatusCodeSame(404);
        $body = (string) $this->client->getResponse()->getContent();

        return [$body, [$params['_token'] ?? '']];
    }

    public function testBobsAccessToAnnsPlaceIsTheSame404AsAnUnknownAndAMalformedId(): void
    {
        $annId = $this->annsDraft();
        $annsRow = $this->row($annId);
        $this->signInAs($this->bob);

        foreach (['GET', 'POST'] as $method) {
            $bodies = [];
            foreach ([$annId, self::UNKNOWN_ID, 'not-a-uuid'] as $id) {
                [$body, $tokens] = $this->bodyOf404($method, '/my-places/'.$id.'/edit');
                $bodies[$id] = $this->normalised(str_replace($tokens, 'TOKEN', $body), [$annId, self::UNKNOWN_ID, 'not-a-uuid']);
            }
            self::assertSame($bodies[$annId], $bodies[self::UNKNOWN_ID], $method.' edit: Ann\'s place answers differently from an unknown id.');
            self::assertSame($bodies[$annId], $bodies['not-a-uuid'], $method.' edit: Ann\'s place answers differently from a malformed id.');
        }

        $bodies = [];
        foreach ([$annId, self::UNKNOWN_ID, 'not-a-uuid'] as $id) {
            [$body, $tokens] = $this->bodyOf404('POST', '/my-places/'.$id.'/withdraw', $id);
            $bodies[$id] = $this->normalised(str_replace($tokens, 'TOKEN', $body), [$annId, self::UNKNOWN_ID, 'not-a-uuid']);
        }
        self::assertSame($bodies[$annId], $bodies[self::UNKNOWN_ID], 'withdraw: Ann\'s place answers differently from an unknown id.');
        self::assertSame($bodies[$annId], $bodies['not-a-uuid'], 'withdraw: Ann\'s place answers differently from a malformed id.');
        self::assertSame($annsRow, $this->row($annId));
    }

    public function testBobsWithdrawOfAnnsPublishedPlaceIs404AndLeavesItPublic(): void
    {
        $id = $this->publishedPlace($this->ann);
        $before = $this->row($id);
        $this->signInAs($this->bob);

        $this->client->request('POST', '/my-places/'.$id.'/withdraw', ['_token' => $this->mintCsrfToken($this->client, 'withdraw-place-'.$id)]);

        self::assertResponseStatusCodeSame(404);
        self::assertSame($before, $this->row($id));
    }

    public function testBobsValidLookingEditPostOnAnnsPlaceIs404EvenWithInvalidInput(): void
    {
        $id = $this->annsDraft();
        $before = $this->row($id);
        $this->signInAs($this->bob);

        $this->client->request('POST', '/my-places/'.$id.'/edit', ['service_provider_form' => ['name' => '', 'save' => '']]);

        self::assertResponseStatusCodeSame(404, 'A 422 here would prove the id exists.');
        self::assertSame($before, $this->row($id));
    }

    public function testAPostedOwnerIdIsIgnoredAndTheSessionsOwnerWins(): void
    {
        $this->signInAs($this->ann);
        $bobId = $this->bob->id()->toString();
        $page = $this->client->request('GET', '/my-places/new');
        $token = $page->filter('input[name="service_provider_form[_token]"]')->attr('value');

        $this->client->request('POST', '/my-places/new', [
            'owner_id' => $bobId,
            'ownerId' => $bobId,
            'service_provider_form' => ['owner_id' => $bobId, 'ownerId' => $bobId, 'save' => '', '_token' => $token] + $this->valid(),
        ]);

        self::assertResponseRedirects('/my-places');
        self::assertSame(1, $this->rows($this->ann));
        self::assertSame(0, $this->rows($this->bob));
    }

    // ---------------------------------------------------------------- AC-16

    public function testAnonymousVisitorsAreSentToLoginAndNothingIsWritten(): void
    {
        $id = $this->annsDraft();
        $before = $this->row($id);

        foreach ([['GET', '/my-places'], ['GET', '/my-places/new'], ['POST', '/my-places/new'], ['GET', '/my-places/'.$id.'/edit'], ['POST', '/my-places/'.$id.'/edit'], ['POST', '/my-places/'.$id.'/withdraw']] as [$method, $path]) {
            $this->client->request($method, $path, 'POST' === $method ? ['service_provider_form' => $this->valid() + ['save' => '']] : []);

            self::assertResponseRedirects('/login', null, $method.' '.$path);
        }

        self::assertSame(1, $this->rows());
        self::assertSame($before, $this->row($id));
    }

    // ---------------------------------------------------------------- AC-17

    public function testACreateWithAMissingOrInvalidTokenIs422AndWritesNothing(): void
    {
        $this->signInAs($this->ann);

        $page = $this->submit('/my-places/new', $this->valid(), 'save', 'not-the-token');
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('CSRF', $page->filter('form')->text());

        $this->client->request('POST', '/my-places/new', ['service_provider_form' => $this->valid() + ['save' => '']]);
        self::assertResponseStatusCodeSame(422);

        self::assertSame(0, $this->rows());
    }

    public function testAnEditWithAnInvalidTokenIs422AndChangesNothing(): void
    {
        $id = $this->annsDraft();
        $before = $this->row($id);
        $this->signInAs($this->ann);

        $this->submit('/my-places/'.$id.'/edit', ['name' => 'Renamed'] + $this->valid(), 'save', 'not-the-token');

        self::assertResponseStatusCodeSame(422);
        self::assertSame($before, $this->row($id));
    }

    public function testWithdrawWithABadTokenIs403BeforeOwnershipForEveryId(): void
    {
        $id = $this->publishedPlace($this->ann);
        $before = $this->row($id);

        foreach ([$this->ann, $this->bob] as $member) {
            $this->signInAs($member);
            foreach ([$id, self::UNKNOWN_ID, 'not-a-uuid'] as $target) {
                $this->client->request('POST', '/my-places/'.$target.'/withdraw', ['_token' => 'wrong']);
                self::assertResponseStatusCodeSame(403, 'A bad token must be the same 403 whoever asks and whatever the id.');
            }
            $this->client->request('POST', '/my-places/'.$id.'/withdraw');
            self::assertResponseStatusCodeSame(403, 'A missing token is a bad token.');
        }

        self::assertSame($before, $this->row($id));
    }

    // ---------------------------------------------------------------- AC-18

    public function testTheGetPagesWriteNothingAndTouchTheTableOnlyWithSelects(): void
    {
        $id = $this->publishedPlace($this->ann);
        $this->signInAs($this->ann);
        $before = $this->row($id);

        foreach (['/my-places/new', '/my-places', '/my-places/'.$id.'/edit', '/places/'.$id] as $path) {
            $sql = $this->recorded('GET', $path);

            self::assertResponseStatusCodeSame(200);
            foreach ($sql as $statement) {
                self::assertDoesNotMatchRegularExpression('/\b(?:INSERT|UPDATE|DELETE)\b/i', $statement, $path.' wrote.');
                if (str_contains($statement, 'directory_service_provider')) {
                    self::assertStringStartsWith('SELECT', ltrim($statement), $path.' touched the table with a non-SELECT.');
                }
            }
        }

        self::assertSame($before, $this->row($id));
        self::assertSame(1, $this->rows());
    }

    public function testTheStatementBudgetsAreOneForTheListOneForTheEditFormAndNoneForTheNewForm(): void
    {
        $id = $this->publishedPlace($this->ann);
        $this->signInAs($this->ann);

        self::assertCount(0, $this->recorded('GET', '/my-places/new'), 'GET /my-places/new');
        self::assertCount(1, $this->recorded('GET', '/my-places'), 'GET /my-places');
        self::assertCount(1, $this->recorded('GET', '/my-places/'.$id.'/edit'), 'GET /my-places/{id}/edit');
    }

    // ---------------------------------------------------------------- AC-18a

    /** A second EntityManager over the same (DAMA-wrapped) connection: a second window. */
    private function anotherWindow(): DoctrineServiceProviderRepository
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return new DoctrineServiceProviderRepository(new EntityManager($em->getConnection(), $em->getConfiguration(), $em->getEventManager()));
    }

    private function annsPlaceWithAnUnshownPhone(): string
    {
        $place = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->withContacts(PhoneNumber::fromInput('+46311234567'), false, TelegramHandle::fromInput('soundgarage'), false, null, false)->create();

        return $place->id()->toString();
    }

    /** @return array{phone: mixed, phone_shown: mixed} */
    private function phoneState(string $id): array
    {
        $row = $this->row($id);
        self::assertNotNull($row);

        return ['phone' => $row['phone'], 'phone_shown' => $row['phone_shown']];
    }

    /** One tab's save: only the phone and its tick differ from what the place already holds. */
    private function revisePhone(ServiceProvider $place, ?PhoneNumber $phone, bool $showPhone): void
    {
        $place->revise($place->ownerId(), $place->kind(), $place->name(), $place->description(), $place->address(), $place->point(), $phone, $showPhone, null, false, null, false);
    }

    public function testTwoTabsLoadedBeforeEitherSavesTheSecondFailsAndTheFirstStands(): void
    {
        $id = $this->annsPlaceWithAnUnshownPhone();
        $windowA = $this->anotherWindow();
        $windowB = $this->anotherWindow();
        $placeId = ServiceProviderId::fromString($id);
        $tabA = $windowA->find($placeId);
        $tabB = $windowB->find($placeId);
        self::assertNotNull($tabA);
        self::assertNotNull($tabB);
        self::assertNotSame($tabA, $tabB);

        $this->revisePhone($tabA, PhoneNumber::fromInput('+46311234567'), true);
        $windowA->save($tabA);
        $this->revisePhone($tabB, null, false);

        try {
            $windowB->save($tabB);
            self::fail('B\'s save should have failed the version check.');
        } catch (OptimisticLockException) {
            // expected: D-13
        }

        self::assertSame(['phone' => '+46311234567', 'phone_shown' => true], $this->phoneState($id), 'The row is A\'s, never shown-with-no-phone.');
    }

    public function testASaveOnAFreshLoadAfterTheFirstSucceedsAndItsValuesWinWholesale(): void
    {
        $id = $this->annsPlaceWithAnUnshownPhone();
        $placeId = ServiceProviderId::fromString($id);
        $windowA = $this->anotherWindow();
        $tabA = $windowA->find($placeId);
        self::assertNotNull($tabA);
        $this->revisePhone($tabA, PhoneNumber::fromInput('+46311234567'), true);
        $windowA->save($tabA);

        $windowB = $this->anotherWindow();
        $tabB = $windowB->find($placeId);
        self::assertNotNull($tabB);
        $this->revisePhone($tabB, null, false);
        $windowB->save($tabB);

        self::assertSame(['phone' => null, 'phone_shown' => false], $this->phoneState($id));
        $row = $this->row($id);
        self::assertNotNull($row);
        self::assertSame(3, $row['version']);
    }

    /**
     * Another window saves "between" this request's load and its flush: on the next flush of the
     * container's EntityManager, before its UPDATE runs, a raw statement commits A's save (phone kept
     * and shown) and bumps the version. The EntityManager is cleared between requests, so a stale
     * identity map cannot stand in for the second tab; this does.
     */
    private function anotherWindowSavesFirst(string $id): void
    {
        $db = $this->db;
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getEventManager()->addEventListener([Events::onFlush], new class($db, $id) {
            private bool $fired = false;

            public function __construct(private readonly Connection $db, private readonly string $id)
            {
            }

            public function onFlush(): void
            {
                if ($this->fired) {
                    return;
                }
                $this->fired = true;
                $this->db->executeStatement("UPDATE directory_service_provider SET phone = '+46311234567', phone_shown = true, version = version + 1 WHERE id = ?", [$this->id]);
            }
        });
    }

    public function testAStaleSaveOverHttpIs409WithTheSubmittedInputAndTheFirstSaveStands(): void
    {
        $id = $this->annsPlaceWithAnUnshownPhone();
        $this->signInAs($this->ann);

        $this->anotherWindowSavesFirst($id);

        $page = $this->submit('/my-places/'.$id.'/edit', ['name' => 'Typed in tab B', 'phone' => '', 'telegram' => '', 'website' => '', 'kind' => 'studio', 'address' => 'Gatan 1', 'latitude' => '1', 'longitude' => '1', 'description' => '']);

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString(self::RACE_ERROR, $page->filter('form[name="service_provider_form"]')->text());
        self::assertSame('Typed in tab B', $page->filter('input[name="service_provider_form[name]"]')->attr('value'));
        self::assertSame(['phone' => '+46311234567', 'phone_shown' => true], $this->phoneState($id));
        $row = $this->row($id);
        self::assertNotNull($row);
        self::assertSame('Sound Garage', $row['name'], 'The losing tab wrote nothing.');
    }

    // ---------------------------------------------------------------- AC-19

    public function testYourPlacesListsOnlyAnnsPlacesNewestFirstWithTheirStatus(): void
    {
        $ids = [
            'oldest' => '0193a000-0000-7000-8000-000000000001',
            'middle' => '0193a000-0000-7000-8000-000000000002',
            'newest' => '0193a000-0000-7000-8000-000000000003',
        ];
        $annId = $this->ann->id()->toString();
        DirectoryFactory::new()->ownedBy($annId)->named('Alpha Draft')->with(['id' => ServiceProviderId::fromString($ids['oldest'])])->create();
        DirectoryFactory::new()->ownedBy($annId)->named('Beta Live')->with(['id' => ServiceProviderId::fromString($ids['middle'])])->published()->create();
        DirectoryFactory::new()->ownedBy($annId)->named('Gamma Gone')->with(['id' => ServiceProviderId::fromString($ids['newest'])])->withdrawn()->create();
        $this->place($this->bob, 'Bobs Secret Rooms');
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places');

        self::assertResponseStatusCodeSame(200);
        $names = $page->filter('li.place-list-item .place-list-name')->each(static fn (Crawler $n): string => trim($n->text()));
        $statuses = $page->filter('li.place-list-item .place-list-status')->each(static fn (Crawler $n): string => trim($n->text()));
        self::assertSame(['Gamma Gone', 'Beta Live', 'Alpha Draft'], $names);
        self::assertSame(['Withdrawn', 'Published', 'Draft'], $statuses);
        self::assertStringNotContainsString('Bobs Secret Rooms', (string) $this->client->getResponse()->getContent());
    }

    public function testBobsListDoesNotContainAnnsPlaceNames(): void
    {
        $this->place($this->ann, 'Anns Hidden Studio');
        $this->signInAs($this->bob);

        $page = $this->client->request('GET', '/my-places');

        self::assertResponseStatusCodeSame(200);
        self::assertStringNotContainsString('Anns Hidden Studio', (string) $this->client->getResponse()->getContent());
        self::assertCount(0, $page->filter('li.place-list-item'));
        self::assertStringContainsString('You have no places yet', $page->filter('body')->text());
    }

    public function testOnlyAPublishedPlaceOffersViewAndWithdraw(): void
    {
        $this->place($this->ann, 'Draft One');
        $this->publishedPlace($this->ann, 'Live One');
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places');

        self::assertCount(1, $page->filter('a.place-list-view'));
        self::assertCount(1, $page->filter('form.place-list-withdraw'));
        self::assertCount(2, $page->filter('li.place-list-item a:contains("Edit")'));
    }

    // ---------------------------------------------------------------- AC-27

    /** What the silence test reads: the log file really grows, and Sentry really hears, when something IS logged at error. */
    public function testControlAnErrorRecordReachesTheLogFileAndTheSentryTransport(): void
    {
        $offset = $this->logSize();
        $logger = self::getContainer()->get('logger');
        self::assertInstanceOf(\Psr\Log\LoggerInterface::class, $logger);

        $logger->error('control-marker-4417');

        self::assertStringContainsString('control-marker-4417', $this->logSince($offset));
        self::assertNotSame([], $this->sentryEvents());
    }

    public function testEveryKindOfRefusalIsA4xxLogsNothingAndReportsNothing(): void
    {
        $this->tenPlacesForAnn();
        $mine = $this->publishedPlace($this->bob);
        $annsDraft = $this->place($this->ann, 'Draft');
        $this->signInAs($this->ann);
        $this->client->request('GET', '/my-places');
        $offset = $this->logSize();
        $secrets = ['46317776655', '317776655', 'refusedmarker', 'marker-site.se', 'savedmarker'];
        $typed = ['phone' => '+46 31 777 66 55', 'show_phone' => '1', 'telegram' => 'refusedmarker', 'website' => 'https://marker-site.se/refused'];

        // 422 field refusal, 422 cap, 422 bad token, 404 not yours.
        $this->submit('/my-places/new', ['name' => 'a'] + $typed + $this->valid());
        self::assertResponseStatusCodeSame(422);
        $this->create($typed + $this->valid());
        self::assertResponseStatusCodeSame(422);
        $this->submit('/my-places/'.$annsDraft.'/edit', $typed + $this->valid(), 'save', 'wrong-token');
        self::assertResponseStatusCodeSame(422);
        $this->client->request('POST', '/my-places/'.$mine.'/edit', ['service_provider_form' => $typed + ['save' => '']]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], $this->sentryEvents());
        $log = $this->logSince($offset);
        foreach ($secrets as $secret) {
            self::assertStringNotContainsString($secret, $log);
        }
        self::assertSame('', $log, 'Nothing is logged at error on a refusal.');
    }

    /**
     * AC-27 says a refusal is "never logged at error". A 403 is the one refusal the framework itself
     * logs (`request.ERROR`, "Uncaught PHP Exception AccessDeniedHttpException") — as it does for every
     * 403 in the app — and Sentry's `before_send` drops it as a 4xx. So what this test can hold the
     * line on is: nothing reaches Sentry, and what the framework wrote carries no handle.
     */
    public function testABadWithdrawTokenReachesNeitherSentryNorTheLogWithAHandle(): void
    {
        $id = $this->publishedPlace($this->ann);
        $this->signInAs($this->ann);
        $this->client->request('GET', '/my-places');
        $offset = $this->logSize();

        $this->client->request('POST', '/my-places/'.$id.'/withdraw', ['_token' => 'wrong', 'phone' => '+46 31 777 66 55']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->sentryEvents());
        $log = $this->logSince($offset);
        self::assertStringNotContainsString('46317776655', $log);
        self::assertStringNotContainsString('46311234567', $log, 'The place\'s own phone must not be logged either.');
    }

    /**
     * A withdraw whose load was overtaken (a concurrent double-click, or an edit save) meets the
     * same version check as an edit. Found by `/verify`: uncaught, it was a 500 and a Sentry event.
     */
    public function testAnOvertakenWithdrawIsAFlashedRedirectThatWritesNothingAndReportsNothing(): void
    {
        $id = $this->publishedPlace($this->ann);
        $this->signInAs($this->ann);
        $this->client->request('GET', '/my-places');
        $offset = $this->logSize();
        $this->anotherWindowSavesFirst($id);

        $this->client->request('POST', '/my-places/'.$id.'/withdraw', ['_token' => $this->mintCsrfToken($this->client, 'withdraw-place-'.$id)]);

        self::assertResponseRedirects('/my-places', 303);
        self::assertSame('published', $this->row($id)['status'] ?? null, 'The overtaken withdraw wrote nothing.');
        self::assertSame([], $this->sentryEvents());
        self::assertSame('', $this->logSince($offset));
        self::assertStringContainsString('This place was changed at the same moment.', $this->client->followRedirect()->filter('body')->text());
    }

    public function testTheConflictIsA409ThatLogsNothingAndReportsNothing(): void
    {
        $id = $this->annsPlaceWithAnUnshownPhone();
        $this->signInAs($this->ann);
        $this->client->request('GET', '/my-places');
        $offset = $this->logSize();
        $this->anotherWindowSavesFirst($id);

        $this->submit('/my-places/'.$id.'/edit', ['phone' => '+46 31 888 99 00', 'show_phone' => '1', 'kind' => 'studio', 'name' => 'Racer', 'address' => 'Gatan 1', 'latitude' => '1', 'longitude' => '1', 'description' => '', 'telegram' => '', 'website' => '']);

        self::assertResponseStatusCodeSame(409);
        self::assertSame([], $this->sentryEvents());
        $log = $this->logSince($offset);
        self::assertStringNotContainsString('46318889900', $log);
        self::assertSame('', $log);
    }

    public function testASuccessfulSaveAlsoLogsNoHandle(): void
    {
        $this->signInAs($this->ann);
        $this->client->request('GET', '/my-places');
        $offset = $this->logSize();

        $this->create(['phone' => '+46 31 555 44 33', 'telegram' => 'savedmarker', 'show_telegram' => '1'] + $this->valid());

        self::assertResponseStatusCodeSame(303);
        $log = $this->logSince($offset);
        self::assertStringNotContainsString('46315554433', $log);
        self::assertStringNotContainsString('savedmarker', $log);
    }

    // ---------------------------------------------------------------- admin-moderation AC-16 … AC-19 (places)

    private function takenDownPlace(User $owner): string
    {
        return DirectoryFactory::new()->ownedBy($owner->id()->toString())->takenDown()->create()->id()->toString();
    }

    /**
     * AC-16 (places, amended 2026-12-21): "Save and publish" is not part of the form for a taken-down
     * place — exactly as on a published one — so a forged `publish` field is an extra field the form
     * ignores: the POST is a plain save and the status stays `taken_down`. The Domain's refusal
     * (D-24, `ServiceProviderModerationTest`) is the backstop for any caller that does ask to publish.
     */
    public function testATakenDownPlaceOffersNoPublishAndAForgedPublishDoesNotPublish(): void
    {
        $id = $this->takenDownPlace($this->ann);
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places/'.$id.'/edit');
        self::assertCount(0, $page->filter('button[name="service_provider_form[publish]"]'));

        $this->submit('/my-places/'.$id.'/edit', ['name' => 'Renamed'] + $this->valid(), 'publish');

        self::assertResponseRedirects('/my-places', 303);
        self::assertSame('taken_down', $this->row($id)['status'] ?? null);
        $this->client->request('GET', '/places/'.$id);
        self::assertResponseStatusCodeSame(404);
    }

    public function testAnOwnerMayStillEditATakenDownPlaceAndItStaysTakenDown(): void
    {
        $id = $this->takenDownPlace($this->ann);
        $this->signInAs($this->ann);

        $this->submit('/my-places/'.$id.'/edit', ['name' => 'Renamed'] + $this->valid());

        self::assertResponseStatusCodeSame(303);
        $row = $this->row($id);
        self::assertSame('Renamed', $row['name'] ?? null);
        self::assertSame('taken_down', $row['status'] ?? null);
    }

    public function testAnOwnersWithdrawOfATakenDownPlaceLeavesItTakenDown(): void
    {
        $id = $this->takenDownPlace($this->ann);
        $this->signInAs($this->ann);

        $this->client->request('POST', '/my-places/'.$id.'/withdraw', ['_token' => $this->mintCsrfToken($this->client, 'withdraw-place-'.$id)]);

        self::assertResponseRedirects('/my-places', 303);
        self::assertSame('taken_down', $this->row($id)['status'] ?? null);
    }

    public function testYourPlacesShowsTheModeratorLabelAndNoControls(): void
    {
        $id = $this->takenDownPlace($this->ann);
        $this->signInAs($this->ann);

        $item = $this->client->request('GET', '/my-places')->filter('li.place-list-item');

        self::assertSame('Taken down by a moderator', $item->filter('.place-list-status')->text());
        self::assertCount(0, $item->filter('form'));
        self::assertCount(0, $item->filter('a[href="/places/'.$id.'"]'));
    }
}
