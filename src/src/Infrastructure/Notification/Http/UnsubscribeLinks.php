<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Http;

use App\Domain\Notification\ValueObject\SearchAlertId;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The alert mail's unsubscribe link (ADR-0034 d.10): `/unsubscribe/alert/{id}/{token}`, where `token`
 * is an HMAC-SHA256 of the alert id under `kernel.secret`, domain-separated, base64url, 43 characters.
 *
 * **Derived, never stored** — the inverse of the reset link (ADR-0009 d.1, ADR-0011): this one must
 * work repeatedly (providers may POST twice), be printed in every mail, and die only with its alert.
 * **A signature, not a challenge**, so it lives here, like CSRF, not behind a Domain port. N-7's
 * second door is "the holder of this link"; the handler trusts this check.
 *
 * **Frozen:** the prefix, the encoding and the URL shape — changing any of them, or rotating
 * `APP_SECRET`, 404s every link already mailed (members can still cancel on `/alerts`).
 */
final readonly class UnsubscribeLinks
{
    private const string PURPOSE = 'notification.search_alert.unsubscribe:';

    public function __construct(
        #[Autowire('%kernel.secret%')]
        private string $secret,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function tokenFor(string $alertId): string
    {
        return rtrim(strtr(base64_encode(hash_hmac('sha256', self::PURPOSE.$alertId, $this->secret, true)), '+/', '-_'), '=');
    }

    /** Absolute — the worker has no request, so the host is `DEFAULT_URI`'s. */
    public function urlFor(SearchAlertId $alert): string
    {
        return $this->urls->generate('app_alert_unsubscribe', [
            'id' => $alert->toString(),
            'token' => $this->tokenFor($alert->toString()),
        ], UrlGeneratorInterface::ABSOLUTE_URL);
    }

    /** Constant-time: never `===` on a secret-derived value. */
    public function isValid(string $alertId, string $token): bool
    {
        return hash_equals($this->tokenFor($alertId), $token);
    }
}
