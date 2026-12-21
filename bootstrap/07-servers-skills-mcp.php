<?php

declare(strict_types=1);

/**
 * Servers over SSH with the command policy, skills, MCP servers and mail, the last two as entries of .mcp.json.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\HostKeyCards;
use OpenCCK\App\Agent\Tool\Files\FileWriteTool;
use OpenCCK\App\Agent\Tool\Self\OpenRouterByokTool;
use OpenCCK\App\Agent\Tool\Servers\ServersTool;
use OpenCCK\App\Agent\Tool\Servers\SqlQueryTool;
use OpenCCK\App\Agent\Tool\Servers\SshRunTool;
use OpenCCK\App\Agent\Tool\Skills\SkillViewTool;
use OpenCCK\App\Agent\Tool\Web\TcpProbeTool;
use OpenCCK\App\Mcp\McpManager;
use OpenCCK\App\Server\ServerConsole;
use OpenCCK\CommandPolicy\SshCommandClassifier;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Http\HttpClients;
use Mercurius\Mcp\HttpMcpClient;
use OpenCCK\Infrastructure\Repository\PostgresCommandAuditRepository;
use OpenCCK\Infrastructure\Repository\PostgresMcpServerRepository;
use OpenCCK\Infrastructure\Repository\PostgresProjectRepository;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\App\Agent\Tool\Guard\AddressGuard $addressGuard
 * @var Closure(): Amp\Http\Client\HttpClient $webHttp
 * @var Mercurius\Messenger\RoutingMessenger $messenger
 * @var OpenCCK\Infrastructure\Repository\PostgresConversationRepository $conversations
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var OpenCCK\Infrastructure\Config\LlmSettings $llmSettings
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Agent\Model\ProviderRegistry $providerRegistry
 * @var OpenCCK\Infrastructure\Media\MediaModels $mediaModels
 * @var OpenCCK\App\Agent\Model\ProviderPauses $providerPauses
 * @var OpenCCK\Infrastructure\Repository\PostgresModelCatalogRepository $modelCatalog
 * @var Amp\Http\Client\HttpClient $modelHttp
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 * @var OpenCCK\App\Service\PolicyService $policies
 * @var OpenCCK\Infrastructure\Repository\PostgresMemberRepository $members
 * @var OpenCCK\Infrastructure\Sandbox\HttpSandboxClient|null $sandbox
 * @var OpenCCK\Infrastructure\Config\SandboxSettings $sandboxSettings
 * @var OpenCCK\App\Agent\RunQueue $runQueue
 * @var OpenCCK\App\Agent\Tool\ToolRegistry $tools
 * @var OpenCCK\App\Vault\Vault $vault
 * @var OpenCCK\Infrastructure\Config\VaultSettings $vaultSettings
 */

// spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — the vault, the registry of servers, SSH with a command policy and a journal
if (!$vault->enabled()) {
    $logger->warning('SECRETS_MASTER_KEY is not set: the vault and SSH are off');
}
$commandAudit = new PostgresCommandAuditRepository($db);
// spec: brief/servers.md#ssh-как-предустановленный-mcp — a server is an SSH entry of our MCP; the core wraps its tools
//       and keeps the host key the owner trusted by the entry
$sshHostKeys = new \OpenCCK\Infrastructure\Repository\PostgresSshHostKeyRepository($db);
$hostKeyCards = new HostKeyCards($sshHostKeys, $messenger, $agentOwnerDirectory);
$mcpInstalls = new \OpenCCK\Infrastructure\Repository\PostgresMcpInstallRepository($db);
$sshEntries = new \OpenCCK\App\Server\SshEntries(
    new PostgresMcpServerRepository($db),
    static fn(string $install): ?string => $mcpInstalls->find($install)?->source,
    $sshHostKeys,
);
// spec: brief/servers.md#недопустимые-команды — the owner may take off any rule of what is never done
$sshNeverOff = array_values(array_filter(array_map('trim', explode(',', \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SSH_NEVER_OFF') ?? '')), static fn(string $r): bool => $r !== ''));
/** @var McpManager|null $mcpManager made below: a command goes through the process of its entry */
$mcpManager = null;
$serverConsole = new ServerConsole(
    $sshEntries,
    new SshCommandClassifier($sshNeverOff),
    $commandAudit,
    static function (\OpenCCK\App\Server\SshServer $target, array $args, \Amp\Cancellation $cancellation) use (&$mcpManager): array {
        if (!$mcpManager instanceof McpManager) {
            throw new \DomainException('MCP is not ready');
        }
        return $mcpManager->call($target->context, $target->name, 'run', $args, $cancellation);
    },
    $sshHostKeys,
    $hostKeyCards->ask(...),
    $logger,
    $vaultSettings->confirmGroups,
);
$tools->register(new ServersTool($sshEntries, $sshHostKeys));
$tools->register(new SshRunTool($serverConsole));
$tools->register($sqlQueryTool = new SqlQueryTool($serverConsole, $vault));
$tools->register(new FileWriteTool($serverConsole, new SshCommandClassifier($sshNeverOff)));
$tools->register(new TcpProbeTool($addressGuard));
$tools->register(new OpenRouterByokTool($modelHttp, $vault));

// spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — skills are files: built-in ones (submodules in skills/), the member's folder and the
// active project's folder in the sandbox; the index is in the prompt, the texts on demand
$skillProjects = new PostgresProjectRepository($db);
$skillLibrary = new \OpenCCK\App\Skill\SkillLibrary(
    \OpenCCK\App\Skill\BuiltinSkills::load(PATH_ROOT . '/skills', $logger),
    $sandbox,
    // the owners' area (the global skills) works with the limits of an owner of the agent
    static function (int $memberId) use ($members, $policies, $agentOwnerDirectory): ?\OpenCCK\Domain\Agent\SandboxLimits {
        $member = $memberId === \OpenCCK\App\Skill\SkillLibrary::AGENT_OWNERS ? $agentOwnerDirectory->member() : $members->find($memberId);
        return $member === null ? null : $policies->forMember($member)->sandbox;
    },
    static fn(): ?int => $agentOwnerDirectory->member()?->id,
    $logger,
);
// spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — the built-in skills lie in the root of the
//       sandbox for the owners to read, a copy of the delivery
if ($sandbox !== null) {
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(15, static function () use ($skillLibrary, $logger): void {
        try {
            $skillLibrary->publishBuiltins(new \Amp\TimeoutCancellation(120));
        } catch (\Throwable $e) {
            $logger->warning('Built-in skills were not copied into the owners\' area', ['error' => $e::class]);
        }
    }));
}
$runQueue->useSkills($skillLibrary);
// spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — skills of the old layout move to .mercurius/skills at start, the old folder kept
if ($sandbox !== null) {
    \Amp\async(static function () use ($sandbox, $members, $policies, $skillProjects, $agentOwnerDirectory, $logger): void {
        $limitsOf = static function (int $id) use ($members, $policies): ?\OpenCCK\Domain\Agent\SandboxLimits {
            $member = $members->find($id);
            return $member === null ? null : $policies->forMember($member)->sandbox;
        };
        try {
            $people = array_values(array_map(
                static fn(Member $p): int => $p->id,
                array_filter($members->all(), static fn(Member $p): bool => $p->role->may(\OpenCCK\Domain\Entity\Permission::Skills)),
            ));
            $agentOwner = $agentOwnerDirectory->member()?->id;
            $projects = [];
            foreach ($skillProjects->all(1000) as $project) {
                $holder = $project->ownerId ?? $agentOwner;
                if ($holder !== null) {
                    $projects[] = [$project->id, $holder];
                }
            }
            $moved = (new \OpenCCK\App\Skill\SkillFolders($sandbox, $limitsOf, null, $logger))->migrate($people, $projects);
            $logger->info('Skill folders checked', ['moved' => $moved]);
        } catch (Throwable $e) {
            $logger->warning('Skill folders were not checked', ['error' => $e::class]);
        }
    })->ignore();
}
// spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — a project named by the agent (a private chat about it), else the conversation's active one
$skillProjectOf = static function (int $conversationId, ?string $name, \OpenCCK\Domain\Entity\Member $sender) use ($conversations, $skillProjects): ?\OpenCCK\Domain\Project\Project {
    $meta = $conversations->meta($conversationId);
    $here = $meta === null ? null : $skillProjects->active($meta->messenger, $meta->chatId, $meta->threadId);
    if ($name !== null && trim($name) !== '') {
        // the project of this chat counts when named, whoever writes: the library then says the writer has no right in
        // it, instead of "no project here" (a member without a level who names the topic's project learns the real reason)
        return $skillProjects->byName(trim($name), \OpenCCK\Domain\Project\Project::scopeOf($sender))
            ?? ($here !== null && mb_strtolower($here->name) === mb_strtolower(trim($name)) ? $here : null);
    }
    return $here;
};
$skillUsage = new \OpenCCK\Infrastructure\Repository\PostgresSkillUsageRepository($db);
$skillLibrary->useUsage($skillUsage);
// spec: brief/members.md#доступ-к-проектам-и-передача — the skills of a project are open to its members
$skillLibrary->useMembers(static fn(\OpenCCK\Domain\Project\Project $project, \OpenCCK\Domain\Entity\Member $sender): ?string => $skillProjects->memberLevel($project->id, $sender->id));
$skillLibrary->useEdits(new \OpenCCK\Infrastructure\Repository\PostgresSkillEditRepository($db));
$tools->register(new SkillViewTool($skillLibrary, $skillProjectOf, static fn(\OpenCCK\Domain\Entity\Member $sender): array => $skillProjects->all(20, \OpenCCK\Domain\Project\Project::scopeOf($sender))));
$skillSaveTool = new \OpenCCK\App\Agent\Tool\Skills\SkillSaveTool($skillLibrary, $skillProjectOf);
$tools->register($skillSaveTool);
// spec: brief/skills-mcp.md#принятые-скиллы-импорт — ordinary SKILL.md skills of other agents, through the SSRF guard
$skillHttp = $webHttp();
// spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — no limit on a skill by default; the owner may cap its number of files
$skillMaxFiles = max(0, (int) (\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SKILL_MAX_FILES') ?? '0'));
$skillImporter = new \OpenCCK\App\Skill\SkillImporter([new \OpenCCK\App\Skill\GitHubSkillSource($skillHttp, $skillMaxFiles), new \OpenCCK\App\Skill\ArchiveSkillSource($skillHttp, $skillMaxFiles)], $skillMaxFiles);
$tools->register(new \OpenCCK\App\Agent\Tool\Skills\SkillImportTool($skillImporter, $skillLibrary, $skillProjectOf, $sandbox));
// spec: brief/skills-mcp.md#mcp-серверы-подключение-и-доверие — external MCP servers over HTTP, and stdio ones in the sandbox, added and approved by the owner
// spec: brief/client-app.md#события-панелей — a change of a connection is told to the panels of MCP of its context
$mcpServers = new \OpenCCK\App\Mcp\WatchedMcpServers(new PostgresMcpServerRepository($db));
// spec: brief/skills-mcp.md#mcp-серверы-подключение-и-доверие — the MCP client of the package speaks in the agent's language
$mcpTexts = \OpenCCK\App\Mcp\McpLanguage::texts();
$stdioMcp = $sandbox === null ? null : new \OpenCCK\Infrastructure\Mcp\StdioMcpClient(
    $sandbox,
    // a server lives for days: its CPU time is capped by a day, not by the limit of one command
    new \OpenCCK\Domain\Agent\SandboxLimits($sandboxSettings->agentOwnerLimits()->diskBytes, $sandboxSettings->agentOwnerLimits()->processes, 86_400, $sandboxSettings->agentOwnerLimits()->memoryBytes, $sandboxSettings->agentOwnerLimits()->concurrentCommands),
    static function (string $server) use (&$mcpManager): void {
        $mcpManager?->toolsChanged($server);
    },
    $logger,
    $mcpTexts,
);
$mcpClient = new \OpenCCK\Infrastructure\Mcp\RoutingMcpClient(new HttpMcpClient(HttpClients::create(), $mcpTexts), $stdioMcp);
$mcpManager = new McpManager(
    $mcpServers,
    $mcpClient,
    $vault,
    $tools,
    // spec: brief/skills-mcp.md#подстановка-секретов — the token of a member's connection is that member's secret, of a
    //       project's — its owner's; others — the first owner's until secrets are bound to MCP
    static function (string $context) use ($members, $agentOwnerDirectory, $skillProjects): ?Member {
        if (preg_match('~^project:(\d+)$~', $context, $m) === 1) {
            $agentOwner = $skillProjects->find((int) $m[1])?->ownerId;
            if ($agentOwner === null) {
                return $agentOwnerDirectory->member();
            }
            $context = \OpenCCK\Domain\Agent\WorkContext::member($agentOwner);
        }
        if (!str_starts_with($context, 'member:')) {
            return $agentOwnerDirectory->member();
        }
        $member = $members->find((int) substr($context, 7));
        return $member !== null && $member->status === \OpenCCK\Domain\Entity\MemberStatus::Active ? $member : null;
    },
    static function (string $text) use ($messenger): void {
        $messenger->send(new OutgoingMessage(\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, $text));
    },
    $logger,
    stdio: $stdioMcp !== null,
);
// spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp — a server of the owners' file may offer models: a provider of them
// the text models of such a server answer through its tool, called the way the core calls a tool of an approved entry
$mcpModelProviders = new \OpenCCK\App\Mcp\McpModelProviders($providerRegistry, $modelCatalog, $logger, static function (\OpenCCK\Domain\Mcp\McpConnection $server, \OpenCCK\App\Mcp\McpModelProviders $providers) use (&$mcpManager): \Mercurius\Llm\LlmClient {
    $name = \OpenCCK\App\Mcp\McpModelProviders::providerName($server->name);
    $entry = $server->name;
    return new \OpenCCK\Infrastructure\Llm\McpChatClient(
        static fn(string $id): ?\Mercurius\Mcp\Models\McpModel => $providers->model($name, $id, 'chat'),
        static fn(string $tool, array $args, \Amp\Cancellation $c): array => $mcpManager->call(\OpenCCK\App\Mcp\McpModelProviders::CONTEXT, $entry, $tool, $args, $c),
    );
});
$mcpManager->useModelProviders($mcpModelProviders);
$mediaModels->useMedia(new \OpenCCK\Infrastructure\Media\McpMedia($mcpModelProviders, $providerPauses));
// spec: brief/skills-mcp.md#подстановка-секретов — an approved entry gets the secrets it names from the layers of its
//       context; the wider layers only where they are turned on
$secretInheritance = new \OpenCCK\Infrastructure\Repository\PostgresSecretInheritanceRepository($db);
// spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a server asks the owner of its entry
$mcpElicitations = new \OpenCCK\App\Mcp\McpElicitations(
    $messenger,
    static function (string $context) use ($members, $skillProjects, $messenger): ?array {
        if (preg_match('~^project:(\d+)$~', $context, $m) === 1) {
            $agentOwner = $skillProjects->find((int) $m[1])?->ownerId;
            $context = $agentOwner === null ? \OpenCCK\Domain\Agent\WorkContext::GLOBAL : \OpenCCK\Domain\Agent\WorkContext::member($agentOwner);
        }
        if (preg_match('~^member:(\d+)$~', $context, $m) === 1) {
            $chat = $members->externalId((int) $m[1], $messenger->name());
            return $chat === null ? null : [$chat, (int) $m[1]];
        }
        return [\OpenCCK\App\Service\AgentOwnersBroadcast::AGENT_OWNERS, null];
    },
    static fn(string $user): bool => $agentOwnerDirectory->isAgentOwnerAccount($user),
);
// spec: brief/skills-mcp.md#процессы-и-реестр-инструментов-по-контекстам — a process nobody asked for 10 minutes stops
if ($stdioMcp !== null) {
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(60, static function () use ($stdioMcp): void {
        $stdioMcp->stopIdle();
    }));
}
$stdioMcp?->useElicitation(static function (string $key, array $params, \Amp\Cancellation $session) use ($mcpElicitations): array {
    // a connection of a context is context|name; a built-in server has no context: the owners answer for it
    $parts = explode('|', $key, 2);
    return count($parts) === 2 ? $mcpElicitations->ask($parts[0], $parts[1], $params, $session) : $mcpElicitations->ask(\OpenCCK\Domain\Agent\WorkContext::GLOBAL, $key, $params, $session);
});
$mcpSecrets = new \OpenCCK\App\Mcp\McpSecrets(
    $vault,
    // a project of the owner of the agent has no owner id: the owner's layer is the owner of the agent
    static function (int $project) use ($skillProjects, $agentOwnerDirectory): ?int {
        $found = $skillProjects->find($project);
        return $found === null ? null : ($found->ownerId ?? $agentOwnerDirectory->member()?->id);
    },
    $secretInheritance,
);
$mcpManager->useSecrets($mcpSecrets);
// spec: brief/servers.md#ssh-как-предустановленный-mcp — an SSH entry of our MCP starts with the host keys the owner
//       trusted, and its tools go to the model through the wrapper of the core
$sshClassifier = new SshCommandClassifier($sshNeverOff);
// spec: brief/skills-mcp.md#ящики-участников-и-проектов — a mailbox is an entry of our mail MCP: its tools go through the
//       wrapper of the core (no internal host, the keeper decides a send), and the mail tools of the core find the mailbox
$mailboxes = new \OpenCCK\App\Mail\Mailboxes(new PostgresMcpServerRepository($db), static fn(string $install): ?string => $mcpInstalls->find($install)?->source);
$mailboxNames = static fn(string $context): array => array_map(static fn(\OpenCCK\App\Mail\MailTarget $box): string => $box->name, $mailboxes->of($context));
$mailKeeper = static function (string $context) use ($members, $skillProjects, $agentOwnerDirectory): ?Member {
    if (preg_match('~^project:(\d+)$~', $context, $m) === 1) {
        $agentOwner = $skillProjects->find((int) $m[1])?->ownerId;
        return $agentOwner === null ? $agentOwnerDirectory->member() : $members->find($agentOwner);
    }
    return preg_match('~^member:(\d+)$~', $context, $m) === 1 ? $members->find((int) $m[1]) : $agentOwnerDirectory->member();
};
// the mailbox of a project is for those who may write in it; elsewhere a chat has no project's mailbox
$mailContextOf = static function (int $conversationId, Member $sender) use ($skillProjectOf, $skillProjects): ?string {
    $project = $skillProjectOf($conversationId, null, $sender);
    return $project !== null && $project->levelOf($sender, $skillProjects->memberLevel($project->id, $sender->id))?->atLeast(\OpenCCK\Domain\Project\ProjectLevel::Write) === true ? \OpenCCK\Domain\Agent\WorkContext::project($project->id) : null;
};
$mcpManager->useSsh(
    $sshEntries->keyArgs(...),
    static function (\OpenCCK\Domain\Mcp\McpConnection $server, \OpenCCK\App\Mcp\McpTool $tool, string $remote) use ($sshEntries, $serverConsole, $sshClassifier, $mailboxes, $addressGuard, $mailKeeper, $mailContextOf, $tools): \OpenCCK\App\Agent\Tool\Tool {
        $target = $sshEntries->target($server);
        if ($target !== null) {
            return new \OpenCCK\App\Server\SshEntryTool($tool, $remote, $target, $serverConsole, $sshClassifier);
        }
        $box = $mailboxes->target($server);
        if ($box === null) {
            return $tool;
        }
        // the first mailbox brings the mail tools of the core, with the schema its server gives
        if ($tools->get('mcp_mail_' . $remote) === null) {
            $tools->register(new \OpenCCK\App\Mail\MailTool($remote, $tool->definition(), $mailboxes, $mailContextOf, static fn(string $context, string $name): ?\OpenCCK\App\Agent\Tool\Tool => $tools->inContext($context, $name)));
        }
        return new \OpenCCK\App\Mail\MailboxTool($tool, $remote, $box, $addressGuard, $mailKeeper);
    },
);
// spec: brief/skills-mcp.md#подстановка-секретов — a request to a site takes the same wider layers
/** @var OpenCCK\App\Agent\Tool\Web\HttpRequestTool|null $httpRequestTool */
$httpRequestTool?->useLayers($mcpSecrets->outside(...));
// spec: brief/agent-loop.md#секреты-маскирование-и-вызовы-с-секретом — a command takes the caller's own secret, then the
//       wider layers of the context; a project's secret is for its site and does not go into commands
/**
 * @var OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool|null $runCommandTool
 * @var OpenCCK\App\Agent\Tool\Sandbox\GitTool|null $gitTool
 * @var OpenCCK\App\Agent\Tool\Web\BrowserTool|null $browserTool
 * @var Closure(int, Member): ?int $secretProjectOf
 */
$widerSecret = static function (string $name, \OpenCCK\App\Agent\Tool\ToolContext $c) use ($mcpSecrets, $secretProjectOf): ?string {
    $project = $secretProjectOf($c->conversationId, $c->member);
    return $mcpSecrets->outside($name, $project === null ? \OpenCCK\Domain\Agent\WorkContext::member($c->member->id) : \OpenCCK\Domain\Agent\WorkContext::project($project));
};
$gitTool?->useWiderSecrets($widerSecret);
$browserTool?->useWiderSecrets($widerSecret);
$sqlQueryTool->useWiderSecrets($widerSecret);
if ($runCommandTool !== null && $sandbox !== null) {
    $runCommandTool->useSecrets($sandbox, static fn(string $name, \OpenCCK\App\Agent\Tool\ToolContext $c): ?string => $vault->reveal($name, $c->member) ?? $widerSecret($name, $c));
}
// spec: brief/skills-mcp.md#mcp-серверы-подключение-и-доверие — the package of an npx/uvx server is looked up in OSV before /mcp on starts it
$mcpManager->useOsv(new \OpenCCK\App\Mcp\OsvCheck(HttpClients::create(), $logger));
if ($sandbox !== null) {
    $mcpManager->useSandbox($sandbox, new DateTimeZone(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'AGENT_OWNER_TIMEZONE') ?? '+03:00'));
}
// spec: brief/skills-mcp.md#как-сделано-чтение-файла-и-одобрение — .mcp.json of each member and project: read at start, once a
//       minute and at once after a write; an entry works only while its hash is the approved one
$mcpFiles = null;
$mcpCards = null;
$mcpConnect = null;
if ($sandbox !== null) {
    // the card of an entry needs the files to approve by; the files send cards: the holder is filled just below
    /** @var \ArrayObject<string, \OpenCCK\App\Mcp\McpEntryCards> $mcpCardsHolder */
    $mcpCardsHolder = new \ArrayObject();
    $mcpFiles = new \OpenCCK\App\Mcp\McpFiles(
        $sandbox,
        // the owners' area works with the limits of an owner of the agent
        static function (int $memberId) use ($members, $policies, $agentOwnerDirectory): ?\OpenCCK\Domain\Agent\SandboxLimits {
            $member = $memberId === \OpenCCK\App\Mcp\McpFiles::AGENT_OWNERS_AREA ? $agentOwnerDirectory->member() : $members->find($memberId);
            return $member === null ? null : $policies->forMember($member)->sandbox;
        },
        $mcpServers,
        $mcpManager,
        new \OpenCCK\App\Mcp\McpEntryGuard(),
        static function (int $projectId) use ($skillProjects, $agentOwnerDirectory): ?int {
            $project = $skillProjects->find($projectId);
            return $project === null ? null : ($project->ownerId ?? $agentOwnerDirectory->member()?->id);
        },
        static function (string $context, \OpenCCK\App\Mcp\McpEntry $entry) use ($mcpCardsHolder): void {
            $cards = $mcpCardsHolder['cards'] ?? null;
            if ($cards instanceof \OpenCCK\App\Mcp\McpEntryCards) {
                $cards->ask($context, $entry);
            }
        },
        $logger,
    );
    // spec: brief/skills-mcp.md#как-сделано-секреты-и-карточка-записи — the owners approve an entry from its card
    $mcpCards = new \OpenCCK\App\Mcp\McpEntryCards(
        $messenger,
        $agentOwnerDirectory,
        $mcpFiles,
        $mcpSecrets,
        static fn(\Mercurius\Messenger\IncomingCallback $press): ?Member => $members->findByMessengerAccount($messenger->name(), $press->userId),
        // spec: brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки — a secret taken on a card wakes the connections
        //       that waited for it, in the background: the press does not wait for a server to start
        static function (string $name) use ($mcpManager, $logger): void {
            \Amp\async(static function () use ($mcpManager, $logger, $name): void {
                try {
                    $mcpManager->secretSaved($name);
                } catch (\Throwable $e) {
                    $logger->warning('MCP connections were not woken after a secret was taken on a card', ['error' => $e::class]);
                }
            });
        },
    );
    $mcpCardsHolder['cards'] = $mcpCards;
    // spec: brief/skills-mcp.md#установка-и-обновление — sources, the agent's plan, steps by the install's own user, a
    //       trial start and the approval of the set; the entry goes into the context that asked for it
    $osvCheck = new \OpenCCK\App\Mcp\OsvCheck(HttpClients::create(), $logger);
    /** @psalm-suppress PossiblyNullReference the sandbox is on here, and with it the stdio client */
    $mcpInstaller = new \OpenCCK\App\Mcp\McpInstaller(
        $mcpInstalls,
        new \OpenCCK\App\Mcp\McpSources($sandbox),
        $sandbox,
        static fn(int $holder, \OpenCCK\Domain\Mcp\McpConnection $server): array => $stdioMcp->trial($holder, $server, new \Amp\TimeoutCancellation(120)),
        static fn(\OpenCCK\App\Mcp\McpEntry $entry, string $context): \OpenCCK\App\Mcp\McpRendered => $mcpSecrets->render($entry, $context),
        static function (string $context, \OpenCCK\App\Mcp\McpEntry $entry, Member $by) use ($mcpFiles): string {
            $mcpFiles->put($context, $entry);
            return $mcpFiles->approve($context, $entry->name, $by, substr($entry->hash(), 0, 12));
        },
        static fn(array $packages): ?string => $osvCheck->packages($packages, new \Amp\TimeoutCancellation(30)),
    );
    // spec: brief/skills-mcp.md#предустановленные-mcp-ssh-и-mail — the samples of the delivery are approved at once
    $mcpInstaller->useAccept(static function (string $context, \OpenCCK\App\Mcp\McpEntry $entry, Member $by) use ($mcpFiles): void {
        $mcpFiles->accept($context, $entry, $by);
    });
    // spec: brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки — an install refused for a secret says which layer to fill
    $mcpInstaller->useHints($mcpSecrets->hint(...));
    // spec: brief/skills-mcp.md#подключение-установленного-mcp — an installed MCP is connected by its own entry
    $mcpConnect = new \OpenCCK\App\Mcp\McpConnect($mcpInstaller->connect(...), $mcpFiles, $mcpSecrets);
    $tools->register(new \OpenCCK\App\Mcp\McpInstallTool($mcpInstaller, $sandbox));
    // spec: brief/skills-mcp.md#запись-агентом-и-состояние-подключений — the agent writes an entry, its card approves it
    $mcpManageTool = new \OpenCCK\App\Mcp\McpManageTool($mcpInstaller);
    $mcpManageTool->useConnections($mcpServers);
    $mcpManageTool->useEntries(static fn(string $context, string $name, array $entry, Member $sender): array => $mcpFiles->request($context, $name, $entry, $sender));
    $mcpManageTool->useConnect(static fn(string $context, string $name, Member $sender): array => $mcpConnect->connect($context, $name, $sender, false));
    $mcpManageTool->useEntryRemoval(static fn(string $context, string $name, Member $sender): array => $mcpFiles->dismiss($context, $name, $sender));
    $tools->register($mcpManageTool);
    // the tools of an entry that runs installed code get the classes its approver set (a tool not in the set is
    // irreversible), and such an entry runs only in a context the install is allowed to
    $installOf = static fn(\OpenCCK\Domain\Mcp\McpConnection $server): ?string => preg_match('~/workspace/mcp/([a-z0-9_]+)/~', $server->url, $m) === 1 ? $m[1] : null;
    $mcpManager->useInstalls(
        static function (\OpenCCK\Domain\Mcp\McpConnection $server, string $tool) use ($mcpInstalls, $installOf): ?string {
            $name = $installOf($server);
            $install = $name === null ? null : $mcpInstalls->find($name);
            return $install === null ? null : ($install->classes[$tool] ?? 'irreversible');
        },
        static function (\OpenCCK\Domain\Mcp\McpConnection $server) use ($mcpInstaller, $installOf): bool {
            $name = $installOf($server);
            return $name === null || $server->context === '' || $mcpInstaller->allowedIn($name, $server->context);
        },
    );
    // spec: brief/skills-mcp.md#предустановленные-mcp-ssh-и-mail — the MCPs of the delivery are installed from the sandbox
    //       image at start, as the owner's installs with no card; until the sandbox answers, again each minute (ten times)
    $mcpPreinstall = new \OpenCCK\App\Mcp\McpPreinstall(
        $mcpInstaller,
        $mcpInstalls,
        $sandbox,
        $agentOwnerDirectory->member(...),
        static fn(string $context): bool => $mcpServers->inContext($context) !== [],
        $logger,
        // the installer of an MCP built again for new environments is told in their chat
        static function (int $by, string $text) use ($members, $messenger): void {
            $chat = $members->externalId($by, $messenger->name());
            if ($chat !== null) {
                $messenger->send(new \Mercurius\Messenger\OutgoingMessage($chat, $text));
            }
        },
        PATH_ROOT . '/storage/' . \OpenCCK\App\Export\AgentImport::RESTORED_FLAG,
        // a clean install is a new base: no conversation yet
        static fn(): bool => ($db->query('SELECT NOT EXISTS (SELECT 1 FROM conversations) AS fresh')->fetchRow()['fresh'] ?? false) === true,
    );
    $preinstall =static function (int $left) use ($mcpPreinstall, $logger, &$preinstall): void {
        try {
            $done = $mcpPreinstall->run();
        } catch (\Throwable $e) {
            $logger->warning('The MCPs of the delivery were not installed', ['error' => $e::class]);
            $done = true;
        }
        if (!$done && $left > 1) {
            \Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(60, static function () use ($preinstall, $left): void { $preinstall($left - 1); }));
        }
    };
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(5, static function () use ($preinstall): void { $preinstall(10); }));
    // spec: brief/skills-mcp.md#установка-и-обновление — new revisions are looked for once a day; nothing updates by itself
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(86400, static function () use ($mcpInstaller, $members, $messenger, $logger): void {
        try {
            foreach ($mcpInstaller->checkUpdates() as [$by, $name, $revision]) {
                $chat = $members->externalId($by, $messenger->name());
                if ($chat !== null) {
                    $messenger->send(new \Mercurius\Messenger\OutgoingMessage($chat, sprintf(\Mercurius\I18n\t('mcp.install.new_revision'), $name, $revision)));
                }
            }
        } catch (\Throwable $e) {
            $logger->warning('MCP revisions were not checked', ['error' => $e::class]);
        }
    }));
    $mcpContexts = static function () use ($members, $skillProjects): array {
        $contexts = [\OpenCCK\Domain\Agent\WorkContext::GLOBAL];
        foreach ($members->all() as $member) {
            if ($member->status === \OpenCCK\Domain\Entity\MemberStatus::Active) {
                $contexts[] = \OpenCCK\Domain\Agent\WorkContext::member($member->id);
            }
        }
        foreach ($skillProjects->all(1000) as $project) {
            $contexts[] = \OpenCCK\Domain\Agent\WorkContext::project($project->id);
        }
        return $contexts;
    };
    // spec: brief/skills-mcp.md#как-сделано-чтение-файла-и-одобрение — there a server runs only by its approved entry
    $mcpManager->useFiles($mcpFiles->keeps(...));
    // a slow sandbox may hold a pass past the next minute: passes never overlap, and one context failing stops no other
    /** @var \ArrayObject<string, true> $mcpSyncing */
    $mcpSyncing = new \ArrayObject();
    $syncMcpFiles = static function () use ($mcpFiles, $mcpContexts, $mcpSyncing, $logger): void {
        if (isset($mcpSyncing['on'])) {
            return;
        }
        $mcpSyncing['on'] = true;
        try {
            foreach ($mcpContexts() as $context) {
                try {
                    $mcpFiles->sync($context);
                } catch (\Throwable $e) {
                    $logger->warning('A .mcp.json was not read', ['context' => $context, 'error' => $e::class]);
                }
            }
        } catch (\Throwable $e) {
            $logger->warning('MCP files were not read', ['error' => $e::class]);
        } finally {
            unset($mcpSyncing['on']);
        }
    };
    \Revolt\EventLoop::defer(static function () use ($syncMcpFiles, $mcpManager): void {
        $syncMcpFiles();
        $mcpManager->connectAll();
    });
    // a file changed by hand is read within a minute
    \Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(60, static function () use ($syncMcpFiles): void {
        \Amp\async($syncMcpFiles)->ignore();
    }));
    /** @var \OpenCCK\App\Agent\Tool\Files\WriteFileTool|null $writeFile */
    $writeFile?->useMcpFiles(static function (int $member, string $path) use ($mcpFiles): void {
        $path = str_replace('\\', '/', $path);
        // spec: brief/agent-loop.md#папка-контекста — from a project's folder: the file lies in its owner's, under projects/
        if (\OpenCCK\Sandbox\Workspace::isProject($member)) {
            $path = 'projects/' . \OpenCCK\Sandbox\Workspace::projectOf($member) . '/' . ltrim(preg_replace('~^(\./)+~', '', $path) ?? $path, '/');
            $member = \OpenCCK\Sandbox\Workspace::memberOf($member);
        }
        if ($member === \OpenCCK\App\Mcp\McpFiles::AGENT_OWNERS_AREA) {
            // from the owners' area: the root's own file, or a member's or project's file inside a member's folder
            $path = preg_replace('~^/workspace/~', '', $path) ?? $path;
            if (preg_match('~^p(\d+)/(.*)$~', $path, $m) === 1) {
                $member = (int) $m[1];
                $path = $m[2];
            } else {
                \Amp\async(static fn() => $mcpFiles->sync(\OpenCCK\Domain\Agent\WorkContext::GLOBAL))->ignore();
                return;
            }
        }
        $path = preg_replace('~^/workspace/p\d+/~', '', $path) ?? $path;
        $context = preg_match('~^projects/(\d+)/\.mcp\.json$~', $path, $m) === 1 ? \OpenCCK\Domain\Agent\WorkContext::project($m[1]) : \OpenCCK\Domain\Agent\WorkContext::member($member);
        \Amp\async(static fn() => $mcpFiles->sync($context))->ignore();
    });
} else {
    \Revolt\EventLoop::defer($mcpManager->connectAll(...));
}
// spec: brief/skills-mcp.md#скиллы--файлы-встроенные-участника-и-проекта — servers down at start are tried again, connected ones are listed again for changes
\Revolt\EventLoop::unreference(\Revolt\EventLoop::repeat(30, static function (string $id) use ($mcpManager): void {
    \Amp\async($mcpManager->tick(...))->ignore();
}));
$tools->register(new \OpenCCK\App\Agent\Tool\Skills\McpResourcesTool($mcpManager));
