<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Mercurius\Peer\AgentIdentity;

/** What a browser gives for a key and a signature: base64 of the SPKI and of r||s (not DER). */
final class WebCryptoSignature {
    public static function raw(AgentIdentity $key, string $data): string {
        $der = (string) base64_decode($key->sign($data), true);
        $at = 2;
        $parts = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$at + 1]);
            $parts .= str_pad(ltrim(substr($der, $at + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $at += 2 + $length;
        }
        return base64_encode($parts);
    }

    public static function spki(AgentIdentity $key): string {
        return (string) preg_replace('~-----[^-]+-----|\s+~', '', $key->publicKey);
    }
}
