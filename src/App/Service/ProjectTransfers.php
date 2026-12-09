<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use DomainException;
use Mercurius\Messenger\Button;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Project\Project;
use OpenCCK\Domain\Project\ProjectTransfer;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\ProjectRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Hands a project over to another member, with the consent of the one who takes it: an offer waits, the taker
 * accepts it by a button or by words, and only then the project, its folder and its jobs become theirs. The former
 * owner keeps the full access until the new one takes it back.
 *
 * spec: brief/participants.md#доступ-к-проектам-и-передача
 */
final class ProjectTransfers implements CallbackHandler {
    public const PREFIX = 'pt';

    /**
     * @param (Closure(int, int, int): void)|null $move moves the folder of a project from the sandbox of one member
     *        to that of another: from, to, project; throws when it could not; null — no sandbox, nothing to move
     * @param (Closure(Member, string, list<list<Button>>): void)|null $tell a message to a member in their private
     *        place, with buttons where the place has them; null — nobody is told
     */
    public function __construct(
        private readonly ProjectRepository $projects,
        private readonly MemberRepository $members,
        private readonly ?Closure $move = null,
        private readonly ?Closure $tell = null,
        private readonly ?Messenger $messenger = null,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    private ?ProjectPolicy $policies = null;

    /** spec: brief/participants.md#политика-проекта — a project passed on keeps no more rights than its new owner has */
    public function usePolicies(ProjectPolicy $policies): void {
        $this->policies = $policies;
    }

    /** The member an owner id stands for: null is the owner of the agent. */
    private function holder(?int $id): ?Member {
        return $id === null ? $this->members->agentOwner() : $this->members->find($id);
    }

    /** A name that opens a sentence: "владелец агента (#1)" there starts with a capital letter. */
    private static function capital(string $name): string {
        return mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
    }

    private static function name(?Member $sender): string {
        return $sender === null ? '—' : sprintf('%s (#%d)', $sender->displayName ?? ($sender->isAgentOwner() ? t('tool.project_edit.agent_owner') : '—'), $sender->id);
    }

    /**
     * Offers the project to a member and tells them.
     *
     * @throws DomainException with the reason said to whoever asked
     */
    public function offer(Project $project, Member $to): ProjectTransfer {
        $from = $this->holder($project->ownerId);
        if ($from !== null && $from->id === $to->id) {
            throw new DomainException(sprintf(t('tool.project_edit.share_owner'), self::name($to)));
        }
        $transfer = $this->projects->offer($project->id, $project->ownerId, $to->isAgentOwner() ? null : $to->id);
        if ($this->tell !== null) {
            ($this->tell)($to, sprintf(t('service.project_transfers.offer'), self::capital(self::name($from)), $project->name, $project->goal === '' ? '' : ' — ' . mb_substr($project->goal, 0, 200), self::name($from)), [[
                new Button(t('service.project_transfers.accept'), sprintf('%s:%d:a', self::PREFIX, $transfer->id)),
                new Button(t('service.project_transfers.decline'), sprintf('%s:%d:d', self::PREFIX, $transfer->id)),
            ]]);
        }
        return $transfer;
    }

    /**
     * The offers of projects that wait for this member, with their projects.
     *
     * @return list<array{ProjectTransfer, Project}>
     */
    public function waitingFor(Member $sender): array {
        $found = [];
        foreach ($this->projects->offersTo($sender->isAgentOwner() ? null : $sender->id) as $transfer) {
            $project = $this->projects->find($transfer->projectId);
            if ($project !== null) {
                $found[] = [$transfer, $project];
            }
        }
        return $found;
    }

    /**
     * The taker says yes or no. On yes the project takes the place of an empty one of that name, its folder moves to
     * the taker's sandbox, and it becomes theirs.
     *
     * @return string what happened, for whoever decided
     * @throws DomainException with the reason; the offer goes on waiting
     */
    public function decide(int $transferId, Member $by, bool $accept): string {
        $transfer = $this->projects->transfer($transferId);
        $project = $transfer === null ? null : $this->projects->find($transfer->projectId);
        if ($transfer === null || $project === null || $transfer->status !== ProjectTransfer::PENDING) {
            throw new DomainException(t('service.project_transfers.settled'));
        }
        if ($transfer->toId === null ? !$by->isAgentOwner() : $transfer->toId !== $by->id) {
            throw new DomainException(t('service.project_transfers.not_yours'));
        }
        $from = $this->holder($transfer->fromId);
        if (!$accept) {
            $this->projects->settle($transfer->id, ProjectTransfer::DECLINED);
            $this->notify($from, sprintf(t('service.project_transfers.declined_notice'), self::capital(self::name($by)), $project->name));
            return sprintf(t('service.project_transfers.declined'), $project->name);
        }
        if ($project->ownerId !== $transfer->fromId) {
            $this->projects->settle($transfer->id, ProjectTransfer::CANCELLED);
            throw new DomainException(t('service.project_transfers.settled'));
        }
        $same = $this->projects->byName($project->name, $transfer->toId);
        $same = $same !== null && $same->id !== $project->id && $same->ownerId === $transfer->toId ? $same : null;
        if ($same !== null && !$this->projects->isEmpty($same->id)) {
            throw new DomainException(sprintf(t('service.project_transfers.clash'), $project->name));
        }
        if ($this->move !== null && $from !== null && $from->id !== $by->id) {
            try {
                ($this->move)($from->id, $by->id, $project->id);
            } catch (Throwable $e) {
                $this->logger->warning('The folder of a project was not moved', ['project' => $project->id, 'error' => $e::class]);
                throw new DomainException(sprintf(t('service.project_transfers.move_failed'), mb_substr($e->getMessage(), 0, 200)));
            }
        }
        if ($same !== null) {
            $this->projects->absorb($project->id, $same->id);
        }
        $this->projects->setProjectOwner($project->id, $transfer->toId);
        if ($transfer->fromId !== null) {
            // the former owner goes on working with the project until the new one decides otherwise
            $this->projects->share($project->id, $transfer->fromId, 'full', $transfer->toId);
        }
        $this->projects->settle($transfer->id, ProjectTransfer::ACCEPTED);
        $this->logger->notice('A project passed to a new owner', ['project' => $project->id, 'from' => $transfer->fromId, 'to' => $transfer->toId]);
        $this->notify($from, sprintf(t('service.project_transfers.accepted_notice'), self::capital(self::name($by)), $project->name));
        $accepted = sprintf(t('service.project_transfers.accepted'), $project->name, self::capital(self::name($from)));
        $moved = $this->projects->find($project->id);
        $changes = $moved === null || $this->policies === null ? [] : $this->policies->reconcile($moved);
        return $changes === [] ? $accepted : $accepted . "
" . sprintf(t('project.policy.narrowed'), $project->name, implode('; ', $changes));
    }

    private function notify(?Member $sender, string $text): void {
        if ($sender === null || $this->tell === null) {
            return;
        }
        try {
            ($this->tell)($sender, $text, []);
        } catch (Throwable $e) {
            $this->logger->warning('A notice about a project was not delivered', ['member' => $sender->id, 'error' => $e::class]);
        }
    }

    public function handleCallback(IncomingCallback $callback): void {
        if ($this->messenger === null) {
            return;
        }
        if (preg_match('/^pt:(\d+):([ad])$/', $callback->data, $m) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        // whoever pressed is found by their account in the messenger of the press (Slack, Telegram…): the offer is
        // theirs alone
        $by = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        if ($by === null) {
            $this->messenger->answerCallback($callback->callbackId, t('service.project_transfers.not_yours'), true);
            return;
        }
        try {
            $text = $this->decide((int) $m[1], $by, $m[2] === 'a');
        } catch (DomainException $e) {
            $this->messenger->answerCallback($callback->callbackId, mb_substr($e->getMessage(), 0, 190), true);
            return;
        }
        $this->messenger->answerCallback($callback->callbackId);
        if ($callback->messageId !== null) {
            $this->messenger->edit($callback->chatId, $callback->messageId, $text);
        }
    }
}
