<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Machine\ServerKey;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства — the server's key of machines is its own secret
 */
final class ServerKeyTest extends AsyncTestCase {
    public function testTheKeyIsMadeOnceAndKeptApartFromTheKeyOfTheNetwork(): void {
        $owner = (new AgentStack(new ScriptedLlm([])))->principals->ensureOwner('telegram', '7', 'Owner');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));

        $first = ServerKey::load($vault, $owner);
        $again = ServerKey::load($vault, $owner);

        self::assertSame($first->fingerprint(), $again->fingerprint());
        self::assertNotNull($vault->reveal(ServerKey::VAULT_NAME, $owner));
        self::assertSame('device-server-key', ServerKey::VAULT_NAME);
        self::assertNull($vault->reveal('a2a-identity-key', $owner), 'the key of the network is not touched');
    }
}
