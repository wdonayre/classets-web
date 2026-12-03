<?php

namespace App\Services;

/**
 * The server's ed25519 key for direct-sync tickets. Derived from APP_KEY, so it needs no storage
 * and stays the same across releases; changing APP_KEY changes it (devices pick the new public
 * key up on their next hello, old tickets simply stop working).
 */
class DirectKey
{
    private static function keypair(): string
    {
        $seed = hash_hmac('sha256', 'classets-direct-ticket-v1', (string) config('app.key'), true);

        return sodium_crypto_sign_seed_keypair($seed);
    }

    public static function publicB64(): string
    {
        return base64_encode(sodium_crypto_sign_publickey(self::keypair()));
    }

    /** base64 of the raw message, and base64 of its detached signature. */
    public static function sign(array $payload): array
    {
        $msg = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $sig = sodium_crypto_sign_detached($msg, sodium_crypto_sign_secretkey(self::keypair()));

        return ['ticket' => base64_encode($msg), 'sig' => base64_encode($sig)];
    }
}
