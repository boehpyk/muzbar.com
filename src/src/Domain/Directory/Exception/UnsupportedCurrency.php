<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * The currency half of `InvalidPrice`, a type of its own so the room form can put it on the currency
 * field without comparing message text. Still an `InvalidPrice` for every existing catch.
 */
final class UnsupportedCurrency extends InvalidPrice
{
}
