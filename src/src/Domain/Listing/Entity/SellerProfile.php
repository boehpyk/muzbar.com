<?php

declare(strict_types=1);

namespace App\Domain\Listing\Entity;

use App\Domain\Listing\Exception\ContactChannelEmpty;
use App\Domain\Listing\ValueObject\PhoneNumber;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Listing\ValueObject\TelegramHandle;

/**
 * How a buyer reaches a seller: a phone number and a Telegram username, each shown or not (ADR-0029).
 * One person, two models: Identity's `User` is who may sign in; this is the same person as a seller,
 * in Listing's words, holding only what selling needs. Neither imports the other — they share an id.
 *
 * L-18 — a channel can be shown only if it holds a handle (`shown ⇒ handle ≠ null`). Decided in
 * `changeContacts()`, phone first, **before anything is assigned**, so a refusal leaves the profile
 * exactly as it was. A handle may be held without being shown (stored, paused).
 *
 * L-19 — a handle appears on the seller's published listing pages only while its channel is shown.
 * It is derived on every public read and **never copied onto a listing**, so un-ticking a channel
 * hides it everywhere on the next view.
 *
 * L-20 — one profile per seller, changed only by that seller: the profile's id **is** the `SellerId`
 * (the primary key), and the caller takes it from the session. No profile exists until the first save.
 *
 * Twin: Directory's `ServiceProvider` copies L-18/L-19 for a business's channels (its D-8) —
 * copied, not shared (ADR-0036 D6). A fix here is not a fix there.
 *
 * Properties are plain `private`, not `readonly` (ADR-0007): Doctrine hydrates them.
 *
 * No events: nothing listens, and the payload would be personal data (ADR-0029 decision 7).
 */
final class SellerProfile
{
    private ?PhoneNumber $phone = null;
    private bool $phoneShown = false;
    private ?TelegramHandle $telegram = null;
    private bool $telegramShown = false;

    private function __construct(
        private SellerId $sellerId,
    ) {
    }

    /** A profile with no handles and nothing shown. */
    public static function start(SellerId $seller): self
    {
        return new self($seller);
    }

    /**
     * Replaces all four values — a call says the whole state, so a changed handle keeps the `shown`
     * given here, not the old one.
     *
     * @throws ContactChannelEmpty (L-18; phone checked first)
     */
    public function changeContacts(?PhoneNumber $phone, bool $showPhone, ?TelegramHandle $telegram, bool $showTelegram): void
    {
        if ($showPhone && null === $phone) {
            throw ContactChannelEmpty::phone();
        }

        if ($showTelegram && null === $telegram) {
            throw ContactChannelEmpty::telegram();
        }

        $this->phone = $phone;
        $this->phoneShown = $showPhone;
        $this->telegram = $telegram;
        $this->telegramShown = $showTelegram;
    }

    public function sellerId(): SellerId
    {
        return $this->sellerId;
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
}
