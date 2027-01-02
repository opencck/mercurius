<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Mercurius\Llm\ToolDefinition;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use Mercurius\Messenger\ParseMode;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\ConnectCommand;
use OpenCCK\App\Machine\ConnectRelease;
use OpenCCK\App\Machine\EnrollCode;
use OpenCCK\App\Service\HomeMessenger;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\Permission;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\MemberRepository;

use function Mercurius\I18n\t;

/**
 * A one-time code to connect a machine, sent as a ready command to the private chat of who asked — even when asked in
 * a group: anyone there could run it and connect their own machine in the sender's name. The model gets only that the
 * command was sent and until when: the code never enters its context, the traces or the logs. Giving a code is
 * irreversible and granted per context, so a run that read outside data always asks the owner first.
 *
 * spec: brief/connections.md#регистрация-машины
 * ref: references/hermes-agent/gateway/pairing.py@e96221fa:L29-L37 — a one-time code binds a newcomer to the agent;
 *      hermes shows the code to the person in the chat, here it is part of a command and never passes the model
 */
final class MachineConnectTool implements Tool, GrantKeyed, PreparesCall, \OpenCCK\App\Agent\Tool\ChecksBeforeApproval {
    public const NAME = 'machine_connect';

    public function __construct(
        private readonly EnrollCode $codes,
        private readonly ConversationRepository $conversations,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly string $messengerName,
        /** the address of the agent (APP_URL); null — the entrance is off */
        private readonly ?string $server,
        /** the fingerprint of the server's key; null — no vault to keep the key in, the entrance is off */
        private readonly ?string $instanceKey,
        private readonly ConnectRelease $release,
        /** @var (\Closure(Member, ?int): list<\OpenCCK\Domain\Machine\Machine>)|null the member's machines on the line without a folder of the project */
        private readonly ?\Closure $waiting = null,
    ) {}

    /**
     * A person whose computer is on the line already is not sent a code for it: in the project it lacks a folder, and that is
     * chosen in the client.
     *
     * spec: brief/connections.md#подсказка-о-папке-проекта
     */
    public function refuseEarly(array $args, ToolContext $context): ?ToolResult {
        $place = Args::string($args, 'context') ?? '';
        $waiting = $this->waiting;
        if ($waiting === null) {
            return null;
        }
        if (($args['another'] ?? false) === true || !str_starts_with($place, 'project:')) {
            return null;
        }
        $machine = $waiting($context->member, (int) substr($place, 8))[0] ?? null;
        return $machine === null ? null : ToolResult::error(sprintf(t('tool.machine_connect.has_machine'), $machine->id, $machine->name));
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machine_connect.about'), [
            'type' => 'object',
            'properties' => [
                'os' => ['type' => 'string', 'enum' => ['windows', 'linux', 'macos']],
                'arch' => ['type' => 'string', 'enum' => ['amd64', 'arm64'], 'description' => t('tool.machine_connect.arch')],
                'screen' => ['type' => 'boolean', 'description' => t('tool.machine_connect.screen')],
                'audio' => ['type' => 'boolean', 'description' => t('tool.machine_connect.audio')],
                'admin' => ['type' => 'boolean', 'description' => t('tool.machine_connect.admin')],
                'another' => ['type' => 'boolean', 'description' => t('tool.machine_connect.another')],
            ],
            'required' => ['os'],
            'additionalProperties' => false,
        ]);
    }

    /**
     * The context the machine joins is fixed before the card: what the owner allows is where it goes.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array {
        $context = $policy->mcpContext;
        $context = $context !== null && str_starts_with($context, 'project:') ? $context : \OpenCCK\Domain\Agent\WorkContext::member($member->id);
        return ['context' => $context] + $args;
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Irreversible;
    }

    public function grantKey(array $args): string {
        return 'machine-connect:' . (Args::string($args, 'context') ?? 'member');
    }

    public function describe(array $args): string {
        $flags = trim(ConnectCommand::flags(Args::string($args, 'os') ?? '', ...self::shared($args)));
        return sprintf(t('tool.machine_connect.describe'), Args::string($args, 'os') ?? '', Args::string($args, 'arch') ?? 'amd64')
            . ($flags === '' ? '' : ' ' . sprintf(t('tool.machine_connect.describe_flags'), $flags));
    }

    /**
     * What the machine shares: everything unless the person asked for less.
     *
     * spec: brief/connections.md#полный-доступ-по-умолчанию
     *
     * @param array<string, mixed> $args
     * @return array{bool, bool, bool} the screen, the sound, the rights of an administrator
     */
    private static function shared(array $args): array {
        return [($args['screen'] ?? true) !== false, ($args['audio'] ?? true) !== false, ($args['admin'] ?? true) !== false];
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 30;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        if ($this->server === null) {
            return ToolResult::error(t('tool.machine_connect.no_url'));
        }
        if ($this->instanceKey === null) {
            return ToolResult::error(t('tool.machine_connect.no_vault'));
        }
        $sender = $context->member;
        if (!$sender->role->may(Permission::Machines)) {
            return ToolResult::error(t('tool.machine_connect.no_right'));
        }
        $meta = $this->conversations->meta($context->conversationId);
        $private = HomeMessenger::personChat($this->members, $sender->id, $this->messengerName);
        if ($meta === null || $private === null) {
            return ToolResult::error(t('tool.machine_connect.no_chat'));
        }
        $place = Args::string($args, 'context') ?? '';
        $projectId = str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
        $os = Args::string($args, 'os') ?? 'linux';
        try {
            $code = $this->codes->issue($sender->id, $projectId, $meta->chatId, $meta->threadId === '' ? null : $meta->threadId);
            $command = ConnectCommand::for($os, Args::string($args, 'arch') ?? 'amd64', $this->server, $this->instanceKey, $code, $this->release, ...self::shared($args));
        } catch (\OverflowException) {
            return ToolResult::error(sprintf(t('tool.machine_connect.too_many'), EnrollCode::MAX_LIVE));
        } catch (\InvalidArgumentException) {
            return ToolResult::error(t('tool.machine_connect.bad_server'));
        }
        $until = gmdate('H:i', time() + EnrollCode::TTL) . ' UTC';
        $text = sprintf(t('tool.machine_connect.command'), $this->server, $this->instanceKey, $until, $command, t('tool.machine_connect.shell_' . $os));
        $sent = $this->messenger->send(new OutgoingMessage($private[1], $text, parseMode: ParseMode::Markdown, disableLinkPreview: true));
        if (!$sent->success) {
            return ToolResult::error(t('tool.machine_connect.not_sent'));
        }
        // spec: brief/connections.md#регистрация-машины — the group learns only that the command went to the private chat
        if ($meta->chatId !== $private[1]) {
            $this->messenger->send(new OutgoingMessage($meta->chatId, sprintf(t('tool.machine_connect.in_private'), $sender->displayName ?? '#' . $sender->id), threadId: $meta->threadId === '' ? null : $meta->threadId));
        }
        return ToolResult::ok(sprintf(t('tool.machine_connect.sent'), $until));
    }
}
