<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Memory;

use Mercurius\Llm\ToolDefinition;
use Mercurius\Memory\App\MemoryProposals;
use Mercurius\Memory\Domain\Gate;
use Mercurius\Memory\Domain\Origin;
use OpenCCK\App\Agent\ContextMemory;
use OpenCCK\App\Agent\ConversationAudience;
use OpenCCK\App\Agent\MemoryFileHolder;
use OpenCCK\App\Agent\Sandbox\SandboxFailure;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Repository\ConversationRepository;

use function Mercurius\I18n\t;

/**
 * Reads and edits a MEMORY.md: the one of this place (the project of the chat, or the group, channel, topic) or the
 * person's own. Everyone with access to the place may change its file, both sections; the person's own file is also
 * an ordinary file of their folder.
 *
 * spec: brief/memory.md#файл-памяти-места
 */
final class MemoryFileTool implements Tool, \OpenCCK\App\Agent\Tool\Unspillable {
    public const NAME = 'memory_file';

    public function __construct(
        private readonly ContextMemory $memory,
        private readonly ConversationRepository $conversations,
        private readonly ConversationAudience $audience,
        private readonly ?MemoryProposals $memoryProposals = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.memory_file.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['read', 'write', 'replace']],
                'file' => ['type' => 'string', 'enum' => ['here', 'mine'], 'description' => t('tool.memory_file.file')],
                'content' => ['type' => 'string', 'maxLength' => ContextMemory::MAX_BYTES],
                'old' => ['type' => 'string'],
                'new' => ['type' => 'string'],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return ($args['action'] ?? null) === 'read' ? DangerClass::Read : DangerClass::Write;
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 30;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $place = $this->place(Args::string($args, 'file'), $context);
        if ($place === null) {
            return ToolResult::error(t('tool.memory_file.none'));
        }
        $action = Args::string($args, 'action');
        if ($action === 'read') {
            $text = $this->memory->read($place, $context->cancellation);
            return ToolResult::ok($text === '' ? t('tool.memory_file.empty') : $text);
        }
        $content = Args::string($args, 'content');
        $old = Args::string($args, 'old');
        $new = Args::string($args, 'new');
        foreach ([$content, $new] as $text) {
            // spec: brief/memory.md#файл-памяти-места — a secret has no place in a file every run of the place reads
            if ($text !== null && SecretMasker::mask($text) !== $text) {
                return ToolResult::error(t('tool.memory_file.secret'));
            }
        }
        $refused = $this->refusedLine($content ?? $new ?? '', $place, $context);
        if ($refused !== null) {
            return ToolResult::error(sprintf(t($refused[1] === Gate::FORGOTTEN ? 'tool.memory_file.forgotten_line' : 'tool.memory_file.sensitive_line'), $refused[0]));
        }
        try {
            if ($action === 'write' && $content !== null) {
                $this->memory->write($place, $content, $context->cancellation);
            } elseif ($action === 'replace' && $old !== null && $new !== null) {
                $this->memory->replace($place, $old, $new, $context->cancellation);
            } else {
                return ToolResult::error(t('tool.memory_file.how'));
            }
        } catch (SandboxFailure $e) {
            return ToolResult::error(sprintf(t('tool.memory_file.failed'), $e->getMessage()));
        }
        return ToolResult::ok(sprintf(t('tool.memory_file.saved'), $place->kind === MemoryFileHolder::PERSON ? t('tool.memory_file.of_person') : t('tool.memory_file.of_place')));
    }

    /**
     * The first line that brings a forgotten text or sensitive details to the file; a line that is there already is no news.
     *
     * spec: brief/memory.md#общая-точка-записи
     *
     * @return array{int, string}|null its number and why (Gate::FORGOTTEN, Gate::SENSITIVE)
     */
    private function refusedLine(string $text, MemoryFileHolder $place, ToolContext $context): ?array {
        if ($this->memoryProposals === null || $text === '') {
            return null;
        }
        $there = null;
        foreach (explode("\n", $text) as $at => $line) {
            $bare = trim($line, " \t\r-*•");
            // a line is judged by its words: asking a model about each line of a file would be a call a line
            $why = $bare === '' ? null : $this->memoryProposals->gate($bare, Origin::Rule, false)->why;
            if ($why !== Gate::FORGOTTEN && $why !== Gate::SENSITIVE) {
                continue;
            }
            $there ??= explode("\n", $this->memory->read($place, $context->cancellation));
            if (!in_array($line, $there, true)) {
                return [$at + 1, $why];
            }
        }
        return null;
    }

    /**
     * The file meant: «mine» — the person's own; «here» or nothing — the place's when there is one, else, in a private
     * chat, the person's. Outside a private chat a person's own file is not at hand: it is not that place's.
     */
    private function place(?string $file, ToolContext $context): ?MemoryFileHolder {
        $private = $this->audience->isPrivate($context->conversationId);
        if ($file === 'mine') {
            return $private ? $this->memory->personal($context->member) : null;
        }
        $meta = $this->conversations->meta($context->conversationId);
        $shared = $meta === null ? null : $this->memory->shared($context->member, $meta->messenger, $meta->chatId, $meta->threadId, $private);
        if ($shared !== null || $file === 'here' || !$private) {
            return $shared;
        }
        return $this->memory->personal($context->member);
    }
}
