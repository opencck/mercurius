<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ProjectRepository;

/**
 * The lists a client of the WebSocket API asks for: the projects its member sees and the chats of that
 * member — the private chat and the places of those projects. Only what the member may see (Б49): the owner of
 * the agent sees every project, a member — their own and those shared with them, as every tool does.
 *
 * spec: brief/operations.md#второй-мессенджер-websocket-api
 * ref: src/App/Peer/PeerPlaceAccesses.php — the places of a project for an agent of the network; here for a member
 */
final class WsApiLists {
    private const LIMIT = 200;

    public function __construct(private readonly ProjectRepository $projects) {}

    /**
     * @return list<array<string, mixed>>|null the items; null — not a list this answers
     */
    public function __invoke(Member $member, string $what): ?array {
        return match ($what) {
            'projects' => $this->projects($member),
            'chats' => $this->chats($member),
            default => null,
        };
    }

    /** @return list<array{id: int, name: string, goal: string, status: string, access: string}> */
    private function projects(Member $member): array {
        $out = [];
        foreach ($this->visible($member) as $p) {
            $access = $p->ownerId === $member->id ? 'own' : ($member->isAgentOwner() ? 'full' : ($this->projects->memberLevel($p->id, $member->id) ?? 'read'));
            $out[] = ['id' => $p->id, 'name' => $p->name, 'goal' => mb_substr($p->goal, 0, 500), 'status' => $p->status, 'access' => $access];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    private function chats(Member $member): array {
        $out = [['id' => WebsocketMessenger::PREFIX . 'p' . $member->id, 'kind' => 'private', 'title' => $member->displayName ?? ('p' . $member->id)]];
        foreach ($this->visible($member) as $p) {
            foreach ($this->projects->placesOf($p->id) as $place) {
                $out[] = [
                    'id' => (new \OpenCCK\Domain\Messenger\Place($place['messenger'], $place['chatId'], $place['threadId']))->apiId(),
                    'kind' => 'project',
                    'project' => $p->id,
                    'title' => $p->name,
                    'channel' => $place['messenger'],
                ];
            }
        }
        return $out;
    }

    /** @return list<\OpenCCK\Domain\Project\Project> */
    private function visible(Member $member): array {
        return $this->projects->all(self::LIMIT, $member->isAgentOwner() ? null : $member->id);
    }
}
