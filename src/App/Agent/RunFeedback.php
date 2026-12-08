<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use DateTimeImmutable;
use Mercurius\Messenger\CallbackHandler;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\Domain\Repository\MemberRepository;
use OpenCCK\Domain\Repository\RunFeedbackRepository;
use OpenCCK\Domain\Repository\RunRepository;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The 👍/👎 under an answer (`fb:<run>:up|down`): the person who asked, or an owner, rates it; the vote goes to the
 * traces, where a bad answer is seen by the self-review.
 *
 * spec: brief/channels.md#slack-ответ-статус-и-стрим
 */
final class RunFeedback implements CallbackHandler {
    public const PREFIX = 'fb';

    public function __construct(
        private readonly RunRepository $runs,
        private readonly MemberRepository $members,
        private readonly RunFeedbackRepository $feedback,
        private readonly Messenger $messenger,
        private readonly LoggerInterface $logger = new NullLogger(),
    ) {}

    public function handleCallback(IncomingCallback $callback): void {
        if (preg_match('/^' . self::PREFIX . ':(\\d+):(up|down)$/', $callback->data, $m) !== 1) {
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $run = $this->runs->find((int) $m[1]);
        $presser = $this->members->findByMessengerAccount($callback->messenger, $callback->userId);
        if ($run === null || $presser === null || ($presser->id !== $run->memberId && !$presser->isAgentOwner())) {
            $this->messenger->answerCallback($callback->callbackId, t('feedback.not_yours'));
            return;
        }
        try {
            $this->feedback->record($run->id, $presser->id, $m[2] === 'up', new DateTimeImmutable());
        } catch (Throwable $e) {
            $this->logger->warning('Feedback was not recorded', ['run' => $run->id, 'error' => $e::class]);
            $this->messenger->answerCallback($callback->callbackId);
            return;
        }
        $this->logger->info('Feedback on an answer', ['run' => $run->id, 'up' => $m[2] === 'up']);
        $this->messenger->answerCallback($callback->callbackId, t('feedback.thanks'));
    }
}
