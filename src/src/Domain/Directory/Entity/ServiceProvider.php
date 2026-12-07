<?php

declare(strict_types=1);

namespace App\Domain\Directory\Entity;

use App\Domain\Directory\Exception\ContactChannelEmpty;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\ServiceProviderNotPublished;
use App\Domain\Directory\Exception\TooManyServiceProviders;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\PhoneNumber;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\ProviderStatus;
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
 * - D-11, an owner holds at most `MAX_PLACES` places, every status counted — decided by
 *   `register()` on a count read without a lock (a member racing themselves may overshoot by one).
 * - D-12, no public read selects the owner — kept by the read model.
 * - D-13, a save never lands on a load another save has overtaken — kept by `$version` (below).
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

    private ProviderStatus $status = ProviderStatus::Draft;

    private ?\DateTimeImmutable $publishedAt = null;

    /**
     * Doctrine's optimistic-lock token (`version="true"`, ADR-0036 decision 10), not a domain value:
     * no rule reads it, and nothing here writes it — Doctrine bumps it on every update and refuses
     * a flush whose loaded version is stale. It is what keeps D-8 whole across two columns when two
     * saves interleave (D-13). Never remove it to "simplify", and never replace the flush with a
     * full-row `UPDATE` (that would write a stale `status` back and silently republish).
     */
    private int $version = 1;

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
     * **No completeness gate** — see the class docblock. Order: D-2 → no-op → assign.
     *
     * @param \DateTimeImmutable $now the `Clock` port's now (whole seconds, ADR-0007)
     *
     * @throws NotTheOwner D-2
     */
    public function publish(OwnerId $by, \DateTimeImmutable $now): void
    {
        $this->assertOwnedBy($by);

        if (ProviderStatus::Published === $this->status) {
            return;
        }

        $this->status = ProviderStatus::Published;
        $this->publishedAt = $now;
    }

    /**
     * Takes a published place down; its data, `publishedAt` included, is kept. On a withdrawn place
     * a no-op; on a draft refused — it was never public (D-9). Order: D-2 → draft → no-op → assign.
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

        $this->status = ProviderStatus::Withdrawn;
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
