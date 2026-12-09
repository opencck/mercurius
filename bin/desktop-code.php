<?php

declare(strict_types=1);

/**
 * Prints a one-time code that registers a desktop client of the owner: 10 minutes, spent once, only its hash is kept.
 * Access to the server already means power over the instance, so the code adds no new point of trust. With the code
 * come the address and the fingerprint of the server's device key — the client pins that key before it signs
 * anything, as the machine client does with --server-key. All three also come as one string to paste.
 *
 *   docker compose exec app php bin/desktop-code.php [member number]
 *
 * Without a number — the first owner of the agent. A number must be an owner too: codes for other members come
 * from the owner in a chat, with their own checks.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 */

use Dotenv\Dotenv;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\App\Machine\InstanceKey;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Infrastructure\Config\Config;
use OpenCCK\Infrastructure\Config\VaultSettings;
use OpenCCK\Infrastructure\Database\Database;
use OpenCCK\Infrastructure\Repository\PostgresMachineRepository;
use OpenCCK\Infrastructure\Repository\PostgresMemberRepository;
use OpenCCK\Infrastructure\Repository\PostgresSecretRepository;

require dirname(__DIR__) . '/vendor/autoload.php';

$root = dirname(__DIR__);
Dotenv::createImmutable($root)->safeLoad();
$env = array_merge($_ENV, getenv());
$config = Config::fromEnv($env);
$asked = $argv[1] ?? null;
if ($asked !== null && preg_match('/^[1-9][0-9]{0,9}$/', $asked) !== 1) {
    fwrite(STDERR, "usage: php bin/desktop-code.php [member number]\n");
    exit(2);
}
if ($config->appUrl === null) {
    fwrite(STDERR, "APP_URL is not set: desktop clients cannot connect\n");
    exit(1);
}
$db = Database::connect($config->postgres);
$agentOwner = null;
foreach ((new PostgresMemberRepository($db))->agentOwners() as $candidate) {
    if ($asked === null || $candidate->id === (int) $asked) {
        $agentOwner = $candidate;
        break;
    }
}
if ($agentOwner === null) {
    fwrite(STDERR, $asked === null ? "the agent has no owner yet\n" : "member {$asked} is not an owner of the agent\n");
    exit(1);
}
$vault = new Vault(new PostgresSecretRepository($db), VaultSettings::fromEnv($env)->key());
if (!$vault->enabled()) {
    fwrite(STDERR, "SECRETS_MASTER_KEY is not set: the server has no device key\n");
    exit(1);
}
$instanceKey = InstanceKey::load($vault, $agentOwner)->fingerprint();
try {
    $code = (new EnrollCode(new PostgresMachineRepository($db)))->issue($agentOwner->id, null, 'ws:p' . $agentOwner->id, null, Machine::ROLE_CHAT);
} catch (\OverflowException) {
    fwrite(STDERR, "too many live codes: wait until they expire\n");
    exit(1);
}
$invite = 'mdc1.' . rtrim(strtr(base64_encode(json_encode(['server' => $config->appUrl, 'key' => $instanceKey, 'code' => $code], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
echo "Desktop client sign-in for member {$agentOwner->id} (valid 10 minutes, once).\n"
    . "Paste this into the client:\n\n  {$invite}\n\n"
    . "Or enter by hand:\n  address     {$config->appUrl}\n  server key  {$instanceKey}\n  code        {$code}\n";
