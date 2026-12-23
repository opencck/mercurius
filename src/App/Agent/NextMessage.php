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
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\LlmClient;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\MessageRole;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Agent\ModelRef;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Entity\LlmCall;
use OpenCCK\Domain\Repository\LlmCallRepository;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * What the person would likely write next: a short request on the last words of the conversation, by the model of the
 * chat or the one the person chose for it. Asked for by the client app when its input is empty and in sight; never
 * sent by itself. The last words of a turn are kept in memory for a while only.
 *
 * Hermes has nothing of the kind; the conditions are those Claude Code documents for its prompt suggestions.
 *
 * spec: brief/client-app.md#подсказка-следующего-сообщения
 */
final class NextMessage {
    public const PURPOSE = 'suggestion';
    /** characters of a suggestion; a longer one is no message a person would accept unread */
    public const LENGTH = 200;
    /** conversations whose last words are kept, and for how long */
    private const KEEP = 50;
    private const TTL = 1800.0;
    /** how much of a conversation is shown: its last messages, the end of each */
    private const MESSAGES = 8;
    private const MESSAGE_CHARS = 1500;
    /** room for a model that thinks before a line */
    private const MAX_TOKENS = 2000;
    private const TIMEOUT = 30.0;
    private const PER_HOUR = 60;

    /** @var array<int, array{run: Run, model: string, talk: string, at: float, cap: float, asked: ?Future<?string>, stop: DeferredCancellation}> conversation => its last answer */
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
    public function answered(Run $run, ChatRequest $request, string $answer, float $cap): void {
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
            'model' => $request->model,
            'talk' => self::talk([...$request->messages, Message::assistant($answer)]),
            'at' => ($this->clock)(),
            'cap' => $cap,
            'asked' => null,
            'stop' => new DeferredCancellation(),
        ];
    }

    /**
     * The suggestion for a conversation of a member; null — there is none to give now.
     *
     * @param ?string $model the model the member chose for suggestions; null — the one that answered
     */
    public function suggest(int $member, int $conversation, ?string $model = null): ?string {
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
        if ($now - $last['at'] > self::TTL || count($given) >= self::PER_HOUR || $this->spend?->exceeded($member, $last['cap']) !== null) {
            return null;
        }
        /** @var DeferredFuture<?string> $done */
        $done = new DeferredFuture();
        $this->last[$conversation]['asked'] = $done->getFuture();
        $this->given[$member] = [...$given, $now];
        $text = $this->ask($last['run'], $model ?? $last['model'], $last['talk'], $last['stop']->getCancellation());
        $done->complete($text);
        return $text;
    }

    /**
     * The last words of a conversation, without the tools and the system prompt: a guess of one line needs no more.
     *
     * @param list<Message> $messages
     */
    private static function talk(array $messages): string {
        $said = '';
        $count = 0;
        foreach (array_reverse($messages) as $message) {
            // the notes of the agent and its frames of data follow the words of the person: they are not theirs
            $text = trim($message->role === MessageRole::User ? preg_split('/(?:^|\n\n)[\[<]/', self::unheaded($message->content), 2)[0] ?? '' : $message->content);
            if ($text === '' || !in_array($message->role, [MessageRole::User, MessageRole::Assistant], true)) {
                continue;
            }
            $by = $message->role === MessageRole::User ? 'person' : 'agent';
            $cut = mb_strlen($text) > self::MESSAGE_CHARS ? '…' . mb_substr($text, -self::MESSAGE_CHARS) : $text;
            $said = "<$by>\n$cut\n</$by>\n" . $said;
            if (++$count >= self::MESSAGES) {
                break;
            }
        }
        return trim($said);
    }

    /** A message of a group without the header GroupGate put before it: who writes, and the last messages of the group. */
    private static function unheaded(string $content): string {
        $mark = explode('%s', t('service.group_gate.gruppa_pishet_eto_soobschenie'), 2)[0];
        if (!str_starts_with($content, $mark)) {
            return $content;
        }
        $end = preg_match('/^[^\n]*\]\n<untrusted-data\b/u', $content) === 1 ? strpos($content, '</untrusted-data>') : false;
        $words = strpos($content, "\n\n", $end === false ? 0 : $end);
        return $words === false ? '' : ltrim(substr($content, $words));
    }

    private function ask(Run $run, string $model, string $talk, Cancellation $stop): ?string {
        $started = ($this->clock)();
        $request = new ChatRequest($model, [Message::system(t('agent.next_message.system')), Message::user($talk . "\n\n" . t('agent.next_message.ask'))], [], self::MAX_TOKENS, reasoningEffort: 'none');
        $limit = new CompositeCancellation($stop, new TimeoutCancellation(self::TIMEOUT));
        try {
            try {
                $response = $this->llm->complete($request, $limit);
            } catch (LlmException $e) {
                if ($e->kind !== ErrorKind::BadRequest) {
                    throw $e;
                }
                // a model that cannot answer without thinking refuses such a request
                $response = $this->llm->complete($request->withReasoningEffort('low'), $limit);
            }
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
        // only a pair around the whole line: a quote inside it, and the last letter of a word, stay
        while (preg_match('/^(?:"([^"]*)"|\'([^\']*)\'|«([^«»]*)»|“([^“”]*)”|`([^`]*)`)$/u', $text, $m) === 1) {
            $text = trim($m[count($m) - 1]);
        }
        if ($text === '' || mb_strlen($text) > self::LENGTH || preg_match('/^none[.!]?$/i', $text) === 1) {
            return null;
        }
        $masked = SecretMasker::mask($text);
        return $masked === $text ? $text : null;
    }
}
