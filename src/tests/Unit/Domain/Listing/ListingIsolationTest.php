<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing;

use PHPUnit\Framework\TestCase;

/**
 * AC-7 (listing-draft) and AC-5 (listing-attribute-values). Deptrac enforces layers, not contexts, so both claims below would otherwise rest on nothing.
 * Each asserts it scanned more than zero files so a wrong path cannot pass vacuously.
 */
final class ListingIsolationTest extends TestCase
{
    /**
     * listing-expiry AC-16 (S-19, ADR-0031): "now" is the `Clock`'s, bound as a parameter — never the
     * database's. `now()` as a SQL call, not `$clock->now()` or a PHP method named `now` (what the lookbehinds spare).
     */
    private const string DATABASE_CLOCK = '/(?<![\w$>:])(?<!function )now\s*\(|\b(?:CURRENT_TIMESTAMP|LOCALTIMESTAMP|clock_timestamp|statement_timestamp|transaction_timestamp)\b/i';

    /**
     * @param list<string> $extensions
     *
     * @return array{int, list<string>} files scanned, matching offences
     */
    private function scan(string $dir, array $extensions, string $pattern): array
    {
        $root = \dirname(__DIR__, 4).'/src';
        $offences = [];
        $scanned = 0;

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root.'/'.$dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            if (!\in_array($file->getExtension(), $extensions, true)) {
                continue;
            }
            ++$scanned;
            preg_match_all($pattern, (string) file_get_contents($file->getPathname()), $m);
            foreach ($m[0] as $hit) {
                $offences[] = substr($file->getPathname(), \strlen($root) + 1).': '.$hit;
            }
        }

        return [$scanned, $offences];
    }

    public function testListingDomainAndApplicationReferenceNoOtherContext(): void
    {
        $scanned = 0;
        $offences = [];
        foreach (['Domain/Listing', 'Application/Listing'] as $dir) {
            // `Shared` is the shared kernel (events, Clock), not a bounded context.
            [$count, $hits] = $this->scan($dir, ['php'], '/App\\\\(?:Domain|Application|Infrastructure)\\\\(?!Listing\\\\|Shared\\\\)\w+\\\\/');
            $scanned += $count;
            $offences = [...$offences, ...$hits];
        }

        self::assertGreaterThan(0, $scanned, 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offences);
    }

    public function testListingInfrastructureNamesNoCatalogTable(): void
    {
        [$scanned, $offences] = $this->scan('Infrastructure/Listing', ['php', 'xml'], '/\bcatalog_\w+/');

        self::assertGreaterThan(0, $scanned, 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offences);
    }

    public function testCatalogInfrastructureNamesNoListingTable(): void
    {
        [$scanned, $offences] = $this->scan('Infrastructure/Catalog', ['php', 'xml'], '/\blisting_\w+/');

        self::assertGreaterThan(0, $scanned, 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offences);
    }

    /**
     * The code of every PHP/XML file under src/, with PHP comments removed: a docblock that names the
     * table for the reader is documentation, a string or identifier that names it is a dependency.
     *
     * @return array<string, string> path relative to src/ => code
     */
    private function sourceWithoutComments(): array
    {
        $root = \dirname(__DIR__, 4).'/src';
        $out = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $relative = substr($file->getPathname(), \strlen($root) + 1);
            $contents = (string) file_get_contents($file->getPathname());

            if ('php' === $file->getExtension()) {
                $code = '';
                foreach (token_get_all($contents) as $token) {
                    if (\is_array($token)) {
                        $code .= \in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1];
                    } else {
                        $code .= $token;
                    }
                }
                $out[$relative] = $code;
            } elseif ('xml' === $file->getExtension()) {
                $out[$relative] = $contents;
            }
        }

        return $out;
    }

    /**
     * @param array<string, string> $sources
     *
     * @return list<string> the files whose code matches
     */
    private function filesMatching(array $sources, string $pattern): array
    {
        return array_keys(array_filter($sources, static fn (string $code): bool => 1 === preg_match($pattern, $code)));
    }

    public function testTheValueTableIsNamedOnlyUnderListingInfrastructure(): void
    {
        $sources = $this->sourceWithoutComments();
        $hits = $this->filesMatching($sources, '/\blisting_attribute_value\b/');

        self::assertGreaterThan(0, \count($sources), 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertNotSame([], $hits, 'The scan never found the table at all, so "only under Listing" proves nothing.');
        self::assertSame(
            [],
            // ADR-0023: Search's read-only projection is the one other directory that may read it.
            array_values(array_filter($hits, static fn (string $path): bool => !str_starts_with($path, 'Infrastructure/Listing/') && !str_starts_with($path, 'Infrastructure/Search/'))),
        );
    }

    /** seller-contact-handles AC-20: the profile table belongs to Listing's Infrastructure alone — not Search (AC-19), not Identity. */
    public function testTheSellerProfileTableIsNamedOnlyUnderListingInfrastructure(): void
    {
        $sources = $this->sourceWithoutComments();
        $hits = $this->filesMatching($sources, '/\blisting_seller_profile\b/');

        self::assertGreaterThan(0, \count($sources), 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertNotSame([], $hits, 'The scan never found the table at all, so "only under Listing" proves nothing.');
        self::assertSame([], array_values(array_filter($hits, static fn (string $path): bool => !str_starts_with($path, 'Infrastructure/Listing/'))));
    }

    public function testTheCatalogAttributeTablesAreNamedOnlyUnderCatalogInfrastructure(): void
    {
        $sources = $this->sourceWithoutComments();
        $hits = $this->filesMatching($sources, '/\bcatalog_attribute\w*\b/');

        self::assertGreaterThan(0, \count($sources), 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertNotSame([], $hits, 'The scan never found the tables at all, so "only under Catalog" proves nothing.');
        self::assertSame(
            [],
            // ADR-0023: Search's read-only projection is the one other directory that may read them.
            array_values(array_filter($hits, static fn (string $path): bool => !str_starts_with($path, 'Infrastructure/Catalog/') && !str_starts_with($path, 'Infrastructure/Search/'))),
        );
    }

    public function testNeitherContextsDomainNorApplicationNamesAnyTable(): void
    {
        $sources = $this->sourceWithoutComments();
        $inner = array_filter($sources, static fn (string $path): bool => 1 === preg_match('#^(Domain|Application)/#', $path), \ARRAY_FILTER_USE_KEY);

        self::assertGreaterThan(0, \count($inner), 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $this->filesMatching($inner, '/\b(?:listing|catalog)_(?:attribute\w*|listing|category)\b/'));
    }

    /**
     * seller-contact-relay AC-30: `listing_enquiry` belongs to Listing's Infrastructure alone — not Search
     * (`SearchIsolationTest` says so too), not Identity. (The one other mention is the migration, which
     * lives outside `src/src`.).
     */
    public function testTheEnquiryTableIsNamedOnlyUnderListingInfrastructure(): void
    {
        $sources = $this->sourceWithoutComments();
        $hits = $this->filesMatching($sources, '/\blisting_enquiry\b/');

        self::assertGreaterThan(0, \count($sources), 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertNotSame([], $hits, 'The scan never found the table at all, so "only under Listing" proves nothing.');
        self::assertSame([], array_values(array_filter($hits, static fn (string $path): bool => !str_starts_with($path, 'Infrastructure/Listing/'))));
    }

    /**
     * AC-30 and ADR-0019 d.4: Identity's table is Identity's. Listing reaches an account's address only
     * through the `Relay` port, whose adapter lives in Identity's Infrastructure.
     */
    public function testIdentitysUserTableIsNotNamedUnderListingInfrastructure(): void
    {
        $sources = array_map(static fn (string $code): string => preg_replace('/<!--.*?-->/s', '', $code) ?? $code, $this->sourceWithoutComments());
        $inListing = array_filter($sources, static fn (string $path): bool => str_starts_with($path, 'Infrastructure/Listing/'), \ARRAY_FILTER_USE_KEY);

        self::assertGreaterThan(0, \count($inListing), 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertNotSame([], $this->filesMatching($sources, '/\bidentity_user\b/'), 'The scan never found the table anywhere, so "not under Listing" proves nothing.');
        self::assertSame([], $this->filesMatching($inListing, '/\bidentity_user\b/'));
    }

    public function testTheRelaysAdapterLivesInIdentitysIntegrationDirectoryAndImplementsListingsPort(): void
    {
        $file = \dirname(__DIR__, 4).'/src/Infrastructure/Identity/Integration/RelayForListing.php';

        self::assertFileExists($file);
        $code = (string) file_get_contents($file);
        self::assertStringContainsString('namespace App\\Infrastructure\\Identity\\Integration;', $code);
        self::assertMatchesRegularExpression('/implements\s+Relay\b/', $code);
        self::assertStringContainsString('use App\\Domain\\Listing\\Port\\Relay;', $code);
    }

    /** AC-30 / the task list's rule: nothing inside Listing holds an address, so nothing there can leak one. */
    public function testListingsDomainAndApplicationNameNoEmailAddressOrMailbox(): void
    {
        $sources = $this->sourceWithoutComments();
        $inner = array_filter($sources, static fn (string $path): bool => 1 === preg_match('#^(Domain|Application)/Listing/#', $path), \ARRAY_FILTER_USE_KEY);

        self::assertGreaterThan(0, \count($inner), 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $this->filesMatching($inner, '/\b(?:e-?mail|mailbox|mailer)\b/i'));
    }

    /** listing-expiry AC-16: the public and seller reads take the `Clock`'s instant as `:now`, never the database's. */
    public function testTheSellerDraftsReadNeverAsksTheDatabaseForTheTime(): void
    {
        $path = 'Infrastructure/Listing/Persistence/Doctrine/DbalSellerDrafts.php';
        $sources = $this->sourceWithoutComments();

        self::assertArrayHasKey($path, $sources, 'The file is not where the scan looks, so it would pass vacuously.');
        self::assertStringContainsString('expires_at', $sources[$path], 'The file no longer reads expiry, so the scan proves nothing.');
        self::assertSame(0, preg_match_all(self::DATABASE_CLOCK, $sources[$path], $m), 'Found: '.implode(', ', $m[0]));
    }

    /** listing-renewal-reminder AC-14 / mutation (m): the reminder's selection and claim bind the `Clock`'s instants; none asks the database. */
    public function testTheListingRepositoryNeverAsksTheDatabaseForTheTime(): void
    {
        $path = 'Infrastructure/Listing/Persistence/Doctrine/DoctrineListingRepository.php';
        $sources = $this->sourceWithoutComments();

        self::assertArrayHasKey($path, $sources, 'The file is not where the scan looks, so it would pass vacuously.');
        self::assertStringContainsString('expires_at', $sources[$path], 'The file no longer reads expiry, so the scan proves nothing.');
        self::assertStringContainsString(':due_by', $sources[$path], 'The reminder selection is gone, so the scan proves nothing.');
        self::assertSame(0, preg_match_all(self::DATABASE_CLOCK, $sources[$path], $m), 'Found: '.implode(', ', $m[0]));
    }

    public function testTheDatabaseClockPatternBitesOnEachSpellingAndSparesTheClockPort(): void
    {
        foreach (['l.expires_at >= now()', 'NOW ()', 'now()', 'CURRENT_TIMESTAMP', 'current_timestamp', 'LOCALTIMESTAMP', 'clock_timestamp()', 'statement_timestamp()', 'Transaction_Timestamp()', "'x' || now()"] as $sql) {
            self::assertSame(1, preg_match(self::DATABASE_CLOCK, $sql), $sql.' must be caught.');
        }
        foreach (['$this->clock->now()', '$clock->now()', 'self::now()', ':now', 'l.expires_at >= :now', '$now', 'known()', 'renew()', 'private function now(): string'] as $fine) {
            self::assertSame(0, preg_match(self::DATABASE_CLOCK, $fine), $fine.' must be spared.');
        }
    }
}
