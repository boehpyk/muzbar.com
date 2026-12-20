<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

/**
 * Where an article is in its life (E-8). `Draft → Published` and `Unpublished → Published` by
 * `publish()`; `Published → Unpublished` by `unpublish()`; nothing returns to `Draft`. Only a
 * published article is public (E-12). The backing string is what the `varchar(16)` `status` column
 * stores.
 *
 * `Listing\ValueObject\ListingStatus` and `Directory\ValueObject\ProviderStatus` have the same shape
 * — **copied, not shared** (ADR-0041 decision 3). The third state is *Unpublished*, not *Withdrawn*:
 * an article is not withdrawn from a market.
 */
enum ArticleStatus: string
{
    case Draft = 'draft';
    case Published = 'published';
    case Unpublished = 'unpublished';
}
