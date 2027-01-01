<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Machines;

use Amp\Cancellation;
use Amp\CancelledException;
use Closure;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\NeedsMachine;
use OpenCCK\App\Agent\Tool\DecidedByMember;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Machine\MachineFailure;
use OpenCCK\App\Machine\MachineHub;
use OpenCCK\App\Machine\MachineScreen;
use OpenCCK\App\Machine\MachineTarget;
use OpenCCK\CommandPolicy\CardText;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\CommandAuditRepository;
use OpenCCK\Domain\Repository\MachineRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\delay;
use function Mercurius\I18n\t;

/**
 * The screen of a connected machine shared with --screen (computer use): a screenshot or a zoom of a region, described
 * by a vision model with coordinates in pixels of the shot; and actions — move, clicks, drag, scroll, typing, keys —
 * whose coordinates refer to that shot (`space`). A shot is outside data: the run is marked and saved grants stop
 * applying, so every action after it waits for the card of the holder, which shows the agent's reason (Б38, Б40).
 * Another holder's screen is shown only by its holder's card (Б39). Combinations and text that are never typed are
 * refused before the card.
 *
 * spec: brief/connections.md#экран-и-ввод
 * ref: references/hermes-agent/tools/computer_use/tool.py@e96221fa:L44-L66 (_reject_unsafe) — the hard refusals before
 *      the approval; L458-L485 (_ACTIONS) — every input action asks, a capture does not
 */
final class MachineScreenTool implements Tool, GrantKeyed, PreparesCall, DecidedByMember, ReadsOutside, NeedsMachine {
    public const NAME = 'machine_screen';
    private const SHOTS = ['screenshot', 'zoom'];
    private const ACTIONS = ['move', 'click', 'double_click', 'right_click', 'middle_click', 'drag', 'scroll', 'type', 'key'];
    private const POINTED = ['move', 'click', 'double_click', 'right_click', 'middle_click', 'drag', 'scroll'];
    private const WAIT_MAX = 10;

    /**
     * @param Closure(string, string, ToolContext): array{text: ?string, model: string, error: ?string} $look the vision model:
     *        PNG bytes and the question
     */
    public function __construct(
        private readonly MachineScreen $screen,
        private readonly MachineTarget $target,
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly MemberRepository $members,
        private readonly CommandAuditRepository $audit,
        private readonly ?Sandbox $sandbox,
        private readonly Closure $look,
        private readonly LoggerInterface $logger,
    ) {}

    public function definition(): ToolDefinition {
        $space = ['type' => 'object', 'properties' => [
            'w' => ['type' => 'integer', 'minimum' => 1],
            'h' => ['type' => 'integer', 'minimum' => 1],
            'region' => ['type' => 'array', 'items' => ['type' => 'integer'], 'minItems' => 4, 'maxItems' => 4],
        ], 'required' => ['w', 'h'], 'additionalProperties' => false, 'description' => t('tool.machine_screen.space')];
        return new ToolDefinition(self::NAME, t('tool.machine_screen.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => [...self::SHOTS, ...self::ACTIONS, 'wait']],
                'machine' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 64, 'description' => t('tool.machine_run.machine')],
                'reason' => ['type' => 'string', 'maxLength' => 300, 'description' => t('tool.machine_screen.reason')],
                'x' => ['type' => 'integer'], 'y' => ['type' => 'integer'], 'x2' => ['type' => 'integer'], 'y2' => ['type' => 'integer'],
                'button' => ['type' => 'string', 'enum' => ['left', 'right', 'middle']],
                'text' => ['type' => 'string', 'maxLength' => 4000],
                'keys' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.machine_screen.keys')],
                'dx' => ['type' => 'integer', 'minimum' => -50, 'maximum' => 50],
                'dy' => ['type' => 'integer', 'minimum' => -50, 'maximum' => 50],
                'space' => $space,
                // spec: brief/connections.md#экран-и-ввод — several monitors
                'display' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 16, 'description' => t('tool.machine_screen.display')],
                'question' => ['type' => 'string', 'maxLength' => 500, 'description' => t('tool.machine_screen.question')],
                'seconds' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::WAIT_MAX],
            ],
            'required' => ['action', 'machine'],
            'additionalProperties' => false,
        ]);
    }

    public function available(): bool {
        return $this->hub->reachableMachineIds() !== [];
    }

    public function prepare(array $args, Member $member, MemberPolicy $policy, Cancellation $cancellation): array|string {
        $action = Args::string($args, 'action') ?? '';
        if (!in_array($action, [...self::SHOTS, ...self::ACTIONS, 'wait'], true)) {
            return t('tool.machine_screen.bad_action');
        }
        if (in_array($action, self::ACTIONS, true) && trim(Args::string($args, 'reason') ?? '') === '') {
            return t('tool.machine_screen.need_reason');
        }
        if ((in_array($action, self::POINTED, true) || $action === 'zoom') && (Args::int($args, 'x') === null || Args::int($args, 'y') === null || self::space($args) === null)) {
            return t('tool.machine_screen.need_point');
        }
        if (in_array($action, ['drag', 'zoom'], true) && (Args::int($args, 'x2') === null || Args::int($args, 'y2') === null)) {
            return t('tool.machine_screen.need_point');
        }
        if ($action === 'key' && (self::blockedKeys(Args::string($args, 'keys') ?? '') || trim(Args::string($args, 'keys') ?? '') === '')) {
            return t('tool.machine_screen.blocked_keys');
        }
        if ($action === 'type' && self::blockedText(Args::string($args, 'text') ?? '')) {
            return t('tool.machine_screen.blocked_text');
        }
        return $this->target->fix($args, Args::string($args, 'machine') ?? '', $member, $policy, $cancellation);
    }

    public function danger(array $args): DangerClass {
        $action = Args::string($args, 'action') ?? '';
        if (in_array($action, self::ACTIONS, true)) {
            return DangerClass::Irreversible;
        }
        return $action !== 'wait' && $this->held($args) ? DangerClass::Irreversible : DangerClass::Read;
    }

    /** By machine and kind of action; another holder's machine — only its own grant. */
    public function grantKey(array $args): ?string {
        if ($this->danger($args) === DangerClass::Read) {
            return null;
        }
        $action = Args::string($args, 'action') ?? '';
        $key = sprintf('machine-screen:%d:%s', Args::int($args, 'machine_id') ?? 0, in_array($action, self::SHOTS, true) ? 'shot' : $action);
        return $this->held($args) ? GrantKeys::HELD_MACHINE . $key : $key;
    }

    public function describe(array $args): string {
        $action = Args::string($args, 'action') ?? '';
        $what = match ($action) {
            'type' => sprintf(t('tool.machine_screen.describe_type'), CardText::command(Args::string($args, 'text') ?? '')),
            'key' => sprintf(t('tool.machine_screen.describe_key'), CardText::command(Args::string($args, 'keys') ?? '')),
            'screenshot', 'zoom' => t('tool.machine_screen.describe_shot'),
            default => sprintf(t('tool.machine_screen.describe_point'), $action, Args::int($args, 'x') ?? 0, Args::int($args, 'y') ?? 0, self::space($args)['w'] ?? 0, self::space($args)['h'] ?? 0) . self::extent($args),
        };
        $reason = trim(Args::string($args, 'reason') ?? '');
        return sprintf(t('tool.machine_screen.describe'), Args::string($args, 'machine_name') ?? '', Args::int($args, 'machine_id') ?? 0, Args::string($args, 'fingerprint') ?? '', $what)
            . ($reason === '' ? '' : "\n" . sprintf(t('tool.machine_screen.describe_reason'), CardText::command($reason)));
    }

    public function decider(array $args): ?Member {
        $holder = Args::int($args, 'holder');
        return $holder === null ? null : $this->members->find($holder);
    }

    /** A screenshot is outside data whoever holds the machine; an action — when the machine is another holder's. */
    public function readsOutside(array $args): bool {
        return in_array(Args::string($args, 'action'), self::SHOTS, true) || $this->held($args);
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 120;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $machine = $this->machines->byId(Args::int($args, 'machine_id') ?? 0);
        if ($machine === null || $machine->type !== Machine::TYPE_MACHINE || $machine->memberId !== Args::int($args, 'holder') || $machine->status !== Machine::ACTIVE) {
            return ToolResult::error(sprintf(t('tool.machine_run.not_found'), Args::string($args, 'machine') ?? ''));
        }
        $action = Args::string($args, 'action') ?? '';
        if ($action === 'wait') {
            delay((float) max(1, min(self::WAIT_MAX, Args::int($args, 'seconds') ?? 1)), cancellation: $context->cancellation);
            return ToolResult::ok(t('tool.machine_screen.waited'));
        }
        $record = ['member' => $context->member->id, 'run' => $context->runId, 'server' => 'machine:' . $machine->id, 'command' => SecretMasker::mask(self::journalLine($args)), 'class' => in_array($action, self::SHOTS, true) ? 'read' : 'change', 'exit' => null, 'ms' => null, 'error' => null];
        try {
            $this->audit->append(['event' => 'start'] + $record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal is down; the screen action did not run', ['machine' => $machine->id, 'error' => $e::class]);
            return ToolResult::error(t('server.server_console.zhurnal_komand_nedostupen_komanda_ne'));
        }
        $started = hrtime(true);
        try {
            $text = in_array($action, self::SHOTS, true) ? $this->shoot($machine, $args, $context) : $this->act($machine, $args, $context);
        } catch (MachineFailure $e) {
            $this->journal(['event' => $e->refused ? 'refused' : 'failed', 'error' => mb_substr($e->getMessage(), 0, 300)] + $record);
            return ToolResult::error($e->getMessage());
        } catch (CancelledException $e) {
            $this->journal(['event' => 'failed', 'error' => 'cancelled'] + $record);
            throw $e;
        }
        $this->journal(['event' => 'done', 'exit' => 0, 'ms' => (int) ((hrtime(true) - $started) / 1_000_000)] + $record);
        return ToolResult::ok($text);
    }

    /** @param array<string, mixed> $args */
    private function shoot(Machine $machine, array $args, ToolContext $context): string {
        $zoom = null;
        if (Args::string($args, 'action') === 'zoom') {
            $zoom = ['space' => self::space($args) ?? ['w' => 1, 'h' => 1], 'box' => [Args::int($args, 'x') ?? 0, Args::int($args, 'y') ?? 0, Args::int($args, 'x2') ?? 0, Args::int($args, 'y2') ?? 0]];
        }
        $shot = $this->screen->shot($machine, MachineScreen::SIDE_DEFAULT, $zoom, $context->cancellation, Args::int($args, 'display') ?? 0);
        $space = json_encode($shot['space'], JSON_THROW_ON_ERROR);
        // a copy only in a private chat of the holder, asked by the holder: a screen is not put where others see it (Б39);
        // the private chat of an agent owner may run in the shared context of the owners — the copy goes to the folder
        // of the run, where send_file reads it (spec: brief/agent-loop.md#папка-контекста)
        $copy = '';
        $limits = $context->policy?->sandbox;
        $place = $context->policy->mcpContext ?? '';
        if ($this->sandbox !== null && $limits !== null && !$this->held($args) && (str_starts_with($place, 'member:') || $place === \OpenCCK\Domain\Agent\WorkContext::GLOBAL)) {
            $path = 'machines/screen-' . date('Ymd-His') . '.png';
            try {
                $this->sandbox->put(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, $shot['png'], $context->cancellation);
                $copy = "\n" . sprintf(t('tool.machine_screen.copy'), $path);
            } catch (Throwable) {
                // the description is what matters; a copy that did not fit is no failure
            }
        }
        $question = sprintf(t('tool.machine_screen.vision_question'), $shot['width'], $shot['height'], trim(Args::string($args, 'question') ?? ''));
        $seen = ($this->look)($shot['png'], $question, $context);
        $head = sprintf(t('tool.machine_screen.shot'), $shot['width'], $shot['height'], $space);
        if ($seen['text'] === null) {
            return $head . "\n" . sprintf(t('tool.machine_screen.no_vision'), $seen['error'] ?? '') . $copy;
        }
        return $head . "\n" . sprintf(t('tool.media.frames'), $seen['model'], SecretMasker::mask($seen['text'])) . $copy;
    }

    /** @param array<string, mixed> $args */
    private function act(Machine $machine, array $args, ToolContext $context): string {
        $action = Args::string($args, 'action') ?? '';
        $params = ['action' => $action, 'space' => self::space($args) ?? ['w' => 1, 'h' => 1]];
        foreach (['x', 'y', 'x2', 'y2', 'dx', 'dy', 'display'] as $k) {
            if (Args::int($args, $k) !== null) {
                $params[$k] = Args::int($args, $k);
            }
        }
        foreach (['button', 'text', 'keys'] as $k) {
            if (Args::string($args, $k) !== null) {
                $params[$k] = Args::string($args, $k);
            }
        }
        $this->screen->act($machine, $params, $context->cancellation);
        return sprintf(t('tool.machine_screen.done'), $action);
    }

    /** @param array<string, mixed> $args */
    private function held(array $args): bool {
        return Args::int($args, 'holder') !== Args::int($args, 'caller');
    }

    /**
     * @param array<string, mixed> $args
     * @return array{w: int, h: int, region?: list<int>}|null
     */
    private static function space(array $args): ?array {
        /** @var mixed $s */
        $s = $args['space'] ?? null;
        if (!is_array($s) || !is_int($s['w'] ?? null) || !is_int($s['h'] ?? null) || $s['w'] < 1 || $s['h'] < 1) {
            return null;
        }
        $out = ['w' => (int) $s['w'], 'h' => (int) $s['h']];
        /** @var mixed $region */
        $region = $s['region'] ?? null;
        if (is_array($region) && count($region) === 4 && array_filter($region, 'is_int') === $region) {
            $out['region'] = array_values(array_map('intval', $region));
        }
        return $out;
    }

    /**
     * What else the card must show (Б38): where a drag ends, how far a scroll goes, the region of a zoomed shot.
     *
     * @param array<string, mixed> $args
     */
    private static function extent(array $args): string {
        $out = '';
        if (Args::string($args, 'action') === 'drag') {
            $out .= sprintf(t('tool.machine_screen.describe_to'), Args::int($args, 'x2') ?? 0, Args::int($args, 'y2') ?? 0);
        }
        if (Args::string($args, 'action') === 'scroll') {
            $out .= sprintf(t('tool.machine_screen.describe_scroll'), Args::int($args, 'dx') ?? 0, Args::int($args, 'dy') ?? 0);
        }
        $region = self::space($args)['region'] ?? null;
        if ($region !== null) {
            $out .= sprintf(t('tool.machine_screen.describe_region'), $region[0], $region[1], $region[2], $region[3]);
        }
        return $out;
    }

    /** @param array<string, mixed> $args */
    private static function journalLine(array $args): string {
        $action = Args::string($args, 'action') ?? '';
        return match ($action) {
            'type' => 'screen type ' . mb_substr(Args::string($args, 'text') ?? '', 0, 200),
            'key' => 'screen key ' . (Args::string($args, 'keys') ?? ''),
            'screenshot' => 'screen shot',
            default => sprintf('screen %s %d,%d', $action, Args::int($args, 'x') ?? 0, Args::int($args, 'y') ?? 0),
        };
    }

    /**
     * ref: references/hermes-agent/tools/computer_use/tool.py@e96221fa:L44-L58 (_BLOCKED_KEY_COMBOS, _canon_key_combo)
     */
    public static function blockedKeys(string $combo): bool {
        // cmd and win are one key: both press the Windows or Super key on the machines served here
        $aliases = ['alt' => 'option', 'del' => 'delete', 'super' => 'win', 'meta' => 'win', 'windows' => 'win', 'command' => 'win', 'cmd' => 'win', 'control' => 'ctrl'];
        $parts = preg_split('~\s*[+\-\s]\s*~', strtolower(trim($combo)), -1, PREG_SPLIT_NO_EMPTY);
        $keys = array_map(static fn(string $k): string => $aliases[$k] ?? $k, $parts === false ? [] : $parts);
        foreach ([['cmd', 'shift', 'backspace'], ['cmd', 'option', 'backspace'], ['cmd', 'ctrl', 'q'], ['cmd', 'shift', 'q'], ['cmd', 'option', 'shift', 'q'], ['win', 'l'], ['ctrl', 'option', 'delete'], ['option', 'f4']] as $blocked) {
            if (array_diff(array_map(static fn(string $k): string => $aliases[$k] ?? $k, $blocked), $keys) === []) {
                return true;
            }
        }
        return false;
    }

    /** ref: references/hermes-agent/tools/computer_use/tool.py@e96221fa:L52-L54 (_BLOCKED_TYPE_PATTERNS) */
    public static function blockedText(string $text): bool {
        foreach (['~curl\s[^|]*\|\s*(ba)?sh~i', '~wget\s[^|]*\|\s*(ba)?sh~i', '~sudo\s+rm\s+-[a-z]*[rf]~i', '~rm\s+-[a-z]*r[a-z]*f?\s+/(\s|$)~i', '~:\(\)\s*\{\s*:\|:&\s*\};:~'] as $pattern) {
            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }
        return false;
    }

    /** @param array{member: ?int, run: ?int, server: string, command: string, class: string, event: string, exit: ?int, ms: ?int, error: ?string} $record */
    private function journal(array $record): void {
        try {
            $this->audit->append($record);
        } catch (Throwable $e) {
            $this->logger->error('Command journal record lost', ['server' => $record['server'], 'event' => $record['event'], 'error' => $e::class]);
        }
    }
}
