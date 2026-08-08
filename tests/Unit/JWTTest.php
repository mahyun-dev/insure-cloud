<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class JWTTest extends TestCase
{
    public function testEncodeProducesThreeBase64UrlSegments(): void
    {
        $token = JWT::encode(['sub' => '1']);

        $parts = explode('.', $token);
        self::assertCount(3, $parts);
        foreach ($parts as $part) {
            self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $part);
        }

        $header = json_decode(base64_decode(strtr($parts[0], '-_', '+/')), true);
        self::assertSame(['alg' => 'HS256', 'typ' => 'JWT'], $header);
    }

    public function testDecodeReturnsOriginalPayloadWithIssuedAt(): void
    {
        $token   = JWT::encode(['sub' => '42', 'email' => 'a@b.com', 'role' => 'admin']);
        $payload = JWT::decode($token);

        self::assertIsArray($payload);
        self::assertSame('42', $payload['sub']);
        self::assertSame('a@b.com', $payload['email']);
        self::assertSame('admin', $payload['role']);
        self::assertArrayHasKey('iat', $payload);
        self::assertArrayNotHasKey('exp', $payload);
    }

    public function testEncodeWithExpiryAddsExpClaim(): void
    {
        $before  = time();
        $payload = JWT::decode(JWT::encode(['sub' => '1'], 900));

        self::assertIsArray($payload);
        self::assertGreaterThanOrEqual($before + 900, $payload['exp']);
        self::assertLessThanOrEqual(time() + 900, $payload['exp']);
    }

    public function testDecodeRejectsExpiredToken(): void
    {
        // 만료 시각을 과거로 직접 서명한 토큰
        self::assertNull(JWT::decode(self::sign(['sub' => '1', 'exp' => time() - 1])));
    }

    public function testDecodeAcceptsTokenExpiringInTheFuture(): void
    {
        self::assertIsArray(JWT::decode(self::sign(['sub' => '1', 'exp' => time() + 60])));
    }

    public function testDecodeRejectsTamperedPayload(): void
    {
        $token = JWT::encode(['sub' => '1', 'role' => 'user']);
        [$header, , $sig] = explode('.', $token);

        $forgedBody = rtrim(strtr(base64_encode(json_encode(['sub' => '1', 'role' => 'admin'])), '+/', '-_'), '=');

        self::assertNull(JWT::decode("$header.$forgedBody.$sig"));
    }

    public function testDecodeRejectsTokenSignedWithAnotherSecret(): void
    {
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $body   = rtrim(strtr(base64_encode(json_encode(['sub' => '1'])), '+/', '-_'), '=');
        $sig    = hash_hmac('sha256', "$header.$body", 'some-other-secret', true);
        $sigB64 = rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');

        self::assertNull(JWT::decode("$header.$body.$sigB64"));
    }

    /**
     * @dataProvider malformedTokenProvider
     */
    public function testDecodeRejectsMalformedTokens(string $token): void
    {
        self::assertNull(JWT::decode($token));
    }

    public static function malformedTokenProvider(): array
    {
        return [
            'empty'         => [''],
            'one segment'   => ['abc'],
            'two segments'  => ['abc.def'],
            'four segments' => ['a.b.c.d'],
        ];
    }

    public function testDecodeRejectsValidSignatureWithNonJsonBody(): void
    {
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $body   = rtrim(strtr(base64_encode('not-json'), '+/', '-_'), '=');
        $sig    = hash_hmac('sha256', "$header.$body", JWT_SECRET, true);
        $sigB64 = rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');

        self::assertNull(JWT::decode("$header.$body.$sigB64"));
    }

    public function testGetPayloadWithoutVerifyReadsClaimsOfUnverifiedToken(): void
    {
        $token = JWT::encode(['sub' => '7', 'email' => 'x@y.z']);
        [$header, $body] = explode('.', $token);

        $payload = JWT::getPayloadWithoutVerify("$header.$body.invalidsignature");

        self::assertSame('7', $payload['sub']);
        self::assertSame('x@y.z', $payload['email']);
    }

    public function testGetPayloadWithoutVerifyReturnsNullForMalformedToken(): void
    {
        self::assertNull(JWT::getPayloadWithoutVerify('only.two'));
        self::assertNull(JWT::getPayloadWithoutVerify('a.b.c'));
    }

    public function testUnicodePayloadSurvivesRoundTrip(): void
    {
        $payload = JWT::decode(JWT::encode(['name' => '홍길동']));

        self::assertSame('홍길동', $payload['name']);
    }

    /** 프로덕션 코드와 동일한 방식으로 임의 payload 를 서명한다. */
    private static function sign(array $payload): string
    {
        $header = rtrim(strtr(base64_encode(json_encode(['alg' => 'HS256', 'typ' => 'JWT'])), '+/', '-_'), '=');
        $body   = rtrim(strtr(base64_encode(json_encode($payload, JSON_UNESCAPED_UNICODE)), '+/', '-_'), '=');
        $sig    = hash_hmac('sha256', "$header.$body", JWT_SECRET, true);

        return "$header.$body." . rtrim(strtr(base64_encode($sig), '+/', '-_'), '=');
    }
}
