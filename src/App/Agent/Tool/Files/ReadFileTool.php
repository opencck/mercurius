<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Files;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\UntrustedWrapper;
use OpenCCK\App\Agent\Tool\ResultFiles;
use OpenCCK\App\Agent\Tool\ResultStore;
use OpenCCK\App\Agent\Tool\Sandbox\SandboxTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Agent\Tool\Unspillable;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\SandboxLimits;

use function Mercurius\I18n\t;

final class ReadFileTool extends SandboxTool implements Unspillable, \OpenCCK\App\Agent\Tool\ReadsOutside {
    public const NAME = 'read_file';
    private const LINES = 2000;
    /** ref: references/kimi-code/packages/agent-core-v2/src/agent/tools/os/read/read.ts@a6ac07d:L12 — a longer line is shown by its beginning */
    private const LINE = 2000;
    /** room for the words of the application and the frame beside the lines */
    private const ASIDE = 1000;

    public function __construct(\OpenCCK\App\Agent\Sandbox\Sandbox $sandbox, private readonly ?ResultStore $results = null) {
        parent::__construct($sandbox);
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.read_file.chitaet_tekstovyy_fayl_iz_tvoego')
            . t('tool.read_file.first_lines'), [
            'type' => 'object',
            'properties' => [
                'area' => self::areaProperty(),
                'path' => ['type' => 'string', 'maxLength' => 4096],
                'start_line' => ['type' => 'integer', 'description' => t('tool.read_file.start_line')],
                'max_lines' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::LINES, 'description' => t('tool.read_file.max_lines')],
            ],
            'required' => ['path'],
            'additionalProperties' => false,
        ]);
    }

    /** @param array<string, mixed> $args */
    private function ownDanger(array $args): DangerClass {
        return DangerClass::Read;
    }

    protected function run(array $args, ToolContext $context, SandboxLimits $limits): ToolResult {
        $path = Args::string($args, 'path') ?? '';
        $start = Args::int($args, 'start_line') ?? 1;
        $start = $start === 0 ? 1 : $start;
        $count = max(1, min(self::LINES, Args::int($args, 'max_lines') ?? self::LINES));
        if ($this->kept($args)) {
            return $this->readKept($path, $start, $count, $context, $limits);
        }
        $read = $this->sandbox->read($this->holder($args, $context), $limits, $path, $start, $count, $context->cancellation);
        $lines = $read['text'] === '' ? [] : explode("\n", str_ends_with($read['text'], "\n") ? substr($read['text'], 0, -1) : $read['text']);
        return self::page($lines, $read['startLine'], $read['totalLines'], $context);
    }

    /**
     * A kept result lies in the folder of the member whose run it is, wherever the run works, and comes with the frame and the
     * mark its text had.
     *
     * spec: brief/agent-loop.md#файлы-результатов
     */
    private function readKept(string $path, int $start, int $count, ToolContext $context, SandboxLimits $limits): ToolResult {
        $kept = $this->results?->read($path, $context->member->id, $limits, $context->cancellation);
        if ($kept === null) {
            return ToolResult::error(sprintf(t('tool.read_file.expired'), ResultStore::DAYS));
        }
        $lines = explode("\n", str_ends_with($kept['text'], "\n") ? substr($kept['text'], 0, -1) : $kept['text']);
        $total = count($lines);
        $start = $start >= 1 ? $start : max(1, $total + $start + 1);
        $page = self::page(array_slice($lines, $start - 1, $count), $start, $total, $context);
        return new ToolResult(
            $kept['frame'] === null ? $page->content : UntrustedWrapper::wrap($kept['frame'], $page->content),
            outside: $kept['outside'],
            notice: $page->notice,
        );
    }

    /**
     * Whole lines with their numbers, as many as the result may hold, and where to go on from.
     *
     * ref: references/hermes-agent/tools/file_tools.py@e96221fa:L67-L94 (_truncate_to_char_budget), L97-L110 (_apply_char_budget)
     *      — cut at a whole line with the number to continue from
     *
     * @param list<string> $lines
     */
    private static function page(array $lines, int $start, int $total, ToolContext $context): ToolResult {
        $room = max(self::ASIDE, ($context->resultChars ?? 50_000) - self::ASIDE);
        $numbered = [];
        foreach ($lines as $offset => $line) {
            $length = mb_strlen($line);
            $line = ($start + $offset) . '| ' . ($length <= self::LINE ? $line : mb_substr($line, 0, self::LINE) . sprintf(t('tool.read_file.long_line'), $length - self::LINE));
            $room -= mb_strlen($line) + 1;
            if ($room < 0 && $numbered !== []) {
                break;
            }
            $numbered[] = $line;
        }
        $end = $start + count($numbered) - 1;
        $notice = $start <= 1 && $end >= $total ? null : sprintf(t('tool.read_file.pokazany_stroki_iz'), $start, max($start, $end), $total)
            . ($end < $total ? sprintf(t('tool.read_file.go_on'), $end + 1) : '');
        return ToolResult::ok(implode("\n", $numbered))->withNotice($notice);
    }

    /** @param array<string, mixed> $args */
    private function kept(array $args): bool {
        return $this->results !== null && ResultFiles::isKept(Args::string($args, 'path') ?? '') && !self::worksInAgentOwnersArea($args);
    }

    /**
     * A kept result marks the run itself, by what its text is; any other way into the folder of results — by the folder.
     *
     * spec: brief/agent-loop.md#запуск-начатый-внешними-данными
     */
    public function readsOutside(array $args): bool {
        return !$this->kept($args) && ResultFiles::covers(Args::string($args, 'path') ?? '');
    }

    public function danger(array $args): DangerClass {
        return self::areaDanger($args, $this->ownDanger($args));
    }
}
