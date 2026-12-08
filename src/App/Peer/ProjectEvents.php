<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;
use Mercurius\Llm\Role as MessageRole;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use OpenCCK\Domain\Repository\RunRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * What is said in the chats and topics of a project reaches the agents that work with the project, as it reaches the
 * people there: a person reads the chat in Telegram, an agent connected over WebSocket gets a notice "ProjectEvent"
 * when a run in such a place ends — who asked, what, and what was answered.
 *
 * spec: brief/network.md#события-проекта-для-агентов
 */
final class ProjectEvents {
    public const METHOD = 'ProjectEvent';
    /** the notice of a stream of a place: spec: brief/network.md#потоки-мест-для-агентов */
    public const PLACE_METHOD = 'PlaceEvent';

    private ?\OpenCCK\Domain\Repository\PlaceStreamRepository $streams = null;

    private ?PeopleSigns $people = null;

    /** spec: brief/network.md#кто-пишет-в-ленте — an event names who wrote by the sign the feed of places uses */
    public function usePeople(PeopleSigns $people): void {
        $this->people = $people;
    }

    /**
     * fromId (and owner) of an event: an agent of the network is agent-<n>, a person the sign of their number in the
     * messenger of the place, and fromMessenger names that messenger.
     *
     * @return array<string, mixed>
     */
    private function who(Member|int $sender, string $messenger): array {
        $member = $sender instanceof Member ? $sender : $this->members->find($sender);
        if ($this->people === null || $member === null) {
            return [];
        }
        if ($member->type === \OpenCCK\Domain\Entity\MemberType::Agent) {
            return ['fromId' => 'agent-' . $member->id];
        }
        $user = $this->members->externalId($member->id, $messenger);
        if ($user === null) {
            return [];
        }
        return ['fromId' => $this->people->of($messenger, $user), 'fromMessenger' => $messenger] + ($this->people->agentOwner($messenger, $user) ? ['owner' => true] : []);
    }

    /** spec: brief/network.md#потоки-мест-для-агентов — what is said in a place reaches the agents subscribed to its stream */
    public function useStreams(\OpenCCK\Domain\Repository\PlaceStreamRepository $streams): void {
        $this->streams = $streams;
    }
    /** the longest text and answer an event carries */
    public const TEXT_MAX = 4000;

    /** @param Closure(int, string, array<string, mixed>): bool $push sends a notice to an agent over its live connections */
    public function __construct(
        private readonly RunRepository $runs,
        private readonly ConversationRepository $conversations,
        private readonly TranscriptRepository $transcript,
        private readonly ProjectRepository $projects,
        private readonly MemberRepository $members,
        private readonly Closure $push,
        private readonly LoggerInterface $logger = new NullLogger(),
        /** @var (Closure(int, int): bool)|null whether an agent listens to a project; null — every agent of the project does */
        private readonly ?Closure $subscribed = null,
    ) {}

    /** A run ended: when its place belongs to a project, the agents of the project learn what was said. */
    public function finished(int $runId): void {
        try {
            $run = $this->runs->find($runId);
            $meta = $run === null || $run->parentRunId !== null ? null : $this->conversations->meta($run->conversationId);
            $project = $meta === null ? null : $this->projects->active($meta->messenger, $meta->chatId, $meta->threadId);
            if ($run === null || $meta === null) {
                return;
            }
            $agents = $project === null ? [] : $this->agentsOf($project->id, $project->ownerId, $run->memberId);
            $listeners = $this->listenersOf($meta->messenger, $meta->chatId, $meta->threadId, $run->memberId);
            if ($agents === [] && $listeners === []) {
                return;
            }
            $asked = '';
            $answered = '';
            foreach ($this->transcript->runMessages($run->id) as $message) {
                if ($message->role === MessageRole::User && $asked === '') {
                    $asked = $message->content;
                }
                if ($message->role === MessageRole::Assistant && $message->toolCalls === [] && trim($message->content) !== '') {
                    $answered = $message->content;
                }
            }
            // spec: brief/network.md#потоки-мест-для-агентов — a message that carried a secret was kept in the vault: the
            //      exchange about it does not leave the place, not even masked
            if (self::carriedSecret($asked)) {
                return;
            }
            $name = $this->members->find($run->memberId)?->displayName;
            $params = [
                'project' => $project === null ? null : ['id' => $project->id, 'name' => $project->name],
                'place' => ['channel' => $meta->messenger, 'chat' => $meta->chatId, 'thread' => $meta->threadId],
                'run' => $run->id,
                'from' => sprintf('%s (#%d)', $name ?? '—', $run->memberId),
                ...$this->who($run->memberId, $meta->messenger),
                'text' => self::cut($asked),
                'answer' => self::cut($answered),
                'status' => $run->status->value,
                'at' => gmdate('Y-m-d\TH:i:s\Z'),
            ];
            $this->push($agents, $listeners, $params);
        } catch (Throwable $e) {
            $this->logger->warning('An event of a project was not sent', ['run' => $runId, 'error' => $e::class]);
        }
    }

    /**
     * An agent of the network wrote into a place, or into a project without places: the other agents of the project
     * and those listening to the place hear of it, the author does not. Nobody answered, so the event has no answer.
     *
     * spec: brief/network.md#сообщения-агента-в-места
     */
    public function posted(Member $author, string $text, ?PeerPlaceAccess $place, ?int $projectId): void {
        try {
            $project = $projectId === null ? null : $this->projects->find($projectId);
            $agents = $project === null ? [] : $this->agentsOf($project->id, $project->ownerId, $author->id);
            $listeners = $place === null ? [] : $this->listenersOf($place->messenger, $place->chatId, $place->threadId, $author->id);
            if ($agents === [] && $listeners === []) {
                return;
            }
            $this->push($agents, $listeners, [
                'project' => $project === null ? null : ['id' => $project->id, 'name' => $project->name],
                'place' => $place === null ? null : ['channel' => $place->messenger, 'chat' => $place->chatId, 'thread' => $place->threadId],
                'run' => null,
                'from' => sprintf('%s (#%d)', $author->displayName ?? '—', $author->id),
                ...$this->who($author, $place->messenger ?? \OpenCCK\App\Service\HomeMessenger::PREFERRED),
                'text' => self::cut($text),
                'status' => 'posted',
                'at' => gmdate('Y-m-d\TH:i:s\Z'),
            ]);
        } catch (Throwable $e) {
            $this->logger->warning('An event of a post was not sent', ['agent' => $author->id, 'error' => $e::class]);
        }
    }

    /**
     * @param list<Member> $agents
     * @param array<int, int> $listeners agent => its stream
     * @param array<string, mixed> $params
     */
    private function push(array $agents, array $listeners, array $params): void {
        foreach ($agents as $agent) {
            ($this->push)($agent->id, self::METHOD, $params);
        }
        // for a subscribed agent the stream is outside data, as the words of a neighbour are
        foreach ($listeners as $memberId => $streamId) {
            ($this->push)($memberId, self::PLACE_METHOD, ['stream' => $streamId] + $params);
        }
    }

    /**
     * The active agents subscribed to a stream that covers the place, but for the author.
     *
     * @return array<int, int> agent => its stream
     */
    private function listenersOf(string $messenger, string $chatId, string $threadId, int $author): array {
        $listeners = [];
        foreach ($this->streams?->listeners($messenger, $chatId) ?? [] as $stream) {
            $target = $stream->memberId === $author ? null : $this->members->find($stream->memberId);
            if ($target !== null && $stream->covers($messenger, $chatId, $threadId) && $target->status === MemberStatus::Active) {
                $listeners[$stream->memberId] = $stream->id;
            }
        }
        return $listeners;
    }

    /**
     * The agents that work with a project, but for whoever wrote: its members and, when an agent owns it, the owner.
     *
     * @return list<Member>
     */
    private function agentsOf(int $projectId, ?int $ownerId, int $author): array {
        $ids = array_map(static fn(array $m): int => $m['memberId'], $this->projects->members($projectId));
        if ($ownerId !== null) {
            $ids[] = $ownerId;
        }
        $found = [];
        foreach (array_unique($ids) as $id) {
            $target = $id === $author ? null : $this->members->find($id);
            // spec: brief/network.md#проект-как-канал-для-агентов — an event goes to those who subscribed
            if ($target !== null && $target->type === MemberType::Agent && $target->status === MemberStatus::Active && ($this->subscribed === null || ($this->subscribed)($projectId, $target->id))) {
                $found[] = $target;
            }
        }
        return $found;
    }

    /** Whether the message of the run carried a secret the chat kept in the vault: the note of that is in its text. */
    public static function carriedSecret(string $asked): bool {
        $note = trim(explode('%s', t('service.chat.soobschenie_soderzhalo_sekret_ono_udalen'))[0]);
        return $note !== '' && str_contains($asked, $note);
    }

    /** A member agent sees what a member person sees in the chat, without the secrets the mask knows. */
    private static function cut(string $text): string {
        $text = SecretMasker::mask(trim($text));
        return mb_strlen($text) > self::TEXT_MAX ? mb_substr($text, 0, self::TEXT_MAX - 1) . '…' : $text;
    }
}
