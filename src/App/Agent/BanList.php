<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\Domain\Agent\Ban;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Repository\ApprovalRepository;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use Psr\Log\LoggerInterface;

use function Mercurius\I18n\t;

/**
 * Bans by command: "/deny" shows them, "/deny <scope> <what>" sets one, "/deny remove <number>" lifts one. The owner of
 * the agent sets and lifts any; the owner of a project — those of their project, but not one the owner of the agent set.
 *
 * spec: brief/agent-loop.md#запреты
 * В референсах запретов нет: у hermes «никогда» — только встроенный список опасных команд (tools/approval.py), а
 * владелец решает каждый раз; здесь владелец сам пополняет список тем же ключом, что у разрешений.
 */
final class BanList implements CallbackHandler {
    public const PREFIX = 'bn';
    private const SHOWN = 30;

    public function __construct(
        private readonly ApprovalRepository $approvals,
        private readonly MemberRepository $members,
        private readonly Messenger $messenger,
        private readonly LoggerInterface $logger,
        private readonly ?ProjectRepository $projects = null,
    ) {}

    public function command(Member $sender, string $argument, string $chatId, ?string $replyTo, ?string $threadId = null): void {
        $argument = trim($argument);
        if ($argument === '') {
            [$text, $rows] = $this->view($sender);
            $this->messenger->send(new OutgoingMessage($chatId, $text, $replyTo, threadId: $threadId, disableLinkPreview: true, buttons: $rows));
            return;
        }
        /** @var list<string> $parts */
        $parts = preg_split('~\s+~u', $argument) ?: [];
        if (strtolower($parts[0]) === 'remove') {
            $this->messenger->send(new OutgoingMessage($chatId, $this->remove($sender, (int) ltrim($parts[1] ?? '', '#')), $replyTo, threadId: $threadId));
            return;
        }
        $this->messenger->send(new OutgoingMessage($chatId, $this->set($sender, $parts), $replyTo, threadId: $threadId, disableLinkPreview: true));
    }

    /** @param list<string> $parts the words of the command: a scope, then what */
    private function set(Member $sender, array $parts): string {
        $kind = strtolower($parts[0] ?? '');
        // the old word of the command, accepted for one release
        $kind = $kind === 'participant' ? 'member' : $kind; // glossary: old name
        $target = $parts[1] ?? '';
        $memberId = $kind === 'member' ? $this->member($target) : null;
        $scope = match ($kind) {
            'all', 'member' => '',
            'project' => $this->project($sender, $target),
            'job' => ctype_digit($target) ? 'job:' . (int) $target : null,
            default => null,
        };
        $rest = array_slice($parts, $kind === 'all' ? 1 : 2);
        if (($kind === 'member' && $memberId === null) || $scope === null || $rest === []) {
            return t('agent.bans.usage');
        }
        // spec: brief/agent-loop.md#запреты — the owner of a project bans in their project only
        if (!$sender->isAgentOwner() && ($kind !== 'project' || $scope === '')) {
            return t('agent.bans.project_only');
        }
        $key = self::key($rest);
        if ($key === null) {
            return t('agent.bans.usage');
        }
        $ban = $this->approvals->addBan($memberId, $scope, $key, null, $sender->id);
        $this->logger->info('Ban saved by command', ['ban' => $ban->id, 'scope' => $scope, 'member' => $memberId]);
        return sprintf(t('agent.bans.set'), $ban->id, GrantKeys::label($key), $this->scope($ban));
    }

    /**
     * What a ban covers: "server <name>", "tool <name>", or a key of a grant, "*" — any text.
     *
     * @param list<string> $rest
     */
    private static function key(array $rest): ?string {
        $what = strtolower($rest[0] ?? '');
        $name = trim(implode(' ', array_slice($rest, 1)));
        return match (true) {
            $what === 'server' && $name !== '' => 'ssh-any:' . mb_strtolower($name),
            $what === 'tool' && preg_match('~^[a-z0-9_]+$~', $name) === 1 => GrantKeys::any($name),
            count($rest) >= 1 && $what !== 'server' && $what !== 'tool' => trim(implode(' ', $rest)),
            default => null,
        };
    }

    private function remove(Member $sender, int $id): string {
        $ban = null;
        foreach ($this->approvals->bans() as $one) {
            if ($one->id === $id) {
                $ban = $one;
            }
        }
        if ($ban === null) {
            return sprintf(t('agent.bans.none'), $id);
        }
        if (!$this->mayLift($sender, $ban)) {
            return t('agent.bans.not_yours');
        }
        $this->approvals->removeBan($id);
        $this->logger->info('Ban lifted', ['ban' => $id]);
        return sprintf(t('agent.bans.lifted'), $id, GrantKeys::label($ban->key));
    }

    /** The owner of the agent lifts any; the owner of a project — a ban of their project set by someone but the owner of the agent. */
    private function mayLift(Member $sender, Ban $ban): bool {
        if ($sender->isAgentOwner()) {
            return true;
        }
        if (!str_starts_with($ban->scope, 'project:')) {
            return false;
        }
        $project = $this->projects?->find((int) substr($ban->scope, 8));
        if ($project === null || $project->ownerId !== $sender->id) {
            return false;
        }
        $setter = $ban->createdBy === null ? null : $this->members->find($ban->createdBy);
        return $setter === null || !$setter->isAgentOwner();
    }

    /** Whether a member sees a ban in their list: the owner of the agent all, the owner of a project those of it. */
    private function sees(Member $sender, Ban $ban): bool {
        if ($sender->isAgentOwner()) {
            return true;
        }
        $project = str_starts_with($ban->scope, 'project:') ? $this->projects?->find((int) substr($ban->scope, 8)) : null;
        return $project !== null && $project->ownerId === $sender->id;
    }

    /** @return array{string, list<list<Button>>} */
    private function view(Member $sender): array {
        $bans = array_values(array_filter($this->approvals->bans(), fn(Ban $b): bool => $this->sees($sender, $b)));
        if ($bans === []) {
            return [t('agent.bans.empty') . "\n\n" . t('agent.bans.usage'), []];
        }
        $lines = [sprintf(t('agent.bans.head'), count($bans)), ''];
        $rows = [];
        foreach (array_slice($bans, 0, self::SHOWN) as $ban) {
            $lines[] = sprintf('#%d · %s · %s', $ban->id, $this->scope($ban), $ban->label ?? GrantKeys::label($ban->key));
            if ($this->mayLift($sender, $ban)) {
                $rows[] = [new Button(sprintf(t('agent.bans.btn_lift'), $ban->id), sprintf('%s:x:%d', self::PREFIX, $ban->id))];
            }
        }
        return [implode("\n", $lines) . "\n\n" . t('agent.bans.usage'), $rows];
    }

    /** spec: brief/agent-loop.md#запреты — a ban is lifted from the list by its button */
    public function handleCallback(IncomingCallback $callback): void {
        $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        if (preg_match('~^bn:x:(\d+)$~', $callback->data, $m) !== 1 || $presser === null) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $answer = $this->remove($presser, (int) $m[1]);
        $this->messenger->answerCallback($callback->callbackId, mb_substr($answer, 0, 190));
        if ($callback->messageId !== null) {
            [$text, $rows] = $this->view($presser);
            $this->messenger->edit($callback->chatId, $callback->messageId, $text, buttons: $rows);
        }
    }

    private function scope(Ban $ban): string {
        return match (true) {
            $ban->memberId !== null => sprintf(t('agent.bans.scope_member'), $this->members->find($ban->memberId)->displayName ?? ('#' . $ban->memberId)),
            str_starts_with($ban->scope, 'project:') => sprintf(t('agent.bans.scope_project'), $this->projects?->find((int) substr($ban->scope, 8))->name ?? $ban->scope),
            str_starts_with($ban->scope, 'job:') => sprintf(t('agent.bans.scope_job'), substr($ban->scope, 4)),
            default => t('agent.bans.scope_all'),
        };
    }

    private function member(string $sender): ?int {
        $id = ltrim($sender, '#');
        if (ctype_digit($id)) {
            return $this->members->find((int) $id)?->id;
        }
        foreach ($this->members->all() as $member) {
            if ($sender !== '' && mb_strtolower((string) $member->displayName) === mb_strtolower($sender)) {
                return $member->id;
            }
        }
        return null;
    }

    /** "project:N" of a project the member sees, by number or a one-word name; null — none. */
    private function project(Member $sender, string $name): ?string {
        $project = ctype_digit($name) ? $this->projects?->find((int) $name) : $this->projects?->byName($name, Project::scopeOf($sender));
        return $project === null || !$project->visibleTo($sender) ? null : 'project:' . $project->id;
    }
}
