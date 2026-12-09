<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Mercurius\Device\DeviceKey;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;

/**
 * The key the server proves itself with to machines: its own secret, apart from the key of the network of agents, so
 * a signature in one protocol never serves the other. Made on the first start, kept in the vault; its fingerprint
 * goes into every connect command, and machines pin it.
 *
 * spec: brief/connections.md#рукопожатие-и-опознание-устройства
 */
final class InstanceKey {
    public const VAULT_NAME = 'device-server-key';

    public static function load(Vault $vault, Member $agentOwner): DeviceKey {
        $pem = $vault->reveal(self::VAULT_NAME, $agentOwner);
        if ($pem === null) {
            $pem = DeviceKey::generate()->privatePem();
            $vault->put(self::VAULT_NAME, 'private_key', $pem, $agentOwner);
        }
        return DeviceKey::fromPem($pem);
    }
}
