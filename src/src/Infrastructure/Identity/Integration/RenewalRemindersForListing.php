<?php

declare(strict_types=1);

namespace App\Infrastructure\Identity\Integration;

use App\Domain\Identity\Port\UserRepository;
use App\Domain\Identity\ValueObject\UserId;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\RenewalReminders;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Listing's `RenewalReminders`, implemented with the address's owner (ADR-0032; `RelayForListing`'s
 * shape, ADR-0030 plan D4). **The seller's address exists here, for one call, and nowhere else** —
 * never in Listing, a log line or an event.
 *
 * `To:` the seller and **no `Reply-To`, `Cc` or `Bcc`** — a reply reaches `MAILER_FROM`, nobody
 * else. Headers come only from stored, validated values: the address from Identity's `Email`, the
 * subject from `ListingTitle` (L-3 refuses every control character). The only link is "Your
 * listings" (plan D3): no token, no query string — renew stays the signed-in POST there.
 *
 * No `->from()` (`mailer.yaml`) and no error handling: a missing account (only a
 * listing saved while its seller was being erased, ADR-0044) throws with **ids only**, and a transport
 * failure propagates; either rolls the claim back and aborts the run (plan D6, D8).
 */
final readonly class RenewalRemindersForListing implements RenewalReminders
{
    public function __construct(
        private UserRepository $users,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function send(Listing $listing): void
    {
        $expiresAt = $listing->expiresAt()
            ?? throw new \LogicException(\sprintf('Cannot remind about listing %s: it has no expiry.', $listing->id()->toString()));
        $sellerId = $listing->sellerId()->toString();
        // A `SellerId` is Listing's name for an Identity user id: same value, by string.
        $seller = $this->users->findById(UserId::fromString($sellerId))?->email()
            ?? throw new \RuntimeException(\sprintf('Cannot remind about listing %s: no account %s.', $listing->id()->toString(), $sellerId));

        $this->mailer->send($this->compose($seller->toString(), $listing->title()->toString(), $expiresAt));
    }

    /**
     * The renewal mail, addressed to `$to`. `send()` and the operator's mail check
     * (`muzbar:ops:mail-check`, phase2-gate plan D5) are its only callers — never build this mail
     * anywhere else, or the check proves a copy.
     */
    public function compose(string $to, string $title, \DateTimeImmutable $expiresAt): TemplatedEmail
    {
        $expiresOn = $expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('j F Y');

        return (new TemplatedEmail())
            ->to($to)
            ->subject(\sprintf('Your listing “%s” expires on %s', $title, $expiresOn))
            ->textTemplate('email/renewal_reminder.txt.twig')
            ->htmlTemplate('email/renewal_reminder.html.twig')
            ->context([
                'title' => $title,
                'expiresOn' => $expiresOn,
                'listingsUrl' => $this->urls->generate('app_sell_drafts', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ]);
    }
}
