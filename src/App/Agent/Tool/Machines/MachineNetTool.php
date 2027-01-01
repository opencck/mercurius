<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Closure;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Sandbox\ForwardsPorts;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\NeedsMachine;
use OpenCCK\App\Agent\Tool\DecidedByMember;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineDoor;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Machine\DoorCredentials;
use OpenCCK\Domain\Repository\MachineNetRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The network of a connected machine: open and close directions (`allow`, `deny`, `list`), a route for MCP (`route`:
 * door credentials kept as a secret of the context, for `SSH_PROXY` and the like), a forward of a port into the
 * member's folder (`forward`: a Unix socket private to them) and `close`. Opening a direction waits for the card
 * of the holder of the machine; a route and a forward reach only directions already open for the context.
 *
 * spec: brief/connections.md#сеть-через-машину
 * ref: references/chisel/share/settings/remote.go@5ee6c74 — a forward names a local end and a remote host:port; here
 *      the local end is a socket in the member's folder and the remote end must be an open direction
 */
final class MachineNetTool implements Tool, GrantKeyed, PreparesCall, DecidedByMember, ReadsOutside, NeedsMachine {
    public const NAME = 'machine_net';
    private const ACTIONS = ['allow', 'deny', 'list', 'route', 'forward', 'close'];
    private const MINUTES_DEFAULT = 60;
    private const MINUTES_MAX = 480;

    /**
     * @param Closure(string, string, Member, ?int): void $storeSecret keeps the route: name, value, author, project
     * @param Closure(string, Member, ?int): bool $removeSecret drops it again
     */
    public function __construct(
        private readonly MachineNetRepository $net,
        private readonly MachineTarget $target,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MemberRepository $members,
        private readonly ?Sandbox $sandbox,
        private readonly Closure $storeSecret,
        private readonly Closure $removeSecret,
        private readonly string $doorHost,
        private readonly int $doorPort,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.machine_net.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                'machine' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => t('tool.machine_run.machine')],
                'host' => ['type' => 'string', 'maxLength' => 253, 'description' => t('tool.machine_net.host')],
                'port' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 65535],
                'minutes' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::MINUTES_MAX, 'description' => t('tool.machine_net.minutes')],
                'name' => ['type' => 'string', 'maxLength' => 64, 'description' => t('tool.machine_net.name')],
            ],
            'required' => ['action', 'machine'],
            'additionalProperties' => false,
        ]);
    }

    public function available(): bool {
        return $this->hub->reachableMachineIds() !== [];
    }

    /** The machine, the context and the direction fixed before the card. */
    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array|string {
        $action = Args::string($args, 'action') ?? '';
        if (!in_array($action, self::ACTIONS, true)) {
            return t('tool.machine_net.bad_action');
        }
        if (in_array($action, ['allow', 'deny', 'forward'], true)) {
            $host = MachineDoor::normal(Args::string($args, 'host') ?? '');
            $port = Args::int($args, 'port') ?? 0;
            if ($host === null || $port < 1 || $port > 65535) {
                return t('tool.machine_net.bad_direction');
            }
            $args['host'] = $host;
            $args['port'] = $port;
        }
        $place = $policy->mcpContext ?? '';
        $project = str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
        $args['context'] = $project === null ? \OpenCCK\Domain\Agent\WorkContext::member($member->id) : \OpenCCK\Domain\Agent\WorkContext::project($project);
        $args['project'] = $project;
        return $this->target->fix($args, Args::string($args, 'machine') ?? '', $member, $policy, $cancellation);
    }

    public function danger(array $args): DangerClass {
        $action = Args::string($args, 'action');
        if ($action === 'allow') {
            return DangerClass::Irreversible;
        }
        // a route, a forward or closing a direction on another holder's machine: its holder decides
        return in_array($action, ['route', 'forward', 'deny'], true) && $this->readsOutside($args) ? DangerClass::Irreversible : DangerClass::Read;
    }

    /** This direction on this machine for this context; another holder's machine — only its own grant. */
    public function grantKey(array $args): ?string {
        if ($this->danger($args) === DangerClass::Read) {
            return null;
        }
        $action = Args::string($args, 'action') ?? '';
        $key = $action === 'allow'
            ? sprintf('machine-net:%d:%s:%s:%d', Args::int($args, 'machine_id') ?? 0, Args::string($args, 'context') ?? '', Args::string($args, 'host') ?? '', Args::int($args, 'port') ?? 0)
            : sprintf('machine-net-use:%d:%s:%s', Args::int($args, 'machine_id') ?? 0, Args::string($args, 'context') ?? '', $action);
        return $this->readsOutside($args) ? GrantKeys::HELD_MACHINE . $key : $key;
    }

    public function describe(array $args): string {
        $action = Args::string($args, 'action') ?? '';
        return sprintf(
            t($action === 'allow' ? 'tool.machine_net.describe_allow' : 'tool.machine_net.describe_use'),
            Args::string($args, 'machine_name') ?? '',
            Args::int($args, 'machine_id') ?? 0,
            Args::string($args, 'fingerprint') ?? '',
            sprintf('%s:%d', Args::string($args, 'host') ?? '', Args::int($args, 'port') ?? 0),
            Args::string($args, 'context') ?? '',
            $action,
        );
    }

    public function decider(array $args): ?Member {
        $holder = Args::int($args, 'holder');
        return $holder === null ? null : $this->members->find($holder);
    }

    public function readsOutside(array $args): bool {
        return Args::int($args, 'holder') !== Args::int($args, 'caller');
    }

    public function untrusted(): bool {
        return false;
    }

    public function timeout(): int {
        return 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        $ctx = Args::string($args, 'context') ?? '';
        if ($machine === null || $machine->type !== Machine::TYPE_MACHINE || $machine->memberId !== Args::int($args, 'holder') || $machine->status !== Machine::ACTIVE || !MachineDoor::inContext($machine, $ctx)) {
            return ToolResult::error(sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        $host = Args::string($args, 'host') ?? '';
        $port = Args::int($args, 'port') ?? 0;
        $project = Args::int($args, 'project');
        try {
            return match (Args::string($args, 'action')) {
                'allow' => $this->allow($machine, $ctx, $host, $port, $context->member),
                'deny' => $this->net->deny($machine->id, $ctx, $host, $port)
                    ? ToolResult::ok(sprintf(t('tool.machine_net.denied'), $host, $port, $machine->name))
                    : ToolResult::error(sprintf(t('tool.machine_net.not_open'), $host, $port)),
                'list' => ToolResult::ok($this->listed($machine, $ctx, $context->member)),
                'route' => $this->route($machine, $ctx, $project, $context->member),
                'forward' => $this->forward($machine, $ctx, $host, $port, Args::int($args, 'minutes') ?? self::MINUTES_DEFAULT, $context),
                default => $this->close($machine, Args::string($args, 'name') ?? '', $project, $context),
            };
        } catch (SandboxFailure $e) {
            return ToolResult::error($e->getMessage());
        }
    }

    private function allow(Machine $machine, string $ctx, string $host, int $port, Member $by): ToolResult {
        $this->net->allow($machine->id, $ctx, $host, $port, $by->id);
        return ToolResult::ok(sprintf(t('tool.machine_net.allowed'), $host, $port, $machine->name, $machine->id));
    }

    private function listed(Machine $machine, string $ctx, Member $sender): string {
        $lines = [];
        foreach ($this->net->directions($machine->id, $ctx) as $d) {
            $lines[] = sprintf('%s:%d', $d['host'], $d['port']);
        }
        $out = $lines === [] ? sprintf(t('tool.machine_net.no_directions'), $machine->name) : sprintf(t('tool.machine_net.directions'), $machine->name) . "\n" . implode("\n", $lines);
        foreach ($this->net->keysOf($sender->id) as $key) {
            if ($key->machineId === $machine->id && $key->context === $ctx) {
                $out .= "\n" . ($key->kind === DoorCredentials::ROUTE
                    ? sprintf(t('tool.machine_net.route_line'), $key->label)
                    : sprintf(t('tool.machine_net.forward_line'), self::forwardName($key->label), $key->host ?? '', $key->port ?? 0, date('H:i', $key->expiresAt ?? time())));
            }
        }
        return $out;
    }

    /** Door credentials as a secret of the context: the model sees the name only. */
    private function route(Machine $machine, string $ctx, ?int $project, Member $sender): ToolResult {
        $name = 'MACHINE_' . $machine->id . '_ROUTE';
        // one route per machine and context: the secret is shared there, so every older one goes, whoever made it
        foreach ($this->net->keysTo($machine->id) as $old) {
            if ($old->kind === DoorCredentials::ROUTE && $old->context === $ctx) {
                $this->net->revokeKey($old->id);
            }
        }
        $password = bin2hex(random_bytes(32));
        $id = $this->net->addKey(hash('sha256', $password), $sender->id, $ctx, $machine->id, DoorCredentials::ROUTE, null, null, $name, null);
        try {
            ($this->storeSecret)($name, sprintf('socks5h://%s%d:%s@%s:%d', MachineDoor::LOGIN_PREFIX, $id, $password, $this->doorHost, $this->doorPort), $sender, $project);
        } catch (Throwable $e) {
            $this->net->revokeKey($id);
            return ToolResult::error(sprintf(t('tool.machine_net.no_secret'), $e->getMessage()));
        }
        return ToolResult::ok(sprintf(t('tool.machine_net.routed'), $name, $machine->name));
    }

    private function forward(Machine $machine, string $ctx, string $host, int $port, int $minutes, ToolContext $context): ToolResult {
        $limits = $context->policy?->sandbox;
        if (!$this->sandbox instanceof ForwardsPorts || $limits === null) {
            return ToolResult::error(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
        }
        if (!$this->net->allowed($machine->id, $ctx, $host, $port)) {
            return ToolResult::error(sprintf(t('tool.machine_net.not_open'), $host, $port));
        }
        $minutes = max(1, min(self::MINUTES_MAX, $minutes));
        $name = substr((string) preg_replace('~[^a-z0-9._-]+~', '-', strtolower($machine->name)), 0, 40) . '-' . $port;
        foreach ($this->net->keysOf($context->member->id, DoorCredentials::FORWARD) as $old) {
            if (self::forwardName($old->label) === $name) {
                return ToolResult::error(sprintf(t('tool.machine_net.forward_exists'), $name));
            }
        }
        $password = bin2hex(random_bytes(32));
        $id = $this->net->addKey(hash('sha256', $password), $context->member->id, $ctx, $machine->id, DoorCredentials::FORWARD, $host, $port, $name, $minutes * 60);
        try {
            $opened = $this->sandbox->forwardOpen(SandboxTool::holderOf($context), $limits, $name, $host, $port, $minutes * 60, ['host' => $this->doorHost, 'port' => $this->doorPort, 'login' => MachineDoor::LOGIN_PREFIX . $id, 'password' => $password], $context->cancellation);
        } catch (SandboxFailure $e) {
            $this->net->revokeKey($id);
            throw $e;
        }
        // the number of the relay goes with the name, to close it later
        $this->net->setLabel($id, $name . '#' . $opened['id']);
        return ToolResult::ok(sprintf(t('tool.machine_net.forwarded'), $host, $port, $machine->name, $opened['socket'], $minutes));
    }

    private function close(Machine $machine, string $name, ?int $project, ToolContext $context): ToolResult {
        foreach ($this->net->keysOf($context->member->id) as $key) {
            if ($key->machineId !== $machine->id) {
                continue;
            }
            if ($key->kind === DoorCredentials::FORWARD && self::forwardName($key->label) === $name) {
                $this->net->revokeKey($key->id);
                $relay = substr($key->label, strlen($name) + 1);
                $limits = $context->policy?->sandbox;
                if ($this->sandbox instanceof ForwardsPorts && $limits !== null && $relay !== '') {
                    $this->sandbox->forwardClose(SandboxTool::holderOf($context), $limits, $relay);
                }
                return ToolResult::ok(sprintf(t('tool.machine_net.closed'), $name));
            }
            if ($key->kind === DoorCredentials::ROUTE && $key->label === $name) {
                $this->net->revokeKey($key->id);
                ($this->removeSecret)($name, $context->member, $project);
                return ToolResult::ok(sprintf(t('tool.machine_net.closed'), $name));
            }
        }
        return ToolResult::error(sprintf(t('tool.machine_net.nothing_to_close'), $name));
    }

    private static function forwardName(string $label): string {
        $hash = strpos($label, '#');
        return $hash === false ? $label : substr($label, 0, $hash);
    }
}
