<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Machine\InstanceKey;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemorySecretRepository;
use OpenCCK\Test\Support\ScriptedLlm;

/**
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства — the server's key of machines is its own secret
 */
final class ServerKeyTest extends AsyncTestCase {
    public function testTheKeyIsMadeOnceAndKeptApartFromTheKeyOfTheNetwork(): void {
        $agentOwner = (new AgentStack(new ScriptedLlm([])))->members->ensureAgentOwner('telegram', '7', 'Owner');
        $vault = new Vault(new InMemorySecretRepository(), random_bytes(32));

        $first = InstanceKey::load($vault, $agentOwner);
        $again = InstanceKey::load($vault, $agentOwner);

        self::assertSame($first->fingerprint(), $again->fingerprint());
        self::assertNotNull($vault->reveal(InstanceKey::VAULT_NAME, $agentOwner));
        self::assertSame('device-server-key', InstanceKey::VAULT_NAME);
        self::assertNull($vault->reveal('a2a-identity-key', $agentOwner), 'the key of the network is not touched');
    }
}
