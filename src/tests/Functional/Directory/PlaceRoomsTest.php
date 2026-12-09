<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Application\Directory\Command\AddRoom;
use App\Application\Directory\Command\RemoveRoom;
use App\Application\Directory\Handler\AddRoomHandler;
use App\Application\Directory\Handler\RemoveRoomHandler;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Domain\Identity\Entity\User;
use App\Infrastructure\Directory\Persistence\Doctrine\DoctrineServiceProviderRepository;
use App\Tests\Factory\DirectoryFactory;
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
 * directory-rooms-equipment AC-17 … AC-25 and AC-30: the owner's room pages under
 * `/my-places/{id}/rooms`. Ann owns the place, Bob is another verified member. Every assertion reads
 * the row through DBAL, and every refusal asserts that the row is byte-identical afterwards.
 */
final class PlaceRoomsTest extends WebTestCase
{
    use ClearsRateLimiters;
    use MintsCsrfTokens;
    use ReadsListingPages;
    use ReadsSentryEvents;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';
    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';
    private const string LIVE = '0193a000-0000-7000-8000-0000000000b1';
    private const string BOOTH = '0193a000-0000-7000-8000-0000000000b2';
    private const string EQUIPMENT = "Yamaha Stage Custom kit\nAmpeg SVT bass rig\n2× Marshall JCM800";
    private const string CAP_ERROR = 'This place already has 20 rooms — the most one place can hold.';
    private const string RACE_ERROR = 'This place was changed in another window. Reload the page and save again.';
    private const string RACE_REMOVE = 'This place was changed at the same moment. Check the rooms below and remove again if you still want to.';

    private KernelBrowser $client;
    private Connection $db;
    private User $ann;
    private User $bob;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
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

    /** @return array<string, string> the spec's valid room input */
    private function valid(): array
    {
        return ['name' => 'Live room', 'area' => '25', 'capacity' => '5', 'rate' => '250', 'currency' => 'SEK', 'equipment' => self::EQUIPMENT];
    }

    /** Ann's place, holding the spec's valid room and a name-only `Booth`. */
    private function annsPlace(bool $published = false): string
    {
        $factory = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->withRooms([
            ['id' => self::LIVE, 'name' => 'Live room', 'area' => '25', 'capacity' => '5', 'rate' => '250', 'currency' => 'SEK', 'equipment' => self::EQUIPMENT],
            ['id' => self::BOOTH, 'name' => 'Booth'],
        ]);

        return ($published ? $factory->published() : $factory)->create()->id()->toString();
    }

    private function bobsPlace(): string
    {
        return DirectoryFactory::new()->ownedBy($this->bob->id()->toString())->named('Bob Studio')->create()->id()->toString();
    }

    /** @return array<string, mixed> */
    private function row(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM directory_service_provider WHERE id = ?', [$id]);
        self::assertIsArray($row);

        return $row;
    }

    /** @return list<array<string, mixed>> */
    private function rooms(string $id): array
    {
        $json = $this->row($id)['rooms'];
        self::assertIsString($json);
        $rooms = json_decode($json, true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($rooms);
        $list = [];
        foreach ($rooms as $room) {
            self::assertIsArray($room);
            $list[] = array_combine(array_map('strval', array_keys($room)), $room);
        }

        return $list;
    }

    /** @return list<string> */
    private function roomNames(string $id): array
    {
        return array_map(static fn (array $room): string => \is_string($room['name']) ? $room['name'] : '', $this->rooms($id));
    }

    /**
     * GETs `$path` for the form's CSRF token, then POSTs `$fields` plus the Save button.
     *
     * @param array<string, string> $fields
     * @param array<string, string> $extra  more top-level POST parameters
     */
    private function submit(string $path, array $fields, ?string $token = null, array $extra = []): Crawler
    {
        $page = $this->client->request('GET', $path);
        $csrf = $page->filter('input[name="room_form[_token]"]')->attr('value');
        self::assertNotNull($csrf, 'The form renders no CSRF token.');

        return $this->client->request('POST', $path, $extra + ['room_form' => $fields + ['save' => '', '_token' => $token ?? $csrf]]);
    }

    private function fieldRow(Crawler $page, string $field): string
    {
        $widget = $page->filter('[id="room_form_'.$field.'"]');
        self::assertCount(1, $widget, 'No widget for '.$field);

        return (string) preg_replace('/\s+/', ' ', $widget->ancestors()->first()->text());
    }

    private function fieldValue(Crawler $page, string $field): string
    {
        $widget = $page->filter('[id="room_form_'.$field.'"]');
        self::assertCount(1, $widget, 'No widget for '.$field);

        return match ($widget->nodeName()) {
            // Not normalised: the line breaks are the point. A textarea's first newline is markup, not content.
            'textarea' => (string) preg_replace('/^\r?\n/', '', $widget->text(null, false)),
            'select' => (string) $widget->filter('option[selected]')->attr('value'),
            default => (string) $widget->attr('value'),
        };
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

    /** A second EntityManager over the same (DAMA-wrapped) connection: a second window. */
    private function anotherWindow(): DoctrineServiceProviderRepository
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return new DoctrineServiceProviderRepository(new EntityManager($em->getConnection(), $em->getConfiguration(), $em->getEventManager()));
    }

    /**
     * Another window saves "between" this request's load and its flush: on the next flush of the
     * container's EntityManager, before its UPDATE runs, a raw statement commits that window's rooms
     * and bumps the version (the technique of `MyPlacesTest`).
     *
     * @param list<array<string, mixed>> $rooms
     */
    private function anotherWindowSavesRooms(string $id, array $rooms): void
    {
        $db = $this->db;
        $json = json_encode($rooms, \JSON_THROW_ON_ERROR);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getEventManager()->addEventListener([Events::onFlush], new class($db, $id, $json) {
            private bool $fired = false;

            public function __construct(private readonly Connection $db, private readonly string $id, private readonly string $json)
            {
            }

            public function onFlush(): void
            {
                if ($this->fired) {
                    return;
                }
                $this->fired = true;
                $this->db->executeStatement('UPDATE directory_service_provider SET rooms = CAST(? AS jsonb), version = version + 1 WHERE id = ?', [$this->json, $this->id]);
            }
        });
    }

    /** @return list<array<string, mixed>> */
    private function racersRooms(): array
    {
        return [['id' => '0193a000-0000-7000-8000-0000000000c1', 'name' => 'Racer', 'area' => null, 'capacity' => null, 'rate' => null, 'equipment' => '']];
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

    // ---------------------------------------------------------------- AC-17

    public function testAddingARoomStoresItRedirectsToTheRoomsSectionAndFlashes(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->create()->id()->toString();
        $this->signInAs($this->ann);

        $this->submit('/my-places/'.$id.'/rooms/new', $this->valid());

        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        $rooms = $this->rooms($id);
        self::assertCount(1, $rooms);
        self::assertSame('Live room', $rooms[0]['name']);
        self::assertSame(25, $rooms[0]['area']);
        self::assertSame(5, $rooms[0]['capacity']);
        self::assertEquals(['amount' => 25000, 'currency' => 'SEK'], $rooms[0]['rate']);
        self::assertSame(self::EQUIPMENT, $rooms[0]['equipment']);
        self::assertIsString($rooms[0]['id']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $rooms[0]['id']);
        self::assertStringContainsString('Room added.', $this->client->followRedirect()->filter('body')->text());
    }

    public function testBlankSizeCapacityAndAmountStoreNullAndABlankAmountIgnoresTheCurrency(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->create()->id()->toString();
        $this->signInAs($this->ann);

        $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'Booth', 'area' => '', 'capacity' => '  ', 'rate' => '', 'currency' => 'USD', 'equipment' => '']);
        $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'Cellar', 'area' => '', 'capacity' => '', 'rate' => ' ', 'currency' => '', 'equipment' => '']);

        $rooms = $this->rooms($id);
        self::assertCount(2, $rooms);
        foreach ($rooms as $room) {
            self::assertNull($room['area']);
            self::assertNull($room['capacity']);
            self::assertNull($room['rate']);
            self::assertSame('', $room['equipment']);
        }
    }

    public function testTheNewPageOffersEurAsTheDefaultCurrency(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places/'.$id.'/rooms/new');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('EUR', $this->fieldValue($page, 'currency'));
    }

    // ---------------------------------------------------------------- AC-18

    public function testTheEditPageIsPrefilledFromTheStoredRoom(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places/'.$id.'/rooms/'.self::LIVE.'/edit');

        self::assertResponseStatusCodeSame(200);
        self::assertSame('Live room', $this->fieldValue($page, 'name'));
        self::assertSame('25', $this->fieldValue($page, 'area'));
        self::assertSame('5', $this->fieldValue($page, 'capacity'));
        self::assertSame('250.00', $this->fieldValue($page, 'rate'));
        self::assertSame('SEK', $this->fieldValue($page, 'currency'));
        self::assertSame(self::EQUIPMENT, $this->fieldValue($page, 'equipment'));
    }

    public function testSavingARevisionKeepsTheIdAndThePositionAndFlashes(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);

        $this->submit('/my-places/'.$id.'/rooms/'.self::LIVE.'/edit', ['name' => 'Big room', 'area' => '', 'capacity' => '8', 'rate' => '', 'currency' => 'EUR', 'equipment' => 'Nothing']);

        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        $rooms = $this->rooms($id);
        self::assertSame([self::LIVE, self::BOOTH], array_column($rooms, 'id'));
        self::assertSame(['Big room', 'Booth'], array_column($rooms, 'name'));
        self::assertNull($rooms[0]['area'], 'A blank size clears it.');
        self::assertSame(8, $rooms[0]['capacity']);
        self::assertNull($rooms[0]['rate'], 'A blank rate clears it.');
        self::assertSame('Nothing', $rooms[0]['equipment']);
        self::assertStringContainsString('Room saved.', $this->client->followRedirect()->filter('body')->text());
    }

    public function testTheEditPageListsEachRoomWithEditAndRemoveAndRemovingUsesItsOwnForm(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places/'.$id.'/edit');

        self::assertCount(2, $page->filter('section#rooms.place-rooms-admin li.place-room-item'));
        self::assertCount(2, $page->filter('li.place-room-item form.place-room-remove'));
        $this->client->submit($page->filter('li.place-room-item')->first()->filter('form.place-room-remove')->form());

        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        self::assertSame(['Booth'], $this->roomNames($id));
        self::assertStringContainsString('Room removed.', $this->client->followRedirect()->filter('body')->text());
    }

    public function testAPlaceWithNoRoomsSaysSo(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->create()->id()->toString();
        $this->signInAs($this->ann);

        $page = $this->client->request('GET', '/my-places/'.$id.'/edit');

        self::assertStringContainsString('No rooms yet.', $page->filter('section#rooms')->text());
    }

    public function testASecondSequentialRemoveOfTheSameRoomIsTheSameSuccessAndWritesNothing(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);
        $path = '/my-places/'.$id.'/rooms/'.self::LIVE.'/remove';

        $this->client->request('POST', $path, ['_token' => $this->mintCsrfToken($this->client, 'remove-room-'.self::LIVE)]);
        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        $after = $this->row($id);
        self::assertSame(['Booth'], $this->roomNames($id));

        $this->client->request('POST', $path, ['_token' => $this->mintCsrfToken($this->client, 'remove-room-'.self::LIVE)]);

        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        self::assertStringContainsString('Room removed.', $this->client->followRedirect()->filter('body')->text());
        self::assertSame($after, $this->row($id), 'A no-op remove writes nothing (rooms and version).');
    }

    // ---------------------------------------------------------------- AC-19

    /**
     * @return iterable<string, array{array<string, string>, string, string}>
     */
    public static function refusals(): iterable
    {
        $name = 'Enter a room name of 1–60 characters.';
        $control = 'The room name contains characters that aren\'t allowed.';
        $area = 'Enter the size in whole square metres, from 1 to 9999.';
        $capacity = 'Enter how many people fit, from 1 to 999.';
        $malformed = 'Enter the hourly rate as a number, e.g. 250 or 250.50.';
        $range = 'Enter an hourly rate between 0.01 and 9,999,999.99.';

        yield 'blank name' => [['name' => ''], 'name', $name];
        yield 'a 61-character name' => [['name' => str_repeat('a', 61)], 'name', $name];
        yield 'a name with a NUL' => [['name' => "Live\0room"], 'name', $control];
        yield 'a name taken, whatever the case' => [['name' => 'live ROOM'], 'name', 'This place already has a room with that name.'];
        yield 'size 12.5' => [['area' => '12.5'], 'area', $area];
        yield 'size 1e3' => [['area' => '1e3'], 'area', $area];
        yield 'size 0' => [['area' => '0'], 'area', $area];
        yield 'size 10000' => [['area' => '10000'], 'area', $area];
        yield 'capacity 1000' => [['capacity' => '1000'], 'capacity', $capacity];
        yield 'capacity 0x10' => [['capacity' => '0x10'], 'capacity', $capacity];
        yield 'a rate that is not a number' => [['rate' => 'abc'], 'rate', $malformed];
        yield 'a rate of zero' => [['rate' => '0'], 'rate', $range];
        yield 'a rate of 0.00' => [['rate' => '0.00'], 'rate', $range];
        yield 'a rate with no currency' => [['currency' => '', 'rate' => '250'], 'currency', 'Choose USD, EUR or SEK.'];
        yield 'a currency not on the list' => [['currency' => 'GBP', 'rate' => '250'], 'currency', 'Choose USD, EUR or SEK.'];
        yield 'equipment over 2 000 characters' => [['equipment' => str_repeat('x', 2001)], 'equipment', 'Keep the equipment list under 2,000 characters.'];
        yield 'equipment with a NUL' => [['equipment' => "Kit\0"], 'equipment', 'The equipment list contains characters that aren\'t allowed.'];
    }

    /**
     * @param array<string, string> $override
     */
    #[DataProvider('refusals')]
    public function testARefusalIs422WithTheErrorOnItsFieldTheInputIntactAndTheRowUntouched(array $override, string $field, string $message): void
    {
        $id = $this->annsPlace(published: true);
        $this->signInAs($this->ann);
        $before = $this->row($id);
        // The edit target is `Booth`, so the taken name is `Live room`'s.
        $targets = [
            'add' => '/my-places/'.$id.'/rooms/new',
            'edit' => '/my-places/'.$id.'/rooms/'.self::BOOTH.'/edit',
        ];

        foreach ($targets as $label => $path) {
            $typed = $override + ['name' => 'Typed room', 'area' => '10', 'capacity' => '3', 'rate' => '99', 'currency' => 'USD', 'equipment' => 'Typed gear'];
            $page = $this->submit($path, $typed);

            self::assertResponseStatusCodeSame(422, $label);
            self::assertStringContainsString($message, $this->fieldRow($page, $field), $label.': the error is not on '.$field);
            foreach (['name', 'area', 'capacity', 'rate', 'currency', 'equipment'] as $other) {
                if ($other !== $field) {
                    self::assertStringNotContainsString($message, $this->fieldRow($page, $other), $label.': the error leaked onto '.$other);
                }
            }
            foreach ($typed as $name => $value) {
                // 'GBP' is not an offered option and '' selects none, so the select holds neither; a NUL cannot ride in an attribute.
                if (str_contains($value, "\0") || 'currency' === $name && \in_array($value, ['GBP', ''], true)) {
                    continue;
                }
                self::assertSame($value, $this->fieldValue($page, $name), $label.': '.$name.' was not re-rendered as typed');
            }
            self::assertSame($before, $this->row($id), $label.': a refusal must write nothing.');
        }
    }

    public function testWithSeveralErrorsOnlyTheFirstInFormOrderIsReported(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);

        $page = $this->submit('/my-places/'.$id.'/rooms/new', ['name' => '', 'area' => 'x', 'capacity' => 'y', 'rate' => 'z', 'equipment' => str_repeat('x', 2001)]);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Enter a room name', $this->fieldRow($page, 'name'));
        foreach (['area', 'capacity', 'rate', 'equipment'] as $other) {
            self::assertStringNotContainsString('Enter ', $this->fieldRow($page, $other), $other.' must not be reported beside the name.');
        }
    }

    public function testTheCapIsCheckedBeforeANameTakenAndTheNameBeforeNothingElse(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->withRoomCount(20)->create()->id()->toString();
        $this->signInAs($this->ann);

        $page = $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'room 1'] + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::CAP_ERROR, $page->filter('form')->text());
        self::assertStringNotContainsString('already has a room with that name', $page->filter('form')->text());
    }

    // ---------------------------------------------------------------- AC-20

    public function testTheTwentiethRoomIsAcceptedAndTheTwentyFirstIs422WithARootError(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->withRoomCount(19)->create()->id()->toString();
        $this->signInAs($this->ann);

        $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'Twentieth'] + $this->valid());
        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        self::assertCount(20, $this->rooms($id));
        $before = $this->row($id);

        $page = $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'Twenty-first'] + $this->valid());

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString(self::CAP_ERROR, $page->filter('form')->text());
        self::assertStringNotContainsString(self::CAP_ERROR, $this->fieldRow($page, 'name'), 'The cap is a root error, not a field error.');
        self::assertSame($before, $this->row($id));
    }

    public function testAnEditStillWorksAtTheCap(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->withRoomCount(20)->create()->id()->toString();
        $first = $this->rooms($id)[0]['id'];
        self::assertIsString($first);
        $this->signInAs($this->ann);

        $this->submit('/my-places/'.$id.'/rooms/'.$first.'/edit', ['name' => 'Renamed'] + $this->valid());

        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        self::assertSame('Renamed', $this->roomNames($id)[0]);
    }

    // ---------------------------------------------------------------- AC-21

    /** @return array{string, string} the page's <title> and <h1> — what the 404 says */
    private function signature(string $body): array
    {
        $page = new Crawler($body);

        return [trim($page->filter('title')->text()), trim($page->filter('h1')->text())];
    }

    /**
     * @param array<string, mixed> $params
     */
    private function bodyOf404(string $method, string $path, array $params = []): string
    {
        $this->client->request($method, $path, $params);
        self::assertResponseStatusCodeSame(404, $method.' '.$path);

        return (string) $this->client->getResponse()->getContent();
    }

    public function testBobsAccessToAnnsRoomRoutesIsTheSame404AsAnUnknownAndAMalformedPlace(): void
    {
        $annId = $this->annsPlace(published: true);
        $before = $this->row($annId);
        $this->signInAs($this->bob);
        $removeToken = $this->mintCsrfToken($this->client, 'remove-room-'.self::LIVE);
        $ids = [$annId, self::UNKNOWN_ID, 'not-a-uuid', self::LIVE, $removeToken];
        $routes = [
            ['GET', '/rooms/new', []],
            ['POST', '/rooms/new', ['room_form' => ['name' => 'Bob was here', 'save' => '']]],
            ['GET', '/rooms/'.self::LIVE.'/edit', []],
            ['POST', '/rooms/'.self::LIVE.'/edit', ['room_form' => ['name' => '', 'save' => '']]],
            ['POST', '/rooms/'.self::LIVE.'/remove', ['_token' => $removeToken]],
        ];

        foreach ($routes as [$method, $suffix, $params]) {
            $bodies = [];
            foreach ([$annId, self::UNKNOWN_ID, 'not-a-uuid'] as $placeId) {
                $bodies[$placeId] = $this->normalised($this->bodyOf404($method, '/my-places/'.$placeId.$suffix, $params), $ids);
            }
            self::assertSame($bodies[self::UNKNOWN_ID], $bodies[$annId], $method.' '.$suffix.': Ann\'s place answers differently from an unknown id.');
            self::assertSame($bodies['not-a-uuid'], $bodies[$annId], $method.' '.$suffix.': Ann\'s place answers differently from a malformed id.');
        }

        self::assertSame($before, $this->row($annId));
    }

    public function testAnUnknownOrMalformedRoomIdOnYourOwnPlaceIsTheSame404Too(): void
    {
        $annId = $this->annsPlace();
        $bobId = $this->bobsPlace();
        $this->signInAs($this->bob);
        $reference = $this->signature($this->bodyOf404('GET', '/my-places/'.$annId.'/rooms/'.self::LIVE.'/edit'));
        $before = $this->row($bobId);

        foreach ([self::UNKNOWN_ID, 'not-a-uuid'] as $roomId) {
            self::assertSame($reference, $this->signature($this->bodyOf404('GET', '/my-places/'.$bobId.'/rooms/'.$roomId.'/edit')), 'GET edit '.$roomId);
            self::assertSame($reference, $this->signature($this->bodyOf404('POST', '/my-places/'.$bobId.'/rooms/'.$roomId.'/edit', ['room_form' => ['name' => 'x', 'save' => '']])), 'POST edit '.$roomId);
        }
        self::assertSame($reference, $this->signature($this->bodyOf404('POST', '/my-places/'.$bobId.'/rooms/not-a-uuid/remove', ['_token' => $this->mintCsrfToken($this->client, 'remove-room-not-a-uuid')])), 'remove a malformed id');
        self::assertSame($before, $this->row($bobId));
    }

    public function testBobsInvalidInputOnAnnsPlaceIs404NotA422(): void
    {
        $annId = $this->annsPlace();
        $before = $this->row($annId);
        $this->signInAs($this->bob);

        foreach (['/rooms/new', '/rooms/'.self::BOOTH.'/edit'] as $suffix) {
            $this->client->request('POST', '/my-places/'.$annId.$suffix, ['room_form' => ['name' => '', 'area' => 'x', 'save' => '']]);

            self::assertResponseStatusCodeSame(404, 'A 422 here would prove the place exists: '.$suffix);
        }
        self::assertSame($before, $this->row($annId));
    }

    public function testAnnGetsA404ForARoomThatIsGone(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);

        $this->bodyOf404('GET', '/my-places/'.$id.'/rooms/'.self::UNKNOWN_ID.'/edit');
        $this->bodyOf404('POST', '/my-places/'.$id.'/rooms/'.self::UNKNOWN_ID.'/edit', ['room_form' => $this->valid() + ['save' => '']]);
        $this->bodyOf404('POST', '/my-places/'.$id.'/rooms/not-a-uuid/remove', ['_token' => $this->mintCsrfToken($this->client, 'remove-room-not-a-uuid')]);

        self::assertSame(['Live room', 'Booth'], $this->roomNames($id));
    }

    // ---------------------------------------------------------------- AC-22

    public function testAnonymousVisitorsAreSentToLoginAndNothingIsWritten(): void
    {
        $id = $this->annsPlace();
        $before = $this->row($id);

        foreach ([
            ['GET', '/rooms/new'], ['POST', '/rooms/new'],
            ['GET', '/rooms/'.self::LIVE.'/edit'], ['POST', '/rooms/'.self::LIVE.'/edit'],
            ['POST', '/rooms/'.self::LIVE.'/remove'],
        ] as [$method, $suffix]) {
            $this->client->request($method, '/my-places/'.$id.$suffix, 'POST' === $method ? ['room_form' => $this->valid() + ['save' => '']] : []);

            self::assertResponseRedirects('/login', null, $method.' '.$suffix);
        }

        self::assertSame($before, $this->row($id));
    }

    public function testAddAndEditWithABadOrMissingFormTokenAre422AndWriteNothing(): void
    {
        $id = $this->annsPlace();
        $before = $this->row($id);
        $this->signInAs($this->ann);

        foreach (['/rooms/new', '/rooms/'.self::LIVE.'/edit'] as $suffix) {
            $page = $this->submit('/my-places/'.$id.$suffix, ['name' => 'Renamed'] + $this->valid(), 'not-the-token');
            self::assertResponseStatusCodeSame(422, $suffix);
            self::assertStringContainsString('CSRF', $page->filter('form')->text());

            $this->client->request('POST', '/my-places/'.$id.$suffix, ['room_form' => ['name' => 'Renamed', 'save' => '']]);
            self::assertResponseStatusCodeSame(422, $suffix.' without a token');
        }

        self::assertSame($before, $this->row($id));
    }

    public function testRemoveWithABadTokenIs403BeforeOwnershipForEveryPlaceAndRoomId(): void
    {
        $id = $this->annsPlace();
        $before = $this->row($id);

        foreach ([$this->ann, $this->bob] as $member) {
            $this->signInAs($member);
            foreach ([$id, self::UNKNOWN_ID, 'not-a-uuid'] as $placeId) {
                foreach ([self::LIVE, self::UNKNOWN_ID, 'not-a-uuid'] as $roomId) {
                    $this->client->request('POST', '/my-places/'.$placeId.'/rooms/'.$roomId.'/remove', ['_token' => 'wrong']);
                    self::assertResponseStatusCodeSame(403, 'A bad token is the same 403 whoever asks and whatever the ids.');
                }
            }
            $this->client->request('POST', '/my-places/'.$id.'/rooms/'.self::LIVE.'/remove');
            self::assertResponseStatusCodeSame(403, 'A missing token is a bad token.');
        }

        self::assertSame($before, $this->row($id));
    }

    // ---------------------------------------------------------------- AC-23

    private function window(DoctrineServiceProviderRepository $repository, string $id): void
    {
        // Load it, so this window holds the version it will later save against.
        self::assertNotNull($repository->find(ServiceProviderId::fromString($id)));
    }

    private function addCommand(string $id, string $name): AddRoom
    {
        return new AddRoom($id, $this->ann->id()->toString(), $name, '', '', '', 'EUR', '');
    }

    public function testTwoWindowsAddingARoomEachLeaveTheFirstAddAndRefuseTheSecond(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->create()->id()->toString();
        $windowA = $this->anotherWindow();
        $windowB = $this->anotherWindow();
        $this->window($windowA, $id);
        $this->window($windowB, $id);

        (new AddRoomHandler($windowA))($this->addCommand($id, 'Live room'));

        try {
            (new AddRoomHandler($windowB))($this->addCommand($id, 'Drum booth'));
            self::fail('B\'s add should have failed the version check.');
        } catch (OptimisticLockException) {
            // expected: D-13
        }

        self::assertSame(['Live room'], $this->roomNames($id), 'B did not overwrite A\'s add, and B\'s room is not there.');
    }

    public function testAPlaceWriteInOneWindowRefusesARoomAddInTheOther(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->create()->id()->toString();
        $windowA = $this->anotherWindow();
        $windowB = $this->anotherWindow();
        $this->window($windowA, $id);
        $this->window($windowB, $id);
        $placeA = $windowA->find(ServiceProviderId::fromString($id));
        self::assertNotNull($placeA);
        $placeA->revise($placeA->ownerId(), $placeA->kind(), \App\Domain\Directory\ValueObject\ProviderName::fromString('Renamed by A'), $placeA->description(), $placeA->address(), $placeA->point(), $placeA->phone(), $placeA->showsPhone(), $placeA->telegram(), $placeA->showsTelegram(), $placeA->website(), $placeA->showsWebsite());
        $windowA->save($placeA);

        try {
            (new AddRoomHandler($windowB))($this->addCommand($id, 'Drum booth'));
            self::fail('B\'s add should have failed the version check.');
        } catch (OptimisticLockException) {
            // expected: D-13 covers a room write against a place write
        }

        $row = $this->row($id);
        self::assertSame('Renamed by A', $row['name'], 'A\'s name stands.');
        self::assertSame([], $this->rooms($id));
    }

    public function testTwoWindowsRemovingTheSameRoomRefuseTheSecond(): void
    {
        $id = $this->annsPlace();
        $windowA = $this->anotherWindow();
        $windowB = $this->anotherWindow();
        $this->window($windowA, $id);
        $this->window($windowB, $id);
        $command = new RemoveRoom($id, self::LIVE, $this->ann->id()->toString());

        (new RemoveRoomHandler($windowA))($command);

        try {
            (new RemoveRoomHandler($windowB))($command);
            self::fail('B\'s remove should have failed the version check.');
        } catch (OptimisticLockException) {
            // expected: D-13
        }

        self::assertSame(['Booth'], $this->roomNames($id));
    }

    public function testASaveOnAFreshLoadAfterTheRaceSucceeds(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->create()->id()->toString();
        $windowA = $this->anotherWindow();
        $windowB = $this->anotherWindow();
        $this->window($windowB, $id);
        (new AddRoomHandler($windowA))($this->addCommand($id, 'Live room'));
        try {
            (new AddRoomHandler($windowB))($this->addCommand($id, 'Drum booth'));
            self::fail('B should have been refused.');
        } catch (OptimisticLockException) {
        }

        (new AddRoomHandler($this->anotherWindow()))($this->addCommand($id, 'Drum booth'));

        self::assertSame(['Live room', 'Drum booth'], $this->roomNames($id));
    }

    public function testARacedAddOverHttpIs409WithTheSubmittedInputAndTheRacersRoomsStand(): void
    {
        $id = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->create()->id()->toString();
        $this->signInAs($this->ann);
        $this->anotherWindowSavesRooms($id, $this->racersRooms());

        $page = $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'Typed in tab B'] + $this->valid());

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString(self::RACE_ERROR, $page->filter('form')->text());
        self::assertSame('Typed in tab B', $this->fieldValue($page, 'name'));
        self::assertSame(['Racer'], $this->roomNames($id));

        // A save on a fresh load after the race succeeds.
        $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'Typed in tab B'] + $this->valid());
        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        self::assertSame(['Racer', 'Typed in tab B'], $this->roomNames($id));
    }

    public function testARacedEditOverHttpIs409AndWritesNothing(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);
        $this->anotherWindowSavesRooms($id, $this->racersRooms());

        $page = $this->submit('/my-places/'.$id.'/rooms/'.self::LIVE.'/edit', ['name' => 'Typed in tab B'] + $this->valid());

        self::assertResponseStatusCodeSame(409);
        self::assertStringContainsString(self::RACE_ERROR, $page->filter('form')->text());
        self::assertSame('Typed in tab B', $this->fieldValue($page, 'name'));
        self::assertSame(['Racer'], $this->roomNames($id));
    }

    public function testARacedRemoveOverHttpIsA303WithAnErrorFlashAndWritesNothing(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);
        $this->client->request('GET', '/my-places/'.$id.'/edit');
        $token = $this->mintCsrfToken($this->client, 'remove-room-'.self::LIVE);
        $this->anotherWindowSavesRooms($id, $this->racersRooms());

        $this->client->request('POST', '/my-places/'.$id.'/rooms/'.self::LIVE.'/remove', ['_token' => $token]);

        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        self::assertSame(['Racer'], $this->roomNames($id), 'The overtaken remove wrote nothing.');
        $body = $this->client->followRedirect()->filter('body')->text();
        self::assertStringContainsString(self::RACE_REMOVE, $body);
        self::assertStringNotContainsString('Room removed.', $body);
    }

    // ---------------------------------------------------------------- AC-24

    public function testTheGetPagesWriteNothingAndTheRoomReadsAreOneStatementEach(): void
    {
        $id = $this->annsPlace(published: true);
        $this->signInAs($this->ann);
        $before = $this->row($id);
        $budgets = [
            '/my-places/'.$id.'/edit' => 1,
            '/my-places/'.$id.'/rooms/new' => 1,
            '/my-places/'.$id.'/rooms/'.self::LIVE.'/edit' => 1,
            '/places/'.$id => 1,
        ];

        foreach ($budgets as $path => $budget) {
            $sql = $this->recorded('GET', $path);

            self::assertResponseStatusCodeSame(200);
            self::assertCount($budget, $sql, 'GET '.$path.' sent: '.implode(' | ', $sql));
            foreach ($sql as $statement) {
                self::assertDoesNotMatchRegularExpression('/\b(?:INSERT|UPDATE|DELETE)\b/i', $statement, $path.' wrote.');
            }
        }

        self::assertSame($before, $this->row($id));
    }

    // ---------------------------------------------------------------- AC-25

    public function testARoomIdInThePostBodyIsIgnoredAndTheRouteDecidesWhichRoomIsRevised(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);

        $this->submit(
            '/my-places/'.$id.'/rooms/'.self::BOOTH.'/edit',
            ['name' => 'Renamed booth', 'id' => self::LIVE, 'room_id' => self::LIVE, 'roomId' => self::LIVE],
            null,
            ['id' => self::LIVE, 'room_id' => self::LIVE, 'roomId' => self::LIVE],
        );

        self::assertResponseRedirects('/my-places/'.$id.'/edit#rooms', 303);
        $rooms = $this->rooms($id);
        self::assertSame(['Live room', 'Renamed booth'], array_column($rooms, 'name'));
        self::assertSame([self::LIVE, self::BOOTH], array_column($rooms, 'id'));
        self::assertSame(25, $rooms[0]['area'], 'The other room is untouched.');
    }

    // ---------------------------------------------------------------- AC-30

    public function testEveryRefusalIsA4xxThatLogsNothingAndReportsNothing(): void
    {
        $capId = DirectoryFactory::new()->ownedBy($this->ann->id()->toString())->named('Capped')->withRoomCount(20)->create()->id()->toString();
        $id = $this->annsPlace();
        $this->signInAs($this->ann);
        $this->client->request('GET', '/my-places/'.$id.'/edit');
        $offset = $this->logSize();

        $this->submit('/my-places/'.$id.'/rooms/new', ['name' => ''] + $this->valid());
        self::assertResponseStatusCodeSame(422);
        $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'live room'] + $this->valid());
        self::assertResponseStatusCodeSame(422);
        $this->submit('/my-places/'.$capId.'/rooms/new', ['name' => 'Twenty-first'] + $this->valid());
        self::assertResponseStatusCodeSame(422);
        $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'X'] + $this->valid(), 'wrong-token');
        self::assertResponseStatusCodeSame(422);
        $this->client->request('GET', '/my-places/'.$id.'/rooms/'.self::UNKNOWN_ID.'/edit');
        self::assertResponseStatusCodeSame(404);
        $this->anotherWindowSavesRooms($id, $this->racersRooms());
        $this->submit('/my-places/'.$id.'/rooms/new', ['name' => 'Raced'] + $this->valid());
        self::assertResponseStatusCodeSame(409);
        $this->client->request('POST', '/my-places/'.$id.'/rooms/'.self::LIVE.'/remove', ['_token' => $this->mintCsrfToken($this->client, 'remove-room-'.self::LIVE)]);
        self::assertResponseStatusCodeSame(303);
        $this->signInAs($this->bob);
        $this->client->request('POST', '/my-places/'.$id.'/rooms/new', ['room_form' => ['name' => '', 'save' => '']]);
        self::assertResponseStatusCodeSame(404);

        self::assertSame([], $this->sentryEvents());
        self::assertSame('', $this->logSince($offset), 'Nothing is logged at error on a refusal.');
    }

    public function testABadRemoveTokenReachesSentryNeverAndTheLogCarriesNoEquipmentText(): void
    {
        $id = $this->annsPlace();
        $this->signInAs($this->ann);
        $this->client->request('GET', '/my-places/'.$id.'/edit');
        $offset = $this->logSize();

        $this->client->request('POST', '/my-places/'.$id.'/rooms/'.self::LIVE.'/remove', ['_token' => 'wrong']);

        self::assertResponseStatusCodeSame(403);
        self::assertSame([], $this->sentryEvents());
        self::assertStringNotContainsString('Ampeg', $this->logSince($offset));
    }
}
