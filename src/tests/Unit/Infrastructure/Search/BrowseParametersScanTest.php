<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Search;

use PHPUnit\Framework\TestCase;

/**
 * search-alert-subscribe AC-26: `BrowseParameters` is the one shape parser and the one
 * surviving-query builder. The browse page and the alert POST both read their input through
 * `fromArray()`; the browse page's links and `SearchCriteriaForNotification::keptOf()` both build
 * the surviving query through `survivingOf()`, and neither rebuilds `f`/`r`/`price` itself.
 */
final class BrowseParametersScanTest extends TestCase
{
    private const array BROWSE = ['src/Infrastructure/Search/Http/Controller/BrowseController.php'];

    private static function code(string $relative): string
    {
        $path = \dirname(__DIR__, 4).'/'.$relative;
        self::assertFileExists($path);
        $source = (string) file_get_contents($path);
        self::assertNotSame('', $source);

        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= \is_array($token) ? (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
        }

        return $code;
    }

    public function testBothControllersParseTheirInputWithFromArray(): void
    {
        self::assertStringContainsString('BrowseParameters::fromArray(', self::code(self::BROWSE[0]));
        self::assertStringContainsString('BrowseParameters::fromArray(', self::code('src/Infrastructure/Notification/Http/Controller/SearchAlertController.php'));
    }

    public function testTheBrowsePageAndKeptOfBothBuildTheSurvivingQueryWithSurvivingOf(): void
    {
        self::assertStringContainsString('BrowseParameters::survivingOf(', self::code(self::BROWSE[0]));
        self::assertStringContainsString('BrowseParameters::survivingOf(', self::code('src/Infrastructure/Search/Integration/SearchCriteriaForNotification.php'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function consumers(): iterable
    {
        yield 'BrowseController' => ['src/Infrastructure/Search/Http/Controller/BrowseController.php'];
        yield 'SearchAlertController' => ['src/Infrastructure/Notification/Http/Controller/SearchAlertController.php'];
        yield 'SearchCriteriaForNotification' => ['src/Infrastructure/Search/Integration/SearchCriteriaForNotification.php'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('consumers')]
    public function testNoConsumerRebuildsTheSelectionsItself(string $file): void
    {
        $code = self::code($file);

        // What `survivingOf()` does with a resolved query: walk its selections and their ids.
        foreach (['->selections()', '->optionIds()', '->booleans()', '->range()', 'minorUnits()'] as $own) {
            self::assertStringNotContainsString($own, $code, $file.' rebuilds the surviving query itself ('.$own.').');
        }
    }

    public function testNeitherControllerReadsTheRawFilterParametersThroughTheTypedGetters(): void
    {
        foreach (['src/Infrastructure/Search/Http/Controller/BrowseController.php', 'src/Infrastructure/Notification/Http/Controller/SearchAlertController.php'] as $file) {
            $code = self::code($file);
            self::assertDoesNotMatchRegularExpression("/->(?:query|request)->(?:all|get|getInt)\\(\\s*'(?:f|r|price|q|category)'/", $code, $file);
        }
    }
}
