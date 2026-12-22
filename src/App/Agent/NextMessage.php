<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Amp\Cancellation;
use Amp\CompositeCancellation;
use Amp\DeferredCancellation;
use Amp\DeferredFuture;
use Amp\Future;
use Amp\TimeoutCancellation;
use Closure;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\Message;
use Mercurius\Llm\Usage;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Domain\Repository\LlmCallRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * What the person would likely write next: a short call of the model of the conversation right after its answer, on
 * the same messages, so the provider reads them from its prompt cache. Asked for by the client app when its input is
 * empty and in sight; never sent by itself. The last request of a turn is kept in memory for a few minutes only.
 *
 * Hermes has nothing of the kind; the conditions are those Claude Code documents for its prompt suggestions.
 *
 * spec: brief/client-app.md#подсказка-следующего-сообщения
 */
final class NextMessage {
    public const PURPOSE = 'suggestion';
    /** characters of a suggestion; a longer one is no message a person would accept unread */
    public const LENGTH = 200;
    /** conversations whose last request is kept, and for how long: the prompt cache of a provider lives five minutes */
    private const KEEP = 20;
    private const TTL = 240.0;
    /** a prompt up to so many tokens is asked again even when nothing of it was in the cache */
    private const COLD_TOKENS = 8000;
    /** room for a model that thinks before a line */
    private const MAX_TOKENS = 600;
    private const TIMEOUT = 30.0;
    private const PER_HOUR = 60;

    /** @var array<int, array{run: Run, request: ChatRequest, usage: Usage, at: float, cap: float, asked: ?Future<?string>, stop: DeferredCancellation}> conversation => its last answer */
    private array $last = [];
    /** @var array<int, list<float>> member => when they were given one */
    private array $given = [];

    /** @param Closure(): float $clock */
    public function __construct(
        private readonly LlmClient $llm,
        private readonly LlmCallRepository $calls,
        private readonly ?SpendGuard $spend,
        private readonly LoggerInterface $logger,
        private readonly Closure $clock,
    ) {}

    /** A turn began: what the person would write next is no question any more. */
    public function began(int $conversation): void {
        $had = $this->last[$conversation] ?? null;
        unset($this->last[$conversation]);
        if ($had !== null) {
            $had['stop']->cancel();
        }
    }

    /** A turn ended with an answer. @param float $cap USD a day of the member may cost */
    public function answered(Run $run, ChatRequest $request, string $answer, Usage $usage, float $cap): void {
        if ($run->parentRunId !== null || trim($answer) === '') {
            return;
        }
        $this->began($run->conversationId);
        $oldest = array_key_first($this->last);
        if ($oldest !== null && count($this->last) >= self::KEEP) {
            unset($this->last[$oldest]);
        }
        $this->last[$run->conversationId] = [
            'run' => $run,
            'request' => $request->withAddedMessages(Message::assistant($answer)),
            'usage' => $usage,
            'at' => ($this->clock)(),
            'cap' => $cap,
            'asked' => null,
            'stop' => new DeferredCancellation(),
        ];
    }

    /** The suggestion for a conversation of a member; null — there is none to give now. */
    public function suggest(int $member, int $conversation): ?string {
        $last = $this->last[$conversation] ?? null;
        if ($last === null || $last['run']->memberId !== $member) {
            return null;
        }
        if ($last['asked'] !== null) {
            // another window of the same chat: one call for one answer
            return $last['asked']->await();
        }
        $now = ($this->clock)();
        $given = array_values(array_filter($this->given[$member] ?? [], static fn(float $at): bool => $now - $at < 3600.0));
        if ($now - $last['at'] > self::TTL || !self::warm($last['usage']) || count($given) >= self::PER_HOUR || $this->spend?->exceeded($member, $last['cap']) !== null) {
            return null;
        }
        /** @var DeferredFuture<?string> $done */
        $done = new DeferredFuture();
        $this->last[$conversation]['asked'] = $done->getFuture();
        $this->given[$member] = [...$given, $now];
        $text = $this->ask($last['run'], $last['request'], $last['stop']->getCancellation());
        $done->complete($text);
        return $text;
    }

    /** Whether the provider reads the messages from its cache, or there is too little of them to matter. */
    private static function warm(Usage $usage): bool {
        $prompt = $usage->promptTokens();
        return $prompt <= self::COLD_TOKENS || ($usage->cacheReadTokens + $usage->cacheWriteTokens) * 2 >= $prompt;
    }

    private function ask(Run $run, ChatRequest $request, Cancellation $stop): ?string {
        $started = ($this->clock)();
        // the tools stay as they were: without them the messages are another prompt to the cache; a call is not run
        $request = $request->withAddedMessages(Message::user(t('agent.next_message.ask')))->withMaxTokens(self::MAX_TOKENS);
        try {
            $response = $this->llm->complete($request, new CompositeCancellation($stop, new TimeoutCancellation(self::TIMEOUT)));
        } catch (Throwable $e) {
            $this->logger->info('No suggestion of the next message', ['run' => $run->id, 'error' => $e::class]);
            return null;
        }
        $usage = $response->usage;
        try {
            $this->calls->record(new LlmCall(
                conversationId: $run->conversationId,
                purpose: self::PURPOSE,
                model: (string) ModelRef::parse($response->model !== '' ? $response->model : $request->model),
                finishReason: $response->finishReason->value,
                errorKind: null,
                inputTokens: max(0, $usage->inputTokens),
                outputTokens: max(0, $usage->outputTokens),
                cacheReadTokens: max(0, $usage->cacheReadTokens),
                cacheWriteTokens: max(0, $usage->cacheWriteTokens),
                reasoningTokens: max(0, $usage->reasoningTokens),
                costUsd: $usage->costUsd,
                durationMs: max(0, (int) round((($this->clock)() - $started) * 1000.0)),
                runId: $run->id,
                remoteUsd: $usage->remoteUsd,
            ));
        } catch (Throwable $e) {
            $this->logger->error('Could not record model usage', ['error' => $e::class]);
        }
        return $response->toolCalls === [] ? self::clean($response->text) : null;
    }

    /** One line a person can read whole before taking it; null — nothing to suggest. */
    public static function clean(string $text): ?string {
        $text = trim(preg_replace('/\p{C}+/u', '', preg_replace('/\s+/u', ' ', $text) ?? '') ?? '');
        $text = trim($text, " \"'«»“”`");
        if ($text === '' || mb_strlen($text) > self::LENGTH || preg_match('/^none[.!]?$/i', $text) === 1) {
            return null;
        }
        $masked = SecretMasker::mask($text);
        return $masked === $text ? $text : null;
    }
}
