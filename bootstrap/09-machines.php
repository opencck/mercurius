<?php

declare(strict_types=1);

/**
 * Machines of users: the registry, the live connections, the entrance /connect/ws, the tools and the cards.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use OpenCCK\App\Machine\ConnectRelease;
use OpenCCK\App\Machine\DeviceEntrance;
use OpenCCK\App\Machine\EnrollCodes;
use OpenCCK\App\Machine\HandshakeLimiter;
use OpenCCK\App\Machine\MachineCards;
use OpenCCK\App\Machine\MachineCommands;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\ServerKey;
use OpenCCK\Infrastructure\Repository\PostgresMachineRepository;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\App\Service\OwnersChannel $channel
 * @var OpenCCK\Infrastructure\Repository\PostgresCommandAuditRepository $commandAudit
 * @var OpenCCK\CommandPolicy\SshCommandClassifier $sshClassifier
 * @var OpenCCK\Infrastructure\Config\Config $config
 * @var OpenCCK\Domain\Entity\Member $configOwner
 * @var OpenCCK\Infrastructure\Repository\PostgresConversationRepository $conversations
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var string $homeChannel
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Service\OwnerDirectory $ownerDirectory
 * @var OpenCCK\Infrastructure\Sandbox\HttpSandboxClient|null $sandbox
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $principals
 * @var OpenCCK\App\Agent\Tool\ToolRegistry $tools
 * @var OpenCCK\App\Vault\Vault $vault
 */

$machineRepository = new PostgresMachineRepository($db);
$machineHub = new MachineHub();
$machineCards = new MachineCards($machineRepository, $machineHub, $principals, $channel, $ownerDirectory, $logger);
$machineCommands = new MachineCommands($machineRepository, $machineHub);
$enrollCodes = new EnrollCodes($machineRepository);
$devicePolicy = new \Mercurius\Device\Policy();

// spec: brief/connections.md#регистрация-машины — the entrance is there only with the agent's address (the audience of
//       the signatures) and the vault (the server's key lives there); otherwise the tool and self_info say why
$machineServerKey = null;
/** @var string|null $machinesOff why machines cannot connect; null — they can */
$machinesOff = match (true) {
    $config->appUrl === null || $config->appUrl === '' => 'APP_URL',
    !$vault->enabled() => 'SECRETS_KEY',
    default => null,
};
if ($machinesOff === null) {
    try {
        $machineServerKey = ServerKey::load($vault, $ownerDirectory->principal() ?? $configOwner);
    } catch (\Throwable $e) {
        $machinesOff = 'SECRETS_KEY';
        $logger->warning('The key of the machine entrance is not available', ['error' => $e::class]);
    }
}
// spec: brief/connections.md#автозапуск-обновление-и-подпись — the client is pinned in this repository, not fetched
$connectRelease = ConnectRelease::fromFile(PATH_ROOT . '/clients/connect.json');
if ($connectRelease === null) {
    $logger->warning('clients/connect.json is missing or broken: machines cannot be connected');
    // no command to give: self_info and doctor say so instead of «on»
    $machinesOff ??= 'clients/connect.json';
}

$deviceHandler = null;
if ($machineServerKey !== null && $config->appUrl !== null) {
    $deviceEntrance = new DeviceEntrance(
        $machineRepository,
        $enrollCodes,
        $machineHub,
        $machineServerKey,
        \Mercurius\Device\Handshake::audience($config->appUrl),
        $devicePolicy,
        static fn(int $id): bool => $principals->find($id)?->isOwner() ?? false,
        $machineCards->pending(...),
        $machineCards->enrolled(...),
        $logger,
    );
    $deviceHandler = new \OpenCCK\Infrastructure\API\Handler\DeviceSocketHandler($deviceEntrance, $machineHub, new HandshakeLimiter(), $devicePolicy, $logger);
}

if ($connectRelease !== null) {
    $tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineConnectTool(
        $enrollCodes,
        $conversations,
        $principals,
        $channel,
        $homeChannel,
        $config->appUrl,
        $machineServerKey?->fingerprint(),
        $connectRelease,
    ));
}
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachinesTool($machineRepository, $machineHub));
// spec: brief/connections.md#команды-на-машине — bash with the policy of SSH (and its rules the owner took off), CMD and
//       PowerShell with their own
$machineConsole = new \OpenCCK\App\Machine\MachineConsole($machineRepository, $machineHub, $commandAudit, $sshClassifier, new \OpenCCK\CommandPolicy\CmdCommandClassifier(), new \OpenCCK\CommandPolicy\PowerShellCommandClassifier(), $logger);
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineRunTool($machineConsole, $machineRepository, $machineHub, $principals));
// spec: brief/connections.md#файлы-машины — files between a machine and the sandbox folder, up to MACHINE_FILE_MAX_MB
$machineFileMax = max(1, min(4096, (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MACHINE_FILE_MAX_MB') ?? 256))) << 20;
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineFileTool(
    new \OpenCCK\App\Machine\MachineFiles($machineHub, $logger, $machineFileMax),
    new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub),
    $machineRepository,
    $machineHub,
    $principals,
    $commandAudit,
    $sandbox,
    $logger,
));
