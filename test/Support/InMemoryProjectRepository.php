<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use DomainException;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ProjectRepository;

final class InMemoryProjectRepository implements ProjectRepository {
    /** @var array<int, Project> */
    public array $projects = [];
    /** @var array<string, string> "project:member" => text */
    public array $relations = [];
    /** @var array<string, int> "channel:chat" => project */
    public array $chats = [];
    /** @var array<string, array{messenger: string, chatId: string, threadId: string}> */
    private array $places = [];

    public function create(string $name, string $goal, ?int $ownerId = null): Project {
        foreach ($this->projects as $p) {
            if ($p->ownerId === $ownerId && mb_strtolower($p->name) === mb_strtolower($name)) {
                throw new DomainException(sprintf('Проект «%s» уже есть.', $name));
            }
        }
        $id = count($this->projects) + 1;
        return $this->projects[$id] = new Project($id, $name, $goal, Project::ACTIVE, '', time(), $ownerId);
    }

    /** @var array<int, \OpenCCK\Domain\Project\ProjectTransfer> */
    private array $transfers = [];

    public function setProjectOwner(int $projectId, ?int $ownerId): ?Project {
        $p = $this->projects[$projectId] ?? null;
        if ($p === null) {
            return null;
        }
        foreach ($this->projects as $other) {
            if ($other->id !== $projectId && $other->ownerId === $ownerId && mb_strtolower($other->name) === mb_strtolower($p->name)) {
                throw new DomainException(sprintf('Проект «%s» уже есть.', $p->name));
            }
        }
        if ($ownerId !== null) {
            unset($this->members[$projectId][$ownerId]);
        }
        return $this->projects[$projectId] = new Project($p->id, $p->name, $p->goal, $p->status, $p->brief, time(), $ownerId, $p->skill);
    }

    public function isEmpty(int $projectId): bool {
        $p = $this->projects[$projectId] ?? null;
        return $p !== null && $p->goal === '' && $p->brief === '' && $p->skill === '';
    }

    public function absorb(int $projectId, int $emptyId): void {
        foreach ($this->chats as $key => $id) {
            if ($id === $emptyId) {
                $this->chats[$key] = $projectId;
            }
        }
        unset($this->projects[$emptyId], $this->members[$emptyId]);
    }

    public function delete(int $projectId): bool {
        if (!isset($this->projects[$projectId])) {
            return false;
        }
        foreach ($this->chats as $key => $id) {
            if ($id === $projectId) {
                unset($this->chats[$key]);
            }
        }
        unset($this->projects[$projectId], $this->members[$projectId]);
        return true;
    }

    public function offer(int $projectId, ?int $fromId, ?int $toId): \OpenCCK\Domain\Project\ProjectTransfer {
        foreach ($this->transfers as $t) {
            if ($t->projectId === $projectId && $t->status === \OpenCCK\Domain\Project\ProjectTransfer::PENDING) {
                $this->settle($t->id, \OpenCCK\Domain\Project\ProjectTransfer::CANCELLED);
            }
        }
        $id = count($this->transfers) + 1;
        return $this->transfers[$id] = new \OpenCCK\Domain\Project\ProjectTransfer($id, $projectId, $fromId, $toId, \OpenCCK\Domain\Project\ProjectTransfer::PENDING);
    }

    public function transfer(int $id): ?\OpenCCK\Domain\Project\ProjectTransfer {
        return $this->transfers[$id] ?? null;
    }

    public function offersTo(?int $toId): array {
        return array_values(array_filter($this->transfers, static fn(\OpenCCK\Domain\Project\ProjectTransfer $t): bool => $t->status === \OpenCCK\Domain\Project\ProjectTransfer::PENDING && $t->toId === $toId));
    }

    public function settle(int $transferId, string $status): bool {
        $t = $this->transfers[$transferId] ?? null;
        if ($t === null || $t->status !== \OpenCCK\Domain\Project\ProjectTransfer::PENDING) {
            return false;
        }
        $this->transfers[$transferId] = new \OpenCCK\Domain\Project\ProjectTransfer($t->id, $t->projectId, $t->fromId, $t->toId, $status);
        return true;
    }

    /** @var array<int, array<int, string>> project => member => access */
    private array $members = [];

    public function share(int $projectId, int $memberId, string $access, ?int $by): void {
        $this->members[$projectId][$memberId] = $access;
    }

    public function unshare(int $projectId, int $memberId): bool {
        $had = isset($this->members[$projectId][$memberId]);
        unset($this->members[$projectId][$memberId]);
        return $had;
    }

    public function memberLevel(int $projectId, int $memberId): ?string {
        return $this->members[$projectId][$memberId] ?? null;
    }

    public function members(int $projectId): array {
        $found = [];
        foreach ($this->members[$projectId] ?? [] as $memberId => $access) {
            $found[] = ['memberId' => $memberId, 'access' => $access];
        }
        return $found;
    }

    public function find(int $id): ?Project {
        return $this->projects[$id] ?? null;
    }

    public function byName(string $name, ?int $for = null): ?Project {
        $found = array_values(array_filter($this->projects, fn(Project $p): bool => mb_strtolower($p->name) === mb_strtolower($name) && ($for === null || $p->ownerId === $for || isset($this->members[$p->id][$for]))));
        usort($found, static fn(Project $a, Project $b): int => [$for === null ? $a->ownerId !== null : $a->ownerId !== $for, $a->id] <=> [$for === null ? $b->ownerId !== null : $b->ownerId !== $for, $b->id]);
        return $found[0] ?? null;
    }

    public function all(int $limit, ?int $for = null): array {
        $all = array_values(array_filter($this->projects, fn(Project $p): bool => $for === null || $p->ownerId === $for || isset($this->members[$p->id][$for])));
        usort($all, static fn(Project $a, Project $b): int => [$a->status !== Project::ACTIVE, mb_strtolower($a->name)] <=> [$b->status !== Project::ACTIVE, mb_strtolower($b->name)]);
        return array_slice($all, 0, $limit);
    }

    public function rename(int $id, string $name): ?Project {
        $p = $this->projects[$id] ?? null;
        if ($p === null) {
            return null;
        }
        foreach ($this->projects as $other) {
            if ($other->id !== $id && $other->ownerId === $p->ownerId && mb_strtolower($other->name) === mb_strtolower($name)) {
                throw new DomainException(sprintf('Проект «%s» уже есть.', $name));
            }
        }
        return $this->projects[$id] = new Project($p->id, $name, $p->goal, $p->status, $p->brief, time(), $p->ownerId, $p->skill);
    }

    public function update(int $id, ?string $goal, ?string $status, ?string $brief): ?Project {
        $p = $this->projects[$id] ?? null;
        if ($p === null) {
            return null;
        }
        return $this->projects[$id] = new Project($p->id, $p->name, $goal ?? $p->goal, $status ?? $p->status, $brief ?? $p->brief, time(), $p->ownerId, $p->skill);
    }

    public function relation(int $projectId, int $memberId): ?string {
        return $this->relations[$projectId . ':' . $memberId] ?? null;
    }

    public function setRelation(int $projectId, int $memberId, string $text): void {
        $this->relations[$projectId . ':' . $memberId] = $text;
    }

    private ?InMemoryConversationRepository $conversations = null;

    /** As in PostgreSQL: a private chat works in the project of its open conversation first. */
    public function useConversations(InMemoryConversationRepository $conversations): void {
        $this->conversations = $conversations;
    }

    public function active(string $messenger, string $chatId, string $threadId = ''): ?Project {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        $context = $threadId === '' && !str_starts_with($chatId, '-') ? $this->conversations?->openContext($messenger, $chatId) : null;
        if ($context !== null && preg_match('/^project:(\d+)$/', $context, $m) === 1 && isset($this->projects[(int) $m[1]])) {
            return $this->projects[(int) $m[1]];
        }
        return $this->boundTo($messenger, $chatId, $threadId);
    }

    public function boundTo(string $messenger, string $chatId, string $threadId = ''): ?Project {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        $id = $this->chats[$messenger . ':' . $chatId . ':' . $threadId] ?? null;
        return $id === null ? null : ($this->projects[$id] ?? null);
    }

    public function topicsOf(int $projectId): array {
        $found = [];
        foreach ($this->chats as $key => $id) {
            $place = $this->places[$key] ?? null;
            if ($id === $projectId && $place !== null && $place['threadId'] !== '') {
                $found[] = $place;
            }
        }
        return $found;
    }

    public function placesOf(int $projectId): array {
        $found = [];
        foreach ($this->chats as $key => $id) {
            $place = $this->places[$key] ?? null;
            if ($id === $projectId && $place !== null && $place['messenger'] !== \OpenCCK\App\Peer\A2aServer::MESSENGER) {
                $found[] = $place;
            }
        }
        return $found;
    }

    /** @var array<string, bool> */
    private array $mirrors = [];

    public function mirrorOf(string $messenger, string $chatId, string $threadId = ''): ?bool {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        return $this->mirrors[$messenger . ':' . $chatId . ':' . $threadId] ?? null;
    }

    public function setMirror(string $messenger, string $chatId, string $threadId, ?bool $on): void {
        $key = $messenger . ':' . $chatId . ':' . \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        if ($on === null) {
            unset($this->mirrors[$key]);
        } elseif (isset($this->chats[$key])) {
            $this->mirrors[$key] = $on;
        }
    }

    public function activate(string $messenger, string $chatId, ?int $projectId, string $threadId = ''): void {
        $threadId = \OpenCCK\App\Service\PlaceKind::placeThread($chatId, $threadId);
        if ($projectId === null) {
            unset($this->chats[$messenger . ':' . $chatId . ':' . $threadId]);
            return;
        }
        $this->chats[$messenger . ':' . $chatId . ':' . $threadId] = $projectId;
        $this->places[$messenger . ':' . $chatId . ':' . $threadId] = ['messenger' => $messenger, 'chatId' => $chatId, 'threadId' => $threadId];
    }
}
