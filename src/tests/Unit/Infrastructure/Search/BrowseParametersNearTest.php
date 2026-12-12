<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Search;

use App\Domain\Search\ValueObject\FacetedQuery;
use App\Domain\Search\ValueObject\FacetSchema;
use App\Domain\Search\ValueObject\FilterRequest;
use App\Infrastructure\Search\Http\BrowseParameters;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * search-near: `BrowseParameters` reads `near`'s shape only, says when it dropped one, and rebuilds
 * the **snapped** centre for every link.
 */
final class BrowseParametersNearTest extends TestCase
{
    public function testAStringMapIsReadAsIs(): void
    {
        $params = BrowseParameters::fromArray(['near' => ['lat' => '59.334567', 'lng' => '18.071234', 'km' => '25', 'x' => 'y']]);

        self::assertSame(['lat' => '59.334567', 'lng' => '18.071234', 'km' => '25'], $params->near);
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function shapes(): iterable
    {
        yield 'absent' => [null, true];
        yield 'a string map' => [['lat' => '1', 'lng' => '2', 'km' => '25'], true];
        yield 'a partial string map' => [['lat' => '1'], true];
        yield 'a string' => ['x', false];
        yield 'an array value' => [['lat' => ['1'], 'lng' => '2', 'km' => '25'], false];
        yield 'an unknown key' => [['lat' => '1', 'lng' => '2', 'km' => '25', 'zoom' => '3'], false];
    }

    #[DataProvider('shapes')]
    public function testWellShapedJudgesNear(mixed $near, bool $wellShaped): void
    {
        $params = BrowseParameters::fromArray(null === $near ? [] : ['near' => $near]);

        self::assertSame($wellShaped, $params->wellShaped);
        if (!$wellShaped && !\is_array($near)) {
            self::assertSame(['lat' => null, 'lng' => null, 'km' => null], $params->near);
        }
    }

    public function testTheSurvivingQueryCarriesTheSnappedCentreNeverTheTypedOne(): void
    {
        $query = FacetedQuery::resolve(null, FilterRequest::parse([], [], ['currency' => null, 'min' => null, 'max' => null], null, ['lat' => '59.334567', 'lng' => '-0.01', 'km' => '025']), FacetSchema::none(), 1);

        self::assertSame(['lat' => '59.35', 'lng' => '0.00', 'km' => 25], BrowseParameters::survivingOf($query)['near']);
    }

    public function testNoSurvivingNearIsEmpty(): void
    {
        $query = FacetedQuery::resolve(null, FilterRequest::parse([], [], ['currency' => null, 'min' => null, 'max' => null], null, ['lat' => '91', 'lng' => '0', 'km' => '25']), FacetSchema::none(), 1);

        self::assertSame([], BrowseParameters::survivingOf($query)['near']);
    }
}
