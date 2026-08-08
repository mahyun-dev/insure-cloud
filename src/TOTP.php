<?php
/**
 * TOTP - RFC 6238 구현 (Google Authenticator 호환)
 * 외부 라이브러리 불필요
 */
class TOTP {
    private const DIGITS   = 6;
    private const PERIOD   = 30;
    private const WINDOW   = 1;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generateSecret(): string {
        $bytes  = random_bytes(20);
        $secret = '';
        $n      = strlen($bytes);
        for ($i = 0; $i < $n; $i += 5) {
            $chunk = array_values(array_map('ord', str_split(substr($bytes . "\0\0\0\0", $i, 5))));
            $secret .= self::ALPHABET[($chunk[0] >> 3) & 0x1f];
            $secret .= self::ALPHABET[(($chunk[0] & 0x07) << 2) | (($chunk[1] >> 6) & 0x03)];
            $secret .= self::ALPHABET[($chunk[1] >> 1) & 0x1f];
            $secret .= self::ALPHABET[(($chunk[1] & 0x01) << 4) | (($chunk[2] >> 4) & 0x0f)];
            $secret .= self::ALPHABET[(($chunk[2] & 0x0f) << 1) | (($chunk[3] >> 7) & 0x01)];
            $secret .= self::ALPHABET[($chunk[3] >> 2) & 0x1f];
            $secret .= self::ALPHABET[(($chunk[3] & 0x03) << 3) | (($chunk[4] >> 5) & 0x07)];
            $secret .= self::ALPHABET[$chunk[4] & 0x1f];
        }
        return substr($secret, 0, 32);
    }

    public static function verify(string $secret, string $code): bool {
        $code = preg_replace('/\s/', '', $code);
        if (!preg_match('/^\d{6}$/', $code)) return false;

        $t = (int) floor(time() / self::PERIOD);
        for ($i = -self::WINDOW; $i <= self::WINDOW; $i++) {
            if (hash_equals(self::generate($secret, $t + $i), $code)) return true;
        }
        return false;
    }

    public static function generate(string $secret, ?int $t = null): string {
        $t    = $t ?? (int) floor(time() / self::PERIOD);
        $key  = self::base32Decode($secret);
        $msg  = pack('N*', 0) . pack('N*', $t);
        $hash = hash_hmac('sha1', $msg, $key, true);
        $off  = ord($hash[19]) & 0x0f;
        $code = (
            ((ord($hash[$off])   & 0x7f) << 24) |
            ((ord($hash[$off+1]) & 0xff) << 16) |
            ((ord($hash[$off+2]) & 0xff) <<  8) |
             (ord($hash[$off+3]) & 0xff)
        ) % (10 ** self::DIGITS);
        return str_pad((string)$code, self::DIGITS, '0', STR_PAD_LEFT);
    }

    public static function getQrUri(string $secret, string $email, string $issuer = APP_NAME): string {
        $label = rawurlencode($issuer . ':' . $email);
        return "otpauth://totp/{$label}?secret={$secret}&issuer=" . rawurlencode($issuer) . '&digits=6&period=30';
    }

    private static function base32Decode(string $input): string {
        $input  = strtoupper($input);
        $output = '';
        $lookup = array_flip(str_split(self::ALPHABET));
        $buffer = 0;
        $bitsLeft = 0;
        foreach (str_split($input) as $c) {
            if (!isset($lookup[$c])) continue;
            $buffer   = ($buffer << 5) | $lookup[$c];
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $output   .= chr(($buffer >> $bitsLeft) & 0xff);
            }
        }
        return $output;
    }
}
