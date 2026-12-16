<?php
declare(strict_types=1);

namespace Trademinator\Client\M6;

use RuntimeException;

/** RFC 6238, six digits, SHA-1, 30 second steps and a 160-bit Base32 seed. */
final class Totp
{
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function generate(): string
    {
        $seed = '';
        for ($i = 0; $i < 32; ++$i) { $seed .= self::ALPHABET[random_int(0, 31)]; }
        return $seed;
    }

    /** Bind an encrypted seed to the password, separately from its login hash. */
    public static function seal(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $seed): string
    {
        self::requireSodium();
        $salt = random_bytes(SODIUM_CRYPTO_PWHASH_SALTBYTES);
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $key = self::derive($password, $salt);
        return base64_encode($salt.$nonce.sodium_crypto_secretbox($seed, $nonce, $key));
    }

    public static function open(#[\SensitiveParameter] string $password, #[\SensitiveParameter] string $sealed): string
    {
        self::requireSodium();
        $bytes = base64_decode($sealed, true);
        $offset = SODIUM_CRYPTO_PWHASH_SALTBYTES;
        $size = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        if ($bytes === false || strlen($bytes) !== $offset + $size + 32 + SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw new RuntimeException('authentication_unavailable');
        }
        $key = self::derive($password, substr($bytes, 0, $offset));
        $seed = sodium_crypto_secretbox_open(substr($bytes, $offset + $size), substr($bytes, $offset, $size), $key);
        if ($seed === false) { throw new RuntimeException('authentication_unavailable'); }
        return $seed;
    }

    private static function derive(#[\SensitiveParameter] string $password, string $salt): string
    {
        return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETBOX_KEYBYTES, $password, $salt,
            2, 19456 * 1024, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }

    public static function requireSodium(): void
    {
        if (!extension_loaded('sodium')) { throw new RuntimeException('TOTP requires the PHP sodium extension.'); }
    }

    /** Return the matching time step only once, allowing one step of clock skew. */
    public static function match(#[\SensitiveParameter] string $seed, #[\SensitiveParameter] string $code, int $now, int $last): ?int
    {
        if (!preg_match('/^[A-Z2-7]{32}$/D', $seed)) { throw new RuntimeException('authentication_unavailable'); }
        if (!preg_match('/^[0-9]{6}$/D', $code)) { return null; }
        $bits = '';
        foreach (str_split($seed) as $digit) {
            $bits .= sprintf('%05b', strpos(self::ALPHABET, $digit));
        }
        $key = '';
        foreach (str_split($bits, 8) as $byte) { $key .= chr(bindec($byte)); }

        $step = intdiv($now, 30);
        $matched = null;
        for ($i = $step - 1; $i <= $step + 1; ++$i) {
            $hash = hash_hmac('sha1', pack('J', $i), $key, true);
            $value = unpack('N', $hash, ord($hash[19]) & 15)[1] & 0x7fffffff;
            if (hash_equals(sprintf('%06d', $value % 1000000), $code) && $i > $last) {
                $matched = $i;
            }
        }
        return $matched;
    }
}
