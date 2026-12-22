<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Notification;

use PHPUnit\Framework\TestCase;

/**
 * search-alert-subscribe AC-25 (context isolation) and the source half of AC-23 (paused is derived by
 * Search's resolution, never by a second check in Notification). Deptrac enforces layers, not
 * contexts, so these scans are the only proof. Comments are stripped before scanning (a docblock
 * that names a forbidden token to forbid it is documentation), and every scan asserts it read more
 * than zero files, so a wrong path cannot pass vacuously.
 */
final class NotificationIsolationTest extends TestCase
{
    private static function root(): string
    {
        return \dirname(__DIR__, 4);
    }

    /**
     * @param list<string> $extensions
     *
     * @return array<string, string> path relative to the project root => source without comments
     */
    private function sourcesUnder(string $dir, array $extensions): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::root().'/'.$dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !\in_array($file->getExtension(), $extensions, true)) {
                continue;
            }
            $source = (string) file_get_contents($file->getPathname());
            $relative = substr($file->getPathname(), \strlen(self::root()) + 1);

            $files[$relative] = match ($file->getExtension()) {
                'php' => self::withoutPhpComments($source),
                'twig' => preg_replace('/\{#.*?#\}/s', '', $source) ?? '',
                'xml' => preg_replace('/<!--.*?-->/s', '', $source) ?? '',
                default => $source,
            };
        }

        return $files;
    }

    private static function withoutPhpComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= \is_array($token) ? (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
        }

        return $code;
    }

    // ---------------------------------------------------------------- AC-25

    public function testNotificationDomainAndApplicationReferenceNoOtherContext(): void
    {
        $offences = [];
        $scanned = 0;

        foreach (['src/Domain/Notification', 'src/Application/Notification'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php']) as $path => $code) {
                ++$scanned;
                // `Shared` is the shared kernel (events, Clock), not a bounded context.
                preg_match_all('/App\\\\(?:Domain|Application|Infrastructure)\\\\(?!Notification\\\\|Shared\\\\)\w+\\\\/', $code, $m);
                foreach ($m[0] as $hit) {
                    $offences[] = $path.': '.$hit;
                }
            }
        }

        self::assertGreaterThan(0, $scanned, 'The scan found no files: the path is wrong, so it would pass vacuously.');
        self::assertSame([], $offences);
    }

    public function testNotificationDomainAndApplicationImportNoFrameworkOrVendor(): void
    {
        $offences = [];
        $scanned = 0;

        foreach (['src/Domain/Notification', 'src/Application/Notification'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php']) as $path => $code) {
                ++$scanned;
                preg_match_all('/^use (?!App\\\\)[A-Za-z]\w*\\\\[^;]+;/m', $code, $m);
                foreach ($m[0] as $hit) {
                    $offences[] = $path.': '.$hit;
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], $offences);
    }

    public function testTheAlertTableIsNamedOnlyUnderNotificationInfrastructureAndTheMigration(): void
    {
        $scanned = 0;
        $named = [];

        foreach (['src', 'templates', 'config', 'migrations'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'twig', 'yaml', 'xml']) as $path => $code) {
                ++$scanned;
                if (1 === preg_match('/(?<!\w)notification_search_alert(?!\w)/', $code)) {
                    $named[] = $path;
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertNotSame([], $named, 'Nothing names the table, so the scan below would prove nothing.');
        foreach ($named as $path) {
            self::assertTrue(
                str_starts_with($path, 'src/Infrastructure/Notification/') || str_starts_with($path, 'migrations/'),
                $path.' names notification_search_alert outside Infrastructure/Notification and the migration.',
            );
        }
    }

    public function testTheSearchAdapterOfNotificationsPortLivesWithSearch(): void
    {
        $adapters = [];
        foreach (['src/Infrastructure'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php']) as $path => $code) {
                if (1 === preg_match('/class\s+SearchCriteriaForNotification\b/', $code)) {
                    $adapters[] = $path;
                }
            }
        }

        self::assertSame(['src/Infrastructure/Search/Integration/SearchCriteriaForNotification.php'], $adapters);
    }

    // ---------------------------------------------------------------- AC-23 (the scan)

    public function testNotificationNamesNoArchivedAtCatalogTableOrParentId(): void
    {
        $scanned = 0;
        $offences = [];

        foreach (['src/Infrastructure/Notification', 'src/Domain/Notification', 'src/Application/Notification', 'templates/notification'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'twig', 'xml']) as $path => $code) {
                ++$scanned;
                foreach (['archived_at', 'catalog_', 'parent_id'] as $needle) {
                    if (str_contains($code, $needle)) {
                        $offences[] = $path.' names '.$needle;
                    }
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], $offences);
    }

    // ---------------------------------------------------------------- search-alert-match AC-25

    public function testNothingOfNotificationReadsTheIdentityUserTable(): void
    {
        $scanned = 0;
        $offences = [];

        foreach (['src/Domain/Notification', 'src/Application/Notification', 'src/Infrastructure/Notification', 'templates/notification'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'twig', 'xml']) as $path => $code) {
                ++$scanned;
                if (1 === preg_match('/(?<![\w])identity_user(?![\w])/', $code)) {
                    $offences[] = $path;
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], $offences, 'The address is Identity\'s: only Infrastructure/Identity/Integration reads it (ADR-0030 d.4).');
    }

    public function testNeitherNotificationNorIdentityCodeReadsAListingTable(): void
    {
        $scanned = 0;
        $offences = [];

        foreach (['src/Domain/Notification', 'src/Application/Notification', 'src/Infrastructure/Notification', 'src/Infrastructure/Identity'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'xml']) as $path => $code) {
                ++$scanned;
                if (1 === preg_match('/(?<![\w])listing_(?:listing|attribute_value|seller_profile|enquiry)(?![\w])/', $code, $m)) {
                    $offences[] = $path.': '.$m[0];
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], $offences, 'Matching asks Search (hit()), never a listing table (ADR-0034 d.3).');
    }

    public function testTheNoticeLedgerIsNamedOnlyByItsAdapterErasureTheMigrationAndTheSchemaFilter(): void
    {
        $scanned = 0;
        $named = [];

        foreach (['src', 'templates', 'config', 'migrations'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php', 'twig', 'yaml', 'xml']) as $path => $code) {
                ++$scanned;
                if (str_contains($code, 'notification_alert_notice')) {
                    $named[] = $path;
                }
            }
        }

        sort($named);
        self::assertGreaterThan(0, $scanned);
        self::assertSame(['config/packages/doctrine.yaml', 'migrations/Version20261204120000.php', 'src/Infrastructure/Notification/Integration/NotificationPersonalData.php', 'src/Infrastructure/Notification/Persistence/Dbal/DbalAlertNotices.php'], $named);
    }

    public function testNoNotificationCodeLogsAnUnsubscribeLink(): void
    {
        $scanned = 0;
        $offences = [];

        foreach (['src/Application/Notification', 'src/Infrastructure/Notification', 'src/Infrastructure/Identity/Integration'] as $dir) {
            foreach ($this->sourcesUnder($dir, ['php']) as $path => $code) {
                ++$scanned;
                if (1 === preg_match('/logger|LoggerInterface/i', $code) && 1 === preg_match('/tokenFor|urlFor|unsubscribe/i', $code)) {
                    $offences[] = $path;
                }
            }
        }

        self::assertGreaterThan(0, $scanned);
        self::assertSame([], $offences, 'A file that logs must not touch the unsubscribe token (AC-19).');
    }
}
