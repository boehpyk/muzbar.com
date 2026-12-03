<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Notification;

use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Search\ValueObject\FilterRequest;
use App\Domain\Search\ValueObject\SearchTerms;
use PHPUnit\Framework\TestCase;

/**
 * search-alert-subscribe AC-3: Notification's caps are copies of Search's, because Notification's
 * Domain may not import Search. A drift would make an honest alert born paused (or refused). This
 * test reads both sides, so changing either constant fails it (the `CurrencyMirrorTest` pattern).
 */
final class AlertCriteriaMirrorTest extends TestCase
{
    public function testTheAttributeCapIsSearchs(): void
    {
        self::assertSame(FilterRequest::MAX_ATTRIBUTES, AlertCriteria::MAX_ATTRIBUTES);
    }

    public function testTheValueCapIsSearchs(): void
    {
        self::assertSame(FilterRequest::MAX_VALUES, AlertCriteria::MAX_VALUES);
    }

    public function testTheTextLengthCapIsSearchs(): void
    {
        self::assertSame(SearchTerms::MAX_LENGTH, AlertCriteria::MAX_TEXT_LENGTH);
    }
}
