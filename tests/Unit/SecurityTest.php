<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SecurityTest extends TestCase
{
    private array $serverBackup;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        $_SESSION = [];
    }

    // ─── CSRF ─────────────────────────────────────────────────────
    public function testGenerateCsrfTokenCreatesHexTokenAndExpiry(): void
    {
        $_SESSION = [];

        $token = Security::generateCsrfToken();

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        self::assertSame($token, $_SESSION['csrf_token']);
        self::assertGreaterThan(time(), $_SESSION['csrf_expiry']);
    }

    public function testGenerateCsrfTokenReusesExistingSessionToken(): void
    {
        $_SESSION = ['csrf_token' => 'existing-token', 'csrf_expiry' => time() + 3600];

        self::assertSame('existing-token', Security::generateCsrfToken());
    }

    // ─── Rate Limiting ────────────────────────────────────────────
    /**
     * @requires extension pdo_mysql
     */
    public function testRateLimitPropagatesDatabaseConnectionFailure(): void
    {
        // rate_limits 테이블 오류는 무시되지만, DB 연결 실패는 500 처리를 위해 전파된다.
        $this->expectException(RuntimeException::class);

        Security::rateLimit('login', 10);
    }

    // ─── 입력 검증 ────────────────────────────────────────────────
    public function testSanitizeStringTrimsStripsTagsAndEscapes(): void
    {
        self::assertSame('홍길동', Security::sanitizeString('  <b>홍길동</b> '));
        self::assertSame('a &amp; b', Security::sanitizeString('a & b'));
        self::assertSame('&quot;q&quot;', Security::sanitizeString('"q"'));
        self::assertSame('alert(1)', Security::sanitizeString('<script>alert(1)</script>'));
    }

    public function testSanitizeStringTruncatesToMaxLengthUsingMultibyteBoundaries(): void
    {
        self::assertSame('가나다', Security::sanitizeString('가나다라마', 3));
        self::assertSame(255, mb_strlen(Security::sanitizeString(str_repeat('가', 300))));
    }

    /**
     * @dataProvider emailProvider
     */
    public function testValidateEmail(string $email, bool $expected): void
    {
        self::assertSame($expected, Security::validateEmail($email));
    }

    public static function emailProvider(): array
    {
        return [
            'simple'        => ['user@example.com', true],
            'subdomain'     => ['user.name+tag@mail.example.co.kr', true],
            'no at'         => ['userexample.com', false],
            'no domain'     => ['user@', false],
            'empty'         => ['', false],
            'spaces'        => ['user @example.com', false],
            'too long'      => [str_repeat('a', 250) . '@example.com', false],
        ];
    }

    public function testValidatePasswordAcceptsStrongPassword(): void
    {
        self::assertSame([], Security::validatePassword('abcd1234'));
    }

    public function testValidatePasswordRejectsShortPassword(): void
    {
        $errors = Security::validatePassword('ab1');

        self::assertContains('비밀번호는 8자 이상이어야 합니다.', $errors);
    }

    public function testValidatePasswordRequiresLetterAndDigit(): void
    {
        self::assertContains('영문자를 포함해야 합니다.', Security::validatePassword('12345678'));
        self::assertContains('숫자를 포함해야 합니다.', Security::validatePassword('abcdefgh'));
    }

    public function testValidatePasswordRejectsTooLongPassword(): void
    {
        $errors = Security::validatePassword(str_repeat('a1', 70));

        self::assertContains('비밀번호는 128자 이하여야 합니다.', $errors);
    }

    public function testValidatePasswordCollectsMultipleErrors(): void
    {
        self::assertCount(3, Security::validatePassword('!!!'));
    }

    /**
     * @dataProvider fileNameProvider
     */
    public function testValidateFileName(string $name, bool $expected): void
    {
        self::assertSame($expected, Security::validateFileName($name));
    }

    public static function fileNameProvider(): array
    {
        return [
            'normal'            => ['보장분석표_홍길동.pdf', true],
            'empty'             => ['', false],
            'too long'          => [str_repeat('a', 256), false],
            'parent traversal'  => ['../../etc/passwd', false],
            'dotdot only'       => ['a..b', false],
            'forward slash'     => ['dir/file.pdf', false],
            'back slash'        => ['dir\\file.pdf', false],
            'reserved con'      => ['CON', false],
            'reserved lower'    => ['nul', false],
            'reserved com1'     => ['COM1', false],
            'reserved with ext' => ['CON.txt', true],
        ];
    }

    // ─── 개인정보 마스킹 ──────────────────────────────────────────
    public function testMaskRrnKeepsBirthDateAndGenderDigit(): void
    {
        self::assertSame('900101-1******', Security::maskRRN('900101-1234567'));
        self::assertSame('고객 900101-2****** 님', Security::maskRRN('고객 900101-2345678 님'));
    }

    public function testMaskRrnLeavesNonRrnTextUnchanged(): void
    {
        self::assertSame('일반 텍스트 12345', Security::maskRRN('일반 텍스트 12345'));
    }

    public function testMaskPhoneHidesLastFourDigits(): void
    {
        self::assertSame('010-1234-****', Security::maskPhone('010-1234-5678'));
        self::assertSame('010-1234-****', Security::maskPhone('010.1234.5678'));
        self::assertSame('010-1234-****', Security::maskPhone('010 1234 5678'));
        self::assertSame('연락처 010-1234-**** 입니다', Security::maskPhone('연락처 010-1234-5678 입니다'));
    }

    public function testMaskEmailKeepsDomainAndHalfOfLocalPart(): void
    {
        self::assertSame('te**@example.com', Security::maskEmail('test@example.com'));
        self::assertSame('abc***@example.com', Security::maskEmail('abcdef@example.com'));
    }

    public function testMaskEmailHandlesVeryShortLocalPart(): void
    {
        self::assertSame('a**@b.com', Security::maskEmail('a@b.com'));
    }

    // ─── 유틸리티 ─────────────────────────────────────────────────
    public function testGetIpPrefersCloudflareHeader(): void
    {
        $_SERVER = [
            'HTTP_CF_CONNECTING_IP' => '203.0.113.7',
            'HTTP_X_FORWARDED_FOR'  => '198.51.100.1',
            'REMOTE_ADDR'           => '10.0.0.1',
        ];

        self::assertSame('203.0.113.7', Security::getIp());
    }

    public function testGetIpUsesFirstEntryOfForwardedForChain(): void
    {
        $_SERVER = ['HTTP_X_FORWARDED_FOR' => '198.51.100.1, 10.0.0.5', 'REMOTE_ADDR' => '10.0.0.1'];

        self::assertSame('198.51.100.1', Security::getIp());
    }

    public function testGetIpSkipsInvalidHeaderValues(): void
    {
        $_SERVER = ['HTTP_X_FORWARDED_FOR' => 'not-an-ip', 'REMOTE_ADDR' => '10.0.0.1'];

        self::assertSame('10.0.0.1', Security::getIp());
    }

    public function testGetIpFallsBackWhenNoHeaderIsPresent(): void
    {
        $_SERVER = [];

        self::assertSame('0.0.0.0', Security::getIp());
    }

    /**
     * @dataProvider byteProvider
     */
    public function testFormatBytes(int $bytes, string $expected): void
    {
        self::assertSame($expected, Security::formatBytes($bytes));
    }

    public static function byteProvider(): array
    {
        return [
            'zero'          => [0, '0B'],
            'bytes'         => [512, '512B'],
            'kb boundary'   => [1024, '1KB'],
            'kb'            => [1536, '1.5KB'],
            'mb boundary'   => [1048576, '1MB'],
            'mb'            => [200 * 1024 * 1024, '200MB'],
            'gb boundary'   => [1073741824, '1GB'],
            'gb'            => [5 * 1073741824, '5GB'],
        ];
    }

    public function testGenerateUuidReturnsUniqueVersion4Uuid(): void
    {
        $uuid = Security::generateUuid();

        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid
        );
        self::assertNotSame($uuid, Security::generateUuid());
    }

    public function testGenerateTokenLengthIsTwiceTheByteCount(): void
    {
        self::assertSame(64, strlen(Security::generateToken()));
        self::assertSame(128, strlen(Security::generateToken(64)));
        self::assertMatchesRegularExpression('/^[0-9a-f]+$/', Security::generateToken(8));
    }

    public function testHashPasswordProducesVerifiableBcryptHash(): void
    {
        $hash = Security::hashPassword('abcd1234');

        self::assertStringStartsWith('$2y$', $hash);
        self::assertTrue(Security::verifyPassword('abcd1234', $hash));
        self::assertFalse(Security::verifyPassword('wrong-password', $hash));
    }

    public function testHashPasswordIsSaltedDifferentlyEachTime(): void
    {
        self::assertNotSame(Security::hashPassword('abcd1234'), Security::hashPassword('abcd1234'));
    }

    public function testBuildStoragePathIsScopedPerUserAndDeterministic(): void
    {
        $path = Security::buildStoragePath(7, 'uuid-value', 'pdf');

        self::assertStringStartsWith(UPLOAD_DIR . '7/', $path);
        self::assertStringEndsWith('/uuid-value.pdf', $path);
        self::assertSame($path, Security::buildStoragePath(7, 'uuid-value', 'pdf'));
        self::assertMatchesRegularExpression('#/[0-9a-f]{8}/#', $path);
    }

    public function testBuildStoragePathDiffersBetweenUsers(): void
    {
        self::assertNotSame(
            Security::buildStoragePath(7, 'uuid-value', 'pdf'),
            Security::buildStoragePath(8, 'uuid-value', 'pdf')
        );
    }

    // ─── 업로드 검증 ──────────────────────────────────────────────
    public function testValidateFileUploadAcceptsAllowedFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'ic-upload');
        file_put_contents($tmp, "고객 메모 내용\n");

        try {
            Security::validateFileUpload([
                'name'     => '메모.txt',
                'type'     => 'text/plain',
                'tmp_name' => $tmp,
                'error'    => UPLOAD_ERR_OK,
                'size'     => filesize($tmp),
            ]);
            $this->addToAssertionCount(1); // Response 를 통한 종료가 발생하지 않음
        } finally {
            unlink($tmp);
        }
    }

    /**
     * xlsx 는 실제 내용이 zip 으로 감지되므로 확장자별 예외 목록으로 허용된다.
     *
     * @dataProvider extensionMimeProvider
     */
    public function testIsMimeAllowedForExtension(string $ext, string $mime, bool $expected): void
    {
        $method = new ReflectionMethod(Security::class, 'isMimeAllowedForExtension');
        $method->setAccessible(true);

        self::assertSame($expected, $method->invoke(null, $ext, $mime));
    }

    public static function extensionMimeProvider(): array
    {
        return [
            'xlsx as zip'            => ['xlsx', 'application/zip', true],
            'xlsx as octet-stream'   => ['xlsx', 'application/octet-stream', true],
            'xls as octet-stream'    => ['xls', 'application/octet-stream', true],
            'm4a as audio/mp4'       => ['m4a', 'audio/mp4', true],
            'xlsx as text/plain'     => ['xlsx', 'text/plain', false],
            'unlisted extension'     => ['pdf', 'application/pdf', false],
        ];
    }
}
