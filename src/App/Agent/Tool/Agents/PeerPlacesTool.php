<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Agents;

use DomainException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Peer\A2aServer;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\PeerRepository;
use RuntimeException;

use function Mercurius\I18n\t;

/**
 * The places of a neighbour: the chats and topics it lets this agent write and ask in, a message there that people
 * read under this agent's name, and a question there whose answer comes back into the conversation that asked.
 *
 * spec: brief/network.md#сообщения-агента-в-места
 */
final class PeerPlacesTool implements Tool {
    public const NAME = 'peer_places';
    private const JSON = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR;

    public function __construct(
        private readonly PeerNetwork $network,
        private readonly ConversationRepository $conversations,
        private readonly PeerRepository $peers,
    ) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.peer_places.about'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => ['places', 'post', 'ask'], 'description' => t('tool.peer_places.action')],
                'peer' => ['type' => 'string', 'maxLength' => 40, 'description' => t('tool.peer_places.peer')],
                'place' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.peer_places.place')],
                'project' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.peer_places.project')],
                'text' => ['type' => 'string', 'maxLength' => 4000, 'description' => t('tool.peer_places.text')],
            ],
            'required' => ['action', 'peer'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return Args::string($args, 'action') === 'places' ? DangerClass::Read : DangerClass::Write;
    }

    /**
     * spec: brief/agent-loop.md#подтверждения-и-запреты — the places and answers of a neighbour are outside text
     *
     * @param array<string, mixed> $args
     */
    public function readsOutside(array $args): bool {
        return true;
    }

    public function untrusted(): bool {
        // titles of places come from the neighbour
        return true;
    }

    public function timeout(): int {
        return 30;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $action = Args::string($args, 'action') ?? '';
        $peer = trim(Args::string($args, 'peer') ?? '');
        if ($peer === '') {
            return ToolResult::error(t('tool.peer_places.no_peer'));
        }
        $place = trim(Args::string($args, 'place') ?? '');
        $project = trim(Args::string($args, 'project') ?? '');
        $text = trim(Args::string($args, 'text') ?? '');
        if ($action !== 'places' && ($text === '' || ($place === '') === ($project === ''))) {
            return ToolResult::error(t('tool.peer_places.need_target'));
        }
        try {
            if ($action === 'places') {
                return ToolResult::ok((string) json_encode($this->network->placesOf($peer), self::JSON));
            }
            if ($action === 'post') {
                $posted = $this->network->postTo($context->principal, $peer, $place === '' ? null : $place, $project === '' ? null : $project, $text);
                return ToolResult::ok(sprintf(t('tool.peer_places.posted'), $peer, implode(', ', $posted)));
            }
            if ($action !== 'ask') {
                return ToolResult::error(t('tool.peer_places.need_target'));
            }
            $meta = $this->conversations->meta($context->conversationId) ?? throw new DomainException(t('tool.peer_delegate.beseda_ne_naydena'));
            // a run that is itself a task from a neighbour carries its chain on
            $parent = $meta->channel === A2aServer::CHANNEL ? $this->peers->taskByRun($context->runId) : null;
            $out = $this->network->askIn($context->principal, $peer, $place === '' ? null : $place, $project === '' ? null : $project, $text, $meta->channel, $meta->chatId, $parent === null ? 0 : $parent->depth, $parent === null ? [] : $parent->path, $context->runId);
            return ToolResult::ok(sprintf(t('tool.peer_places.asked'), $out->id, $peer));
        } catch (DomainException | RuntimeException $e) {
            return ToolResult::error($e->getMessage());
        }
    }
}
