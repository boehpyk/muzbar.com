<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Notification;

use App\Infrastructure\Notification\Http\UnsubscribeLinks;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** search-alert-match AC-19: the derived unsubscribe token. */
final class UnsubscribeLinksTest extends TestCase
{
    private const string ALERT = '018f5b2a-0000-7000-8000-0000000000e1';
    private const string OTHER_ALERT = '018f5b2a-0000-7000-8000-0000000000e2';

    /** HMAC-SHA256("notification.search_alert.unsubscribe:" . ALERT, "test-secret-one"), base64url, computed outside this class. */
    private const string PINNED = 'pCTjJ0lW4TTjs7LNLKl4d8NJRbczdCqlzN3pg697X6s';

    private function links(string $secret = 'test-secret-one'): UnsubscribeLinks
    {
        return new UnsubscribeLinks($secret, $this->createStub(UrlGeneratorInterface::class));
    }

    public function testTheTokenIsPinnedToALiteralForAFixedIdAndSecret(): void
    {
        self::assertSame(self::PINNED, $this->links()->tokenFor(self::ALERT));
    }

    public function testTheTokenIs43CharactersOfBase64UrlWithoutPadding(): void
    {
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/D', $this->links()->tokenFor(self::ALERT));
    }

    public function testTheTokenDiffersPerAlert(): void
    {
        self::assertNotSame($this->links()->tokenFor(self::ALERT), $this->links()->tokenFor(self::OTHER_ALERT));
    }

    public function testTheTokenDiffersPerSecret(): void
    {
        self::assertNotSame($this->links()->tokenFor(self::ALERT), $this->links('test-secret-two')->tokenFor(self::ALERT));
    }

    public function testItsOwnTokenIsValidForItsAlertAndForNoOtherAlert(): void
    {
        $links = $this->links();

        self::assertTrue($links->isValid(self::ALERT, self::PINNED));
        self::assertFalse($links->isValid(self::OTHER_ALERT, self::PINNED));
        self::assertFalse($links->isValid(strtoupper(self::ALERT), self::PINNED));
    }

    public function testATruncatedExtendedEmptyOrForeignSecretTokenIsInvalid(): void
    {
        $links = $this->links();

        self::assertFalse($links->isValid(self::ALERT, substr(self::PINNED, 0, 42)));
        self::assertFalse($links->isValid(self::ALERT, self::PINNED.'A'));
        self::assertFalse($links->isValid(self::ALERT, ''));
        self::assertFalse($links->isValid(self::ALERT, $this->links('test-secret-two')->tokenFor(self::ALERT)));
    }

    public function testValidityIsDecidedByHashEqualsAndNeverByAnEqualityOperatorOnTheToken(): void
    {
        $source = (string) file_get_contents(\dirname(__DIR__, 4).'/src/Infrastructure/Notification/Http/UnsubscribeLinks.php');
        $code = '';
        foreach (token_get_all($source) as $token) {
            $code .= \is_array($token) ? (\in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1]) : $token;
        }

        self::assertStringContainsString('hash_equals(', $code);
        self::assertDoesNotMatchRegularExpression('/\$token\s*[!=]==?|[!=]==?\s*\$token/', $code);
        self::assertDoesNotMatchRegularExpression('/tokenFor\([^)]*\)\s*[!=]==?|[!=]==?\s*\$this->tokenFor/', $code);
    }
}
