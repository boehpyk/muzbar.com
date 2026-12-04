<?php

declare(strict_types=1);

namespace App\Application\Notification\Exception;

use App\Domain\Notification\ValueObject\ListingId;

/**
 * Some alerts of one match run failed (ADR-0034 d.8). Thrown **after** every alert was tried, so
 * Messenger retries the message (claimed members are skipped by N-11) and, once retries are
 * exhausted, logs it at `critical` → Sentry. **Ids only** — never an address or criteria.
 *
 * "Ids only" covers this message, **not `previous`**: the first failure travels unchanged and Sentry
 * receives the whole chain, so a future adapter whose exception names an address is caught only by
 * `SentryEventScrubber`. Adapters' exceptions must stay id-only too.
 */
final class AlertsNotNotified extends \RuntimeException
{
    /**
     * @param non-empty-list<string> $alertIds
     */
    public static function of(ListingId $listing, array $alertIds, \Throwable $first): self
    {
        return new self(\sprintf(
            'Could not match listing %s against alerts %s; the first failure is the previous exception.',
            $listing->toString(),
            implode(', ', $alertIds),
        ), 0, $first);
    }
}
