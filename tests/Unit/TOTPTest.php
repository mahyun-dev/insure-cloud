<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class TOTPTest extends TestCase
{
    /** RFC 6238 테스트 벡터의 SHA1 시드("12345678901234567890")의 base32 표현 */
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    /**
     * RFC 6238 Appendix B (SHA1) 벡터. 8자리 값의 하위 6자리와 일치해야 한다.
     *
     * @dataProvider rfcVectorProvider
     */
    public function testGenerateMatchesRfc6238Vectors(int $unixTime, string $expected): void
    {
        self::assertSame($expected, TOTP::generate(self::RFC_SECRET, intdiv($unixTime, 30)));
    }

    public static function rfcVectorProvider(): array
    {
        return [
            '59'         => [59, '287082'],
            '1111111109' => [1111111109, '081804'],
            '1111111111' => [1111111111, '050471'],
            '1234567890' => [1234567890, '005924'],
            '2000000000' => [2000000000, '279037'],
        ];
    }

    public function testGenerateIsLowercaseInsensitiveOnSecret(): void
    {
        self::assertSame(
            TOTP::generate(self::RFC_SECRET, 1),
            TOTP::generate(strtolower(self::RFC_SECRET), 1)
        );
    }

    public function testGenerateWithoutCounterUsesCurrentTimeStep(): void
    {
        self::assertSame(
            TOTP::generate(self::RFC_SECRET, intdiv(time(), 30)),
            TOTP::generate(self::RFC_SECRET)
        );
    }

    public function testGenerateAlwaysReturnsSixDigits(): void
    {
        for ($t = 0; $t < 200; $t++) {
            $code = TOTP::generate(self::RFC_SECRET, $t);
            self::assertMatchesRegularExpression('/^\d{6}$/', $code);
        }
    }

    public function testGenerateSecretIs32Base32Chars(): void
    {
        $secret = TOTP::generateSecret();

        self::assertSame(32, strlen($secret));
        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $secret);
        self::assertNotSame($secret, TOTP::generateSecret());
    }

    public function testVerifyAcceptsCurrentCode(): void
    {
        $secret = TOTP::generateSecret();

        self::assertTrue(TOTP::verify($secret, TOTP::generate($secret)));
    }

    public function testVerifyIgnoresWhitespaceInCode(): void
    {
        $secret = TOTP::generateSecret();
        $code   = TOTP::generate($secret);

        self::assertTrue(TOTP::verify($secret, substr($code, 0, 3) . ' ' . substr($code, 3)));
    }

    public function testVerifyAcceptsAdjacentTimeStepsWithinWindow(): void
    {
        $secret = TOTP::generateSecret();
        $t      = intdiv(time(), 30);

        self::assertTrue(TOTP::verify($secret, TOTP::generate($secret, $t - 1)));
        self::assertTrue(TOTP::verify($secret, TOTP::generate($secret, $t + 1)));
    }

    public function testVerifyRejectsCodeOutsideWindow(): void
    {
        $secret = TOTP::generateSecret();
        $t      = intdiv(time(), 30);

        self::assertFalse(TOTP::verify($secret, TOTP::generate($secret, $t - 10)));
    }

    public function testDifferentSecretsProduceDifferentCodes(): void
    {
        $t = intdiv(time(), 30);

        self::assertNotSame(
            TOTP::generate(self::RFC_SECRET, $t),
            TOTP::generate('MZXW6YTBOI======MZXW6YTBOI======', $t)
        );
    }

    /**
     * @dataProvider invalidCodeProvider
     */
    public function testVerifyRejectsMalformedCodes(string $code): void
    {
        self::assertFalse(TOTP::verify(self::RFC_SECRET, $code));
    }

    public static function invalidCodeProvider(): array
    {
        return [
            'empty'      => [''],
            'too short'  => ['12345'],
            'too long'   => ['1234567'],
            'letters'    => ['abcdef'],
            'mixed'      => ['12a456'],
        ];
    }

    public function testGetQrUriContainsSecretAndIssuer(): void
    {
        $uri = TOTP::getQrUri('ABCDEFGHIJKLMNOP', 'user@example.com', 'MyIssuer');

        self::assertStringStartsWith('otpauth://totp/', $uri);
        self::assertStringContainsString(rawurlencode('MyIssuer:user@example.com'), $uri);
        self::assertStringContainsString('secret=ABCDEFGHIJKLMNOP', $uri);
        self::assertStringContainsString('issuer=MyIssuer', $uri);
        self::assertStringContainsString('digits=6', $uri);
        self::assertStringContainsString('period=30', $uri);
    }

    public function testGetQrUriDefaultsToAppNameIssuer(): void
    {
        $uri = TOTP::getQrUri('ABCDEFGHIJKLMNOP', 'user@example.com');

        self::assertStringContainsString('issuer=' . rawurlencode(APP_NAME), $uri);
    }
}
