<?php

declare(strict_types=1);

namespace OpenCCK\App\Daemon;

use Amp\Cancellation;
use Amp\NullCancellation;
use Closure;
use DateTimeImmutable;
use Mercurius\Messenger\IncomingMessage;
use Mercurius\Messenger\Messenger;
use Mercurius\Messenger\OutgoingMessage;
use OpenCCK\App\Agent\GrantKeys;
use OpenCCK\App\Agent\Sandbox\RunsDaemons;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Daemon\Daemon;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\ApprovalRepository;
use OpenCCK\Domain\Repository\DaemonQuestionRepository;
use OpenCCK\Domain\Repository\DaemonRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Amp\async;
use function Mercurius\I18n\t;

/**
 * The entrance of daemons on the side of the application: what a daemon may do that only the application can — a
 * message to the place of its context, a question to a person (answered by a reply to its message), an action in a
 * tab of the browser that belongs to the daemon, one step of a model. Each call passes the same checks and grants as
 * a call of a tool in a run: the scope of grants is the daemon, what it lacked comes to its owner as one card, and a
 * daemon whose files were not checked at its start counts as started by outside data. Calls a minute and tokens a day
 * are bounded per daemon.
 *
 * spec: brief/agent-loop.md#точка-входа-служб
 */
final class DaemonEndpoint {
    public const METHODS = ['message', 'ask', 'answer', 'browser', 'model'];
    private const TEXT_MAX = 4000;
    private const PROMPT_MAX = 60_000;

    /** @var array<int, list<int>> the moments of the calls of the last minute, by daemon */
    private array $calls = [];
    /** @var array<int, array{string, int}> tokens of the model spent today, by daemon */
    private array $tokens = [];
    private bool $running = false;

    /**
     * @param Closure(int, string): ?Daemon $daemonOf the daemon a holder and a name stand for
     * @param Closure(string): ?Member $ownerOf whose the context is: its member, the owner of its project, the owner of the agent
     * @param Closure(string): ?array{chatId: string, threadId: ?string} $placeOf where the daemon of a context writes
     * @param Closure(string, Member): ?MemberPolicy $policyOf the policy of a run in the context
     * @param Closure(Daemon): bool $checked whether the files of the daemon were checked at its start
     * @param Closure(string, string): void $lacking a grant the daemon lacked: its scope and the label, for one card
     * @param Closure(string, int): array{text: string, tokens: int} $model one step of the model: prompt, max tokens
     * @param Closure(): array{callsPerMinute: int, tokensPerDay: int} $limits
     * @param Closure(string, Member): bool $mayAnswer whether a member may answer a question of a daemon of a context
     */
    public function __construct(
        private readonly RunsDaemons $sandbox,
        private readonly DaemonRepository $daemons,
        private readonly DaemonQuestionRepository $questions,
        private readonly Messenger $messenger,
        private readonly ApprovalRepository $approvals,
        private readonly Closure $daemonOf,
        private readonly Closure $ownerOf,
        private readonly Closure $placeOf,
        private readonly Closure $policyOf,
        private readonly Closure $checked,
        private readonly Closure $lacking,
        private readonly Closure $model,
        private readonly Closure $limits,
        private readonly Closure $mayAnswer,
        private readonly LoggerInterface $logger,
        private readonly ?Tool $browser = null,
        /** @var (Closure(Daemon): int)|null the conversation the tabs of a daemon belong to */
        private readonly ?Closure $conversationOf = null,
    ) {}

    /** Takes the calls of daemons from the sandbox and answers them, until the application stops. */
    public function run(Cancellation $cancellation = new NullCancellation()): void {
        if ($this->running) {
            return;
        }
        $this->running = true;
        while (!$cancellation->isRequested()) {
            try {
                $calls = $this->sandbox->daemonCalls(20, $cancellation);
            } catch (Throwable $e) {
                $this->logger->notice('Calls of daemons not read', ['error' => $e::class]);
                \Amp\delay(5);
                continue;
            }
            foreach ($calls as $call) {
                async(function () use ($call): void {
                    /** @var array<string, mixed> $answer */
                    $answer = $this->handle($call['holder'], $call['name'], $call['method'], $call['params']);
                    try {
                        $this->sandbox->daemonAnswer($call['id'], $answer, new NullCancellation());
                    } catch (Throwable $e) {
                        $this->logger->notice('Answer to a daemon not sent', ['error' => $e::class]);
                    }
                })->ignore();
            }
        }
        $this->running = false;
    }

    /**
     * One call of a daemon.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed> ok true with what was asked, or ok false with the error
     */
    public function handle(int $holder, string $name, string $method, array $params): array {
        $daemon = ($this->daemonOf)($holder, $name);
        if ($daemon === null) {
            return self::error(t('daemon.entry.unknown'));
        }
        if (!in_array($method, self::METHODS, true)) {
            return self::error(sprintf(t('daemon.entry.methods'), implode(', ', self::METHODS)));
        }
        $limits = ($this->limits)();
        if (!$this->admit($daemon->id, $limits['callsPerMinute'])) {
            return self::error(sprintf(t('daemon.entry.too_often'), $limits['callsPerMinute']));
        }
        $contextOwner = ($this->ownerOf)($daemon->context);
        if ($contextOwner === null) {
            return self::error(t('daemon.no_folder'));
        }
        /** @var mixed $args */
        $args = $params['args'] ?? null;
        try {
            return match ($method) {
                'message' => $this->message($daemon, self::text($params, 'text')),
                'ask' => $this->ask($daemon, self::text($params, 'text'), self::number($params, 'minutes', 30)),
                'answer' => $this->answer($daemon, self::number($params, 'question', 0)),
                'browser' => $this->browser($daemon, $contextOwner, is_array($args) ? $args : []),
                default => $this->step($daemon, self::text($params, 'prompt', self::PROMPT_MAX), self::number($params, 'max_tokens', 1000), $limits['tokensPerDay']),
            };
        } catch (Throwable $e) {
            $this->logger->warning('Call of a daemon failed', ['daemon' => $daemon->id, 'method' => $method, 'error' => $e::class]);
            return self::error(t('daemon.entry.failed'));
        }
    }

    /**
     * A reply to a question of a daemon is its answer: kept for the daemon, and the message goes no further.
     *
     * @return bool whether the message was such an answer
     */
    public function answered(IncomingMessage $message, Member $member): bool {
        if ($message->replyToMessageId === null) {
            return false;
        }
        $id = $this->questions->openFor($message->chatId, $message->replyToMessageId);
        $question = $id === null ? null : $this->questions->find($id);
        $daemon = $question === null ? null : $this->daemons->find($question['daemon']);
        if ($id === null || $daemon === null || !($this->mayAnswer)($daemon->context, $member)) {
            return false;
        }
        $this->questions->answer($id, mb_substr(trim($message->text), 0, self::TEXT_MAX), $member->id);
        $this->send($daemon, sprintf(t('daemon.entry.answer_taken'), $daemon->name), $message->messageId);
        return true;
    }

    /** @return array<string, mixed> */
    private function message(Daemon $daemon, string $text): array {
        if ($text === '') {
            return self::error(t('daemon.entry.no_text'));
        }
        $sent = $this->send($daemon, sprintf(t('daemon.entry.says'), $daemon->name, $text));
        return $sent === null ? self::error(t('daemon.entry.not_sent')) : ['ok' => true, 'message' => $sent];
    }

    /** @return array<string, mixed> */
    private function ask(Daemon $daemon, string $text, int $minutes): array {
        if ($text === '') {
            return self::error(t('daemon.entry.no_text'));
        }
        $place = ($this->placeOf)($daemon->context);
        if ($place === null) {
            return self::error(t('daemon.entry.not_sent'));
        }
        $minutes = max(1, min($minutes, 7 * 24 * 60));
        $id = $this->questions->ask($daemon->id, '', $place['chatId'], $place['threadId'] ?? '', $text, new DateTimeImmutable('+' . $minutes . ' minutes'));
        $sent = $this->messenger->send(new OutgoingMessage($place['chatId'], SecretMasker::mask(sprintf(t('daemon.entry.asks'), $daemon->name, $text, $minutes)), threadId: $place['threadId']));
        if (!$sent->success || $sent->messageId === null) {
            return self::error(t('daemon.entry.not_sent'));
        }
        $this->questions->setMessage($id, $sent->messageId);
        return ['ok' => true, 'question' => $id];
    }

    /** @return array<string, mixed> */
    private function answer(Daemon $daemon, int $id): array {
        $question = $this->questions->find($id);
        if ($question === null || $question['daemon'] !== $daemon->id) {
            return self::error(t('daemon.entry.no_question'));
        }
        return ['ok' => true, 'status' => $question['status'], 'answer' => $question['status'] === 'answered' ? $question['answer'] : null];
    }

    /**
     * An action in a tab of the browser that belongs to the daemon, through the same checks as in a run.
     *
     * @param array<array-key, mixed> $args
     * @return array<string, mixed>
     */
    private function browser(Daemon $daemon, Member $contextOwner, array $args): array {
        $tool = $this->browser;
        $policy = ($this->policyOf)($daemon->context, $contextOwner);
        if ($tool === null || $policy === null || $this->conversationOf === null) {
            return self::error(t('daemon.entry.no_browser'));
        }
        /** @var array<string, mixed> $args */
        $context = new ToolContext(0, ($this->conversationOf)($daemon), $contextOwner, new NullCancellation(), $policy);
        if ($tool instanceof PreparesCall) {
            $prepared = $tool->prepare($args, $contextOwner, $policy, new NullCancellation());
            if (is_string($prepared)) {
                return self::error($prepared);
            }
            $args = $prepared;
        }
        if ($tool->danger($args) === DangerClass::Irreversible && !$this->granted($daemon, $contextOwner, $tool, $args)) {
            return self::error(t('daemon.entry.lacking'));
        }
        $result = $tool->execute($args, $context);
        return $result->isError ? self::error($result->content) : ['ok' => true, 'result' => $result->content];
    }

    /**
     * A saved grant of the daemon's scope covers the call; otherwise what it lacked joins the owner's card. A daemon
     * whose files were not checked uses only grants given after outside data.
     *
     * @param array<string, mixed> $args
     */
    private function granted(Daemon $daemon, Member $contextOwner, Tool $tool, array $args): bool {
        $scope = 'daemon:' . $daemon->id;
        $keys = GrantKeys::of($tool, $args, 'browser');
        $grant = $this->approvals->grantFor($contextOwner->id, $keys->candidates('browser', [$scope]), null, !($this->checked)($daemon));
        if ($grant !== null) {
            $this->approvals->useGrant($grant->id);
            return true;
        }
        $label = SecretMasker::mask($tool instanceof GrantKeyed ? $tool->describe($args) : 'browser');
        $this->approvals->noteNeed($scope, $contextOwner->id, $keys->exact, mb_substr($label, 0, 300));
        ($this->lacking)($scope, sprintf('«%s»', $daemon->name));
        return false;
    }

    /** @return array<string, mixed> */
    private function step(Daemon $daemon, string $prompt, int $maxTokens, int $perDay): array {
        if ($prompt === '') {
            return self::error(t('daemon.entry.no_text'));
        }
        $today = date('Y-m-d');
        [$day, $spent] = $this->tokens[$daemon->id] ?? [$today, 0];
        if ($day !== $today) {
            $spent = 0;
        }
        if ($spent >= $perDay) {
            return self::error(sprintf(t('daemon.entry.tokens_spent'), $perDay));
        }
        $answer = ($this->model)($prompt, max(16, min($maxTokens, 8000, $perDay - $spent)));
        $this->tokens[$daemon->id] = [$today, $spent + $answer['tokens']];
        return ['ok' => true, 'text' => $answer['text'], 'tokens' => $answer['tokens']];
    }

    private function send(Daemon $daemon, string $text, ?string $replyTo = null): ?string {
        $place = ($this->placeOf)($daemon->context);
        if ($place === null) {
            return null;
        }
        $sent = $this->messenger->send(new OutgoingMessage($place['chatId'], SecretMasker::mask($text), $replyTo, threadId: $place['threadId']));
        return $sent->success ? ($sent->messageId ?? '') : null;
    }

    private function admit(int $id, int $perMinute): bool {
        $now = time();
        $recent = array_values(array_filter($this->calls[$id] ?? [], static fn(int $at): bool => $at > $now - 60));
        if (count($recent) >= $perMinute) {
            $this->calls[$id] = $recent;
            return false;
        }
        $recent[] = $now;
        $this->calls[$id] = $recent;
        return true;
    }

    /** @param array<string, mixed> $params */
    private static function number(array $params, string $key, int $default): int {
        /** @var mixed $value */
        $value = $params[$key] ?? null;
        return is_int($value) ? $value : $default;
    }

    /** @param array<string, mixed> $params */
    private static function text(array $params, string $key, int $max = self::TEXT_MAX): string {
        /** @var mixed $value */
        $value = $params[$key] ?? '';
        return is_string($value) ? mb_substr(trim($value), 0, $max) : '';
    }

    /** @return array{ok: false, error: string} */
    private static function error(string $error): array {
        return ['ok' => false, 'error' => $error];
    }
}
