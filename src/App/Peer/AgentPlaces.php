<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Peer\PlaceStream;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\PlaceStreamRepository;
use OpenCCK\Domain\Repository\ProjectRepository;

/**
 * Where an agent of the network may write and ask: the places of its streams that keep writing (a stream of a whole
 * chat also covers its topics) and the chats and topics of the projects it has at the level write or above. A place
 * is only a chat the agent itself could write to: an approved group or the owner's private chat.
 *
 * spec: brief/network.md#сообщения-агента-в-места
 */
final class AgentPlaces {
    /**
     * @param Closure(string, string): bool $open whether the agent writes to the chat of the channel at all
     */
    public function __construct(
        private readonly PlaceStreamRepository $streams,
        private readonly ProjectRepository $projects,
        private readonly ProjectChannels $channels,
        private readonly Closure $open,
    ) {}

    /** @return list<AgentPlace> */
    public function of(Member $agent): array {
        $found = [];
        foreach ($this->writable($agent) as $stream) {
            $place = $this->place($stream->channel, $stream->chatId, $stream->threadId, $stream->title, AgentPlace::VIA_STREAM);
            $found[$stream->channel . ':' . $place->id] ??= $place;
        }
        foreach ($this->projects->all(200, \OpenCCK\Domain\Project\Project::scopeOf($agent)) as $project) {
            if (!($this->channels->levelOf($project, $agent)?->atLeast(ProjectLevel::Write) ?? false)) {
                continue;
            }
            foreach ($this->projectPlaces($project->id, $project->name) as $place) {
                $found[$place->channel . ':' . $place->id] ??= $place;
            }
        }
        return array_values($found);
    }

    /** A place by its number, "<chat>" or "<chat>/<topic>"; null — the agent may not write there. */
    public function find(Member $agent, string $placeId): ?AgentPlace {
        [$chat, $thread] = array_pad(explode('/', trim($placeId), 2), 2, '');
        if ($chat === '') {
            return null;
        }
        foreach ($this->writable($agent) as $stream) {
            if ($stream->chatId === $chat && ($stream->threadId === $thread || $stream->threadId === '')) {
                $title = $stream->threadId === $thread ? $stream->title : $stream->title . ' / ' . $thread;
                return $this->place($stream->channel, $chat, $thread, $title, AgentPlace::VIA_STREAM);
            }
        }
        foreach ($this->of($agent) as $place) {
            if ($place->id === AgentPlace::idOf($chat, $thread)) {
                return $place;
            }
        }
        return null;
    }

    /**
     * The number of a project the agent may write to, by its name or number, and its places; a string — why not.
     *
     * @return array{int, list<AgentPlace>}|string
     */
    public function ofProject(Member $agent, string $project): array|string {
        $found = $this->channels->find($agent, $project);
        if ($found === null) {
            return 'no such project for this agent (ListProjects)';
        }
        if (!($this->channels->levelOf($found, $agent)?->atLeast(ProjectLevel::Write) ?? false)) {
            return 'this agent only reads the project: writing needs the level write';
        }
        return [$found->id, $this->projectPlaces($found->id, $found->name)];
    }

    /** @return list<PlaceStream> */
    private function writable(Member $agent): array {
        return array_values(array_filter($this->streams->of($agent->id), fn(PlaceStream $s): bool => $s->write && ($this->open)($s->channel, $s->chatId)));
    }

    /** @return list<AgentPlace> */
    private function projectPlaces(int $projectId, string $name): array {
        $found = [];
        foreach ($this->projects->placesOf($projectId) as $at) {
            if (($this->open)($at['channel'], $at['chatId'])) {
                $found[] = new AgentPlace(AgentPlace::idOf($at['chatId'], $at['threadId']), $name, $at['channel'], $at['chatId'], $at['threadId'], $projectId, AgentPlace::VIA_PROJECT);
            }
        }
        return $found;
    }

    private function place(string $channel, string $chatId, string $threadId, string $title, string $via): AgentPlace {
        return new AgentPlace(AgentPlace::idOf($chatId, $threadId), $title, $channel, $chatId, $threadId, $this->projects->active($channel, $chatId, $threadId)?->id, $via);
    }
}
