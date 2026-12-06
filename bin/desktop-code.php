<?php

declare(strict_types=1);

/**
 * Prints a one-time code that registers a desktop client of the owner: 10 minutes, spent once, only its hash is kept.
 * Access to the server already means power over the instance, so the code adds no new point of trust. With the code
 * come the address and the fingerprint of the server's device key — the client pins that key before it signs
 * anything, as the machine client does with --server-key. All three also come as one string to paste.
 *
 *   docker compose exec app php bin/desktop-code.php [participant number]
 *
 * Without a number — the first owner of the agent. A number must be an owner too: codes for other participants come
 * from the owner in a chat, with their own checks.
 *
 * spec: brief/connections.md#вход-клиента-без-мессенджеров
 */

use Dotenv\Dotenv;
use OpenCCK\App\Machine\EnrollCodes;
use OpenCCK\App\Machine\ServerKey;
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
    fwrite(STDERR, "usage: php bin/desktop-code.php [participant number]\n");
    exit(2);
}
if ($config->appUrl === null) {
    fwrite(STDERR, "APP_URL is not set: desktop clients cannot connect\n");
    exit(1);
}
$db = Database::connect($config->postgres);
$owner = null;
foreach ((new PostgresMemberRepository($db))->owners() as $candidate) {
    if ($asked === null || $candidate->id === (int) $asked) {
        $owner = $candidate;
        break;
    }
}
if ($owner === null) {
    fwrite(STDERR, $asked === null ? "the agent has no owner yet\n" : "participant {$asked} is not an owner of the agent\n");
    exit(1);
}
$vault = new Vault(new PostgresSecretRepository($db), VaultSettings::fromEnv($env)->key());
if (!$vault->enabled()) {
    fwrite(STDERR, "SECRETS_KEY is not set: the server has no device key\n");
    exit(1);
}
$serverKey = ServerKey::load($vault, $owner)->fingerprint();
try {
    $code = (new EnrollCodes(new PostgresMachineRepository($db)))->issue($owner->id, null, 'ws:p' . $owner->id, null, Machine::ROLE_CHAT);
} catch (\OverflowException) {
    fwrite(STDERR, "too many live codes: wait until they expire\n");
    exit(1);
}
$invite = 'mdc1.' . rtrim(strtr(base64_encode(json_encode(['server' => $config->appUrl, 'key' => $serverKey, 'code' => $code], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)), '+/', '-_'), '=');
echo "Desktop client sign-in for participant {$owner->id} (valid 10 minutes, once).\n"
    . "Paste this into the client:\n\n  {$invite}\n\n"
    . "Or enter by hand:\n  address     {$config->appUrl}\n  server key  {$serverKey}\n  code        {$code}\n";
