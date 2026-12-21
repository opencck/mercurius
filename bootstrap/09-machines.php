<?php

declare(strict_types=1);

/**
 * Machines of users: the registry, the live connections, the entrance /connect/ws, the tools and the cards.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use OpenCCK\App\Machine\ConnectRelease;
use OpenCCK\App\Machine\DeviceEndpoint;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\App\Machine\HandshakeLimiter;
use OpenCCK\App\Machine\MachineCards;
use OpenCCK\App\Machine\MachineCommands;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\InstanceKey;
use OpenCCK\Infrastructure\Repository\PostgresMachineRepository;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\App\Service\AgentOwnersBroadcast $messenger
 * @var OpenCCK\Infrastructure\Repository\PostgresCommandAuditRepository $commandAudit
 * @var OpenCCK\Infrastructure\Repository\PostgresProjectRepository $projectRepository
 * @var OpenCCK\CommandPolicy\SshCommandClassifier $sshClassifier
 * @var OpenCCK\Infrastructure\Config\Config $config
 * @var OpenCCK\Domain\Entity\Member $configAgentOwner
 * @var OpenCCK\Infrastructure\Repository\PostgresConversationRepository $conversations
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var string $homeMessenger
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 * @var OpenCCK\Infrastructure\Sandbox\HttpSandboxClient|null $sandbox
 * @var OpenCCK\Infrastructure\Media\MediaModels $mediaModels
 * @var OpenCCK\App\Agent\Media\MediaPrefs $mediaPrefs
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $members
 * @var OpenCCK\App\Agent\Tool\ToolRegistry $tools
 * @var OpenCCK\App\Vault\Vault $vault
 * @var OpenCCK\App\Agent\RunQueue $runQueue
 * @var OpenCCK\App\Skill\SkillLibrary $skillLibrary
 * @var OpenCCK\App\Agent\Tool\Skills\SkillSaveTool $skillSaveTool
 */

$machineRepository = new PostgresMachineRepository($db);
$machineHub = new MachineHub();
$machineCards = new MachineCards($machineRepository, $machineHub, $members, $messenger, $agentOwnerDirectory, $logger);
// spec: brief/client-app.md#вход-в-клиентское-приложение — a new device of the client app is told in the messenger too
$machineCards->useHome($homeMessenger);
$machineCommands = new MachineCommands($machineRepository, $machineHub);
$enrollCode = new EnrollCode($machineRepository);
$linkParams = new \Mercurius\Device\LinkParams();

// spec: brief/connections.md#регистрация-машины — the entrance is there only with the agent's address (the audience of
//       the signatures) and the vault (the server's key lives there); otherwise the tool and self_info say why
$machineServerKey = null;
/** @var string|null $machinesOff why machines cannot connect; null — they can */
$machinesOff = match (true) {
    $config->appUrl === null || $config->appUrl === '' => 'APP_URL',
    !$vault->enabled() => 'SECRETS_MASTER_KEY',
    default => null,
};
if ($machinesOff === null) {
    try {
        $machineServerKey = InstanceKey::load($vault, $agentOwnerDirectory->member() ?? $configAgentOwner);
    } catch (\Throwable $e) {
        $machinesOff = 'SECRETS_MASTER_KEY';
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

// spec: brief/skills-mcp.md#раскрытие-по-проводу — the skills of the folders of machines, read by the server itself
$machineFiles = new \OpenCCK\App\Machine\MachineFiles($machineHub, $logger);
$machineSkillList = new \OpenCCK\Infrastructure\Repository\PostgresMachineSkillRepository($db);
$machineSkills = new \OpenCCK\App\Machine\MachineSkills($machineSkillList, $machineRepository, $machineHub, $machineFiles, $logger);
$machineCards->useOnActive($machineSkills->soon(...));
// spec: brief/skills-mcp.md#согласие-и-проверка — the holder of a machine says yes to the skills of a folder once
// spec: brief/skills-mcp.md#запись-скиллов-на-машину — skill_save writes into the skills of a machine folder
$skillSaveTool->useMachines(new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub), $machineSkills, $machineRepository, $members);
$machineSkillCards = new \OpenCCK\App\Machine\MachineSkillCards($machineSkills, $machineRepository, $members, $messenger, $homeMessenger, $logger);
$machineSkills->useConsent($machineSkillCards->ask(...), $machineSkillCards->changed(...));
// spec: brief/skills-mcp.md#места-и-порядок — the skills of the machines a run reaches join its catalog
$skillLibrary->useMachines($machineSkillList, $machineSkills, static fn(\OpenCCK\Domain\Entity\Member $member, ?\OpenCCK\Domain\Project\Project $project): array => array_values(array_filter(
    $machineRepository->inContext($member->id, $project?->id),
    static fn(\OpenCCK\Domain\Machine\Machine $m): bool => $m->status === \OpenCCK\Domain\Machine\Machine::ACTIVE && $machineHub->online($m->id),
)));

$deviceHandler = null;
// spec: brief/connections.md#клиент-как-мессенджер-и-устройство — desktop clients (role "chat"); the gateway comes in 11-http
$deviceChat = new \OpenCCK\App\Machine\DeviceChat($members, $machineRepository, $logger);
if ($machineServerKey !== null && $config->appUrl !== null) {
    $deviceEndpoint = new DeviceEndpoint(
        $machineRepository,
        $enrollCode,
        $machineHub,
        $machineServerKey,
        \Mercurius\Device\Handshake::audience($config->appUrl),
        $linkParams,
        static fn(int $id): bool => $members->find($id)?->isAgentOwner() ?? false,
        $machineCards->pending(...),
        $machineCards->enrolled(...),
        $logger,
        release: $connectRelease,
        chat: $deviceChat,
        machineHandler: $machineSkills->handler(...),
    );
    $deviceHandler = new \OpenCCK\Infrastructure\API\Handler\DeviceSocketHandler($deviceEndpoint, $machineHub, new HandshakeLimiter(), $linkParams, $logger, chat: $deviceChat, onMachine: $machineSkills->soon(...));
}

// spec: brief/connections.md#сеть-через-машину — the SOCKS5 door of the sandbox to the network of machines, with
//       credentials only; it listens while machines can connect
$machineNet = new \OpenCCK\Infrastructure\Repository\PostgresMachineNetRepository($db);
$machineDoorHost = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MACHINE_DOOR_HOST') ?? 'app';
$machineDoorPort = max(1, min(65535, (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'MACHINE_DOOR_PORT') ?? 1081)));
$machineDoor = null;
if ($deviceHandler !== null) {
    $machineDoor = new \OpenCCK\App\Machine\MachineDoor($machineNet, $machineRepository, $machineHub, $members, $commandAudit, $logger, \OpenCCK\App\Machine\MachineDoor::projectMembership($projectRepository, $members));
    try {
        $machineDoor->listen('0.0.0.0:' . $machineDoorPort);
    } catch (\Throwable $e) {
        $logger->warning('The machine door did not open', ['port' => $machineDoorPort, 'error' => $e::class]);
        $machineDoor = null;
    }
}

if ($connectRelease !== null) {
    $tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineConnectTool(
        $enrollCode,
        $conversations,
        $members,
        $messenger,
        $homeMessenger,
        $config->appUrl,
        $machineServerKey?->fingerprint(),
        $connectRelease,
    ));
}
$machinesTool = new \OpenCCK\App\Agent\Tool\Machines\MachinesTool($machineRepository, $machineHub);
// spec: brief/connections.md#наблюдаемость-машин — the owner of the agent sees every machine and device with its holder
$machinesTool->useHolders($machineCards->holder(...));
$tools->register($machinesTool);
// spec: brief/connections.md#рабочий-каталог-машины — a run hears of the machines it can work on and their folders
$machineRunContext = new \OpenCCK\App\Machine\MachineRunContext($machineRepository, $machineHub);
$runQueue->useMachines($machineRunContext->text(...));
// spec: brief/skills-mcp.md#раскрытие-по-проводу — the skills of a machine come with the note of a run, next to its line
$machineRunContext->useSkills(static fn(\OpenCCK\Domain\Entity\Member $member, ?int $projectId): array => $skillLibrary->machineSkills($member, $projectId === null ? null : $projectRepository->find($projectId)));
// spec: brief/connections.md#команды-на-машине — bash with the policy of SSH (and its rules the owner took off), CMD and
//       PowerShell with their own
$machineConsole = new \OpenCCK\App\Machine\MachineConsole($machineRepository, $machineHub, $commandAudit, $sshClassifier, new \OpenCCK\CommandPolicy\CmdCommandClassifier(), new \OpenCCK\CommandPolicy\PowerShellCommandClassifier(), $logger);
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineRunTool($machineConsole, $machineRepository, $machineHub, $members));
// spec: brief/connections.md#файлы-машины — files of any size between a machine and the sandbox folder
// spec: brief/connections.md#экран-и-ввод — the screen of a machine shared with --screen; a vision model of the owner's
//       media settings looks at the shot, as for the browser
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineScreenTool(
    new \OpenCCK\App\Machine\MachineScreen($machineHub),
    new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub),
    $machineRepository,
    $machineHub,
    $members,
    $commandAudit,
    $sandbox,
    static function (string $png, string $question, \OpenCCK\App\Agent\Tool\ToolContext $context) use ($mediaModels, $mediaPrefs): array {
        $refs = \OpenCCK\App\Agent\Media\MediaPrefs::candidates($mediaPrefs->settings, 'vision', $mediaPrefs->of($context->member->id, 'image')->model);
        if ($refs === []) {
            return ['text' => null, 'model' => '', 'error' => \Mercurius\I18n\t('tool.browser.shot_no_vision')];
        }
        $call = new \OpenCCK\Infrastructure\Media\MediaCall($context->conversationId, $context->runId, $context->cancellation);
        $answer = $mediaModels->first($refs, static fn(string $ref): \OpenCCK\Infrastructure\Media\MediaAnswer => $mediaModels->look($ref, [['bytes' => $png, 'mime' => 'image/png']], $question, $call));
        return ['text' => $answer->text, 'model' => $answer->model, 'error' => $answer->error];
    },
    $logger,
));
// spec: brief/connections.md#звук-с-машины — the microphone of a machine shared with --audio, a card for each recording
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineAudioTool(
    new \OpenCCK\App\Machine\MachineAudio($machineHub),
    new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub),
    $machineRepository,
    $machineHub,
    $members,
    $commandAudit,
    $sandbox,
    $logger,
));
if ($machineDoor !== null) {
    $tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineNetTool(
        $machineNet,
        new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub),
        $machineRepository,
        $machineHub,
        $members,
        $sandbox,
        // a route is a secret of its context: the member's own, or the project's for the door's host only
        static function (string $name, string $value, \OpenCCK\Domain\Entity\Member $author, ?int $project) use ($vault, $machineDoorHost): void {
            if ($project !== null) {
                $vault->putProject($project, $name, $machineDoorHost, $value, $author);
                return;
            }
            $vault->put($name, 'token', $value, $author, true);
        },
        static fn(string $name, \OpenCCK\Domain\Entity\Member $sender, ?int $project): bool => $project !== null ? $vault->removeProject($name, $project) : $vault->remove($name, $sender),
        $machineDoorHost,
        $machineDoorPort,
    ));
}
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineFileTool(
    $machineFiles,
    new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub),
    $machineRepository,
    $machineHub,
    $members,
    $commandAudit,
    $sandbox,
    $logger,
));
