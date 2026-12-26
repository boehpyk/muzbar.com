<?php

declare(strict_types=1);

namespace App\Domain\Listing\Entity;

use App\Domain\Listing\Event\ListingPublished;
use App\Domain\Listing\Exception\CannotEnquireAboutOwnListing;
use App\Domain\Listing\Exception\CategoryIsNotALeaf;
use App\Domain\Listing\Exception\InvalidAttributeValue;
use App\Domain\Listing\Exception\ListingIncomplete;
use App\Domain\Listing\Exception\ListingNotPublished;
use App\Domain\Listing\Exception\ListingTakenDown;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\Exception\PhotoNotFound;
use App\Domain\Listing\Exception\PublishedListingCannotBeRefiled;
use App\Domain\Listing\Exception\TooManyPhotos;
use App\Domain\Listing\Exception\UnknownCategory;
use App\Domain\Listing\ValueObject\AttributeInput;
use App\Domain\Listing\ValueObject\AttributeSchema;
use App\Domain\Listing\ValueObject\AttributeValues;
use App\Domain\Listing\ValueObject\BuyerId;
use App\Domain\Listing\ValueObject\CategoryId;
use App\Domain\Listing\ValueObject\CategoryStatus;
use App\Domain\Listing\ValueObject\EnquiryId;
use App\Domain\Listing\ValueObject\ListingDescription;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\Location;
use App\Domain\Listing\ValueObject\Photo;
use App\Domain\Listing\ValueObject\Photos;
use App\Domain\Listing\ValueObject\Price;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Shared\Event\RecordsEvents;

/**
 * A seller's advertisement for one piece of gear (ADR-0019). It refers to its seller and its category **by id** (ADR-0009 decision 4), each in
 * Listing's own words (`SellerId`, Listing's `CategoryId`), never another context's type.
 *
 * THE L-2 CONTRACT (leaf-only, ADR-0019 decision 5). Whether the category exists and is a leaf is a
 * fact about the catalog, which this object cannot see. So it is handed a `CategoryStatus` and
 * **it decides**, as pure logic a unit test reaches without a database. What makes that status
 * current is `Categories::holdSteady()`: every Listing write reads the status and saves inside it,
 * holding the catalog lock in shared mode. And because a listing can stop being on a leaf without
 * being touched — an admin adds a subcategory under it — Catalog keeps the other half: C-23 and
 * C-24 refuse to delete, or give a child to, a category with listings filed under it. The
 * aggregate owns the rule, the lock owns the truth of its input, Catalog guards the doors this
 * object never sees.
 *
 * L-6 (only the seller revises) is decided here too, **first**: someone else's revise is refused
 * before anything about the new values is even looked at (ADR-0019 decision 8).
 *
 * THE LIFECYCLE (L-12, ADR-0021). `Draft → Published` and `Withdrawn → Published` by `publish()`;
 * `Published → Withdrawn` by `withdraw()`; nothing returns to `Draft`. A draft and a withdrawn
 * listing are private to their seller; a published one is public. `publishedAt` is null exactly when
 * the listing was never published (L-16), kept on withdraw, moved forward on publish-again.
 *
 * MODERATION (L-36…L-38, ADR-0042). `Published | Withdrawn → TakenDown` by `takeDown()` and
 * `TakenDown → Withdrawn` by `reinstate()` — a moderator's acts, so **no `SellerId`**: ownership is a
 * fact about this object and is checked here (L-6), the role is a fact about the session and is
 * checked at the door (ADR-0005's two locks). L-36: a draft is refused (never public), a repeat is a
 * no-op that keeps the first `takenDownAt`. L-37: the seller can never leave `TakenDown` — `publish()`
 * refuses, `withdraw()` is a no-op (it must not launder the status into `Withdrawn`), `renew()` already
 * refuses (not published); `revise()` is allowed and keeps the status. L-38: reinstate goes to
 * `Withdrawn`, **never `Published`** — a moderator never makes anything public (publishing runs a gate
 * and starts a new 30-day life, both the seller's decisions, and would fire `ListingPublished`).
 * `takenDownAt` is null exactly when never taken down and is kept by reinstate (the audit trail).
 * Persist both with `ListingRepository::saveModeration()`, **never `save()`** (ADR-0042 D6).
 *
 * THE L-13 CONTRACT (completeness) — an invariant whose force depends on the state. Every attribute
 * marked `required` in the category's effective schema **current at the write** must have a value
 * when the listing becomes public (`publish()`) and whenever it is revised while public. Never on a
 * draft or a withdrawn listing (L-11). And **never retroactively**: the rule is checked on writes,
 * so an admin who later marks an attribute required, or narrows a bound, makes a published listing
 * incomplete only when its seller next touches it. That is the design (roadmap D11.2), not a gap —
 * do not add a sweep.
 *
 * THE EXPIRY CONTRACT (L-29…L-31, ADR-0031). Expired is a **predicate on a stored instant**, not a
 * status: `expiresAt` is set by every real `publish()` and moved by every `renew()`, and by nothing
 * else (L-29); a listing is live while `Published` and `now ≤ expiresAt` (L-30). An expired listing
 * is **still published** for every write rule — L-11, L-13 and L-15 key on the status — it is only
 * hidden from every public read. Never add a sweep or an `Expired` status: no job can be late at
 * hiding what a predicate hides. Readers repeat L-30 in SQL with the `Clock` instant bound as a
 * parameter, never the database's clock. `renew()` (L-31) is the seller's, runs publish's gate and
 * never moves `publishedAt`.
 *
 * The renewal reminder (L-32, L-33, ADR-0032). A live listing is **due** once its `expiresAt` is at
 * most `RENEWAL_REMINDER_DAYS` away and it has not been reminded for that `expiresAt`;
 * `remindToRenew()` decides that and records the mark, `renewalRemindedFor` = the `expiresAt` it
 * warned about. A renew or a publish-again moves `expiresAt` strictly forward, so the mark stops
 * matching and the next period is due again — no reset code, and nothing else touches the mark.
 * **The mark is persisted by `ListingRepository::saveRenewalReminder()`, a compare-and-set of that
 * one column — never by `save()`** (plan D5). The job loads a listing without excluding its seller,
 * and `save()` deletes and re-inserts every attribute value from the loaded copy, so a `save()`
 * here would silently revert a seller's Details edit committed in between.
 *
 * THE LOCATION CONTRACT (L-34, L-35, ADR-0039). A listing's location is an **area, never a pin**
 * (L-34): `Location` snaps the seller's pin to its grid in its only input constructor, so this object
 * cannot hold the precise point — nothing here re-snaps or checks it. It is **optional and whole**
 * (L-35): none, or both coordinates; `draft()` and `revise()` take it as a required `?Location` and a
 * revise **replaces** it like every other field, so `null` clears it (blank = clear). No lifecycle
 * rule reads it — `publish()`, `renew()`, `withdraw()`, `enquire()`, `remindToRenew()` neither require
 * nor change it, and `ListingPublished` does not carry it.
 *
 * THE PHOTOS CONTRACT (L-39…L-42, ADR-0047). An ordered list of at most `Photos::MAX`, the first being
 * the cover (L-39, kept by `Photos`). The seller adds, removes and re-covers in **every** status, taken
 * down included, and nothing else moves: no status, date, mark or value, no publish gate (L-13) and no
 * event (L-40). A moderator may only remove one (L-41): `removePhotoAsModerator()` takes no `SellerId`,
 * like `takeDown()`, but works on a draft too, because a draft's files are public to anyone with the URL.
 * The limit is true only on a listing from `ListingRepository::getLocked()`, and the result is persisted
 * by `savePhotos()`, **never `save()`** (L-42: a row never names discarded files). No other method may
 * assign `$photos`, and the list is replaced, never mutated: that is why an ordinary save of an older
 * copy never writes the column.
 *
 * Events: `publish()` records `ListingPublished` (not on a no-op); nothing else records. The handler
 * releases them inside `Categories::holdSteady()` and dispatches after it returns — after commit,
 * not merely after `save()` (ADR-0008 amendment, plan D5).
 *
 * Properties are plain `private`, not `readonly` (ADR-0007): Doctrine hydrates them.
 *
 * Except one: `$attributeValues` — the listing's "Details", its parts (ADR-0020 decision 1) — is
 * **not** Doctrine-mapped. The Domain may not hold a Doctrine collection, and the values belong in a
 * typed table for Phase 2's facets, so the repository writes them and a `postLoad` listener sets
 * them (decision 2). A load path that skipped the listener leaves the property uninitialised and
 * the first read throws — loud, never a silent empty set.
 *
 * The location is two nullable floats, not a `?Location` property (ADR-0039, plan D5): Doctrine
 * cannot hydrate a null embeddable (it builds an object of nulls). Both null or both set — kept by
 * the only writer, `assignLocation()` — and read only through `location()`. They are declared with a
 * `null` default, outside the constructor, so a hydrated object always has them initialised.
 */
final class Listing
{
    use RecordsEvents;

    /** How long a publish or a renew keeps a listing live (L-29). */
    public const int LIFETIME_DAYS = 30;

    /**
     * How long before `expiresAt` the seller is reminded to renew (L-32; PRD §6: "3 days before").
     * Must stay below `LIFETIME_DAYS`, or a fresh publish would be due at once.
     */
    public const int RENEWAL_REMINDER_DAYS = 3;

    private ?float $locationLatitude = null;

    private ?float $locationLongitude = null;

    private ?\DateTimeImmutable $takenDownAt = null;

    private function __construct(
        private ListingId $id,
        private SellerId $sellerId,
        private CategoryId $categoryId,
        private ListingTitle $title,
        private ListingDescription $description,
        private Price $price,
        private ListingStatus $status,
        private AttributeValues $attributeValues,
        private ?\DateTimeImmutable $publishedAt,
        private ?\DateTimeImmutable $expiresAt,
        private ?\DateTimeImmutable $renewalRemindedFor,
        private Photos $photos,
    ) {
    }

    /**
     * L-1: the seller is fixed here and never changes. L-7 (amended): a new listing is a draft whose
     * details are read by L-9 at birth, exactly as on every later write — `$schema` is the effective
     * schema of `$categoryId`, a fact true only under the shared lock. An empty input is a draft
     * with no details. No L-10 (there is no earlier category to drop from), no L-17 (nothing is
     * stored yet) and no L-13 (a draft never checks `required` — L-11).
     *
     * Order: L-2 → L-9 → assign (the location last, L-35).
     *
     * @throws UnknownCategory
     * @throws CategoryIsNotALeaf
     * @throws InvalidAttributeValue
     */
    public static function draft(
        ListingId $id,
        SellerId $sellerId,
        CategoryId $categoryId,
        CategoryStatus $categoryStatus,
        ListingTitle $title,
        ListingDescription $description,
        Price $price,
        AttributeSchema $schema,
        AttributeInput $input,
        ?Location $location,
    ): self {
        self::assertFileableUnder($categoryId, $categoryStatus);

        $listing = new self($id, $sellerId, $categoryId, $title, $description, $price, ListingStatus::Draft, $schema->read($input), null, null, null, Photos::none());
        $listing->assignLocation($location);

        return $listing;
    }

    /**
     * Replaces everything the edit form submits at once, details included. Every check happens
     * before any assignment, so a refused revise mutates nothing.
     *
     * Order: L-6 (the seller) → L-15, only when the category changes → L-2, only when the category
     * changes → L-10, only when the category changes → L-9 → L-17, only when the category is kept →
     * L-13, only while published → assign, the location included (L-35: `null` clears it). Keeping the current category skips L-2 — the
     * `Category::moveUnder()`-to-current-parent shape — so a listing found on a non-leaf (legacy
     * data) can still be edited without being re-filed.
     *
     * THE L-9 CONTRACT (ADR-0020 decisions 3, 4, 6). `$schema` is the effective schema of the
     * **target** category (the new one on a re-file), a fact about the catalog this object cannot
     * see. The aggregate decides: every value is read against its attribute's rule, current at this
     * write. The shared lock (`Categories::holdSteady()`) makes the schema true until commit, and
     * Catalog's C-25/C-26 refuse the hard deletes that would strand a stored value later.
     *
     * L-10: on a re-file the form was rendered for the *old* category, so inputs for attributes not
     * in force on the new one are **dropped**; with the category unchanged such an input is
     * **refused** — nothing a seller sees should vanish without a re-file to explain it.
     *
     * L-17 (ADR-0022): a stored value whose attribute is not in force on `$schema` — archived, or
     * taken out of the lineage by a category move — is **dormant**. A revise that keeps the category
     * carries every dormant value over unchanged (the form never shows one, so dropping it would lose
     * data the seller never saw, and a restore or a move back wakes it); a re-file drops it (L-10:
     * the seller chose a new schema). L-9, L-13 and L-14 never read a dormant value. Dormant is a
     * fact about the pair (value, today's schema), not a state of the value — nothing is stored. An
     * **archived option** is not dormant: its attribute is in force, so the value is *stale* — a
     * narrowed rule, like narrowed bounds — and L-9 refuses it on the next write.
     *
     * L-15: a published listing cannot be re-filed — its form was rendered for the old category, so
     * the new one's required details could not have been filled. Withdraw, re-file, publish again.
     *
     * L-13 bites only while published (L-11): a draft or a withdrawn listing saves with required
     * details empty. Narrowed bounds are never retroactive — a stored value outside them stays until
     * this listing's next write, which reads it against the current rule and refuses it.
     *
     * @throws NotTheSeller
     * @throws PublishedListingCannotBeRefiled
     * @throws UnknownCategory
     * @throws CategoryIsNotALeaf
     * @throws InvalidAttributeValue
     * @throws ListingIncomplete
     */
    public function revise(
        SellerId $by,
        CategoryId $categoryId,
        CategoryStatus $categoryStatus,
        AttributeSchema $schema,
        ListingTitle $title,
        ListingDescription $description,
        Price $price,
        AttributeInput $input,
        ?Location $location,
    ): void {
        if (!$this->isSoldBy($by)) {
            throw NotTheSeller::of($this->id);
        }

        $refiles = !$categoryId->equals($this->categoryId);

        if ($refiles) {
            if (ListingStatus::Published === $this->status) {
                throw PublishedListingCannotBeRefiled::for($this->id);
            }

            self::assertFileableUnder($categoryId, $categoryStatus);
            $input = $input->onlyFor($schema);
        }

        $attributeValues = $schema->read($input);

        if (!$refiles) {
            // L-17: disjoint by construction — `read()` yields only in-force ids, `notIn()` only others.
            $attributeValues = AttributeValues::of(
                ...$attributeValues->toList(),
                ...$this->attributeValues->notIn($schema)->toList(),
            );
        }

        if (ListingStatus::Published === $this->status) {
            self::assertComplete($schema, $attributeValues);
        }

        $this->categoryId = $categoryId;
        $this->title = $title;
        $this->description = $description;
        $this->price = $price;
        $this->attributeValues = $attributeValues;
        $this->assignLocation($location);
    }

    /**
     * Makes the listing public. From `Draft` or `Withdrawn`; on a published listing a no-op that
     * records nothing (ADR-0008 decision 7: idempotency lives here, so a double-submit needs no
     * handler branch). Every check happens before any assignment or event.
     *
     * Order: L-6 → no-op → L-2 → L-9 on the stored values in force → L-13 → assign + record.
     *
     * L-14: what the listing claims about its category is re-checked **unconditionally**, even if
     * nothing changed since the last save — `$categoryStatus` and `$schema` describe the listing's
     * own category, read inside `holdSteady()`. The stored values are re-read through the one parser
     * (`AttributeValue::toRaw()` → `AttributeSchema::read()`), so a refusal is the same
     * `InvalidAttributeValue` as on edit. Only values **in force** are re-read (L-14 narrowed by
     * ADR-0022): a dormant value (L-17) is skipped, a stale one — an archived option — is refused. It
     * does not trust that a `revise()` just ran (ADR-0012
     * d.2: the Domain owns the part that can be wrong — the next caller may be an import).
     *
     * L-37: a taken-down listing is refused right after L-6 — only a moderator's reinstate lets the
     * seller publish it again.
     *
     * @throws NotTheSeller
     * @throws ListingTakenDown
     * @throws UnknownCategory
     * @throws CategoryIsNotALeaf
     * @throws InvalidAttributeValue
     * @throws ListingIncomplete
     */
    public function publish(SellerId $by, CategoryStatus $categoryStatus, AttributeSchema $schema, \DateTimeImmutable $now): void
    {
        if (!$this->isSoldBy($by)) {
            throw NotTheSeller::of($this->id);
        }

        if (ListingStatus::TakenDown === $this->status) {
            throw ListingTakenDown::cannotPublish();
        }

        if (ListingStatus::Published === $this->status) {
            return;
        }

        $this->assertPublishable($categoryStatus, $schema);

        $this->status = ListingStatus::Published;
        $this->publishedAt = $now;
        $this->expiresAt = self::expiryFrom($now);
        $this->recordThat(new ListingPublished($this->id, $this->sellerId, $this->categoryId, $now));
    }

    /**
     * Takes a published listing down; its data, `publishedAt` included, is kept. On a withdrawn
     * listing a no-op; on a draft refused — it was never public (L-12). No event: nothing consumes
     * one (plan Q3). On a taken-down listing a no-op too (L-37): a seller's withdraw must not launder
     * a moderator's take-down into a status the seller can publish out of.
     *
     * @throws NotTheSeller
     * @throws ListingNotPublished
     */
    public function withdraw(SellerId $by): void
    {
        if (!$this->isSoldBy($by)) {
            throw NotTheSeller::of($this->id);
        }

        if (ListingStatus::Draft === $this->status) {
            throw ListingNotPublished::cannotWithdraw($this->id);
        }

        if (ListingStatus::TakenDown === $this->status) {
            return;
        }

        $this->status = ListingStatus::Withdrawn;
    }

    /**
     * A moderator takes the listing down (L-36): from `Published` (live or expired) or `Withdrawn`;
     * a draft is refused — it was never public. Already taken down → `false` and nothing changes
     * (`takenDownAt` keeps the first instant; a double-submit). No seller check (D1), no event (D5).
     * Persist with `ListingRepository::saveModeration()`, never `save()`.
     *
     * @param \DateTimeImmutable $now the `Clock` port's now (whole seconds, ADR-0007)
     *
     * @throws ListingNotPublished L-36
     */
    public function takeDown(\DateTimeImmutable $now): bool
    {
        if (ListingStatus::Draft === $this->status) {
            throw ListingNotPublished::cannotTakeDown($this->id);
        }

        if (ListingStatus::TakenDown === $this->status) {
            return false;
        }

        $this->status = ListingStatus::TakenDown;
        $this->takenDownAt = $now;

        return true;
    }

    /**
     * A moderator undoes a take-down (L-38): `TakenDown → Withdrawn` — **never `Published`** (a
     * moderator never makes anything public, ADR-0042 D3; the seller decides whether to publish
     * again). `takenDownAt` is kept. Anything else → `false`, nothing changes.
     */
    public function reinstate(): bool
    {
        if (ListingStatus::TakenDown !== $this->status) {
            return false;
        }

        $this->status = ListingStatus::Withdrawn;

        return true;
    }

    /**
     * Adds a photo in the last place; the first one added is the cover (L-39, L-40).
     *
     * @throws NotTheSeller
     * @throws TooManyPhotos
     */
    public function addPhoto(SellerId $by, Photo $photo): void
    {
        if (!$this->isSoldBy($by)) {
            throw NotTheSeller::of($this->id);
        }

        $this->photos = $this->photos->with($photo);
    }

    /**
     * Removes a photo; the next one becomes the cover if it was the first (L-40).
     *
     * @return Photo|null the removed photo, whose files the caller discards after the commit; null when
     *                    there is none with that key (a double-submit), and nothing changes
     *
     * @throws NotTheSeller
     */
    public function removePhoto(SellerId $by, string $key): ?Photo
    {
        if (!$this->isSoldBy($by)) {
            throw NotTheSeller::of($this->id);
        }

        return $this->withoutPhoto($key);
    }

    /**
     * Moves a photo to the first place; the others keep their order (L-39, L-40).
     *
     * @throws NotTheSeller
     * @throws PhotoNotFound
     */
    public function makeCover(SellerId $by, string $key): void
    {
        if (!$this->isSoldBy($by)) {
            throw NotTheSeller::of($this->id);
        }

        $this->photos = $this->photos->withCover($key);
    }

    /**
     * A moderator removes a photo (L-41), in every status. No seller check (ADR-0042 D1). It makes nothing
     * public: the next cover was already on the page.
     *
     * @return Photo|null as `removePhoto()`
     */
    public function removePhotoAsModerator(string $key): ?Photo
    {
        return $this->withoutPhoto($key);
    }

    /**
     * Keeps a published listing — live or expired — live for another `LIFETIME_DAYS` from `$now`
     * (L-31). It makes an expired listing public again, so it runs publish's gate on the listing's
     * own category, read inside `holdSteady()`. Every check happens before the assignment. Never a
     * no-op (time moves), never moves `publishedAt`, records no event (plan D8).
     *
     * Order: L-6 → status → L-2 → L-9 on the stored values in force → L-13 → assign.
     *
     * @throws NotTheSeller
     * @throws ListingNotPublished
     * @throws UnknownCategory
     * @throws CategoryIsNotALeaf
     * @throws InvalidAttributeValue
     * @throws ListingIncomplete
     */
    public function renew(SellerId $by, CategoryStatus $categoryStatus, AttributeSchema $schema, \DateTimeImmutable $now): void
    {
        if (!$this->isSoldBy($by)) {
            throw NotTheSeller::of($this->id);
        }

        if (ListingStatus::Published !== $this->status) {
            throw ListingNotPublished::cannotRenew($this->id);
        }

        $this->assertPublishable($categoryStatus, $schema);

        $this->expiresAt = self::expiryFrom($now);
    }

    /**
     * A member asks this listing's seller about it (ADR-0030). The listing decides the rules about
     * itself and hands back a separate aggregate holding its **id** (the `Attribute::newOption()`
     * shape): an enquiry has its own lifecycle and an unbounded count. No state change, no event.
     *
     * Order: L-21 → L-22, so a seller's own non-public listing looks like any other non-public one.
     * L-21 (amended, ADR-0031): only a **live** listing — an expired one is refused like a withdrawn one.
     *
     * @param \DateTimeImmutable $now the `Clock` port's now (whole seconds, ADR-0007)
     *
     * @throws ListingNotPublished          L-21
     * @throws CannotEnquireAboutOwnListing L-22
     */
    public function enquire(EnquiryId $id, BuyerId $buyer, \DateTimeImmutable $now): Enquiry
    {
        if (!$this->isLiveAt($now)) {
            throw ListingNotPublished::cannotEnquire($this->id);
        }

        // By value, on purpose: a buyer and a seller are two roles of one person, so two types, and
        // `UuidIdShape::equals()` across types is a TypeError by design (ADR-0009 amendment).
        if ($buyer->toString() === $this->sellerId->toString()) {
            throw CannotEnquireAboutOwnListing::create();
        }

        return Enquiry::open($id, $this->id, $this->sellerId, $buyer, $now);
    }

    /**
     * The system reminds the seller that this listing stops being public soon. Not due → false and
     * nothing changes (L-28's "a repeat is a no-op" shape: not due is the job's normal case, not an
     * error). Due → the mark is set to the warned-about `expiresAt` and true is returned. No event:
     * the mail is the use case (plan D10).
     *
     * L-32 (due): live at `$now` (L-30), `expiresAt ≤ renewalReminderDueBy($now)`, and not yet
     * reminded for this `expiresAt`. L-33 (once per period): the mark is the `expiresAt` it warned
     * about, compared by value.
     *
     * Persist the result with `ListingRepository::saveRenewalReminder()`, **never `save()`** (D5).
     *
     * @param \DateTimeImmutable $now the `Clock` port's now (whole seconds, ADR-0007)
     */
    public function remindToRenew(\DateTimeImmutable $now): bool
    {
        $expiresAt = $this->expiresAt;

        if (null === $expiresAt || !$this->isLiveAt($now) || $expiresAt > self::renewalReminderDueBy($now)) {
            return false;
        }

        // By value: the mark and `expiresAt` are separately hydrated instances of one instant.
        if (null !== $this->renewalRemindedFor && $this->renewalRemindedFor->getTimestamp() === $expiresAt->getTimestamp()) {
            return false;
        }

        $this->renewalRemindedFor = $expiresAt;

        return true;
    }

    /** The latest `expiresAt` that is due for a reminder at `$now` (L-32): `$now + RENEWAL_REMINDER_DAYS`. */
    public static function renewalReminderDueBy(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->add(new \DateInterval(\sprintf('P%dD', self::RENEWAL_REMINDER_DAYS)));
    }

    public function isSoldBy(SellerId $sellerId): bool
    {
        return $this->sellerId->equals($sellerId);
    }

    public function id(): ListingId
    {
        return $this->id;
    }

    public function sellerId(): SellerId
    {
        return $this->sellerId;
    }

    public function categoryId(): CategoryId
    {
        return $this->categoryId;
    }

    public function title(): ListingTitle
    {
        return $this->title;
    }

    public function description(): ListingDescription
    {
        return $this->description;
    }

    public function price(): Price
    {
        return $this->price;
    }

    public function status(): ListingStatus
    {
        return $this->status;
    }

    public function attributeValues(): AttributeValues
    {
        return $this->attributeValues;
    }

    /** The area the listing is offered from (L-34); null when the seller gave none (L-35). */
    public function location(): ?Location
    {
        if (null === $this->locationLatitude || null === $this->locationLongitude) {
            return null;
        }

        return Location::fromStored($this->locationLatitude, $this->locationLongitude);
    }

    public function photos(): Photos
    {
        return $this->photos;
    }

    /** The moment the listing last became public; null exactly when it never was (L-16). */
    public function publishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }

    /** The last second the listing is live; null exactly when it was never published (L-29). */
    public function expiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    /** When a moderator last took the listing down; null exactly when never (L-36), kept by reinstate (L-38). */
    public function takenDownAt(): ?\DateTimeImmutable
    {
        return $this->takenDownAt;
    }

    /** The `expiresAt` the seller was last reminded about; null when never reminded (L-33). */
    public function renewalRemindedFor(): ?\DateTimeImmutable
    {
        return $this->renewalRemindedFor;
    }

    /**
     * L-30: published and not past its expiry. Live **at** the expiry second, expired one second
     * later (the I-18 convention). Never published means never live.
     */
    public function isLiveAt(\DateTimeImmutable $now): bool
    {
        return ListingStatus::Published === $this->status
            && null !== $this->expiresAt
            && $now <= $this->expiresAt;
    }

    /**
     * What makes a listing fit to be public, on its own category: L-2, L-9 on the stored values in
     * force (L-14), L-13.
     *
     * @throws UnknownCategory
     * @throws CategoryIsNotALeaf
     * @throws InvalidAttributeValue
     * @throws ListingIncomplete
     */
    private function assertPublishable(CategoryStatus $categoryStatus, AttributeSchema $schema): void
    {
        self::assertFileableUnder($this->categoryId, $categoryStatus);
        $schema->read(self::asInput($this->attributeValues->onlyFor($schema)));
        self::assertComplete($schema, $this->attributeValues);
    }

    private function withoutPhoto(string $key): ?Photo
    {
        $photo = $this->photos->find($key);

        if (null !== $photo) {
            $this->photos = $this->photos->without($key);
        }

        return $photo;
    }

    /** L-35: the pair is written together, so it is both null or both set. */
    private function assignLocation(?Location $location): void
    {
        $this->locationLatitude = $location?->latitude();
        $this->locationLongitude = $location?->longitude();
    }

    /** L-29: `$now` is whole-second UTC (the `Clock`), so this is exactly 2 592 000 s. */
    private static function expiryFrom(\DateTimeImmutable $now): \DateTimeImmutable
    {
        return $now->add(new \DateInterval(\sprintf('P%dD', self::LIFETIME_DAYS)));
    }

    /**
     * L-13.
     *
     * @throws ListingIncomplete
     */
    private static function assertComplete(AttributeSchema $schema, AttributeValues $values): void
    {
        $missing = $schema->missingFrom($values);

        if ([] !== $missing) {
            throw ListingIncomplete::missing($missing);
        }
    }

    /** The stored values as the seller's text again — the round trip `AttributeValue::toRaw()` promises. */
    private static function asInput(AttributeValues $values): AttributeInput
    {
        $raw = [];

        foreach ($values->toList() as $value) {
            $raw[$value->attributeId()->toString()] = $value->toRaw();
        }

        return AttributeInput::fromArray($raw);
    }

    /**
     * L-2.
     *
     * @throws UnknownCategory
     * @throws CategoryIsNotALeaf
     */
    private static function assertFileableUnder(CategoryId $categoryId, CategoryStatus $status): void
    {
        match ($status) {
            CategoryStatus::Missing => throw UnknownCategory::for($categoryId),
            CategoryStatus::Branch => throw CategoryIsNotALeaf::for($categoryId),
            CategoryStatus::Leaf => null,
        };
    }
}
