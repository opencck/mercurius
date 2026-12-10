<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use DateTimeInterface;
use DomainException;
use InvalidArgumentException;
use Mercurius\Messenger\ChatType;
use Mercurius\Messenger\Websocket\WebsocketMessenger;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Group\Group;
use OpenCCK\Domain\Messenger\AppChat;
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
 * spec: brief/client-app.md#чаты-клиентского-приложения
 */
final class AppChats {
    /** the projects a member sees, as WsApiLists counts them */
    private const PROJECTS = 200;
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

    public function __construct(
        private readonly AppChatRepository $chats,
        private readonly ProjectRepository $projects,
        private readonly GroupRepository $groups,
        private readonly MemberRepository $members,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The chats a member sees: their own private chats, the shared chats they are a member of, and the shared chats of
     * the projects they have access to; archived ones too.
     *
     * @return list<array{id: string, kind: string, project: ?int, title: string, mentionOnly: bool, archived: bool, lastMessageAt: ?string, canWrite: bool}>
     */
    public function visible(Member $m): array {
        if ($m->status !== MemberStatus::Active) {
            return [];
        }
        $seen = [];
        foreach ([...$this->chats->ofMember($m->id), ...$this->chats->ofMember($m->id, true)] as $chat) {
            $seen[$chat->id] = $chat;
        }
        foreach ($this->projects->all(self::PROJECTS, $m->isAgentOwner() ? null : $m->id) as $project) {
            foreach ($this->chats->ofProject($project->id) as $chat) {
                if ($chat->kind === AppChat::SHARED && !isset($seen[$chat->id])) {
                    $seen[$chat->id] = $chat;
                }
            }
        }
        $out = [];
        foreach ($seen as $chat) {
            $out[] = [
                'id' => $chat->place(),
                'kind' => $chat->kind,
                'project' => $chat->projectId,
                'title' => $chat->title,
                'mentionOnly' => $chat->mentionOnly,
                'archived' => $chat->archivedAt !== null,
                'lastMessageAt' => $chat->lastMessageAt?->format(DateTimeInterface::ATOM),
                'canWrite' => $this->writes($m, $chat),
            ];
        }
        return $out;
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
            $this->projects->activate('ws', $chat->place(), $chat->projectId);
            $this->groups->create('ws', $chat->place(), $title);
            $this->groups->decide('ws', $chat->place(), Group::APPROVED, Group::MENTION);
        }
        return $chat;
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

    /** @throws AppChatError */
    public function setMentionOnly(Member $m, int $chatId, bool $on): void {
        $this->managed($m, $chatId, 'mention');
        $this->chats->setMentionOnly($chatId, $on);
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
        $chat = $this->chat($chatId);
        if ($chat === null) {
            return null;
        }
        $ids = $chat->kind === AppChat::SHARED ? $this->chats->members($chat->id) : [$chat->creatorId];
        return array_map(static fn(int $id): string => WebsocketMessenger::PREFIX . 'p' . $id, $ids);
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
     * spec: brief/client-app.md#протокол-клиентского-приложения
     */
    public function canStop(Member $m, string $chatId, ?int $askedBy): bool {
        if (!$this->canRead($m, $chatId)) {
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
     * A chat the member manages: the creator while they are still in it — a member of a shared chat, with a current
     * level in the project of the chat —, and for a shared chat the project owner and the agent owner always.
     *
     * @throws AppChatError
     */
    private function managed(Member $m, int $chatId, string $action): AppChat {
        $chat = $this->seen($m, $chatId, $action);
        if ($chat->creatorId === $m->id && $this->inProject($m, $chat) && ($chat->kind === AppChat::PRIVATE || $this->isMember($m, $chat))) {
            return $chat;
        }
        $project = $this->project($chat);
        if ($m->isAgentOwner() || ($project !== null && $this->level($m, $project) === ProjectLevel::Owner)) {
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
     * @param AppChatError::NOT_FOUND|AppChatError::FORBIDDEN|AppChatError::PROJECT|AppChatError::LIMIT|AppChatError::TITLE $reason
     * @throws AppChatError
     */
    private function refuse(string $reason, Member $m, string $chat, string $action): never {
        $this->logger->notice('App chat refused', ['member' => $m->id, 'chat' => $chat, 'action' => $action, 'reason' => $reason]);
        throw new AppChatError($reason);
    }
}
