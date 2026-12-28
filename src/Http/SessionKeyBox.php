<?php
declare(strict_types=1);

namespace Darky\Http;

use Pillow\Crypto;

/**
 * Keeps the vault key out of the session file. The session stores it encrypted,
 * and the secret that opens it lives only in the visitor's cookie.
 */
final class SessionKeyBox
{
    public const COOKIE = 'darky_sk';

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    public static function open(array $session, string $secretHex): array
    {
        $sealed = $session['darky_key_sealed'] ?? null;
        unset($session['darky_key_sealed']);
        if (is_string($sealed)) {
            try {
                $session['darky_key'] = Crypto::decrypt((string) base64_decode($sealed, true), Crypto::keyFromHex($secretHex));
            } catch (\Throwable) {
                unset($session['darky_key']);
            }
        }
        return $session;
    }

    /**
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    public static function seal(array $session, string $secretHex): array
    {
        if (isset($session['darky_key'])) {
            $session['darky_key_sealed'] = base64_encode(Crypto::encrypt((string) $session['darky_key'], Crypto::keyFromHex($secretHex)));
            unset($session['darky_key']);
        }
        return $session;
    }

    public static function isValidSecret(string $secretHex): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $secretHex) === 1;
    }
}
