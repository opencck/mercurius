<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp\Http;

/**
 * What the sign-in page signs with the key of the agent, and the signature of WebCrypto (r||s) turned into the DER
 * OpenSSL checks. The string names the instance and the client: a signature made for one is no good at another.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 */
final class LoginSignature {
    public static function data(string $nonce, string $base, string $clientId): string {
        return "a2a-mcp-login\n{$nonce}\n{$base}\n{$clientId}";
    }

    /** DER of a P-256 signature of 64 bytes r||s; null when it is not 64 bytes. */
    public static function der(string $raw): ?string {
        if (strlen($raw) !== 64) {
            return null;
        }
        $body = self::integer(substr($raw, 0, 32)) . self::integer(substr($raw, 32));
        return "\x30" . chr(strlen($body)) . $body;
    }

    private static function integer(string $bytes): string {
        $bytes = ltrim($bytes, "\0");
        if ($bytes === '' || ord($bytes[0]) >= 0x80) {
            $bytes = "\0" . $bytes;
        }
        return "\x02" . chr(strlen($bytes)) . $bytes;
    }
}
