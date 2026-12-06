<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Mercurius\Messenger\Websocket\WebsocketChannel;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ProjectRepository;

/**
 * The lists a client of the WebSocket API asks for: the projects its participant sees and the chats of that
 * participant — the private chat and the places of those projects. Only what the participant may see (Б49): the owner of
 * the agent sees every project, a participant — their own and those shared with them, as every tool does.
 *
 * spec: brief/operations.md#второй-канал-websocket-api
 * ref: src/App/Peer/AgentPlaces.php — the places of a project for an agent of the network; here for a participant
 */
final class ApiLists {
    private const LIMIT = 200;

    public function __construct(private readonly ProjectRepository $projects) {}

    /**
     * @return list<array<string, mixed>>|null the items; null — not a list this answers
     */
    public function __invoke(Member $principal, string $what): ?array {
        return match ($what) {
            'projects' => $this->projects($principal),
            'chats' => $this->chats($principal),
            default => null,
        };
    }

    /** @return list<array{id: int, name: string, goal: string, status: string, access: string}> */
    private function projects(Member $principal): array {
        $out = [];
        foreach ($this->visible($principal) as $p) {
            $access = $p->ownerId === $principal->id ? 'own' : ($principal->isOwner() ? 'full' : ($this->projects->memberLevel($p->id, $principal->id) ?? 'read'));
            $out[] = ['id' => $p->id, 'name' => $p->name, 'goal' => mb_substr($p->goal, 0, 500), 'status' => $p->status, 'access' => $access];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function chats(Member $principal): array {
        $out = [['id' => WebsocketChannel::PREFIX . 'p' . $principal->id, 'kind' => 'private', 'title' => $principal->displayName ?? ('p' . $principal->id)]];
        foreach ($this->visible($principal) as $p) {
            foreach ($this->projects->placesOf($p->id) as $place) {
                $out[] = [
                    'id' => $place['channel'] . ':' . $place['chatId'] . ($place['threadId'] === '' ? '' : ':' . $place['threadId']),
                    'kind' => 'project',
                    'project' => $p->id,
                    'title' => $p->name,
                    'channel' => $place['channel'],
                ];
            }
        }
        return $out;
    }

    /** @return list<\OpenCCK\Domain\Project\Project> */
    private function visible(Member $principal): array {
        return $this->projects->all(self::LIMIT, $principal->isOwner() ? null : $principal->id);
    }
}
