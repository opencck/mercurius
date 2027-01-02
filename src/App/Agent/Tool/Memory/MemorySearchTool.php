<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Memory;

use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\ConversationAudience;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\Domain\Agent\DangerClass;
use Mercurius\Memory\App\Recall;
use Mercurius\Memory\Domain\Fact;
use Mercurius\Memory\Domain\MemoryStore;

use function Mercurius\I18n\t;

/**
 * Searches memory within the conversation's audience: the same facts the run could be given, on the model's request.
 *
 * spec: brief/memory.md#как-сделано-области-и-факты
 */
final class MemorySearchTool implements Tool, \OpenCCK\App\Agent\Tool\Unspillable {
    public const NAME = 'memory_search';
    /** facts of a page and the facts paged through at most */
    private const MINE = 20;
    private const MINE_ALL = 2000;

    public function __construct(
        private readonly Recall $recall,
        private readonly ConversationAudience $audience,
        private readonly ?MemoryStore $store = null,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.memory_search.ischet_v_dolgovremennoy_pamyati_fakty')
            . t('tool.memory_search.dogovorennostyah_vozvraschaet_stroki_nom')
            . t('tool.memory_search.query_chto_ischesh_related_vmesto'), [
            'type' => 'object',
            'properties' => [
                'query' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 500],
                'related' => ['type' => 'string', 'minLength' => 2, 'maxLength' => 100],
                // spec: brief/memory.md#факты — the weekly review shows facts that fell under the threshold
                // spec: brief/memory.md#участник-и-факты-о-себе
                'mine' => ['type' => 'boolean', 'description' => t('tool.memory_search.mine')],
                'page' => ['type' => 'integer', 'minimum' => 1],
                'faded' => ['type' => 'boolean', 'description' => t('tool.memory_search.faded')],
            ],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return DangerClass::Read;
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 10;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $scopes = $this->audience->scopes($context->member, $context->conversationId);
        $related = Args::string($args, 'related');
        if (($args['mine'] ?? false) === true) {
            return $this->mine($context, $scopes, max(1, Args::int($args, 'page') ?? 1));
        }
        if (($args['faded'] ?? false) === true) {
            if (!$context->member->isAgentOwner()) {
                return ToolResult::error(t('tool.memory_search.faded'));
            }
            $faded = $this->recall->faded($scopes);
            return ToolResult::ok($faded === [] ? t('tool.memory_search.faded_none') : implode("\n", array_map(static fn(Fact $f): string => sprintf('#%d %s (%.2f)', $f->id, $f->text, $f->trust), $faded)));
        }
        if ($related === null && Args::string($args, 'query') === null) {
            return ToolResult::error(t('tool.memory_search.nuzhen_query_ili_related'));
        }
        // ref: references/hermes-plugin-holographic/__init__.py@9b49943:L2845 — a query over 4000
        //      characters is refused at once with a hint: it is a pasted text, not a question
        if (mb_strlen($related ?? Args::string($args, 'query') ?? '') > Recall::QUERY_MAX) {
            return ToolResult::error(sprintf(t('tool.memory_search.too_long'), Recall::QUERY_MAX));
        }
        $facts = $related !== null ? $this->recall->related($related, $scopes) : $this->recall->find(Args::string($args, 'query') ?? '', $scopes);
        return ToolResult::ok($facts === [] ? t('tool.memory_search.nichego_ne_nashlos') : $this->recall->lines($facts));
    }

    /**
     * Everything remembered about the person: only from their own memory and only where nobody else reads the answer.
     *
     * spec: brief/memory.md#участник-и-факты-о-себе
     *
     * @param list<string> $scopes
     */
    private function mine(ToolContext $context, array $scopes, int $page): ToolResult {
        if ($this->store === null || $scopes === [] || !$this->audience->isPrivate($context->conversationId)) {
            return ToolResult::error(t('tool.memory_search.mine_private'));
        }
        // in a private chat the first scope is the person's own
        $facts = $this->store->recent([$scopes[0]], self::MINE_ALL);
        $pages = max(1, (int) ceil(count($facts) / self::MINE));
        $page = min($page, $pages);
        $lines = array_map(static fn(Fact $f): string => sprintf('[#%d] %s — %s', $f->id, $f->text, t('memory.provenance.' . $f->provenance)), array_slice($facts, ($page - 1) * self::MINE, self::MINE));
        return ToolResult::ok($facts === [] ? t('tool.memory_search.mine_none') : sprintf(t('tool.memory_search.mine_page'), count($facts), $page, $pages) . "\n" . implode("\n", $lines));
    }
}
