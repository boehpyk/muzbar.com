<?php

declare(strict_types=1);

namespace App\Infrastructure\Identity\Integration;

use App\Domain\Identity\Port\UserRepository;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\UserId;
use App\Domain\Listing\Entity\Enquiry;
use App\Domain\Listing\Port\Relay;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\MessageText;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Listing's `Relay`, implemented with the data's owner (ADR-0019 d.4, ADR-0030 plan D4): the one
 * thing it reads — an account's email address — is Identity's. The reverse direction of
 * `CategoriesForListing`. **The addresses exist here, for one method call, and nowhere else**: they
 * never return to Listing, never reach a log line, and never enter an event.
 *
 * L-25 lives in the headers, so it lives in this class:
 * - the enquiry mail is `To:` the seller and has **no `Reply-To`, `Cc` or `Bcc`**, and nothing in it
 *   names the buyer — no address, no id. A seller hitting "reply" reaches `MAILER_FROM` and nobody,
 *   which the mail's first line says;
 * - the answer mail is `To:` the buyer with **`Reply-To:` the seller** — the reveal the seller chose by
 *   pressing "Send answer" under a sentence saying so. The buyer's address goes to nobody, ever.
 * Never "simplify" either: a `Reply-To` on the enquiry mail is the whole privacy contract broken.
 *
 * Headers come only from stored, validated values (plan D11): `To`/`Reply-To` from Identity's `Email`,
 * the subject from `ListingTitle` (L-3 refuses every control character). The text goes only into the
 * Twig context — the body.
 *
 * No `->from()` (`mailer.yaml`, the `TwigPasswordResetMailer` reasoning) and no error handling: a
 * missing account (unreachable today — sign-in needs a verified account, nothing deletes one) throws
 * with **ids only**, and a transport failure propagates; both become a 500 → `error` → Sentry.
 */
final readonly class RelayForListing implements Relay
{
    public function __construct(
        private UserRepository $users,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function forwardEnquiry(Enquiry $enquiry, ListingTitle $title, MessageText $text): void
    {
        $seller = $this->addressOf($enquiry->sellerId()->toString(), $enquiry);

        $this->mailer->send((new TemplatedEmail())
            ->to($seller->toString())
            ->subject(\sprintf('A muzbar member asked about “%s”', $title->toString()))
            ->textTemplate('email/enquiry.txt.twig')
            ->htmlTemplate('email/enquiry.html.twig')
            ->context([
                'title' => $title->toString(),
                'text' => $text->toString(),
                'enquiryUrl' => $this->urls->generate('app_enquiry', ['id' => $enquiry->id()->toString()], UrlGeneratorInterface::ABSOLUTE_URL),
                'listingUrl' => $this->listingUrl($enquiry),
            ]));
    }

    public function forwardAnswer(Enquiry $enquiry, ListingTitle $title, MessageText $text): void
    {
        $buyer = $this->addressOf($enquiry->buyerId()->toString(), $enquiry);
        $seller = $this->addressOf($enquiry->sellerId()->toString(), $enquiry);

        $this->mailer->send((new TemplatedEmail())
            ->to($buyer->toString())
            // The reveal (L-25): the seller's address, as the reply address only — never in a part.
            ->replyTo($seller->toString())
            ->subject(\sprintf('The seller of “%s” answered', $title->toString()))
            ->textTemplate('email/enquiry_answer.txt.twig')
            ->htmlTemplate('email/enquiry_answer.html.twig')
            ->context([
                'title' => $title->toString(),
                'text' => $text->toString(),
                'listingUrl' => $this->listingUrl($enquiry),
            ]));
    }

    /** A `SellerId` or `BuyerId` is Listing's name for an Identity user id: same value, by string. */
    private function addressOf(string $userId, Enquiry $enquiry): Email
    {
        return $this->users->findById(UserId::fromString($userId))?->email()
            ?? throw new \RuntimeException(\sprintf('Cannot relay enquiry %s: no account %s.', $enquiry->id()->toString(), $userId));
    }

    private function listingUrl(Enquiry $enquiry): string
    {
        return $this->urls->generate('app_listing_show', ['id' => $enquiry->listingId()->toString()], UrlGeneratorInterface::ABSOLUTE_URL);
    }
}
