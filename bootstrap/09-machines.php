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
 * @var \OpenCCK\App\Agent\Shell\ShellFolders $shellFolders
 * @var \OpenCCK\App\Agent\Sandbox\BackgroundCommands|null $backgroundCommands
 * @var OpenCCK\App\Agent\AgentLoop $loop
 * @var OpenCCK\App\Agent\Tool\ToolSearch $toolSearch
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
 * @var OpenCCK\App\Mcp\WatchedMcpServers $mcpServers
 * @var OpenCCK\App\Mcp\McpManager $mcpManager
 * @var OpenCCK\Infrastructure\Mcp\RoutingMcpClient $mcpClient
 * @var Mercurius\Mcp\McpTexts $mcpTexts
 */

$machineRepository = new PostgresMachineRepository($db);
$machineHub = new MachineHub();
$machineCards = new MachineCards($machineRepository, $machineHub, $members, $messenger, $agentOwnerDirectory, $logger);
// spec: brief/client-app.md#вход-в-клиентское-приложение — a new device of the client app is told in the messenger too
$machineCards->useHome($homeMessenger);
// spec: brief/connections.md#список-машин-и-отзыв — what a person does with a remembered machine: the panel and /machine
$machineControl = new \OpenCCK\App\Machine\MachineControl($machineRepository, $machineHub, static function (\OpenCCK\Domain\Entity\Member $m, int $project) use ($projectRepository): bool {
    return $projectRepository->find($project)?->ownerId === $m->id;
}, $logger);
$machineControl->useTell(static function (\OpenCCK\Domain\Machine\Machine $m, \OpenCCK\Domain\Entity\Member $by, string $action) use ($machineCards): void {
    $machineCards->told($m, sprintf(\Mercurius\I18n\t('machine.told.' . $action), $m->name, $m->id, $by->displayName ?? '#' . $by->id));
});
$machineCommands = new MachineCommands($machineRepository, $machineHub, $machineControl);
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
// spec: brief/connections.md#чтение-git-на-машине — the folders of a member's machines in the explorer of the client app
$machineExplorer = new \OpenCCK\App\Machine\MachineExplorer($machineRepository, $machineHub, $machineFiles, $commandAudit, $logger);
$machineSkillList = new \OpenCCK\Infrastructure\Repository\PostgresMachineSkillRepository($db);
$machineSkills = new \OpenCCK\App\Machine\MachineSkills($machineSkillList, $machineRepository, $machineHub, $machineFiles, $logger);
$machineCards->useOnActive($machineSkills->soon(...));
// spec: brief/skills-mcp.md#согласие-и-проверка — the switch of the client is the consent: the holder is only told
// spec: brief/skills-mcp.md#запись-скиллов-на-машину — skill_save writes into the skills of a machine folder
$skillSaveTool->useMachines(new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub), $machineSkills, $machineRepository, $members);
$machineSkillCards = new \OpenCCK\App\Machine\MachineSkillCards($members, $messenger, $homeMessenger, $logger);
$machineSkills->useTell($machineSkillCards->changed(...));
// spec: brief/skills-mcp.md#mcp-машины — the entries of .mcp.json of the folders of machines become connections of their
//       contexts; their processes run on the machines, served by the stdio client of MCP as they are
$machineMcpStreams = new \OpenCCK\App\Machine\MachineMcpStreams($machineRepository, $machineHub);
$machineMcpClient = new \OpenCCK\Infrastructure\Mcp\StdioMcpClient(
    $machineMcpStreams,
    new \OpenCCK\Domain\Agent\SandboxLimits(1, 1, 86_400, 1, 1),
    static function (string $server) use ($mcpManager): void {
        $mcpManager->toolsChanged($server);
    },
    $logger,
    $mcpTexts,
    \OpenCCK\App\Machine\MachineMcp::PREFIX,
);
$mcpClient->useMachine($machineMcpClient);
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(60, static function () use ($machineMcpClient): void {
    $machineMcpClient->stopIdle();
}));
$machineMcp = new \OpenCCK\App\Machine\MachineMcp($mcpServers, $mcpManager, $machineRepository, $machineHub, $machineMcpStreams, new \OpenCCK\App\Mcp\McpEntryGuard(), $logger);
// spec: brief/skills-mcp.md#mcp-машины — an entry whose program came after the file comes to life by itself
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(60, static function () use ($machineMcp): void {
    $machineMcp->retryFailed();
}));
$machineMcp->useProjects(static function (int $memberId, int $projectId) use ($members, $projectRepository): bool {
    $m = $members->find($memberId);
    $project = $projectRepository->find($projectId);
    return $m !== null && $project !== null && $project->levelOf($m, $projectRepository->memberLevel($project->id, $m->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
});
// spec: brief/connections.md#машина-участника-для-проекта — a machine of a member with a folder of a project serves those
//       who write there; the holder is told of the first look and the first edit of a day
$machineShares = new \OpenCCK\App\Machine\MachineShares($machineRepository, static function (int $memberId, int $projectId) use ($members, $projectRepository): bool {
    $m = $members->find($memberId);
    $project = $projectRepository->find($projectId);
    return $m !== null && $m->status === \OpenCCK\Domain\Entity\MemberStatus::Active && $project !== null
        && $project->levelOf($m, $projectRepository->memberLevel($project->id, $m->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
});
$machineExplorer->useShares($machineShares, $machineCards->holder(...));
$machineExplorer->onVisit(static function (\OpenCCK\Domain\Machine\Machine $machine, \OpenCCK\Domain\Entity\Member $m, bool $edit) use ($machineCards): void {
    $machineCards->told($machine, sprintf(\Mercurius\I18n\t($edit ? 'machine.told.edit' : 'machine.told.read'), $machine->name, $machine->id, $machineCards->holder($m->id)));
});
$machineMcp->useOsv(new \OpenCCK\App\Mcp\OsvCheck(\OpenCCK\Infrastructure\Http\HttpClients::create(), $logger));
$machineMcpCards = new \OpenCCK\App\Machine\MachineMcpCards($mcpServers, $mcpManager, $machineRepository, $members, $messenger, $homeMessenger, $logger);
$machineMcp->useTell($machineMcpCards->tell(...));
$mcpManager->useMachines($machineMcp->holderOf(...));
// a machine approved by the owner of the agent: its skills and its MCP entries are listed
$machineCards->useOnActive(static function (int $id) use ($machineSkills, $machineMcp): void {
    $machineSkills->soon($id);
    $machineMcp->soon($id);
});
// spec: brief/connections.md#живой-экран-и-звук — people see the screen and hear the sound of a machine live in the client app
$machineWatch = new \OpenCCK\App\Machine\MachineWatch(
    $machineRepository,
    $machineHub,
    new \OpenCCK\Infrastructure\Repository\PostgresMachineWatcherRepository($db),
    $commandAudit,
    static function (int $memberId, int $projectId) use ($members, $projectRepository): bool {
        $m = $members->find($memberId);
        $project = $projectRepository->find($projectId);
        return $m !== null && $project !== null && $project->levelOf($m, $projectRepository->memberLevel($project->id, $m->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true;
    },
    static fn(int $id): ?\OpenCCK\Domain\Entity\Member => $members->find($id),
    static fn(): float => microtime(true),
    $logger,
);
$machineWatchCards = new \OpenCCK\App\Machine\MachineWatchCards($machineWatch, $machineRepository, $members, $messenger, $homeMessenger, $logger);
$machineWatch->useHolder($machineWatchCards->ask(...), $machineWatchCards->tell(...));
$machineControl->onChange($machineWatch->changed(...));
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(5, $machineWatch->sweep(...)));
// a machine disconnected, forgotten or taken from a project: its skills and MCP entries go or are listed anew
$machineControl->onChange(static function (\OpenCCK\Domain\Machine\Machine $m) use ($machineSkills, $machineMcp): void {
    $machineSkills->soon($m->id);
    $machineMcp->soon($m->id);
});
// spec: brief/skills-mcp.md#места-и-порядок — the skills of the machines a run reaches join its catalog
$skillLibrary->useMachines($machineSkillList, $machineSkills, static fn(\OpenCCK\Domain\Entity\Member $member, ?\OpenCCK\Domain\Project\Project $project): array => array_values(array_filter(
    $machineRepository->inContext($member->id, $project?->id),
    static fn(\OpenCCK\Domain\Machine\Machine $m): bool => $m->status === \OpenCCK\Domain\Machine\Machine::ACTIVE && $machineHub->reachable($m->id),
)));

// spec: brief/agent-loop.md#редкие-инструменты--за-мостом — a run with a machine has its tools in sight, also for a minute after
//       the machine was lost (spec: brief/connections.md#работа-при-обрывах-связи), a run of
//       a job the question to a person and the end of the job
$loop->useToolSearch($toolSearch, static function (\OpenCCK\Domain\Agent\Run $run, \OpenCCK\Domain\Agent\MemberPolicy $policy) use ($machineRepository, $machineHub, $conversations, $machineShares): array {
    $inSight = [];
    if ($machineHub->reachableMachineIds() !== []) {
        $project = \OpenCCK\App\Machine\MachineRunContext::project($policy);
        foreach ([...$machineRepository->inContext($run->memberId, $project), ...($policy->readOnly ? [] : $machineShares->of($run->memberId, $project))] as $machine) {
            if ($machine->status === \OpenCCK\Domain\Machine\Machine::ACTIVE && $machineHub->reachable($machine->id)) {
                $inSight = ['machine_run', 'machine_write', 'machine_edit', 'machine_screen'];
                break;
            }
        }
    }
    if ($conversations->meta($run->conversationId)?->messenger === \OpenCCK\App\Job\Scheduler::MESSENGER) {
        $inSight[] = 'job_question';
        $inSight[] = 'job_finish';
    }
    return $inSight;
});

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
        machineHandler: static fn(\OpenCCK\Domain\Machine\Machine $m): \Closure => $machineWatch->handler($m, $machineMcp->handler($m, $machineExplorer->handler($m, $machineSkills->handler($m)))),
    );
    $deviceHandler = new \OpenCCK\Infrastructure\API\Handler\DeviceSocketHandler($deviceEndpoint, $machineHub, new HandshakeLimiter(), $linkParams, $logger, chat: $deviceChat, onMachine: static function (int $id) use ($machineSkills, $machineMcp): void {
        $machineSkills->soon($id);
        $machineMcp->soon($id);
    });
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
        // spec: brief/connections.md#подсказка-о-папке-проекта
        static fn(\OpenCCK\Domain\Entity\Member $member, ?int $project): array => \OpenCCK\App\Machine\MachineHints::withoutFolder($member, $project, $machineRepository, $machineHub),
    ));
}
$machinesTool = new \OpenCCK\App\Agent\Tool\Machines\MachinesTool($machineRepository, $machineHub);
$machinesTool->useShares($machineShares, $machineCards->holder(...));
// spec: brief/connections.md#наблюдаемость-машин — the owner of the agent sees every machine and device with its holder
$machinesTool->useHolders($machineCards->holder(...));
$machinesTool->useMcp($machineMcp->linesOf(...));
$tools->register($machinesTool);
// spec: brief/connections.md#рабочий-каталог-машины — a run hears of the machines it can work on and their folders
$machineRunContext = new \OpenCCK\App\Machine\MachineRunContext($machineRepository, $machineHub);
$machineRunContext->useShares($machineShares, $machineCards->holder(...));
$runQueue->useMachines($machineRunContext->lines(...));
// spec: brief/skills-mcp.md#раскрытие-по-проводу — the skills of a machine come with the note of a run, next to its line
// spec: brief/skills-mcp.md#запись-агентом — and the MCP entries of each machine
$machineRunContext->useMcp($machineMcp->namesOf(...));
$machineRunContext->useSkills(static fn(\OpenCCK\Domain\Entity\Member $member, ?int $projectId): array => $skillLibrary->machineSkills($member, $projectId === null ? null : $projectRepository->find($projectId)));
// spec: brief/connections.md#команды-на-машине — bash with the policy of SSH (and its rules the owner took off), CMD and
//       PowerShell with their own
$machineConsole = new \OpenCCK\App\Machine\MachineConsole($machineRepository, $machineHub, $commandAudit, $sshClassifier, new \OpenCCK\CommandPolicy\CmdCommandClassifier(), new \OpenCCK\CommandPolicy\PowerShellCommandClassifier(), $logger);
$machineRunTool = new \OpenCCK\App\Agent\Tool\Machines\MachineRunTool($machineConsole, $machineRepository, $machineHub, $members);
$machineRunTool->useShares($machineShares);
$machineRunTool->useShellFolders($shellFolders);
if ($backgroundCommands !== null) {
    // spec: brief/connections.md#фоновая-команда-на-машине
    $backgroundCommands->useMachines(new \OpenCCK\App\Machine\MachineKeptCommands($machineRepository, $machineHub));
    $machineRunTool->useBackground($backgroundCommands);
}
$tools->register($machineRunTool);
// spec: brief/connections.md#файлы-машины — files of any size between a machine and the sandbox folder
// spec: brief/connections.md#экран-и-ввод — the screen of a machine shared with --screen; a vision model of the owner's
//       media settings looks at the shot, as for the browser
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineScreenTool(
    new \OpenCCK\App\Machine\MachineScreen($machineHub),
    new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub, $machineShares),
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
        return ['text' => $answer->marked(), 'model' => $answer->model, 'error' => $answer->error];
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
// spec: brief/connections.md#запись-содержимого-и-точечная-правка
$machineWrites = new \OpenCCK\App\Machine\MachineWrites($machineFiles, $machineRepository, $members, $commandAudit, $logger);
$machineTarget = new \OpenCCK\App\Machine\MachineTarget($machineRepository, $machineHub, $machineShares);
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineWriteTool($machineWrites, $machineTarget, $machineHub, $members));
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineEditTool($machineWrites, $machineTarget, $machineHub, $members));
$tools->register(new \OpenCCK\App\Agent\Tool\Machines\MachineFileTool(
    $machineFiles,
    $machineTarget,
    $machineWrites,
    $machineHub,
    $members,
    $commandAudit,
    $sandbox,
    $logger,
));
