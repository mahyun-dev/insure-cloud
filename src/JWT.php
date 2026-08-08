<?php
/**
 * JWT - HS256 구현 (외부 라이브러리 불필요)
 */
class JWT {

    public static function encode(array $payload, int $expiry = 0): string {
        $header = self::base64url(['alg' => 'HS256', 'typ' => 'JWT']);
        if ($expiry > 0) {
            $payload['exp'] = time() + $expiry;
        }
        $payload['iat'] = time();
        $body = self::base64url($payload);
        $sig = hash_hmac('sha256', "$header.$body", JWT_SECRET, true);
        return "$header.$body." . self::b64url(base64_encode($sig));
    }

    public static function decode(string $token): ?array {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return null;

        [$headerB64, $bodyB64, $sigB64] = $parts;

        $expected = hash_hmac('sha256', "$headerB64.$bodyB64", JWT_SECRET, true);
        $provided  = base64_decode(self::b64decode($sigB64));
        if (!hash_equals($expected, $provided)) return null;

        $payload = json_decode(base64_decode(self::b64decode($bodyB64)), true);
        if (!$payload) return null;

        if (isset($payload['exp']) && $payload['exp'] < time()) return null;

        return $payload;
    }

    public static function getPayloadWithoutVerify(string $token): ?array {
        $parts = explode('.', $token);
        if (count($parts) !== 3) return null;
        $payload = json_decode(base64_decode(self::b64decode($parts[1])), true);
        return $payload ?: null;
    }

    private static function base64url(array $data): string {
        return self::b64url(base64_encode(json_encode($data, JSON_UNESCAPED_UNICODE)));
    }

    private static function b64url(string $input): string {
        return rtrim(strtr($input, '+/', '-_'), '=');
    }

    private static function b64decode(string $input): string {
        return strtr($input, '-_', '+/') . str_repeat('=', (4 - strlen($input) % 4) % 4);
    }
}
