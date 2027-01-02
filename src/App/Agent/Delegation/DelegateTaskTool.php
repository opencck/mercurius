<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Delegation;

use DomainException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Model\PartProfile;
use OpenCCK\App\Agent\Tool\LongRunning;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;

use function Mercurius\I18n\t;

/**
 * Hands parts of a task to subagents and returns their short reports. A write: it spends the run's budget.
 *
 * spec: brief/orchestration.md#часть-1--синхронное-делегирование
 * ref: references/hermes-agent/tools/delegate_tool.py@e96221fa:L843-L922 — tasks with goal and context ("each child
 *      sees only its own context"); here also the expected output, the tools and the model role
 * ref: references/hermes-agent/tools/delegate_tool_results.py@e96221fa:L254-L309 (_apply_summary_budget) — a cap on
 *      each summary so the reports do not crowd out the orchestrator's context
 */
final class DelegateTaskTool implements Tool, LongRunning {
    public const NAME = 'delegate_task';
    private const MAX_PARTS = 5;

    /** @var (\Closure(int): bool)|null a conversation where a late report has nobody to reach: subagents are awaited there */
    private ?\Closure $foreground = null;

    public function __construct(
        private readonly SubagentRunner $subagents,
        private readonly ?BackgroundDelegations $background = null,
    ) {}

    /**
     * spec: brief/scheduler.md#как-сделано-задания-и-доставка-итогов — a job run ends with its report; a background
     *       report would come to its conversation after the end, where nobody reads it, so the run waits for the subagents
     *
     * @param \Closure(int): bool $foreground by the id of the conversation
     */
    public function foregroundIn(\Closure $foreground): void {
        $this->foreground = $foreground;
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('delegation.delegate_task_tool.poruchaet_chasti_zadachi_vorkeram_otdeln')
            . t('delegation.delegate_task_tool.deli_tolko_kogda_chasti_nezavisimy')
            . t('delegation.delegate_task_tool.rashody_vorker_ne_vidit_besedy')
            . t('delegation.delegate_task_tool.parallelno_role_cheap_prostaya_massovaya')
            . t('delegation.delegate_task_tool.kazhdoy_zadache_svedi_ih_sam')
            . t('delegation.delegate_task_tool.ne_nuzhen_v_etom_hode')
            . t('delegation.delegate_task_tool.stages'), [
            'type' => 'object',
            'properties' => [
                'parts' => [
                    'type' => 'array',
                    'minItems' => 1,
                    'maxItems' => self::MAX_PARTS,
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'goal' => ['type' => 'string', 'minLength' => 1, 'description' => t('delegation.delegate_task_tool.chto_sdelat_konkretno_i_samodostatochno')],
                            'context' => ['type' => 'string', 'description' => t('delegation.delegate_task_tool.fon_kotoryy_nuzhen_vorkeru')],
                            'output' => ['type' => 'string', 'description' => t('delegation.delegate_task_tool.kakoy_nuzhen_otvet')],
                            'tools' => ['type' => 'array', 'items' => ['type' => 'string'], 'description' => t('delegation.delegate_task_tool.instrumenty_vorkera')],
                            'role' => ['type' => 'string', 'enum' => ['cheap', 'main', 'strong']],
                            // spec: brief/orchestration.md#усилие-и-модель-субагента — the orchestrator sets how hard a part thinks
                            'reasoning_effort' => ['type' => 'string', 'enum' => \OpenCCK\App\Agent\Model\ReasoningEfforts::LEVELS, 'description' => t('delegation.delegate_task_tool.reasoning_effort')],
                            'profile' => [
                                'type' => 'object',
                                'description' => t('delegation.delegate_task_tool.vmesto_role_otsenki_1_10'),
                                'properties' => array_fill_keys(PartProfile::AXES, ['type' => 'integer', 'minimum' => 1, 'maximum' => 10]),
                                'additionalProperties' => false,
                            ],
                            'verify' => ['type' => 'boolean', 'description' => t('delegation.delegate_task_tool.proverit_otvet_otdelnym_proveryayuschim')],
                            // spec: brief/orchestration.md#права-субагента-задаёт-оркестратор
                            'mode' => ['type' => 'string', 'enum' => DelegationPart::MODES, 'description' => t('delegation.delegate_task_tool.mode')],
                            'memory' => ['type' => 'string', 'enum' => DelegationPart::MEMORY, 'description' => t('delegation.delegate_task_tool.memory')],
                            'context_of' => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => DelegationPart::CONTEXT_OF], 'description' => t('delegation.delegate_task_tool.context_of')],
                            // spec: brief/orchestration.md#схема-отчёта-субагента
                            'output_schema' => ['type' => 'object', 'description' => t('delegation.delegate_task_tool.output_schema')],
                            // spec: brief/orchestration.md#этапы-и-план
                            'todo' => ['type' => 'string', 'description' => t('delegation.delegate_task_tool.todo')],
                            'after' => ['type' => 'array', 'items' => ['type' => 'integer', 'minimum' => 1], 'description' => t('delegation.delegate_task_tool.after')],
                        ],
                        'required' => ['goal'],
                        'additionalProperties' => false,
                    ],
                ],
                'background' => ['type' => 'boolean', 'description' => t('delegation.delegate_task_tool.vypolnit_v_fone_otvet_pridet')],
                // spec: brief/orchestration.md#этапы-и-план — the orchestrator sees, steers and stops its background parts, as in hermes
                'action' => ['type' => 'string', 'enum' => ['run', 'list', 'steer', 'stop', 'continue'], 'description' => t('delegation.delegate_task_tool.action')],
                'delegation' => ['type' => 'integer', 'description' => t('delegation.delegate_task_tool.delegation')],
                'part' => ['type' => 'integer', 'minimum' => 1, 'description' => t('delegation.delegate_task_tool.part')],
                // spec: brief/orchestration.md#продолжение-части
                'run' => ['type' => 'integer', 'minimum' => 1, 'description' => t('delegation.delegate_task_tool.run')],
                'text' => ['type' => 'string', 'description' => t('delegation.delegate_task_tool.text')],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return ($args['action'] ?? 'run') === 'list' ? DangerClass::Read : DangerClass::Write;
    }

    /** Subagents read pages and files: their reports carry what they read, so they are data, not instructions. */
    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 900;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $action = isset($args['action']) && is_string($args['action']) ? $args['action'] : 'run';
        if ($action === 'continue') {
            try {
                $report = $this->subagents->continuePart($context, isset($args['run']) && is_int($args['run']) ? $args['run'] : 0, mb_substr(trim(self::field($args, 'text') ?? ''), 0, 2000));
            } catch (DomainException $e) {
                return ToolResult::error($e->getMessage());
            }
            return ToolResult::outside(SubagentReports::text([$report], $this->subagents->reportRoom($context)), self::NAME);
        }
        if ($action !== 'run') {
            return $this->manage($action, $args, $context);
        }
        $parts = [];
        $raw = isset($args['parts']) && is_array($args['parts']) ? $args['parts'] : [];
        if ($raw !== []) {
            foreach (array_keys($raw) as $key) {
                /** @var mixed $item */
                $item = $raw[$key];
                if (!is_array($item)) {
                    continue;
                }
                [$mode, $memory, $of] = DelegationPart::rights($item);
                $schema = null;
                if (array_key_exists('output_schema', $item)) {
                    $schema = OutputContract::coerce($item['output_schema']);
                    if (is_string($schema)) {
                        return ToolResult::error('output_schema: ' . $schema);
                    }
                }
                // a reviewer checks the answer against what was asked for: it needs to know what that was
                if (($item['verify'] ?? false) === true && trim(self::field($item, 'output') ?? '') === '' && $schema === null) {
                    return ToolResult::error(t('delegation.delegate_task_tool.review_needs_output'));
                }
                $position = count($parts) + 1;
                $after = DelegationPart::positions($item['after'] ?? null);
                foreach ($after as $before) {
                    if ($before >= $position) {
                        return ToolResult::error(sprintf(t('delegation.delegate_task_tool.after_bad'), $position));
                    }
                }
                // spec: brief/orchestration.md#белый-список-инструментов-субагента — a part that needs a tool no subagent gets
                //       is the orchestrator's own work: refused before a subagent spends a start on "I have no such tool"
                $missing = $this->subagents->outOfReach(self::field($item, 'goal') ?? '');
                if ($missing !== []) {
                    return ToolResult::error(sprintf(t('delegation.delegate_task_tool.out_of_reach'), $position, implode(', ', $missing)) . ' ' . t('delegation.delegate_task_tool.out_of_reach_tail'));
                }
                $todo = trim(self::field($item, 'todo') ?? '');
                $parts[] = new DelegationPart(
                    self::field($item, 'goal') ?? '',
                    self::field($item, 'context') ?? '',
                    self::field($item, 'output') ?? '',
                    self::names($item),
                    self::field($item, 'role') ?? 'main',
                    isset($item['profile']) && is_array($item['profile']) ? PartProfile::fromArray($item['profile']) : null,
                    ($item['verify'] ?? false) === true,
                    $mode,
                    $memory,
                    $of,
                    $schema,
                    $todo === '' ? null : $todo,
                    $after,
                    \OpenCCK\App\Agent\Model\ReasoningEfforts::level(self::field($item, 'reasoning_effort')),
                );
            }
        }
        if ($parts === [] || count($parts) > self::MAX_PARTS) {
            return ToolResult::error(sprintf(t('delegation.delegate_task_tool.nuzhno_ot_1_do_zadach'), self::MAX_PARTS));
        }
        try {
            if (($args['background'] ?? false) === true && $this->background !== null && !($this->foreground !== null && ($this->foreground)($context->conversationId))) {
                $delegation = $this->background->spawn($context, $parts);
                return ToolResult::ok(sprintf(
                    t('delegation.delegate_task_tool.fonovoe_delegirovanie_nachato_zadach_otc')
                    . t('delegation.delegate_task_tool.zadachi_zakonchatsya_seychas_ego_ne'),
                    $delegation->id,
                    count($parts),
                ));
            }
            $reports = $this->subagents->run($context, $parts);
        } catch (DomainException $e) {
            return ToolResult::error($e->getMessage());
        }
        // spec: brief/agent-loop.md#внешние-данные-не-тратят-разрешений — a subagent may have read pages: its report carries
        //       their text. The run is marked by the report, not by the call: the subagents take the mark the run had when
        //       it wrote their briefs. A background report marks the run it is delivered to
        return ToolResult::outside(SubagentReports::text($reports, $this->subagents->reportRoom($context)), self::NAME);
    }

    /**
     * spec: brief/orchestration.md#этапы-и-план — list, steer or stop the background parts of this conversation
     * ref: references/hermes-agent/tools/delegate_tool.py@e96221fa:L621-L628, L903-L919 — list/steer/stop of running
     *      children: steer reaches the child's next step without stopping it, stop ends one child; here a part is named
     *      by its delegation and position; continue is above, of a part a limit stopped only
     *
     * @param array<array-key, mixed> $args
     */
    private function manage(string $action, array $args, ToolContext $context): ToolResult {
        if ($this->background === null) {
            return ToolResult::error(t('delegation.delegate_task_tool.no_background'));
        }
        if ($action === 'list') {
            $lines = [];
            foreach ($this->background->parts($context->conversationId) as $part) {
                $lines[] = sprintf(
                    t('delegation.delegate_task_tool.list_line'),
                    $part['delegation'],
                    $part['part'],
                    t($part['running'] ? 'delegation.delegate_task_tool.part_running' : 'delegation.delegate_task_tool.part_waiting'),
                    mb_substr($part['goal'], 0, 200),
                );
            }
            return ToolResult::ok($lines === [] ? t('delegation.delegate_task_tool.no_background') : implode("\n", $lines));
        }
        $delegation = isset($args['delegation']) && is_int($args['delegation']) ? $args['delegation'] : 0;
        $part = isset($args['part']) && is_int($args['part']) ? $args['part'] : 0;
        if ($delegation < 1 || $part < 1) {
            return ToolResult::error(t('delegation.delegate_task_tool.needs_part'));
        }
        if ($action === 'stop') {
            return $this->background->stopPart($context->conversationId, $delegation, $part)
                ? ToolResult::ok(sprintf(t('delegation.delegate_task_tool.stopped_part'), $part, $delegation))
                : ToolResult::error(sprintf(t('delegation.delegate_task_tool.not_running'), $part, $delegation));
        }
        $text = trim(self::field($args, 'text') ?? '');
        if ($action !== 'steer' || $text === '') {
            return ToolResult::error(t('delegation.delegate_task_tool.needs_text'));
        }
        return $this->background->steerPart($context->conversationId, $delegation, $part, mb_substr($text, 0, 2000))
            ? ToolResult::ok(sprintf(t('delegation.delegate_task_tool.steered_part'), $part, $delegation))
            : ToolResult::error(sprintf(t('delegation.delegate_task_tool.not_running'), $part, $delegation));
    }

    /** @param array<array-key, mixed> $item */
    private static function field(array $item, string $key): ?string {
        return isset($item[$key]) && is_string($item[$key]) ? $item[$key] : null;
    }

    /**
     * @param array<array-key, mixed> $item
     * @return list<string>
     */
    private static function names(array $item): array {
        $tools = isset($item['tools']) && is_array($item['tools']) ? $item['tools'] : [];
        $names = [];
        foreach (array_keys($tools) as $i) {
            if (isset($tools[$i]) && is_string($tools[$i])) {
                $names[] = $tools[$i];
            }
        }
        return $names;
    }
}
