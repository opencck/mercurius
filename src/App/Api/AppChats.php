<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use DateTimeInterface;
use DomainException;
use InvalidArgumentException;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Group\Group;
use OpenCCK\Domain\Messenger\AppChat;
use OpenCCK\Domain\Messenger\Place;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Project\ProjectLevel;
use OpenCCK\Domain\Repository\AppChatRepository;
use OpenCCK\Domain\Repository\GroupRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use Psr\Log\LoggerInterface;

/**
 * The app chats of a member and what they may do with them. A private chat belongs to its creator alone. A shared chat
 * lies in a project: its members and everyone with access to the project see it, only its members write in it; a
 * member with the level write or higher joins by themselves, the others are invited — those with access to the
 * project by the creator, the project owner or the agent owner, those without it by the project owner or the agent
 * owner only, since the agent in the chat works with the memory and the folder of the project. For the same reason a
 * private chat of a project is written in only while its creator keeps access to the project. The creator (while still
 * in the chat and the project), the project owner and the agent owner manage a shared chat. An archived chat is
 * read-only. A chat the member may not see looks missing, and an inactive member sees none; every refusal is logged
 * with the member and the chat, never the title.
 *
 * A place of Telegram or Slack bound to a project is a chat of the app too: any level in the project reads it, the
 * level write or higher writes in it — access to the place, not membership in the group of the messenger.
 *
 * spec: brief/client-app.md#чаты-клиентского-приложения
 */
final class AppChats {
    /** the projects a member sees, as WsApiLists counts them */
    private const PROJECTS = 200;
    /** the people of a chat `people()` names, as the card of a project (AppProjects::PEOPLE_MAX) */
    public const PEOPLE_MAX = 200;
    /** the kind of a place of another messenger in the list of chats */
    public const PLACE = 'place';
    /** the personal chat of a member in the messenger ws */
    private const PERSONAL = '/^ws:p([1-9][0-9]{0,17})$/D';
    /**
     * Characters a title drops: every format character (zero-width, bidi marks and overrides, the soft hyphen, the
     * byte order mark, tag characters), the rest of the tag block and the object replacement character.
     *
     * ref: references/hermes-agent/hermes_state_titles.py@e96221f:L31-L32 (_TITLE_CONTROL_RE, _TITLE_INVISIBLE_RE) — the
     *      invisible characters; here the whole class Cf, wider than its list, and control characters and line breaks
     *      become a space, not nothing, so "a\nb" stays two words
     */
    private const INVISIBLE = '/[\p{Cf}\x{FFFC}\x{E0000}-\x{E007F}]/u';
    /** control characters, line and paragraph separators and every kind of space: one space each run */
    private const SPACES = '/[\p{Cc}\p{Z}\s]+/u';
    /** how long the readers of a place are trusted for its live events, and of how many places they are kept */
    private const READERS_SECONDS = 30;
    private const READERS_KEPT = 1000;

    /** @var array<string, array{list<string>, float}> the personal chats of the readers of a place, until */
    private array $readers = [];
    /** @var \Closure(): float */
    private readonly \Closure $clock;

    /** @param (\Closure(): float)|null $clock seconds, for the readers of places */
    public function __construct(
        private readonly AppChatRepository $chats,
        private readonly ProjectRepository $projects,
        private readonly GroupRepository $groups,
        private readonly MemberRepository $members,
        private readonly LoggerInterface $logger,
        ?\Closure $clock = null,
    ) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * The chats a member sees: their own private chats, the shared chats they are a member of, the shared chats of the
     * projects they have access to, archived ones too, and the places of those projects in other messengers.
     *
     * @return list<array<string, mixed>>
     */
    public function visible(Member $m): array {
        if ($m->status !== MemberStatus::Active) {
            return [];
        }
        $seen = [];
        foreach ([...$this->chats->ofMember($m->id), ...$this->chats->ofMember($m->id, true)] as $chat) {
            $seen[$chat->id] = $chat;
        }
        $places = [];
        /** @var array<int, ?ProjectLevel> $levels the level of the member by project, read once for the list */
        $levels = [];
        foreach ($this->projects->all(self::PROJECTS, $m->isAgentOwner() ? null : $m->id) as $project) {
            foreach ($this->chats->ofProject($project->id) as $chat) {
                if ($chat->kind === AppChat::SHARED && !isset($seen[$chat->id])) {
                    $seen[$chat->id] = $chat;
                }
            }
            // spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении — the places of the project in Telegram and Slack
            $level = $levels[$project->id] = $this->level($m, $project);
            if ($level === null) {
                continue;
            }
            foreach ($this->projects->placesOf($project->id) as $at) {
                $place = new Place($at['messenger'], $at['chatId'], $at['threadId']);
                if (AppPlaces::parse((string) $place) === null) {
                    continue;
                }
                $places[] = [
                    'id' => (string) $place,
                    'kind' => self::PLACE,
                    'messenger' => $place->messenger,
                    'project' => $project->id,
                    'title' => $this->placeTitle($place),
                    'archived' => false,
                    'canWrite' => $level->atLeast(ProjectLevel::Write),
                    'canManage' => false,
                    'canShare' => false,
                    ...$this->placeMode($m, $place),
                ];
            }
        }
        $out = [];
        foreach ($seen as $chat) {
            if ($chat->projectId !== null && !array_key_exists($chat->projectId, $levels)) {
                $project = $this->project($chat);
                $levels[$chat->projectId] = $project === null ? null : $this->level($m, $project);
            }
            $out[] = [
                'id' => $chat->place(),
                'kind' => $chat->kind,
                'project' => $chat->projectId,
                'title' => $chat->title,
                'mentionOnly' => $chat->mentionOnly,
                'mirror' => $this->mirrors($chat),
                'archived' => $chat->archivedAt !== null,
                'lastMessageAt' => $chat->lastMessageAt?->format(DateTimeInterface::ATOM),
                'canWrite' => $this->writes($m, $chat),
                ...$this->abilities($m, $chat, $chat->projectId === null ? null : $levels[$chat->projectId] ?? null),
            ];
        }
        return [...$out, ...$places];
    }

    /**
     * What the client offers on a chat the member sees: to rename, archive and delete it, to make it shared.
     *
     * spec: brief/client-app.md#личный-чат-становится-общим
     *
     * @return array{canManage: bool, canShare: bool}
     */
    public function abilitiesOf(Member $m, AppChat $chat): array {
        $project = $this->project($chat);
        return $this->abilities($m, $chat, $project === null ? null : $this->level($m, $project));
    }

    /**
     * @param ?ProjectLevel $level the level of the member in the project of the chat
     * @return array{canManage: bool, canShare: bool}
     */
    private function abilities(Member $m, AppChat $chat, ?ProjectLevel $level): array {
        return [
            'canManage' => $this->manages($m, $chat, $level),
            'canShare' => $chat->kind === AppChat::PRIVATE && $chat->creatorId === $m->id && $chat->archivedAt === null
                && $level !== null && $level->atLeast(ProjectLevel::Write),
        ];
    }

    /**
     * Whether the member manages a chat they see: the creator while they are still in it — a member of a shared chat,
     * with a current level in the project of the chat —, and for a shared chat the project owner and the agent owner.
     */
    private function manages(Member $m, AppChat $chat, ?ProjectLevel $level): bool {
        if ($m->isAgentOwner() || $level === ProjectLevel::Owner) {
            return true;
        }
        return $chat->creatorId === $m->id && ($chat->projectId === null || $level !== null)
            && ($chat->kind === AppChat::PRIVATE || $this->isMember($m, $chat));
    }

    /**
     * A new chat. A private one may lie in a project the member sees; a shared one lies in a project where the member
     * writes: its creator is its first member, the place is bound to the project and approved as a group that answers
     * on mention.
     *
     * @throws AppChatError
     */
    public function create(Member $m, string $kind, ?int $projectId, string $title): AppChat {
        if ($m->status !== MemberStatus::Active) {
            $this->refuse(AppChatError::NOT_FOUND, $m, 'new', 'create');
        }
        $title = $this->title($m, 'new', $title);
        if ($kind !== AppChat::PRIVATE && $kind !== AppChat::SHARED) {
            $this->refuse(AppChatError::FORBIDDEN, $m, 'new', 'create');
        }
        if ($kind === AppChat::SHARED && $projectId === null) {
            $this->refuse(AppChatError::PROJECT, $m, 'new', 'create');
        }
        if ($projectId !== null) {
            $project = $this->projects->find($projectId);
            $level = $project === null ? null : $this->level($m, $project);
            if ($level === null) {
                $this->refuse(AppChatError::PROJECT, $m, 'new', 'create');
            }
            if ($kind === AppChat::SHARED && !$level->atLeast(ProjectLevel::Write)) {
                $this->refuse(AppChatError::FORBIDDEN, $m, 'new', 'create');
            }
            if ($this->chats->countOfProject($projectId) >= AppChat::MAX_OF_PROJECT) {
                $this->refuse(AppChatError::LIMIT, $m, 'new', 'create');
            }
        }
        if ($this->chats->countOfMember($m->id) >= AppChat::MAX_OF_MEMBER) {
            $this->refuse(AppChatError::LIMIT, $m, 'new', 'create');
        }
        $chat = $this->chats->create($kind, $projectId, $m->id, $title);
        if ($chat->kind === AppChat::SHARED) {
            $this->bind($chat);
        }
        return $chat;
    }

    /** A shared chat is a place of its project and a group the agent works in. */
    private function bind(AppChat $chat): void {
        $this->projects->activate('ws', $chat->place(), $chat->projectId);
        $this->groups->create('ws', $chat->place(), $chat->title);
        $this->groups->decide('ws', $chat->place(), Group::APPROVED, Group::MENTION);
    }

    /** @var (Closure(string): bool)|null whether the agent works in a chat now */
    private ?Closure $busy = null;
    /** @var (Closure(string): void)|null a chat became shared: its open conversation is no longer a private one */
    private ?Closure $shared = null;

    /**
     * @param Closure(string): bool $busy
     * @param Closure(string): void $shared
     */
    public function useConversations(Closure $busy, Closure $shared): void {
        $this->busy = $busy;
        $this->shared = $shared;
    }

    /**
     * A private chat of a project becomes shared, with its number, title, history and conversation; its creator is its
     * first member. Only the creator sees a private chat, so only they share it, with the level write in the project.
     * Not while the agent works there: a run started with the rights and the memory of a private chat would answer in
     * a shared one.
     *
     * spec: brief/client-app.md#личный-чат-становится-общим
     *
     * @throws AppChatError
     */
    public function share(Member $m, int $chatId): void {
        $chat = $this->seen($m, $chatId, 'share');
        if ($chat->projectId === null) {
            $this->refuse(AppChatError::PROJECT, $m, $chat->place(), 'share');
        }
        if (!$this->abilitiesOf($m, $chat)['canShare']) {
            $this->refuse(AppChatError::FORBIDDEN, $m, $chat->place(), 'share');
        }
        if ($this->busy !== null && ($this->busy)($chat->place())) {
            $this->refuse(AppChatError::BUSY, $m, $chat->place(), 'share');
        }
        // the place and the conversation first: a chat others read is never without its project or still private inside
        $this->bind($chat);
        if ($this->shared !== null) {
            ($this->shared)($chat->place());
        }
        if (!$this->chats->share($chat->id)) {
            $this->refuse(AppChatError::FORBIDDEN, $m, $chat->place(), 'share');
        }
        $this->logger->info('App chat became shared', ['member' => $m->id, 'chat' => $chat->place(), 'project' => $chat->projectId]);
    }

    /** @throws AppChatError */
    public function rename(Member $m, int $chatId, string $title): void {
        $this->managed($m, $chatId, 'rename');
        $this->chats->rename($chatId, $this->title($m, AppChat::PREFIX . $chatId, $title));
    }

    /** @throws AppChatError */
    public function archive(Member $m, int $chatId, bool $archived): void {
        $this->managed($m, $chatId, 'archive');
        $this->chats->archive($chatId, $archived);
    }

    /**
     * Deletes a chat and unbinds its place from the project.
     *
     * @throws AppChatError
     */
    public function delete(Member $m, int $chatId): void {
        $chat = $this->managed($m, $chatId, 'delete');
        $this->chats->delete($chatId);
        if ($chat->projectId !== null) {
            $this->projects->activate('ws', $chat->place(), null);
        }
    }

    /**
     * Whether the agent answers a shared chat only on mention: managed as a rename is; a private chat has no such switch.
     *
     * spec: brief/client-app.md#чаты-клиентского-приложения
     *
     * @throws AppChatError
     */
    /**
     * Whether a shared chat takes part in the mirror of its project; a private one never does.
     *
     * spec: brief/channels.md#зеркало-места
     */
    public function mirrors(AppChat $chat): bool {
        if ($chat->kind !== AppChat::SHARED || $chat->projectId === null) {
            return false;
        }
        $messenger = \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME;
        return $this->projects->mirrorOf($messenger, $chat->place()) ?? \OpenCCK\App\Service\ProjectMirror::byDefault($messenger);
    }

    /**
     * A shared chat takes part in the mirror of its project or keeps to itself: who manages the chat decides.
     *
     * spec: brief/channels.md#зеркало-места
     *
     * @throws AppChatError
     */
    public function setMirror(Member $m, int $chatId, bool $on): void {
        $chat = $this->managed($m, $chatId, 'mirror');
        if ($chat->kind !== AppChat::SHARED || $chat->projectId === null) {
            $this->refuse(AppChatError::FORBIDDEN, $m, $chat->place(), 'mirror');
        }
        $this->projects->setMirror(\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, $chat->place(), '', $on);
    }

    public function setMentionOnly(Member $m, int $chatId, bool $on): void {
        $chat = $this->managed($m, $chatId, 'mention');
        if ($chat->kind !== AppChat::SHARED) {
            $this->refuse(AppChatError::FORBIDDEN, $m, $chat->place(), 'mention');
        }
        $this->chats->setMentionOnly($chatId, $on);
    }

    /**
     * The people of a chat the member reads: the members of a shared chat (its creator marked), the creator of a private
     * one, the member of their personal chat; of a place — the owner of its project and those given access to it. Only
     * active members, by the time they joined. Null — the member does not read the chat.
     *
     * spec: brief/client-app.md#участники-общего-чата
     *
     * @return ?list<array{id: int, name: string, creator: bool}>
     */
    public function people(Member $m, string $chatId): ?array {
        if (!$this->canRead($m, $chatId)) {
            return null;
        }
        $creator = null;
        $place = AppPlaces::parse($chatId);
        if ($place !== null) {
            $project = $this->projects->boundTo($place->messenger, $place->chatId, $place->threadId);
            $ids = $project === null ? [] : [...($project->ownerId === null ? [] : [$project->ownerId]), ...array_column($this->projects->members($project->id), 'memberId')];
        } elseif (($personal = self::personal($chatId)) !== null) {
            $ids = [$personal];
        } else {
            $chat = $this->chat($chatId);
            if ($chat === null) {
                return null;
            }
            $creator = $chat->creatorId;
            $ids = $chat->kind === AppChat::SHARED ? $this->chats->members($chat->id) : [$chat->creatorId];
        }
        // one query for all of them, at most PEOPLE_MAX — a place lists the people of its whole project
        $ids = array_slice(array_values(array_unique($ids)), 0, self::PEOPLE_MAX);
        $found = $this->members->findMany($ids);
        $out = [];
        foreach ($ids as $id) {
            $person = $found[$id] ?? null;
            if ($person !== null && $person->status === MemberStatus::Active) {
                $out[] = ['id' => $person->id, 'name' => $person->displayName ?? ('#' . $person->id), 'creator' => $person->id === $creator];
            }
        }
        return $out;
    }

    /**
     * Makes a member a member of a shared chat. Whoever has access to the project is invited by the creator, the
     * project owner or the agent owner; whoever has none — by the project owner or the agent owner only. The invitation
     * opens this chat, not the project.
     *
     * @throws AppChatError
     */
    public function invite(Member $by, int $chatId, int $memberId): void {
        $chat = $this->seen($by, $chatId, 'invite');
        if ($chat->kind !== AppChat::SHARED) {
            $this->refuse(AppChatError::FORBIDDEN, $by, $chat->place(), 'invite');
        }
        // the right of the inviter first: whoever may not invite learns nothing about the invited id
        $project = $this->project($chat);
        $ownsProject = $project !== null && $this->level($by, $project) === ProjectLevel::Owner;
        if (!$ownsProject && $chat->creatorId !== $by->id) {
            $this->refuse(AppChatError::FORBIDDEN, $by, $chat->place(), 'invite');
        }
        $invited = $this->members->find($memberId);
        if ($invited === null || $invited->status !== MemberStatus::Active) {
            $this->refuse(AppChatError::NOT_FOUND, $by, $chat->place(), 'invite');
        }
        if (!$ownsProject && ($project === null || $this->level($invited, $project) === null)) {
            $this->refuse(AppChatError::FORBIDDEN, $by, $chat->place(), 'invite');
        }
        $this->add($by, $chat, $memberId, 'invite');
    }

    /**
     * A member with the level write or higher in the project joins a shared chat by themselves; not an archived one.
     *
     * @throws AppChatError
     */
    public function join(Member $m, int $chatId): void {
        $chat = $this->seen($m, $chatId, 'join');
        $project = $this->project($chat);
        $level = $project === null ? null : $this->level($m, $project);
        if ($chat->kind !== AppChat::SHARED || $chat->archivedAt !== null || $level === null || !$level->atLeast(ProjectLevel::Write)) {
            $this->refuse(AppChatError::FORBIDDEN, $m, $chat->place(), 'join');
        }
        $this->add($m, $chat, $m->id, 'join');
    }

    /**
     * A member leaves a shared chat. The creator of a private chat does not leave it: deleting it is the way.
     *
     * @throws AppChatError
     */
    public function leave(Member $m, int $chatId): void {
        $chat = $this->seen($m, $chatId, 'leave');
        if ($chat->kind === AppChat::PRIVATE) {
            $this->refuse(AppChatError::FORBIDDEN, $m, $chat->place(), 'leave');
        }
        if (!$this->isMember($m, $chat)) {
            $this->refuse(AppChatError::NOT_FOUND, $m, $chat->place(), 'leave');
        }
        $this->chats->leave($chat->id, $m->id);
    }

    /**
     * Who reads a chat of the messenger ws: their own personal chat, their own private chat, a shared chat they are a
     * member of or whose project they have access to.
     */
    public function canRead(Member $m, string $chatId): bool {
        if ($m->status !== MemberStatus::Active) {
            return false;
        }
        $place = AppPlaces::parse($chatId);
        if ($place !== null) {
            return $this->placeLevel($m, $place) !== null;
        }
        if (self::personal($chatId) !== null) {
            return self::personal($chatId) === $m->id;
        }
        $chat = $this->chat($chatId);
        return $chat !== null && $this->reads($m, $chat);
    }

    /**
     * Who writes in a chat of the messenger ws: their own personal chat, their own private chat — one of a project
     * while they keep access to it, since the conversation runs in its context —, a shared chat they are a member of;
     * an archived chat is read-only.
     */
    public function canWrite(Member $m, string $chatId): bool {
        if ($m->status !== MemberStatus::Active) {
            return false;
        }
        $place = AppPlaces::parse($chatId);
        if ($place !== null) {
            return $this->placeLevel($m, $place)?->atLeast(ProjectLevel::Write) === true;
        }
        if (self::personal($chatId) !== null) {
            return self::personal($chatId) === $m->id;
        }
        $chat = $this->chat($chatId);
        return $chat !== null && $this->writes($m, $chat);
    }

    /**
     * The personal chats a message of a chat goes to: the members of a shared chat, the creator of a private one, the
     * member of a personal chat; null — not a chat of this service.
     *
     * @return ?list<string>
     */
    public function audience(string $chatId): ?array {
        if (self::personal($chatId) !== null) {
            return [$chatId];
        }
        $place = AppPlaces::parse($chatId);
        if ($place !== null) {
            return $this->placeReaders($place);
        }
        $chat = $this->chat($chatId);
        if ($chat === null) {
            return null;
        }
        $ids = $chat->kind === AppChat::SHARED ? $this->chats->members($chat->id) : [$chat->creatorId];
        // a member who is no longer active hears nothing of the chat
        $ids = array_values(array_filter($ids, fn(int $id): bool => $this->members->find($id)?->status === \OpenCCK\Domain\Entity\MemberStatus::Active));
        return array_map(static fn(int $id): string => WebsocketMessenger::PREFIX . 'p' . $id, $ids);
    }

    /**
     * The personal chats of those whose list shows a chat: its audience and, for a shared one, everyone who reads its
     * project — they see the chat without being its members, so a change of it changes their lists too.
     *
     * spec: brief/client-app.md#личный-чат-становится-общим
     *
     * @return list<string>
     */
    public function listedTo(string $chatId): array {
        $audience = $this->audience($chatId) ?? [];
        if ($this->chat($chatId)?->kind !== AppChat::SHARED) {
            return $audience;
        }
        return array_values(array_unique([...$audience, ...($this->placeReaders(new Place(WebsocketMessenger::NAME, $chatId)) ?? [])]));
    }

    /**
     * Whether the agent answers every message of a chat: a shared chat is made for work with the agent, unless it
     * answers on mention only; a private chat does not pass the gate of groups at all.
     */
    public function answersEvery(string $chatId): bool {
        $chat = $this->chat($chatId);
        return $chat !== null && $chat->kind === AppChat::SHARED && !$chat->mentionOnly;
    }

    /**
     * Who stops the run of a chat the member reads: in their own personal or private chat — the member; in a shared
     * chat — the member who asked (when the run tells who), the project owner and the agent owner, and the creator
     * while it is not known who asked.
     *
     * spec: brief/client-app.md#устройство-протокола
     */
    public function canStop(Member $m, string $chatId, ?int $askedBy): bool {
        // a run in a place of another messenger is stopped there, not from the app
        if (!$this->canRead($m, $chatId) || AppPlaces::parse($chatId) !== null) {
            return false;
        }
        $chat = self::personal($chatId) === null ? $this->chat($chatId) : null;
        if ($chat === null || $chat->kind === AppChat::PRIVATE) {
            return true;
        }
        $project = $this->project($chat);
        if ($m->isAgentOwner() || ($project !== null && $this->level($m, $project) === ProjectLevel::Owner)) {
            return true;
        }
        return $askedBy !== null ? $askedBy === $m->id && $this->isMember($m, $chat) : $chat->creatorId === $m->id && $this->isMember($m, $chat);
    }

    /** A shared chat is a group; a private chat and anything else is private. */
    public function kind(string $chatId): ChatType {
        return $this->chat($chatId)?->kind === AppChat::SHARED ? ChatType::Group : ChatType::Private;
    }

    /**
     * The level of a member in the project a place is bound to; null — no access, or the place is bound to none. Only the
     * binding of the place counts: the project a private chat works in is no binding (and a private chat is no place).
     *
     * spec: brief/client-app.md#места-мессенджеров-в-клиентском-приложении
     */
    private function placeLevel(Member $m, Place $place): ?ProjectLevel {
        $project = $this->projects->boundTo($place->messenger, $place->chatId, $place->threadId);
        return $project === null ? null : $this->level($m, $project);
    }

    /**
     * A place of a project as people name it: a chat of the client app by its title, a group or a channel by its own,
     * with its topic.
     *
     * spec: brief/client-app.md#параметры-проекта-в-управлении
     */
    public function titleOf(Place $place): string {
        $id = $place->messenger === \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME ? AppChat::idOf($place->chatId) : null;
        if ($id !== null) {
            return $this->chats->find($id)->title ?? $place->chatId;
        }
        return $this->placeTitle($place);
    }

    /**
     * How the agent answers in a group the owner approved, and whether the member may change it: the agent owner only.
     * A private chat of a messenger and a group that waits for its card have no mode.
     *
     * spec: brief/channels.md#режим-агента-в-месте
     *
     * @return array{mentionOnly?: bool, canMode?: bool}
     */
    private function placeMode(Member $m, Place $place): array {
        $group = $this->groups->find($place->messenger, $place->chatId);
        return $group === null || $group->status !== Group::APPROVED ? [] : ['mentionOnly' => $group->mode === Group::MENTION, 'canMode' => $m->isAgentOwner()];
    }

    private function placeTitle(Place $place): string {
        $group = $this->groups->find($place->messenger, $place->chatId);
        $title = $group === null || $group->title === '' ? $place->chatId : $group->title;
        return $place->threadId === '' ? $title : $title . ' #' . $place->threadId;
    }

    /**
     * The personal chats of the active members who read a place — the agent owners, the project owner and the members of
     * its project — for its live events; read anew at most every READERS_SECONDS, so a member who lost the project
     * stops getting them soon. Null — the place is bound to no project.
     *
     * @return ?list<string>
     */
    private function placeReaders(Place $place): ?array {
        $key = (string) $place;
        $now = ($this->clock)();
        $known = $this->readers[$key] ?? null;
        if ($known !== null && $known[1] > $now) {
            return $known[0];
        }
        $project = $this->projects->boundTo($place->messenger, $place->chatId, $place->threadId);
        if ($project === null) {
            unset($this->readers[$key]);
            return null;
        }
        $ids = [];
        foreach ($this->members->agentOwners() as $agentOwner) {
            $ids[$agentOwner->id] = true;
        }
        if ($project->ownerId !== null) {
            $ids[$project->ownerId] = true;
        }
        foreach ($this->projects->members($project->id) as $given) {
            $ids[$given['memberId']] = true;
        }
        $addresses = [];
        foreach (array_keys($ids) as $id) {
            $member = $this->members->find($id);
            if ($member !== null && $member->status === MemberStatus::Active && $this->level($member, $project) !== null) {
                $addresses[] = WebsocketMessenger::PREFIX . 'p' . $id;
            }
        }
        unset($this->readers[$key]);
        $this->readers[$key] = [$addresses, $now + (float) self::READERS_SECONDS];
        if (count($this->readers) > self::READERS_KEPT) {
            unset($this->readers[array_key_first($this->readers)]);
        }
        return $addresses;
    }

    private function chat(string $chatId): ?AppChat {
        $id = AppChat::idOf($chatId);
        return $id === null ? null : $this->chats->find($id);
    }

    private static function personal(string $chatId): ?int {
        return preg_match(self::PERSONAL, $chatId, $m) === 1 ? (int) $m[1] : null;
    }

    private function reads(Member $m, AppChat $chat): bool {
        if ($chat->kind === AppChat::PRIVATE) {
            return $chat->creatorId === $m->id;
        }
        if ($this->isMember($m, $chat)) {
            return true;
        }
        $project = $this->project($chat);
        return $project !== null && $this->level($m, $project) !== null;
    }

    private function writes(Member $m, AppChat $chat): bool {
        if ($chat->archivedAt !== null) {
            return false;
        }
        if ($chat->kind === AppChat::SHARED) {
            return $this->isMember($m, $chat);
        }
        return $chat->creatorId === $m->id && $this->inProject($m, $chat);
    }

    /** A chat outside projects, or a member with a current level in the project of the chat. */
    /** Whether an active member has any access to a project (the layout of its panes is the member's then). */
    public function readsProject(Member $m, int $projectId): bool {
        $project = $m->status === MemberStatus::Active ? $this->projects->find($projectId) : null;
        return $project !== null && $this->level($m, $project) !== null;
    }

    private function inProject(Member $m, AppChat $chat): bool {
        if ($chat->projectId === null) {
            return true;
        }
        $project = $this->project($chat);
        return $project !== null && $this->level($m, $project) !== null;
    }

    private function isMember(Member $m, AppChat $chat): bool {
        return in_array($m->id, $this->chats->members($chat->id), true);
    }

    private function project(AppChat $chat): ?Project {
        return $chat->projectId === null ? null : $this->projects->find($chat->projectId);
    }

    /** The level of a member in a project, as WsApiLists and the tools count it. */
    private function level(Member $m, Project $project): ?ProjectLevel {
        return $project->levelOf($m, $this->projects->memberLevel($project->id, $m->id));
    }

    /**
     * A chat the member sees; anything else looks missing, and so does every chat to an inactive member.
     *
     * @throws AppChatError
     */
    private function seen(Member $m, int $chatId, string $action): AppChat {
        $chat = $m->status === MemberStatus::Active ? $this->chats->find($chatId) : null;
        if ($chat === null || !$this->reads($m, $chat)) {
            $this->refuse(AppChatError::NOT_FOUND, $m, AppChat::PREFIX . $chatId, $action);
        }
        return $chat;
    }

    /**
     * A chat the member manages, see manages().
     *
     * @throws AppChatError
     */
    private function managed(Member $m, int $chatId, string $action): AppChat {
        $chat = $this->seen($m, $chatId, $action);
        if ($this->abilitiesOf($m, $chat)['canManage']) {
            return $chat;
        }
        $this->refuse(AppChatError::FORBIDDEN, $m, $chat->place(), $action);
    }

    /** @throws AppChatError */
    private function add(Member $by, AppChat $chat, int $memberId, string $action): void {
        try {
            $this->chats->join($chat->id, $memberId);
        } catch (DomainException) {
            $this->refuse(AppChatError::LIMIT, $by, $chat->place(), $action);
        }
    }

    /**
     * A title as one clean line: invisible characters dropped, control characters, line breaks and runs of spaces made
     * one space, trimmed; 1 to AppChat::MAX_TITLE characters.
     *
     * @throws AppChatError
     */
    private function title(Member $m, string $chat, string $title): string {
        $clean = preg_replace(self::INVISIBLE, '', $title);
        $clean = $clean === null ? null : preg_replace(self::SPACES, ' ', $clean);
        $clean = $clean === null ? '' : trim($clean, ' ');
        if ($clean === '' || mb_strlen($clean) > AppChat::MAX_TITLE) {
            $this->refuse(AppChatError::TITLE, $m, $chat, 'title');
        }
        try {
            return AppChat::title($clean);
        } catch (InvalidArgumentException) {
            $this->refuse(AppChatError::TITLE, $m, $chat, 'title');
        }
    }

    /**
     * @param AppChatError::NOT_FOUND|AppChatError::FORBIDDEN|AppChatError::PROJECT|AppChatError::LIMIT|AppChatError::TITLE|AppChatError::BUSY $reason
     * @throws AppChatError
     */
    private function refuse(string $reason, Member $m, string $chat, string $action): never {
        $this->logger->notice('App chat refused', ['member' => $m->id, 'chat' => $chat, 'action' => $action, 'reason' => $reason]);
        throw new AppChatError($reason);
    }
}
