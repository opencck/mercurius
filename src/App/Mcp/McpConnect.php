<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp;

use Closure;
use InvalidArgumentException;
use OpenCCK\Domain\Entity\Member;

use function Mercurius\I18n\t;

/**
 * Connects an installed MCP in a context: the entry is the install's own, so nobody composes it. The command of the
 * one who may approve is the approval — the entry is on at once; asked by the agent, it waits for its card. An entry
 * that misses a secret always waits on its card: the card shows the layers and gives the presser's own secret to the
 * context.
 *
 * spec: brief/skills-mcp.md#подключение-установленного-mcp
 */
final class McpConnect {
    /** @param Closure(Member, string, string): (array<array-key, mixed>|string) $entryOf the entry of an install for a context, or why there is none */
    public function __construct(
        private readonly Closure $entryOf,
        private readonly McpFiles $files,
        private readonly McpSecrets $secrets,
    ) {}

    /**
     * @param bool $atOnce the caller's own command: approved without a card when no secret is missing
     * @return array{bool, string} whether the entry is in the file, and what happened
     */
    public function connect(string $context, string $name, Member $sender, bool $atOnce): array {
        $raw = ($this->entryOf)($sender, $context, $name);
        if (is_string($raw)) {
            return [false, $raw];
        }
        try {
            $entry = McpEntry::fromArray($name, $raw);
        } catch (InvalidArgumentException $e) {
            return [false, $e->getMessage()];
        }
        $current = $this->files->current($context, $name);
        if ($current !== null && !$current->disabled && hash_equals($current->hash(), $entry->hash()) && $this->files->approved($context, $entry)) {
            return [true, sprintf(t('mcp.connect.already'), $name, $context)];
        }
        $missing = $this->secrets->render($entry, $context)->missing;
        $approve = $atOnce && $missing === [];
        [$written, $answer] = $this->files->request($context, $name, $raw, $sender, !$approve);
        if (!$written) {
            return [false, $answer];
        }
        if ($missing !== []) {
            return [true, sprintf(t('mcp.connect.waits_secret'), $name, $context) . ' ' . $this->secrets->hint($missing, $context, $sender)];
        }
        return [true, $approve ? $this->files->approve($context, $name, $sender) : sprintf(t('mcp.connect.waits_card'), $name, $context)];
    }
}
