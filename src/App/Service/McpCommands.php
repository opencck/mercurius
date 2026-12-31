<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Amp\TimeoutCancellation;
use DomainException;
use OpenCCK\App\Mcp\McpEntry;
use OpenCCK\App\Mcp\McpEntryGuard;
use OpenCCK\App\Mcp\McpFiles;
use OpenCCK\App\Mcp\McpManager;
use OpenCCK\Domain\Mcp\McpConnection;
use OpenCCK\Domain\Repository\McpServerRepository;

use function Mercurius\I18n\t;

/**
 * MCP servers from the chat: the list, adding, approving (turning on), turning off, removing.
 *
 * spec: brief/skills-mcp.md#mcp-серверы-подключение-и-доверие — managed from the channel
 * spec: brief/members.md#свои-роли — by whoever has the permission mcp
 * spec: brief/skills-mcp.md#как-сделано-команды-mcp — the commands write the context's .mcp.json; on approves
 *       the entry the file holds
 */
final class McpCommands {
    /**
     * @param McpFiles|null $files null — no sandbox to keep files in: the connections are changed in the store only
     * @param \Closure(int): ?int|null $projectOwner the owner of a project, null — none
     */
    public function __construct(
        private readonly McpManager $manager,
        private readonly McpServerRepository $servers,
        private readonly ?McpFiles $files = null,
        private readonly ?\Closure $projectOwner = null,
    ) {}

    /** @var (\Closure(string, string, \OpenCCK\Domain\Entity\Member, bool): array{bool, string})|null connects an installed MCP in a context */
    private ?\Closure $connect = null;

    /**
     * spec: brief/skills-mcp.md#подключение-установленного-mcp — /mcp connect <name>: the command is the approval
     *
     * @param \Closure(string, string, \OpenCCK\Domain\Entity\Member, bool): array{bool, string} $connect context, name, who, at once
     */
    public function useConnect(\Closure $connect): void {
        $this->connect = $connect;
    }

    /** @var (\Closure(string, McpEntry): string)|null what the card of an entry says */
    private ?\Closure $card = null;

    /**
     * spec: brief/skills-mcp.md#одобрение-командой — an entry the sender has not seen is shown before it is approved
     *
     * @param \Closure(string, McpEntry): string $card context, entry
     */
    public function useCard(\Closure $card): void {
        $this->card = $card;
    }

    /**
     * spec: brief/skills-mcp.md#три-слоя-установленный-mcp-запись-подключение — the commands work in the private
     *       context of the one who writes, member:<id>
     */
    public function handle(string $argument, \OpenCCK\Domain\Entity\Member $sender): string {
        $context = \OpenCCK\Domain\Agent\WorkContext::member($sender->id);
        // another context: /mcp project:<number>: … or /mcp member:<number>: …
        if (preg_match('~^\s*((?:project|member):\d+|global|owners):\s*(.*)$~s', $argument, $m) === 1) {
            // the old word of the global context is still understood in a command
            $context = $m[1] === \OpenCCK\Domain\Agent\WorkContext::OLD_GLOBAL ? \OpenCCK\Domain\Agent\WorkContext::GLOBAL : $m[1];
            $argument = $m[2];
            if (!$this->mayManage($context, $sender)) {
                return t('service.mcp_commands.not_yours');
            }
        }
        // the command of a stdio server has spaces of its own: everything after ' -- ' is it
        [$head, $command] = array_pad(explode(' -- ', trim($argument), 2), 2, null);
        $parts = preg_split('~\s+~', trim((string) $head)) ?: [];
        $action = $parts[0] ?? '';
        $name = $parts[1] ?? '';
        // spec: brief/skills-mcp.md#mcp-машины — an entry of a machine lives in .mcp.json on the machine: it is turned on
        //       and off here, taken out there
        $onMachine = $name !== '' && str_starts_with(($this->servers->find($context, $name)->url ?? ''), \OpenCCK\App\Machine\MachineMcp::PREFIX);
        try {
            if ($onMachine && in_array($action, ['on', 'off', 'remove'], true)) {
                return match ($action) {
                    'on' => $this->manager->approve($context, $name, new TimeoutCancellation(60)),
                    'off' => $this->manager->disable($context, $name) ? sprintf(t('service.mcp_commands.mcp_server_vyklyuchen'), $name) : sprintf(t('service.mcp_commands.mcp_servera_net'), $name),
                    default => sprintf(t('machine.mcp.on_machine'), $name),
                };
            }
            return match ($action) {
                '' => $this->list($context),
                'add' => $this->add($context, $name, $parts[2] ?? '', $parts[3] ?? null),
                'connect' => $this->connect === null || $name === '' ? t('service.mcp_commands.connect_usage') : ($this->connect)($context, $name, $sender, true)[1],
                'stdio' => $command === null || trim($command) === '' || $name === '' ? t('service.mcp_commands.stdio_usage') : $this->add($context, $name, 'stdio:' . trim($command), $parts[2] ?? null),
                'on' => $this->on($context, $name, $parts[2] ?? null, $sender),
                'off' => ($this->files?->switch($context, $name, false) ?? $this->manager->disable($context, $name)) ? sprintf(t('service.mcp_commands.mcp_server_vyklyuchen'), $name) : sprintf(t('service.mcp_commands.mcp_servera_net'), $name),
                'remove' => ($this->files?->drop($context, $name) ?? $this->manager->remove($context, $name)) ? sprintf(t('service.mcp_commands.mcp_server_udalen'), $name) : sprintf(t('service.mcp_commands.mcp_servera_net'), $name),
                'tools' => $this->tools($context, $name, $parts[2] ?? '', $parts[3] ?? ''),
                default => t('service.mcp_commands.mcp_spisok_mcp_add_imya')
                    . t('service.mcp_commands.mcp_tools_imya_include_exclude'),
            };
        } catch (DomainException|\InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    /**
     * /mcp on <name> [mark]: approves the entry the sender has seen — by its card (an owner of the agent gets it) or by
     * the answer of this command, whose mark names the entry. Any other entry is shown, and nothing is approved.
     *
     * spec: brief/skills-mcp.md#одобрение-командой
     */
    private function on(string $context, string $name, ?string $mark, \OpenCCK\Domain\Entity\Member $sender): string {
        if ($this->files === null) {
            return $this->manager->approve($context, $name, new TimeoutCancellation(60));
        }
        if ($mark !== null) {
            return preg_match('~^[0-9a-f]{12}$~D', $mark) === 1 ? $this->files->approve($context, $name, $sender, $mark) : t('mcp.cards.decided');
        }
        $entry = $this->files->current($context, $name);
        if ($entry === null) {
            // no such entry, or the file is not read: the approval says which. An entry that appears meanwhile has no such mark
            return $this->files->approve($context, $name, $sender, '-');
        }
        if ($this->files->approved($context, $entry) || ($sender->isAgentOwner() && $this->files->shown($context, $entry))) {
            return $this->files->approve($context, $name, $sender, $entry->tag());
        }
        $problem = (new McpEntryGuard())->problem($entry);
        if ($problem !== null) {
            return $problem;
        }
        $command = sprintf('/mcp %son %s %s', $context === \OpenCCK\Domain\Agent\WorkContext::member($sender->id) ? '' : $context . ': ', $name, $entry->tag());
        return ($this->card === null ? $entry->address() : ($this->card)($context, $entry)) . "\n\n" . sprintf(t('mcp.cards.not_seen'), $command);
    }

    /**
     * Another context is managed by its own: a member's by that member, a project's by its owner; an owner of the agent
     * manages every one. Its connections take secrets from the vault of the context's owner, so this is that vault too.
     *
     * spec: brief/skills-mcp.md#как-сделано-команды-mcp
     */
    private function mayManage(string $context, \OpenCCK\Domain\Entity\Member $sender): bool {
        if ($sender->isAgentOwner()) {
            return true;
        }
        [$kind, $id] = array_pad(explode(':', $context, 2), 2, '');
        if ($kind === \OpenCCK\Domain\Agent\WorkContext::GLOBAL) {
            // the global context is the agent owners' alone
            return false;
        }
        if ($kind === 'member') {
            return (int) $id === $sender->id;
        }
        return $this->projectOwner !== null && ($this->projectOwner)((int) $id) === $sender->id;
    }

    /** /mcp tools <name> include a,b* | exclude c* | all */
    private function tools(string $context, string $name, string $mode, string $masks): string {
        $server = match ($mode) {
            'include' => $this->manager->filter($context, $name, $masks, '', new TimeoutCancellation(60)),
            'exclude' => $this->manager->filter($context, $name, null, $masks, new TimeoutCancellation(60)),
            'all' => $this->manager->filter($context, $name, null, '', new TimeoutCancellation(60)),
            default => null,
        };
        if ($server === null) {
            return t('service.mcp_commands.mcp_tools_imya_include_imena');
        }
        return sprintf(t('service.mcp_commands.instrumenty_mcp_servera'), $server->name, self::filterText($server));
    }

    private static function filterText(McpConnection $server): string {
        return match (true) {
            $server->include === '' => t('service.mcp_commands.ni_odnogo'),
            $server->include !== null => t('service.mcp_commands.tolko') . $server->include,
            $server->exclude !== '' => t('service.mcp_commands.vse_krome') . $server->exclude,
            default => t('service.mcp_commands.vse'),
        };
    }

    /** An entry of the context's file from the command: a url with a bearer secret, or a command with one variable. */
    private function add(string $context, string $name, string $url, ?string $secret): string {
        // the checks of the address and of stdio stay the manager's
        $this->manager->checkAddress($url);
        if ($this->files === null) {
            $server = $this->manager->add($context, $name, $url, $secret);
            return sprintf(t('service.mcp_commands.mcp_server_dobavlen_i_zhdet'), $server->name, $server->name);
        }
        if (str_starts_with($url, 'stdio:')) {
            $words = preg_split('~\s+~', trim(substr($url, 6))) ?: [];
            [$secretName, $variable] = array_pad(explode(':', (string) $secret, 2), 2, 'MCP_TOKEN');
            $raw = ['command' => (string) array_shift($words), 'args' => $words, 'env' => $secret === null ? [] : [$variable => '{' . $secretName . '}']];
        } else {
            $raw = ['url' => $url, 'headers' => $secret === null ? [] : ['Authorization' => 'Bearer {' . $secret . '}']];
        }
        try {
            $entry = McpEntry::fromArray($name, $raw);
        } catch (\InvalidArgumentException $e) {
            throw new DomainException($e->getMessage());
        }
        if ($this->servers->find($context, $name) !== null) {
            throw new DomainException(sprintf(t('repository.postgres_mcp_server.mcp_server_uzhe_est'), $name));
        }
        try {
            $this->files->put($context, $entry);
        } catch (\InvalidArgumentException $e) {
            throw new DomainException($e->getMessage());
        }
        // an entry that cannot run is kept waiting and says why
        return (new McpEntryGuard())->problem($entry) ?? sprintf(t('service.mcp_commands.mcp_server_dobavlen_i_zhdet'), $name, $name);
    }

    /** Where a connection runs: its address, or the machine and the folder of an entry of a machine. */
    private static function where(McpConnection $s): string {
        $a = \OpenCCK\App\Machine\MachineMcp::addressOf($s);
        if ($a === null) {
            return $s->url;
        }
        $folder = $a['folder'] === \OpenCCK\App\Machine\MachineSkills::WORK ? t('machine.skills.work') : sprintf(t('machine.skills.project'), (int) substr($a['folder'], strlen('project:')));
        return sprintf(t('machine.mcp.where'), $a['machine'], $folder, $a['kind']);
    }

    private function list(string $context): string {
        $all = $this->servers->inContext($context);
        if ($all === []) {
            return t('service.mcp_commands.mcp_serverov_net_mcp_add');
        }
        return t('service.mcp_commands.mcp_servery') . implode("\n", array_map(fn(McpConnection $s): string => sprintf(
            '%s — %s, %s%s%s',
            $s->name,
            // an entry of a machine is named by its machine and folder, never by what it runs
            self::where($s),
            // spec: brief/skills-mcp.md#три-слоя-установленный-mcp-запись-подключение — the state of each connection
            t('service.mcp_commands.state.' . $s->status),
            $s->note === '' ? '' : ' (' . $s->note . ')',
            ($tools = $this->manager->tools($s->key())) === [] ? '' : ': ' . implode(', ', $tools),
        ), $all));
    }
}
