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
 * is only a chat the agent itself could write to: an approved group or the owner's private chat. To read, any stream of
 * the place is enough, and a project at the level read.
 *
 * spec: brief/network.md#сообщения-агента-в-места
 * spec: brief/network.md#чтение-мест-агентами
 */
final class PeerPlaceAccesses {
    /**
     * @param Closure(string, string): bool $open whether the agent writes to the chat of the channel at all
     */
    public function __construct(
        private readonly PlaceStreamRepository $streams,
        private readonly ProjectRepository $projects,
        private readonly ProjectWatch $projectWatch,
        private readonly Closure $open,
    ) {}

    /**
     * The places the agent may write to; with $reading, also those it only reads (their write is false).
     *
     * @return list<PeerPlaceAccess>
     */
    public function of(Member $agent, bool $reading = false): array {
        $found = [];
        foreach ($this->streamsOf($agent, $reading) as $stream) {
            $place = $this->place($stream->messenger, $stream->chatId, $stream->threadId, $stream->title, PeerPlaceAccess::VIA_STREAM, $stream->write);
            $found[$stream->messenger . ':' . $place->id] ??= $place;
        }
        foreach ($this->projects->all(200, \OpenCCK\Domain\Project\Project::scopeOf($agent)) as $project) {
            $level = $this->projectWatch->levelOf($project, $agent);
            $write = $level?->atLeast(ProjectLevel::Write) ?? false;
            if (!$write && !($reading && $level !== null)) {
                continue;
            }
            foreach ($this->projectPlaces($project->id, $project->name, $write) as $place) {
                $known = $found[$place->messenger . ':' . $place->id] ?? null;
                $found[$place->messenger . ':' . $place->id] = $known === null || (!$known->write && $place->write) ? $place : $known;
            }
        }
        // spec: brief/network.md#личка-агента-как-место — every agent reads its own private conversation, nobody gives it
        if ($reading) {
            $found['own'] = PeerPlaceAccess::privateOf($agent->id);
        }
        return array_values($found);
    }

    /** A place by its number, "<chat>" or "<chat>/<topic>"; null — the agent may not write (with $reading — read) there. */
    public function find(Member $agent, string $placeId, bool $reading = false): ?PeerPlaceAccess {
        if (trim($placeId) === PeerPlaceAccess::PRIVATE) {
            return $reading ? PeerPlaceAccess::privateOf($agent->id) : null;
        }
        [$chat, $thread] = array_pad(explode('/', trim($placeId), 2), 2, '');
        if ($chat === '') {
            return null;
        }
        foreach ($this->streamsOf($agent, $reading) as $stream) {
            if ($stream->chatId === $chat && ($stream->threadId === $thread || $stream->threadId === '')) {
                $title = $stream->threadId === $thread ? $stream->title : $stream->title . ' / ' . $thread;
                return $this->place($stream->messenger, $chat, $thread, $title, PeerPlaceAccess::VIA_STREAM, $stream->write);
            }
        }
        foreach ($this->of($agent, $reading) as $place) {
            if ($place->id === PeerPlaceAccess::idOf($chat, $thread)) {
                return $place;
            }
        }
        return null;
    }

    /**
     * The number of a project the agent may write to, by its name or number, and its places; a string — why not.
     *
     * @return array{int, list<PeerPlaceAccess>}|string
     */
    public function ofProject(Member $agent, string $project): array|string {
        $found = $this->projectWatch->find($agent, $project);
        if ($found === null) {
            return 'no such project for this agent (ListProjects)';
        }
        if (!($this->projectWatch->levelOf($found, $agent)?->atLeast(ProjectLevel::Write) ?? false)) {
            return 'this agent only reads the project: writing needs the level write';
        }
        return [$found->id, $this->projectPlaces($found->id, $found->name)];
    }

    /** @return list<PlaceStream> */
    private function streamsOf(Member $agent, bool $reading): array {
        return array_values(array_filter($this->streams->of($agent->id), fn(PlaceStream $s): bool => ($reading || $s->write) && ($this->open)($s->messenger, $s->chatId)));
    }

    /** @return list<PeerPlaceAccess> */
    private function projectPlaces(int $projectId, string $name, bool $write = true): array {
        $found = [];
        foreach ($this->projects->placesOf($projectId) as $at) {
            if (($this->open)($at['messenger'], $at['chatId'])) {
                $found[] = new PeerPlaceAccess(PeerPlaceAccess::idOf($at['chatId'], $at['threadId']), $name, $at['messenger'], $at['chatId'], $at['threadId'], $projectId, PeerPlaceAccess::VIA_PROJECT, $write);
            }
        }
        return $found;
    }

    private function place(string $messenger, string $chatId, string $threadId, string $title, string $via, bool $write): PeerPlaceAccess {
        return new PeerPlaceAccess(PeerPlaceAccess::idOf($chatId, $threadId), $title, $messenger, $chatId, $threadId, $this->projects->active($messenger, $chatId, $threadId)?->id, $via, $write);
    }
}
