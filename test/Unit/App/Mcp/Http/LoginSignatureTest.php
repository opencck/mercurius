<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Mcp\Http;

use Mercurius\Peer\AgentIdentity;
use OpenCCK\App\Mcp\Http\LoginSignature;
use PHPUnit\Framework\TestCase;

/**
 * WebCrypto signs ECDSA as r||s; OpenSSL checks DER.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 */
final class LoginSignatureTest extends TestCase {
    public function testARawSignatureBecomesDerThatOpenSslChecks(): void {
        $key = AgentIdentity::generate();
        $data = LoginSignature::data('n1', 'https://agent.example.com', 'mcp-c1');
        $der = (string) base64_decode($key->sign($data), true);
        // r||s out of the DER signature of OpenSSL, the way a browser gives it
        $at = 2;
        $raw = '';
        for ($i = 0; $i < 2; $i++) {
            $length = ord($der[$at + 1]);
            $raw .= str_pad(ltrim(substr($der, $at + 2, $length), "\0"), 32, "\0", STR_PAD_LEFT);
            $at += 2 + $length;
        }

        $back = LoginSignature::der($raw);

        self::assertNotNull($back);
        self::assertTrue(AgentIdentity::verify($key->publicKey, $data, base64_encode($back)));
        self::assertSame("a2a-mcp-login\nn1\nhttps://agent.example.com\nmcp-c1", $data);
    }

    public function testASignatureOfAnotherLengthIsNone(): void {
        self::assertNull(LoginSignature::der(str_repeat('a', 63)));
        self::assertNull(LoginSignature::der(''));
    }

    public function testHighBitsAndLeadingZerosAreEncodedAsDerWants(): void {
        $der = LoginSignature::der(str_repeat("\x80", 32) . "\0\0" . str_repeat("\x01", 30));

        self::assertSame("\x30\x43\x02\x21\x00" . str_repeat("\x80", 32) . "\x02\x1e" . str_repeat("\x01", 30), $der);
    }
}
