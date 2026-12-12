<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Notification;

use App\Domain\Notification\Exception\InvalidAlertCriteria;
use App\Domain\Notification\ValueObject\AlertCriteria;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * search-alert-subscribe AC-1 (accepted, canonical), AC-2 (refused, never dropped) and AC-4
 * (`droppedFrom()`, the one definition of dormant). Pure: no kernel.
 */
final class AlertCriteriaTest extends TestCase
{
    private const string BASSES = '018f5b2a-0000-7000-8000-00000000ca01';
    private const string BRAND = '018f5b2a-0000-7000-8000-0000000000b1';
    private const string FENDER = '018f5b2a-0000-7000-8000-0000000000f1';
    private const string SQUIER = '018f5b2a-0000-7000-8000-0000000000f2';
    private const string STRINGS = '018f5b2a-0000-7000-8000-0000000000c1';
    private const string LEFTY = '018f5b2a-0000-7000-8000-0000000000d1';
    private const array NEAR = ['lat' => '59.35', 'lng' => '18.05', 'km' => '25'];

    /** Q0: Basses · Brand: Fender · Strings 5–6 · price EUR ≤ 800 · q "jazz". */
    private function q0(): AlertCriteria
    {
        return AlertCriteria::fromQuery(
            self::BASSES,
            [self::BRAND => [self::FENDER]],
            [self::STRINGS => ['min' => '5', 'max' => '6']],
            ['currency' => 'EUR', 'min' => null, 'max' => '800'],
            'jazz',
            [],
        );
    }

    /** @return array<string, mixed> */
    private function q0Query(): array
    {
        return [
            'category' => self::BASSES,
            'f' => [self::BRAND => [self::FENDER]],
            'r' => [self::STRINGS => ['min' => '5', 'max' => '6']],
            'price' => ['currency' => 'EUR', 'max' => '800'],
            'q' => 'jazz',
        ];
    }

    // ---------------------------------------------------------------- AC-1

    public function testQ0RoundTripsThroughToQueryWithTheSameParts(): void
    {
        self::assertSame($this->q0Query(), $this->q0()->toQuery());
    }

    public function testToQueryOmitsAbsentPartsAndBlankBounds(): void
    {
        $criteria = AlertCriteria::fromQuery(null, [], [self::STRINGS => ['min' => '', 'max' => '6']], ['currency' => null, 'min' => null, 'max' => null], null, []);

        self::assertSame(['r' => [self::STRINGS => ['max' => '6']]], $criteria->toQuery());
    }

    public function testKeyIs64LowerCaseHexCharacters(): void
    {
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $this->q0()->key());
    }

    /**
     * The key is persisted (`criteria_key`, under the unique index), so it must not drift between
     * releases: a changed canonical form or json flag would make every stored row miss `existsFor()`
     * and `ON CONFLICT`, and a re-subscribe would silently duplicate. The literal is SHA-256 of Q0's
     * canonical JSON computed outside this class. Changing it needs a `criteria_key` backfill migration.
     */
    public function testQ0sKeyIsPinnedAcrossReleases(): void
    {
        self::assertSame('ffc9783428081e21a7f77bb5a099d24e13aecbe77210ffbf235a166a766e5670', $this->q0()->key());
    }

    public function testInputsDifferingOnlyInOrderCaseAndRepeatsAreEqualWithTheSameKey(): void
    {
        $other = AlertCriteria::fromQuery(
            strtoupper(self::BASSES),
            [
                self::LEFTY => ['yes'],
                self::BRAND => [strtoupper(self::SQUIER), self::FENDER, self::FENDER, strtoupper(self::SQUIER)],
            ],
            [],
            [],
            null,
            [],
        );
        $same = AlertCriteria::fromQuery(
            self::BASSES,
            [
                self::BRAND => [self::SQUIER, self::FENDER],
                self::LEFTY => ['yes', 'yes'],
            ],
            [],
            [],
            null,
            [],
        );

        self::assertTrue($other->equals($same));
        self::assertSame($same->key(), $other->key());
        self::assertSame($same->toQuery(), $other->toQuery());
    }

    public function testValuesAreSortedAndDeduplicatedInTheCanonicalForm(): void
    {
        $criteria = AlertCriteria::fromQuery(null, [self::BRAND => [self::SQUIER, self::FENDER, self::SQUIER]], [], [], null, []);

        self::assertSame([self::BRAND => [self::FENDER, self::SQUIER]], $criteria->toQuery()['f'] ?? null);
    }

    /**
     * @return iterable<string, array{AlertCriteria}>
     */
    public static function oneThingChanged(): iterable
    {
        $with = static fn (?string $category = self::BASSES, array $f = [self::BRAND => [self::FENDER]], array $r = [self::STRINGS => ['min' => '5', 'max' => '6']], array $price = ['currency' => 'EUR', 'max' => '800'], ?string $q = 'jazz', array $near = []): AlertCriteria => AlertCriteria::fromQuery($category, $f, $r, $price, $q, $near);

        yield 'category' => [$with(category: '018f5b2a-0000-7000-8000-00000000ca02')];
        yield 'option id' => [$with(f: [self::BRAND => [self::SQUIER]])];
        yield 'attribute id' => [$with(f: [self::LEFTY => [self::FENDER]])];
        yield 'a boolean value instead' => [$with(f: [self::BRAND => ['yes']])];
        yield 'range min' => [$with(r: [self::STRINGS => ['min' => '4', 'max' => '6']])];
        yield 'range max' => [$with(r: [self::STRINGS => ['min' => '5', 'max' => '7']])];
        yield 'currency' => [$with(price: ['currency' => 'USD', 'max' => '800'])];
        yield 'price bound' => [$with(price: ['currency' => 'EUR', 'max' => '801'])];
        yield 'text' => [$with(q: 'blues')];
        yield 'a near filter added' => [$with(near: self::NEAR)];
    }

    #[DataProvider('oneThingChanged')]
    public function testChangingAnyOnePartChangesTheKeyAndBreaksEquality(AlertCriteria $changed): void
    {
        self::assertNotSame($this->q0()->key(), $changed->key());
        self::assertFalse($this->q0()->equals($changed));
    }

    public function testFromQueryOfToQueryEqualsTheOriginal(): void
    {
        $x = $this->q0();
        $query = $x->toQuery();

        $again = AlertCriteria::fromQuery(
            $query['category'] ?? null,
            $query['f'] ?? [],
            $query['r'] ?? [],
            $query['price'] ?? [],
            $query['q'] ?? null,
            [],
        );

        self::assertTrue($x->equals($again));
        self::assertSame($x->key(), $again->key());
    }

    public function testBoundsAreStoredInTheirShortestDigitFormAsStrings(): void
    {
        $criteria = AlertCriteria::fromQuery(null, [], [self::STRINGS => ['min' => '007', 'max' => '0012']], ['currency' => 'EUR', 'min' => '0100'], null, []);

        self::assertSame(['min' => '7', 'max' => '12'], $criteria->toQuery()['r'][self::STRINGS] ?? null);
        self::assertSame(['currency' => 'EUR', 'min' => '100'], $criteria->toQuery()['price'] ?? null);
    }

    public function testAnIntegerBoundFromSearchsSurvivingQueryIsAccepted(): void
    {
        $criteria = AlertCriteria::fromQuery(null, [], [self::STRINGS => ['min' => 5, 'max' => 6]], [], null, []);

        self::assertSame(['min' => '5', 'max' => '6'], $criteria->toQuery()['r'][self::STRINGS] ?? null);
    }

    public function testTheOneAttributeMayHoldBothBoundsEqual(): void
    {
        $criteria = AlertCriteria::fromQuery(null, [], [self::STRINGS => ['min' => '5', 'max' => '5']], [], null, []);

        self::assertSame(['min' => '5', 'max' => '5'], $criteria->toQuery()['r'][self::STRINGS] ?? null);
    }

    // ---------------------------------------------------------------- AC-2

    /**
     * @return iterable<string, array{?string, array<mixed>, array<mixed>, array<mixed>, ?string}>
     */
    public static function refused(): iterable
    {
        $ok = [self::BRAND => [self::FENDER]];
        $range = [self::STRINGS => ['min' => '5']];

        yield 'malformed category' => ['not-a-uuid', $ok, [], [], null];
        yield 'category with trailing newline' => [self::BASSES."\n", $ok, [], [], null];
        yield 'attribute key that is not a uuid' => [null, ['brand' => [self::FENDER]], [], [], null];
        yield 'range key that is not a uuid' => [null, [], ['strings' => ['min' => '5']], [], null];
        yield 'a good value beside a bad one' => [null, [self::BRAND => [self::FENDER, 'YES']], [], [], null];
        yield 'value YES' => [null, [self::BRAND => ['YES']], [], [], null];
        yield 'value true' => [null, [self::BRAND => ['true']], [], [], null];
        yield 'value uuid with trailing newline' => [null, [self::BRAND => [self::FENDER."\n"]], [], [], null];
        yield 'value that is not a string' => [null, [self::BRAND => [5]], [], [], null];
        yield 'attribute with no values' => [null, [self::BRAND => []], [], [], null];
        yield 'bound 1.5' => [null, [], [self::STRINGS => ['min' => '1.5']], [], null];
        yield 'bound +3' => [null, [], [self::STRINGS => ['min' => '+3']], [], null];
        yield 'bound with leading space' => [null, [], [self::STRINGS => ['min' => ' 3']], [], null];
        yield 'bound with trailing newline' => [null, [], [self::STRINGS => ['min' => "3\n"]], [], null];
        yield 'bound of 19 digits' => [null, [], [self::STRINGS => ['min' => '1000000000000000000']], [], null];
        yield 'range with no bound' => [null, [], [self::STRINGS => ['min' => '', 'max' => '']], [], null];
        yield 'range that is not an array' => [null, [], [self::STRINGS => '5'], [], null];
        yield 'range with an unknown key' => [null, [], [self::STRINGS => ['min' => '5', 'exact' => '5']], [], null];
        yield 'inverted range' => [null, [], [self::STRINGS => ['min' => '7', 'max' => '6']], [], null];
        yield 'one attribute in both f and r' => [null, [self::STRINGS => [self::FENDER]], $range, [], null];
        yield 'one attribute twice in r by hex case' => [null, [], [self::STRINGS => ['min' => '5'], strtoupper(self::STRINGS) => ['min' => '6']], [], null];
        yield 'price bound with no currency' => [null, [], [], ['min' => '1'], null];
        yield 'currency eur' => [null, [], [], ['currency' => 'eur', 'max' => '1'], null];
        yield 'currency EURO' => [null, [], [], ['currency' => 'EURO', 'max' => '1'], null];
        yield 'currency empty string' => [null, [], [], ['currency' => '', 'max' => '1'], null];
        yield 'currency with trailing newline' => [null, [], [], ['currency' => "EUR\n"], null];
        yield 'price bound -1' => [null, [], [], ['currency' => 'EUR', 'max' => '-1'], null];
        yield 'price bound of 8 digits' => [null, [], [], ['currency' => 'EUR', 'max' => '12345678'], null];
        yield 'inverted price' => [null, [], [], ['currency' => 'EUR', 'min' => '9', 'max' => '8'], null];
        yield 'blank text' => [null, $ok, [], [], ''];
        yield 'text with leading whitespace' => [null, $ok, [], [], ' jazz'];
        yield 'text with trailing whitespace' => [null, $ok, [], [], "jazz\n"];
        yield 'text over 100 characters' => [null, $ok, [], [], str_repeat('a', 101)];
        yield 'text with a control character' => [null, $ok, [], [], "ja\x01zz"];
        yield 'text with a NUL' => [null, $ok, [], [], "ja\0zz"];
        yield 'text that is invalid UTF-8' => [null, $ok, [], [], "ja\xC3"];
        yield '21 distinct attributes' => [null, self::attributes(21), [], [], null];
        yield '51 values on one attribute' => [null, [self::BRAND => self::values(51)], [], [], null];
        yield 'empty criteria' => [null, [], [], [], null];
        yield 'empty criteria with an empty price shape' => [null, [], [], ['currency' => null, 'min' => null, 'max' => null], null];
    }

    /**
     * @param array<mixed> $f
     * @param array<mixed> $r
     * @param array<mixed> $price
     */
    #[DataProvider('refused')]
    public function testMalformedCriteriaAreRefusedNeverDropped(?string $category, array $f, array $r, array $price, ?string $q): void
    {
        $this->expectException(InvalidAlertCriteria::class);

        AlertCriteria::fromQuery($category, $f, $r, $price, $q, []);
    }

    /**
     * @return iterable<string, array{?string, array<mixed>, array<mixed>, array<mixed>, ?string}>
     */
    public static function refusedWithAMalformedPart(): iterable
    {
        foreach (self::refused() as $name => $case) {
            // The empty-criteria cases have no malformed part to put beside a good one.
            if (!str_starts_with($name, 'empty criteria')) {
                yield $name => $case;
            }
        }
    }

    /**
     * A malformed part beside a good one: dropping it would leave a lawful alert broader than asked.
     *
     * @param array<mixed> $f
     * @param array<mixed> $r
     * @param array<mixed> $price
     */
    #[DataProvider('refusedWithAMalformedPart')]
    public function testAMalformedPartIsRefusedEvenBesideAGoodOne(?string $category, array $f, array $r, array $price, ?string $q): void
    {
        $this->expectException(InvalidAlertCriteria::class);

        AlertCriteria::fromQuery(
            $category,
            $f + [self::LEFTY => ['yes']],
            $r,
            $price,
            $q ?? 'jazz',
            [],
        );
    }

    public function testTheRefusalIsAFixedSentenceThatEchoesNoInput(): void
    {
        try {
            AlertCriteria::fromQuery(null, [self::BRAND => ['secret-value-xyz']], [], [], 'secret-text-xyz', []);
            self::fail('Expected a refusal.');
        } catch (InvalidAlertCriteria $e) {
            self::assertStringNotContainsString('secret', $e->getMessage());
            self::assertSame(InvalidAlertCriteria::refused()->getMessage(), $e->getMessage());
        }
    }

    public function testTwentyAttributesAndFiftyValuesAreAccepted(): void
    {
        $criteria = AlertCriteria::fromQuery(null, self::attributes(18) + [self::BRAND => self::values(50)], [self::STRINGS => ['min' => '1']], [], null, []);

        self::assertCount(19, $criteria->toQuery()['f'] ?? []);
        self::assertCount(50, $criteria->toQuery()['f'][self::BRAND] ?? []);
    }

    public function testATextOfExactlyOneHundredMultibyteCharactersIsAccepted(): void
    {
        $text = str_repeat('é', 100);

        self::assertSame($text, AlertCriteria::fromQuery(null, [], [], [], $text, [])->toQuery()['q'] ?? null);
    }

    // ---------------------------------------------------------------- AC-4

    public function testNothingIsDroppedWhenSearchKeptEverything(): void
    {
        $c = $this->q0();

        self::assertSame([], $c->droppedFrom($c->toQuery()));
    }

    public function testNothingIsDroppedWhenTheKeptParametersComeInAnotherOrderAndCase(): void
    {
        $kept = [
            'q' => 'jazz',
            'price' => ['max' => 800, 'currency' => 'EUR'],
            'r' => [strtoupper(self::STRINGS) => ['max' => 6, 'min' => 5]],
            'f' => [strtoupper(self::BRAND) => [strtoupper(self::FENDER)]],
            'category' => strtoupper(self::BASSES),
        ];

        self::assertSame([], $this->q0()->droppedFrom($kept));
    }

    public function testAnOptionSearchDroppedFromAKeptAttributeIsReportedAsThatOption(): void
    {
        $kept = $this->q0Query();
        $kept['f'] = [self::BRAND => []];

        self::assertSame([['kind' => 'option', 'id' => self::FENDER]], $this->q0()->droppedFrom($kept));
    }

    public function testOnlyTheMissingOptionIsReportedWhenAnotherSurvives(): void
    {
        $c = AlertCriteria::fromQuery(self::BASSES, [self::BRAND => [self::FENDER, self::SQUIER]], [], [], null, []);

        self::assertSame(
            [['kind' => 'option', 'id' => self::FENDER]],
            $c->droppedFrom(['category' => self::BASSES, 'f' => [self::BRAND => [self::SQUIER]]]),
        );
    }

    public function testAnAttributeAbsentFromKeptIsReportedAsTheAttributeWithNoOptionEntries(): void
    {
        $kept = $this->q0Query();
        unset($kept['f']);

        self::assertSame([['kind' => 'attribute', 'id' => self::BRAND]], $this->q0()->droppedFrom($kept));
    }

    public function testARangeAbsentFromKeptIsReportedAsItsAttribute(): void
    {
        $kept = $this->q0Query();
        unset($kept['r']);

        self::assertSame([['kind' => 'attribute', 'id' => self::STRINGS]], $this->q0()->droppedFrom($kept));
    }

    public function testARangeSearchChangedIsReportedAsItsAttribute(): void
    {
        $kept = $this->q0Query();
        $kept['r'] = [self::STRINGS => ['min' => '5']];

        self::assertSame([['kind' => 'attribute', 'id' => self::STRINGS]], $this->q0()->droppedFrom($kept));
    }

    public function testAPriceAbsentFromKeptIsReportedAsItsCurrency(): void
    {
        $kept = $this->q0Query();
        unset($kept['price']);

        self::assertSame([['kind' => 'price', 'id' => 'EUR']], $this->q0()->droppedFrom($kept));
    }

    public function testTextAbsentFromKeptIsReportedWithNoId(): void
    {
        $kept = $this->q0Query();
        unset($kept['q']);

        self::assertSame([['kind' => 'text', 'id' => null]], $this->q0()->droppedFrom($kept));
    }

    public function testAnUnknownCategoryIsReportedAloneNothingElseOfTheSearch(): void
    {
        self::assertSame([['kind' => 'category', 'id' => self::BASSES]], $this->q0()->droppedFrom([]));
    }

    public function testADroppedYesOrNoIsReportedAsItsAttribute(): void
    {
        $c = AlertCriteria::fromQuery(self::BASSES, [self::LEFTY => ['yes']], [], [], null, []);

        self::assertSame(
            [['kind' => 'attribute', 'id' => self::LEFTY]],
            $c->droppedFrom(['category' => self::BASSES, 'f' => [self::LEFTY => []]]),
        );
    }

    public function testSeveralDropsComeInCategoryAttributesAndOptionsPricePriceThenTextOrder(): void
    {
        $c = AlertCriteria::fromQuery(
            null,
            [self::BRAND => [self::FENDER], self::LEFTY => ['no']],
            [self::STRINGS => ['min' => '5']],
            ['currency' => 'GBP'],
            'jazz',
            [],
        );

        // Canonical attribute order is by id: BRAND (…b1) < STRINGS (…c1) < LEFTY (…d1).
        self::assertSame([
            ['kind' => 'option', 'id' => self::FENDER],
            ['kind' => 'attribute', 'id' => self::STRINGS],
            ['kind' => 'attribute', 'id' => self::LEFTY],
            ['kind' => 'price', 'id' => 'GBP'],
            ['kind' => 'text', 'id' => null],
        ], $c->droppedFrom(['f' => [self::BRAND => [], self::LEFTY => []]]));
    }

    /**
     * @return iterable<string, array{array<mixed>}>
     */
    public static function partialOrNonsenseKept(): iterable
    {
        yield 'empty' => [[]];
        yield 'f is a string' => [['f' => 'x']];
        yield 'f values are not arrays' => [['f' => [self::BRAND => 'x']]];
        yield 'r bounds are not arrays' => [['r' => [self::STRINGS => 'x']]];
        yield 'r with a malformed bound' => [['r' => [self::STRINGS => ['min' => 'abc']]]];
        yield 'price is a string' => [['price' => 'EUR']];
        yield 'price currency is an int' => [['price' => ['currency' => 5]]];
        yield 'q is an array' => [['q' => ['x']]];
        yield 'category is an array' => [['category' => ['x']]];
        yield 'keys that are not uuids' => [['f' => ['brand' => ['x']], 'r' => ['strings' => ['min' => '1']]]];
    }

    /**
     * @param array<mixed> $kept
     */
    #[DataProvider('partialOrNonsenseKept')]
    public function testDroppedFromNeverThrowsOnAnEmptyOrPartialKeptArray(array $kept): void
    {
        $dropped = $this->q0()->droppedFrom($kept);

        self::assertNotSame([], $dropped, 'A nonsense kept array keeps nothing, so something must be dropped.');
    }

    /**
     * @return array<string, list<string>>
     */
    private static function attributes(int $count): array
    {
        $attributes = [];
        for ($i = 1; $i <= $count; ++$i) {
            $attributes[\sprintf('018f5b2a-0000-7000-8000-%012x', 0x100 + $i)] = [self::FENDER];
        }

        return $attributes;
    }

    /**
     * @return list<string>
     */
    private static function values(int $count): array
    {
        $values = [];
        for ($i = 1; $i <= $count; ++$i) {
            $values[] = \sprintf('018f5b2a-0000-7000-8000-%012x', 0x500 + $i);
        }

        return $values;
    }

    // ---------------------------------------------------------------- search-near AC-17/AC-18 (N-12)

    public function testANearFilterRoundTripsThroughToQueryLast(): void
    {
        $criteria = AlertCriteria::fromQuery(self::BASSES, [], [], [], 'jazz', self::NEAR);

        self::assertSame(['category' => self::BASSES, 'q' => 'jazz', 'near' => self::NEAR], $criteria->toQuery());
        self::assertSame(['category', 'q', 'near'], array_keys($criteria->toQuery()), 'near comes after q');

        $again = AlertCriteria::fromQuery(self::BASSES, [], [], [], 'jazz', $criteria->toQuery()['near']);
        self::assertTrue($again->equals($criteria));
        self::assertSame($criteria->key(), $again->key());
    }

    /**
     * @return iterable<string, array{array<string, mixed>, array{lat: string, lng: string, km: string}}>
     */
    public static function canonicalNear(): iterable
    {
        yield 'one decimal is printed with two' => [['lat' => '59.3', 'lng' => '18', 'km' => '25'], ['lat' => '59.30', 'lng' => '18.00', 'km' => '25']];
        yield 'negative zero is zero' => [['lat' => '-0.00', 'lng' => '-0', 'km' => '10'], ['lat' => '0.00', 'lng' => '0.00', 'km' => '10']];
        yield 'leading zeros on km' => [['lat' => '1.05', 'lng' => '-2.10', 'km' => '025'], ['lat' => '1.05', 'lng' => '-2.10', 'km' => '25']];
        yield 'an int km from Search' => [['lat' => '59.35', 'lng' => '18.05', 'km' => 250], ['lat' => '59.35', 'lng' => '18.05', 'km' => '250']];
        yield 'keys in another order' => [['km' => '50', 'lng' => '18.05', 'lat' => '59.35'], ['lat' => '59.35', 'lng' => '18.05', 'km' => '50']];
    }

    /**
     * @param array<string, mixed>                        $near
     * @param array{lat: string, lng: string, km: string} $canonical
     */
    #[DataProvider('canonicalNear')]
    public function testANearFilterIsStoredInItsCanonicalForm(array $near, array $canonical): void
    {
        self::assertSame($canonical, AlertCriteria::fromQuery(null, [], [], [], null, $near)->toQuery()['near'] ?? null);
    }

    /**
     * @return iterable<string, array{array<array-key, mixed>}>
     */
    public static function refusedNear(): iterable
    {
        foreach (['lat', 'lng', 'km'] as $part) {
            $missing = self::NEAR;
            unset($missing[$part]);
            yield "{$part} missing" => [$missing];
            yield "{$part} blank" => [[$part => ''] + self::NEAR];
            yield "{$part} null" => [[$part => null] + self::NEAR];
        }

        yield 'an extra key' => [self::NEAR + ['radius' => '25']];
        yield 'an extra blank key alone' => [['radius' => '']];
        yield 'three decimals' => [['lat' => '59.333'] + self::NEAR];
        yield 'an exponent' => [['lat' => '1e1'] + self::NEAR];
        yield 'a plus sign' => [['lng' => '+18.05'] + self::NEAR];
        yield 'a trailing newline' => [['lng' => '18.05
'] + self::NEAR];
        yield 'a float coordinate' => [['lat' => 59.35] + self::NEAR];
        yield 'km x' => [['km' => 'x'] + self::NEAR];
        yield 'km 25.0' => [['km' => '25.0'] + self::NEAR];
        yield 'km negative' => [['km' => '-25'] + self::NEAR];
        yield 'km an array' => [['km' => ['25']] + self::NEAR];
        yield 'a list instead of a map' => [['59.35', '18.05', '25']];
    }

    /**
     * @param array<array-key, mixed> $near
     */
    #[DataProvider('refusedNear')]
    public function testAMalformedNearFilterIsRefusedNeverDropped(array $near): void
    {
        $this->expectException(InvalidAlertCriteria::class);

        AlertCriteria::fromQuery(self::BASSES, [], [], [], 'jazz', $near);
    }

    public function testANearFilterWithEveryPartAbsentOrBlankIsAbsent(): void
    {
        foreach ([[], ['lat' => '', 'lng' => '', 'km' => ''], ['lat' => null, 'lng' => null, 'km' => null]] as $near) {
            self::assertArrayNotHasKey('near', AlertCriteria::fromQuery(null, [], [], [], 'jazz', $near)->toQuery());
        }
    }

    public function testANearFilterAloneIsACriterion(): void
    {
        self::assertSame(['near' => self::NEAR], AlertCriteria::fromQuery(null, [], [], [], null, self::NEAR)->toQuery());
    }

    public function testCriteriaWithoutNearKeepTheirStoredFormAndKey(): void
    {
        self::assertArrayNotHasKey('near', $this->q0()->toQuery());
        self::assertSame($this->q0Query(), $this->q0()->toQuery());
        // A pre-search-near row's stored jsonb, hydrated as AlertCriteriaType does (no `near` key → []).
        $hydrated = AlertCriteria::fromQuery(
            self::BASSES,
            [self::BRAND => [self::FENDER]],
            [self::STRINGS => ['min' => '5', 'max' => '6']],
            ['currency' => 'EUR', 'max' => '800'],
            'jazz',
            [],
        );
        self::assertSame('ffc9783428081e21a7f77bb5a099d24e13aecbe77210ffbf235a166a766e5670', $hydrated->key());
    }

    public function testANearFilterSearchKeptIsNotDropped(): void
    {
        $criteria = AlertCriteria::fromQuery(null, [], [], [], 'jazz', self::NEAR);

        self::assertSame([], $criteria->droppedFrom(['q' => 'jazz', 'near' => ['lat' => '59.35', 'lng' => '18.05', 'km' => 25]]));
    }

    public function testANearFilterSearchDroppedIsReportedLastWithNoId(): void
    {
        $criteria = AlertCriteria::fromQuery(null, [], [], [], 'jazz', ['km' => '7'] + self::NEAR);

        self::assertSame([['kind' => 'text', 'id' => null], ['kind' => 'near', 'id' => null]], $criteria->droppedFrom([]));
        self::assertSame([['kind' => 'near', 'id' => null]], $criteria->droppedFrom(['q' => 'jazz']));
        self::assertSame([['kind' => 'near', 'id' => null]], $criteria->droppedFrom(['q' => 'jazz', 'near' => 'x']), 'unreadable kept near never throws');
    }
}
