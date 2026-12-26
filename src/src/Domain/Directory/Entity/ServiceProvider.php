<?php

declare(strict_types=1);

namespace App\Domain\Directory\Entity;

use App\Domain\Directory\Exception\ContactChannelEmpty;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\PhotoNotFound;
use App\Domain\Directory\Exception\RoomNameTaken;
use App\Domain\Directory\Exception\RoomNotFound;
use App\Domain\Directory\Exception\ServiceProviderNotPublished;
use App\Domain\Directory\Exception\ServiceProviderTakenDown;
use App\Domain\Directory\Exception\TooManyPhotos;
use App\Domain\Directory\Exception\TooManyRooms;
use App\Domain\Directory\Exception\TooManyServiceProviders;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\Photo;
use App\Domain\Directory\ValueObject\Photos;
use App\Domain\Directory\ValueObject\Price;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Domain\Directory\ValueObject\RoomArea;
use App\Domain\Directory\ValueObject\RoomCapacity;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Domain\Directory\ValueObject\TelegramHandle;
use App\Domain\Directory\ValueObject\WebsiteUrl;

/**
 * A business with a physical location musicians visit — a studio, a rehearsal space or a shop
 * (ADR-0036). The UI calls it a **place**; the code never does. It refers to its owner **by id**
 * (ADR-0009 decision 4), in Directory's own words (`OwnerId`), and imports nothing from another
 * context: no fact it decides on belongs to anyone else (decision 1).
 *
 * THE RULES (the Directory series):
 * - D-1, the owner is fixed at birth; no method changes it.
 * - D-2, only the owner revises, publishes or withdraws — checked **first** in each method, before
 *   anything about the state or the new values is looked at. The HTTP answer is a 404.
 * - D-3…D-7, name, description, address, point and kind — kept by their value objects.
 * - D-8, each contact channel (phone, Telegram, website) is optional and has its own `shown` tick:
 *   **shown ⇒ a handle** (L-18's twin, copied — ADR-0036 decision 6). Decided for every channel,
 *   in form order, **before anything is assigned**, so a refusal leaves the place as it was. A
 *   handle may be held unshown. Whether a handle is public is decided in SQL on every public read —
 *   published **and** ticked — never copied anywhere (L-19's twin).
 * - D-9, the lifecycle `Draft → Published ⇄ Withdrawn`; nothing returns to `Draft`; `publishedAt`
 *   is null exactly when the place was never published, kept on withdraw, moved on publish-again.
 * - D-10, a place is public iff `Published` (no expiry: a business profile is not a 30-day ad) —
 *   kept by the one public read, in SQL.
 * - D-11, an owner holds at most `MAX_PLACES` places, every status counted (`TakenDown` too) — decided by
 *   `register()` on a count read without a lock (a member racing themselves may overshoot by one).
 * - D-12, no public read selects the owner — kept by the read model.
 * - D-13, a save never lands on a load another save has overtaken — kept by `$version` (below),
 *   **rooms and photos included**, because both lists are replaced, never mutated (`$rooms`, ADR-0037
 *   D4; `$photos`).
 * - D-14, rooms are parts of the place, reached only through it (`Room` is an inner entity); each
 *   has a `RoomId` unique within the place, fixed at birth and minted by the repository.
 * - D-15, a place holds at most `MAX_ROOMS` rooms — decided by `addRoom()` on its own state: no
 *   fact, no lock, and no overshoot (two concurrent adds are two flushes of one row; the version
 *   refuses the second).
 * - D-16, room names are unique within the place by `RoomName::key()`; a revise excludes the room
 *   itself. Own state again — no index, no lock (C-17's contrast: options were separate aggregates).
 * - D-17, room writes are allowed in every status (`TakenDown` too) and never change the status, `publishedAt` or a
 *   place field; `publish()` stays gate-free (a place with zero rooms — a shop — publishes).
 * - D-18, removing a room not in the list is a no-op: nothing is reassigned, so nothing is written.
 * - D-23, a moderator takes a published or withdrawn place down (`TakenDown`, `takenDownAt` set);
 *   a draft is refused (never public); a repeat is a no-op keeping the first instant.
 * - D-24, the owner can never leave `TakenDown`: `publish()` refuses, `withdraw()` is a no-op (it
 *   must not launder the status into `Withdrawn`); `revise()` and room writes keep the status.
 * - D-25, a moderator's reinstate goes to `Withdrawn`, **never `Published`** — a moderator never
 *   makes anything public (ADR-0042 D3). `takenDownAt` is kept.
 * - D-26, an ordered list of at most `Photos::MAX` photos with distinct keys, the first being the
 *   cover — kept by `Photos`; no overshoot, for D-15's reason.
 * - D-27, the owner adds, removes and re-covers photos in every status (`TakenDown` too), and nothing
 *   else moves: no status, date, room or field, and `publish()` stays gate-free. A change that changes
 *   nothing writes nothing (D-18's rule).
 * - D-28, a moderator may remove any photo, in every status, and can neither add nor reorder. A draft
 *   too, unlike D-23: its files are public to whoever has the URL.
 * - D-29, a row never names files that a request has discarded — kept by `$version` and by the order
 *   in the handlers: files before the save that names them, discarded only after the save that stops.
 *
 * D-23…D-25 are `Listing`'s L-36…L-38, **copied** (ADR-0042). The moderator's methods take no
 * `OwnerId`: ownership is a fact about this object (D-2), the role is a fact about the session,
 * checked at the door (ADR-0005's two locks).
 *
 * Every room method, and every photo method of the owner, checks D-2 **first**, then its own rules
 * (ADR-0037 D7).
 *
 * THE LIFECYCLE IS `Listing`'S SHAPE, COPIED, NOT SHARED (decision 3). `Listing::publish()` runs a
 * completeness gate (L-2, L-9, L-13) because its category's schema can change under it.
 * `publish()` here checks **only ownership, on purpose**: every required field is required at birth
 * and on every revise, so nothing can be missing by the time a place is published. No base class,
 * trait or shared enum — do not "align" the two.
 *
 * No events (decision 9): nothing consumes one. Hence no `RecordsEvents`.
 *
 * Properties are plain `private`, not `readonly` (ADR-0007): Doctrine hydrates them.
 */
final class ServiceProvider
{
    /** D-11: the free allowance per owner, every status counted (owner, Q2). */
    public const int MAX_PLACES = 10;

    /**
     * D-15 (owner, Q5). ponytail: the whole list lives in one jsonb on the row and the public page
     * reads it whole — at 20 rooms × 2 000 characters of equipment, ~200 KB TOASTed. A bigger cap or
     * rooms written independently (bookings) means promoting rooms to a table (ADR-0037 D1).
     */
    public const int MAX_ROOMS = 20;

    private ProviderStatus $status = ProviderStatus::Draft;

    private ?\DateTimeImmutable $publishedAt = null;

    private ?\DateTimeImmutable $takenDownAt = null;

    /**
     * Doctrine's optimistic-lock token (`version="true"`, ADR-0036 decision 10), not a domain value:
     * no rule reads it, and nothing here writes it — Doctrine bumps it on every update and refuses
     * a flush whose loaded version is stale. It is what keeps D-8 whole across two columns when two
     * saves interleave (D-13). Never remove it to "simplify", and never replace the flush with a
     * full-row `UPDATE` (that would write a stale `status` back and silently republish).
     */
    private int $version = 1;

    /**
     * The place's rooms, in the order added (D-14) — hydrated by Doctrine through one jsonb type.
     *
     * REPLACED, NEVER MUTATED (ADR-0037 D4). Every room write assigns a **new** list of immutable
     * `Room`s. Doctrine detects a changed field by comparing its original and current value with
     * `===`, element by element for an array of objects, so a new list is a change → one `UPDATE`
     * that also checks and bumps `$version` (D-13 covers rooms). A no-op (D-18) assigns nothing, so
     * no `UPDATE` follows. Mutating a `Room` in place — a mutable room class, a collection object
     * with its own inner array — would make room writes invisible to Doctrine and to the version.
     *
     * @var list<Room>
     */
    private array $rooms = [];

    /**
     * The place's photos, the cover first (D-26). Replaced, never mutated, for `$rooms`'s reason; only
     * the photo methods assign it.
     */
    private Photos $photos;

    private function __construct(
        private ServiceProviderId $id,
        private OwnerId $ownerId,
        private ProviderKind $kind,
        private ProviderName $name,
        private ProviderDescription $description,
        private ProviderAddress $address,
        private GeoPoint $point,
        private ?PhoneNumber $phone,
        private bool $phoneShown,
        private ?TelegramHandle $telegram,
        private bool $telegramShown,
        private ?WebsiteUrl $website,
        private bool $websiteShown,
    ) {
        $this->photos = Photos::none();
    }

    /**
     * A new place is a draft (D-9). Order: D-11 → D-8 → construct.
     *
     * @param int $held how many places the owner holds now, every status (D-11's fact)
     *
     * @throws TooManyServiceProviders D-11
     * @throws ContactChannelEmpty     D-8 (phone, then Telegram, then website)
     */
    public static function register(
        ServiceProviderId $id,
        OwnerId $ownerId,
        int $held,
        ProviderKind $kind,
        ProviderName $name,
        ProviderDescription $description,
        ProviderAddress $address,
        GeoPoint $point,
        ?PhoneNumber $phone,
        bool $showPhone,
        ?TelegramHandle $telegram,
        bool $showTelegram,
        ?WebsiteUrl $website,
        bool $showWebsite,
    ): self {
        if ($held >= self::MAX_PLACES) {
            throw TooManyServiceProviders::atMost(self::MAX_PLACES);
        }

        self::assertShownChannelsHeld($phone, $showPhone, $telegram, $showTelegram, $website, $showWebsite);

        return new self($id, $ownerId, $kind, $name, $description, $address, $point, $phone, $showPhone, $telegram, $showTelegram, $website, $showWebsite);
    }

    /**
     * Replaces every field and every tick at once — a call says the whole state, so a null channel
     * clears it. In every status; never changes the status or `publishedAt`. Order: D-2 → D-8 → assign.
     *
     * @throws NotTheOwner         D-2
     * @throws ContactChannelEmpty D-8 (phone, then Telegram, then website)
     */
    public function revise(
        OwnerId $by,
        ProviderKind $kind,
        ProviderName $name,
        ProviderDescription $description,
        ProviderAddress $address,
        GeoPoint $point,
        ?PhoneNumber $phone,
        bool $showPhone,
        ?TelegramHandle $telegram,
        bool $showTelegram,
        ?WebsiteUrl $website,
        bool $showWebsite,
    ): void {
        $this->assertOwnedBy($by);
        self::assertShownChannelsHeld($phone, $showPhone, $telegram, $showTelegram, $website, $showWebsite);

        $this->kind = $kind;
        $this->name = $name;
        $this->description = $description;
        $this->address = $address;
        $this->point = $point;
        $this->phone = $phone;
        $this->phoneShown = $showPhone;
        $this->telegram = $telegram;
        $this->telegramShown = $showTelegram;
        $this->website = $website;
        $this->websiteShown = $showWebsite;
    }

    /**
     * Makes a draft or a withdrawn place public; on a published place a no-op (`publishedAt` stays).
     * **No completeness gate** — see the class docblock. Order: D-2 → D-24 → no-op → assign.
     *
     * @param \DateTimeImmutable $now the `Clock` port's now (whole seconds, ADR-0007)
     *
     * @throws NotTheOwner              D-2
     * @throws ServiceProviderTakenDown D-24
     */
    public function publish(OwnerId $by, \DateTimeImmutable $now): void
    {
        $this->assertOwnedBy($by);

        if (ProviderStatus::TakenDown === $this->status) {
            throw ServiceProviderTakenDown::cannotPublish();
        }

        if (ProviderStatus::Published === $this->status) {
            return;
        }

        $this->status = ProviderStatus::Published;
        $this->publishedAt = $now;
    }

    /**
     * Takes a published place down; its data, `publishedAt` included, is kept. On a withdrawn place
     * a no-op; on a draft refused — it was never public (D-9); on a taken-down place a no-op (D-24).
     * Order: D-2 → draft → no-op → assign.
     *
     * @throws NotTheOwner                 D-2 (before the status: someone else's draft is not
     *                                     "not published", it is not theirs)
     * @throws ServiceProviderNotPublished D-9
     */
    public function withdraw(OwnerId $by): void
    {
        $this->assertOwnedBy($by);

        if (ProviderStatus::Draft === $this->status) {
            throw ServiceProviderNotPublished::cannotWithdraw();
        }

        if (ProviderStatus::TakenDown === $this->status) {
            return;
        }

        $this->status = ProviderStatus::Withdrawn;
    }

    /**
     * A moderator takes the place down (D-23): from `Published` or `Withdrawn`; a draft is refused.
     * Already taken down → `false`, nothing changes (the first `takenDownAt` stays). No owner check.
     *
     * @param \DateTimeImmutable $now the `Clock` port's now (whole seconds, ADR-0007)
     *
     * @throws ServiceProviderNotPublished D-23
     */
    public function takeDown(\DateTimeImmutable $now): bool
    {
        if (ProviderStatus::Draft === $this->status) {
            throw ServiceProviderNotPublished::cannotTakeDown();
        }

        if (ProviderStatus::TakenDown === $this->status) {
            return false;
        }

        $this->status = ProviderStatus::TakenDown;
        $this->takenDownAt = $now;

        return true;
    }

    /**
     * A moderator undoes a take-down (D-25): `TakenDown → Withdrawn`, **never `Published`** (ADR-0042
     * D3). `takenDownAt` is kept. Anything else → `false`, nothing changes.
     */
    public function reinstate(): bool
    {
        if (ProviderStatus::TakenDown !== $this->status) {
            return false;
        }

        $this->status = ProviderStatus::Withdrawn;

        return true;
    }

    /**
     * Appends a room (D-14). In every status; changes nothing else (D-17).
     * Order: D-2 → D-15 → D-16 → assign.
     *
     * @throws NotTheOwner   D-2
     * @throws TooManyRooms  D-15
     * @throws RoomNameTaken D-16
     */
    public function addRoom(
        OwnerId $by,
        RoomId $id,
        RoomName $name,
        ?RoomArea $area,
        ?RoomCapacity $capacity,
        ?Price $hourlyRate,
        RoomEquipment $equipment,
    ): void {
        $this->assertOwnedBy($by);

        if (\count($this->rooms) >= self::MAX_ROOMS) {
            throw TooManyRooms::atMost(self::MAX_ROOMS);
        }

        $this->assertRoomNameFree($name, null);

        // A new list, never `$this->rooms[] = …` in spirit or letter — see `$rooms` (D4).
        $this->rooms = [...$this->rooms, Room::reconstitute($id, $name, $area, $capacity, $hourlyRate, $equipment)];
    }

    /**
     * Replaces every field of one room at once — a null size, capacity or rate clears it — keeping
     * its id and its position; the other rooms are untouched. In every status (D-17).
     * Order: D-2 → `RoomNotFound` → D-16 (excluding the room itself) → replace.
     *
     * @throws NotTheOwner   D-2 (before `RoomNotFound`: someone else's place says nothing about its rooms)
     * @throws RoomNotFound  an id not in this place (incl. one another tab removed)
     * @throws RoomNameTaken D-16
     */
    public function reviseRoom(
        OwnerId $by,
        RoomId $id,
        RoomName $name,
        ?RoomArea $area,
        ?RoomCapacity $capacity,
        ?Price $hourlyRate,
        RoomEquipment $equipment,
    ): void {
        $this->assertOwnedBy($by);

        if (!$this->holdsRoom($id)) {
            throw RoomNotFound::create();
        }

        $this->assertRoomNameFree($name, $id);

        $revised = Room::reconstitute($id, $name, $area, $capacity, $hourlyRate, $equipment);

        // A new list with the room replaced in place (D4).
        $this->rooms = array_map(
            static fn (Room $room): Room => $room->id()->equals($id) ? $revised : $room,
            $this->rooms,
        );
    }

    /**
     * Removes a room; the others keep their order. An id not in the list is a no-op (D-18) — it
     * returns **before** assigning, so Doctrine sees no change and writes nothing (a second,
     * sequential remove of the same room is harmless). Order: D-2 → absent ⇒ return → remove.
     *
     * @throws NotTheOwner D-2
     */
    public function removeRoom(OwnerId $by, RoomId $id): void
    {
        $this->assertOwnedBy($by);

        if (!$this->holdsRoom($id)) {
            return;
        }

        // A new list without the room (D4).
        $this->rooms = array_values(array_filter(
            $this->rooms,
            static fn (Room $room): bool => !$room->id()->equals($id),
        ));
    }

    /**
     * Adds a photo in the last place; the first one added is the cover. In every status; changes
     * nothing else (D-27). Order: D-2 → D-26 → assign.
     *
     * @throws NotTheOwner   D-2
     * @throws TooManyPhotos D-26
     */
    public function addPhoto(OwnerId $by, Photo $photo): void
    {
        $this->assertOwnedBy($by);

        $this->photos = $this->photos->with($photo);
    }

    /**
     * Removes a photo; the next one becomes the cover if it was the first (D-27). In every status.
     *
     * @return Photo|null the removed photo, whose files the caller discards after the save; null when
     *                    there is none with that key (a double-submit), and nothing is assigned
     *
     * @throws NotTheOwner D-2
     */
    public function removePhoto(OwnerId $by, string $key): ?Photo
    {
        $this->assertOwnedBy($by);

        return $this->withoutPhoto($key);
    }

    /**
     * Moves a photo to the first place; the others keep their order (D-26, D-27). In every status. On the
     * current cover a no-op: `Photos::withCover()` returns the same object, so nothing is written.
     *
     * @throws NotTheOwner   D-2 (before `PhotoNotFound`, as in `reviseRoom()`)
     * @throws PhotoNotFound
     */
    public function makePhotoCover(OwnerId $by, string $key): void
    {
        $this->assertOwnedBy($by);

        $this->photos = $this->photos->withCover($key);
    }

    /**
     * A moderator removes a photo (D-28), in every status. No owner check (ADR-0042 D1). It makes nothing
     * public: the next cover was already on the page.
     *
     * @return Photo|null as `removePhoto()`
     */
    public function removePhotoAsModerator(string $key): ?Photo
    {
        return $this->withoutPhoto($key);
    }

    public function photos(): Photos
    {
        return $this->photos;
    }

    /**
     * In the order added.
     *
     * @return list<Room>
     */
    public function rooms(): array
    {
        return $this->rooms;
    }

    public function isOwnedBy(OwnerId $owner): bool
    {
        return $this->ownerId->equals($owner);
    }

    public function id(): ServiceProviderId
    {
        return $this->id;
    }

    public function ownerId(): OwnerId
    {
        return $this->ownerId;
    }

    public function kind(): ProviderKind
    {
        return $this->kind;
    }

    public function name(): ProviderName
    {
        return $this->name;
    }

    public function description(): ProviderDescription
    {
        return $this->description;
    }

    public function address(): ProviderAddress
    {
        return $this->address;
    }

    public function point(): GeoPoint
    {
        return $this->point;
    }

    public function phone(): ?PhoneNumber
    {
        return $this->phone;
    }

    public function showsPhone(): bool
    {
        return $this->phoneShown;
    }

    public function telegram(): ?TelegramHandle
    {
        return $this->telegram;
    }

    public function showsTelegram(): bool
    {
        return $this->telegramShown;
    }

    public function website(): ?WebsiteUrl
    {
        return $this->website;
    }

    public function showsWebsite(): bool
    {
        return $this->websiteShown;
    }

    public function status(): ProviderStatus
    {
        return $this->status;
    }

    public function publishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /** When a moderator last took the place down; null exactly when never (D-23), kept by reinstate (D-25). */
    public function takenDownAt(): ?\DateTimeImmutable
    {
        return $this->takenDownAt;
    }

    /**
     * Doctrine's concurrency token (see `$version`) — for reading only, never for a rule. It exists
     * because PHPStan cannot see Doctrine's reflection reads, and suppressing that is not allowed.
     */
    public function version(): int
    {
        return $this->version;
    }

    /** @throws NotTheOwner D-2 */
    private function assertOwnedBy(OwnerId $by): void
    {
        if (!$this->isOwnedBy($by)) {
            throw NotTheOwner::create();
        }
    }

    /** An unknown key returns before assigning, so Doctrine sees no change and writes nothing (D-27). */
    private function withoutPhoto(string $key): ?Photo
    {
        $photo = $this->photos->find($key);

        if (null !== $photo) {
            $this->photos = $this->photos->without($key);
        }

        return $photo;
    }

    private function holdsRoom(RoomId $id): bool
    {
        foreach ($this->rooms as $room) {
            if ($room->id()->equals($id)) {
                return true;
            }
        }

        return false;
    }

    /**
     * D-16, one definition for `addRoom()` and `reviseRoom()`: compared by `RoomName::key()`, never
     * by the text as typed. `$except` is the room being revised — renaming a room to itself (or
     * re-casing it) is not a clash.
     *
     * @throws RoomNameTaken
     */
    private function assertRoomNameFree(RoomName $name, ?RoomId $except): void
    {
        foreach ($this->rooms as $room) {
            if (null !== $except && $room->id()->equals($except)) {
                continue;
            }

            if ($room->name()->key() === $name->key()) {
                throw RoomNameTaken::create();
            }
        }
    }

    /**
     * D-8, one definition for `register()` and `revise()`: shown ⇒ a handle, in form order.
     *
     * @throws ContactChannelEmpty
     */
    private static function assertShownChannelsHeld(
        ?PhoneNumber $phone,
        bool $showPhone,
        ?TelegramHandle $telegram,
        bool $showTelegram,
        ?WebsiteUrl $website,
        bool $showWebsite,
    ): void {
        if ($showPhone && null === $phone) {
            throw ContactChannelEmpty::phone();
        }

        if ($showTelegram && null === $telegram) {
            throw ContactChannelEmpty::telegram();
        }

        if ($showWebsite && null === $website) {
            throw ContactChannelEmpty::website();
        }
    }
}
