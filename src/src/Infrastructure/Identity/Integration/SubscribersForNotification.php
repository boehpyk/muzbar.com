<?php

declare(strict_types=1);

namespace App\Infrastructure\Identity\Integration;

use App\Domain\Identity\Port\UserRepository;
use App\Domain\Identity\ValueObject\UserId;
use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Port\Subscribers;
use App\Domain\Notification\ValueObject\MatchedListing;
use App\Domain\Notification\ValueObject\SearchAlertId;
// Notification owns the link's signature; never copy the HMAC here (ADR-0034 d.10).
use App\Infrastructure\Notification\Http\UnsubscribeLinks;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Notification's `Subscribers`, implemented with the address's owner (ADR-0034 d.7; `RelayForListing`'s
 * shape, ADR-0030 plan D4). **The subscriber's address exists here, for one call, and nowhere else** —
 * never in Notification, a log line or an event.
 *
 * `To:` the subscriber and **no `Reply-To`, `Cc` or `Bcc`** — a reply reaches `MAILER_FROM`. Nothing
 * about the seller can reach the mail: `MatchedListing` has no seller field (S-9). Headers come only
 * from stored, validated values — the subject from `ListingTitle` (L-3 refuses every control
 * character), `List-Unsubscribe` from a generated URL.
 *
 * **One-click (RFC 8058):** `List-Unsubscribe: <url>` + `List-Unsubscribe-Post: List-Unsubscribe=One-Click`,
 * the same URL as the body's "Stop these emails" link. Every URL is absolute on `DEFAULT_URI` — this
 * runs in `messenger-worker`, outside any request.
 *
 * No `->from()` (`mailer.yaml`) and no error handling: a missing account (only an
 * alert saved while its owner was being erased, ADR-0044) throws with **ids only**, and a transport
 * failure propagates; either rolls the claim back (`AlertNotices::once()`) and fails that alert (ADR-0034 d.8).
 */
final readonly class SubscribersForNotification implements Subscribers
{
    public function __construct(
        private UserRepository $users,
        private MailerInterface $mailer,
        private UrlGeneratorInterface $urls,
        private UnsubscribeLinks $unsubscribeLinks,
    ) {
    }

    public function tell(SearchAlert $alert, MatchedListing $listing): void
    {
        // A `SubscriberId` is Notification's name for an Identity user id: same value, by string.
        $subscriberId = $alert->subscriberId()->toString();
        $address = $this->users->findById(UserId::fromString($subscriberId))?->email()
            ?? throw new \RuntimeException(\sprintf('Cannot tell alert %s about listing %s: no account %s.', $alert->id()->toString(), $listing->id->toString(), $subscriberId));

        $this->mailer->send($this->compose($address->toString(), $alert->id(), $alert->criteria()->toQuery(), $listing));
    }

    /**
     * The alert mail, addressed to `$to`, headers included. `tell()` and the operator's mail check
     * (`muzbar:ops:mail-check`, phase2-gate plan D5) are its only callers — never build this mail
     * anywhere else, or the check proves a copy.
     *
     * @param array<string, mixed> $searchQuery the alert's browse parameters (`AlertCriteria::toQuery()`)
     */
    public function compose(string $to, SearchAlertId $alert, array $searchQuery, MatchedListing $listing): TemplatedEmail
    {
        $unsubscribeUrl = $this->unsubscribeLinks->urlFor($alert);

        $email = (new TemplatedEmail())
            ->to($to)
            ->subject(\sprintf('New on muzbar: “%s”', $listing->title))
            ->textTemplate('email/search_alert_match.txt.twig')
            ->htmlTemplate('email/search_alert_match.html.twig')
            ->context([
                'title' => $listing->title,
                'price' => $listing->price,
                'currency' => $listing->currency,
                'listingUrl' => $this->urls->generate('app_listing_show', ['id' => $listing->id->toString()], UrlGeneratorInterface::ABSOLUTE_URL),
                'searchUrl' => $this->urls->generate('app_browse', $searchQuery, UrlGeneratorInterface::ABSOLUTE_URL),
                'alertsUrl' => $this->urls->generate('app_alerts', [], UrlGeneratorInterface::ABSOLUTE_URL),
                'unsubscribeUrl' => $unsubscribeUrl,
            ]);

        $email->getHeaders()
            ->addTextHeader('List-Unsubscribe', '<'.$unsubscribeUrl.'>')
            ->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');

        return $email;
    }
}
