<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use Amp\TimeoutCancellation;
use Closure;
use InvalidArgumentException;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\Message;
use Mercurius\Llm\MessageRole;
use OpenCCK\App\Agent\Model\RecordedLlm;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\Memory\MemoryProposeTool;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Repository\ConversationRepository;
use OpenCCK\Domain\Repository\TranscriptRepository;
use OpenCCK\Domain\Repository\ForgetMarkRepository;
use Mercurius\Memory\App\MemoryProposals;
use Mercurius\Memory\Domain\Gate;
use Mercurius\Memory\Domain\Origin;
use Psr\Log\LoggerInterface;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Every N turns of a person a cheap model reads the last turns and proposes facts worth keeping; each goes to the
 * point every text passes on its way to memory, and is written with a word about it in the person's private chat. A turn
 * where the agent proposed a fact itself starts the count again.
 *
 * spec: brief/memory.md#факты — the background proposal of facts
 * ref: references/hermes-agent/agent/turn_context.py@e96221fa:L820-L829 (_tick_memory_nudge) — every
 *      memory.nudge_interval (10) user turns, reset when the model used the memory tool itself
 * ref: references/hermes-agent/agent/background_review.py@e96221fa:L446-L472 (_MEMORY_ROUTING_BLOCK,
 *      _MEMORY_REVIEW_PROMPT) — only facts grounded in the conversation, no guessed traits, a one-off request is not a
 *      standing preference. Hermes forks the agent on the main model with tools and writes at once; here one call of
 *      the cheap model without tools, and the owner decides
 */
final class FactNudge {
    public const EVERY = 10;
    public const MAX_FACTS = 3;
    public const MAX_RULES = 2;
    private const TURNS_TEXT = 12_000;
    /** models asked at most when an answer is not usable: the review costs two calls and no more */
    private const MODELS = 2;
    private const SKIPPED_MESSENGERS = ['a2a', 'eval'];

    /** @var array<int, int> turns since the last review, by conversation */
    private array $turns = [];

    /**
     * @param Closure(): list<string> $models the cheap models in the order to ask them
     * @param int $every turns between reviews; 0 — off
     */
    public function __construct(
        private readonly RecordedLlm $llm,
        private readonly Closure $models,
        private readonly TranscriptRepository $transcript,
        private readonly ConversationRepository $conversations,
        private readonly MemoryProposals $memoryProposals,
        private readonly MemoryCards $cards,
        private readonly ConversationAudience $audience,
        private readonly LoggerInterface $logger,
        private readonly int $every = self::EVERY,
        private readonly float $timeout = 60.0,
    ) {}

    private ?ContextMemory $files = null;

    /**
     * Where a standing instruction about how to work goes: the «Правила» section of the MEMORY.md of the place it was
     * said in (the project's or the group's), or of the person's own file in their private chat — not a fact.
     *
     * spec: brief/memory.md#одно-знание--в-одно-место
     */
    public function useMemoryFiles(ContextMemory $files): void {
        $this->files = $files;
    }

    private ?ForgetMarkRepository $marks = null;

    /** spec: brief/memory.md#забывание — what was said before a forgetting is not read for facts again */
    public function useForgetMarks(ForgetMarkRepository $marks): void {
        $this->marks = $marks;
    }

    public function afterRun(Run $run, Member $member): void {
        if ($this->every <= 0 || $run->stopReason !== StopReason::Answered || $member->type === MemberType::Agent) {
            return;
        }
        $meta = $this->conversations->meta($run->conversationId);
        if ($meta === null || in_array($meta->messenger, self::SKIPPED_MESSENGERS, true)) {
            return;
        }
        foreach ($this->transcript->runMessages($run->id) as $message) {
            foreach ($message->toolCalls as $call) {
                if ($call->name === MemoryProposeTool::NAME) {
                    unset($this->turns[$run->conversationId]);
                    return;
                }
            }
        }
        $this->turns[$run->conversationId] = ($this->turns[$run->conversationId] ?? 0) + 1;
        if ($this->turns[$run->conversationId] < $this->every) {
            return;
        }
        unset($this->turns[$run->conversationId]);
        try {
            $this->review($run, $member);
        } catch (Throwable $e) {
            $this->logger->warning('Background fact review failed', ['run' => $run->id, 'error' => $e::class]);
        }
    }

    private function review(Run $run, Member $member): void {
        $scopes = $this->audience->scopes($member, $run->conversationId);
        if ($scopes === []) {
            return;
        }
        $lines = [];
        foreach ($this->transcript->historyEntries($run->conversationId, $run->id + 1, max(2, $this->every * 2), $this->marks?->last($scopes) ?? 0) as $entry) {
            $message = $entry->message;
            $said = $message->role === MessageRole::User ? self::said($message->content) : trim($message->content);
            if (($message->role === MessageRole::User || $message->role === MessageRole::Assistant) && $said !== '') {
                $lines[] = t($message->role === MessageRole::User ? 'agent.fact_nudge.person' : 'agent.fact_nudge.agent') . ': ' . $said;
            }
        }
        $text = SecretMasker::mask(mb_substr(implode("\n\n", $lines), -self::TURNS_TEXT));
        if ($text === '') {
            return;
        }
        // spec: brief/operations.md#расход-что-знает-агент — the run is over: the call is in the spend, not in its budget
        $response = $this->answer($run, $text);
        if ($response === null) {
            return;
        }
        $sent = 0;
        $this->writeRules($run, $member, self::rules($response->text));
        foreach (self::facts($response->text) as $fact) {
            try {
                $memoryProposal = $this->memoryProposals->propose('add', null, $fact['text'], t('agent.fact_nudge.reason') . $fact['reason'], $scopes, $member->id, $run->id, sensitive: $fact['sensitive'], origin: Origin::Collector);
            } catch (InvalidArgumentException $e) {
                $this->logger->info('Background fact not proposed', ['run' => $run->id, 'why' => $e->getMessage()]);
                continue;
            }
            $this->cards->show($memoryProposal);
            $sent++;
        }
        $this->logger->info('Background fact review', ['run' => $run->id, 'proposed' => $sent, 'finish' => $response->finishReason->value]);
    }

    /**
     * The first usable answer of two models at most; null — neither gave one. A cut or broken answer read as «no facts»,
     * and the turns it was asked about were never looked at again.
     *
     * ref: references/hermes-agent/agent/auxiliary_client.py@e96221fa:L7676-L7737 — the models of a task in order; the
     *      main model outside the owner's list is not taken, nor is the reasoning in place of an answer
     */
    private function answer(Run $run, string $text): ?ChatResponse {
        $tried = [];
        foreach (array_slice(($this->models)(), 0, self::MODELS) as $model) {
            $response = $this->llm->of($run->conversationId, $run->id)->complete(new ChatRequest(
                $model,
                [Message::system(t('agent.fact_nudge.prompt')), Message::user($text)],
                [],
                800,
            ), new TimeoutCancellation($this->timeout));
            if (self::usable($response->text, $response->finishReason)) {
                return $response;
            }
            $tried[] = $model . ': ' . $response->finishReason->value;
        }
        $this->logger->notice('Background fact review: no usable answer', ['run' => $run->id, 'tried' => $tried]);
        return null;
    }

    /** Whether an answer is whole and is the JSON asked; «no facts» is an answer. */
    public static function usable(string $answer, FinishReason $finish): bool {
        if ($finish === FinishReason::Length || preg_match('~\{.*\}~s', $answer, $m) !== 1) {
            return false;
        }
        /** @var mixed $data */
        $data = json_decode($m[0], true, 8);
        return is_array($data) && (is_array($data['facts'] ?? null) || is_array($data['rules'] ?? null));
    }

    /**
     * What a message of the person says without what the application added to it: a fact given back is not said again —
     * the collector would write it a second time in other words — and the plan of the agent is no fact about a person.
     *
     * spec: brief/memory.md#факты — the collector takes what was said in the conversation
     */
    public static function said(string $content): string {
        return MemberWords::inContext($content);
    }

    /** @param list<string> $rules */
    private function writeRules(Run $run, Member $member, array $rules): void {
        if ($rules === [] || $this->files === null) {
            return;
        }
        $meta = $this->conversations->meta($run->conversationId);
        if ($meta === null) {
            return;
        }
        $private = $this->audience->isPrivate($run->conversationId);
        $place = $this->files->shared($member, $meta->messenger, $meta->chatId, $meta->threadId, $private) ?? ($private ? $this->files->personal($member) : null);
        if ($place === null) {
            return;
        }
        $file = MemoryFile::parse($this->files->read($place));
        $added = 0;
        $held = 0;
        foreach ($rules as $rule) {
            $gate = $this->memoryProposals->gate($rule, Origin::Rule, false);
            $held += $gate->outcome === Gate::WRITE ? 0 : 1;
            $next = $gate->outcome === Gate::WRITE && SecretMasker::mask($rule) === $rule ? $file->withRule($rule) : null;
            if ($next !== null) {
                $file = $next;
                $added++;
            }
        }
        if ($held > 0) {
            $this->logger->info('Rules held back from MEMORY.md', ['run' => $run->id, 'rules' => $held]);
        }
        if ($added === 0) {
            return;
        }
        try {
            $this->files->write($place, $file->text(), new TimeoutCancellation(10));
            $this->logger->info('Rules written to MEMORY.md', ['run' => $run->id, 'rules' => $added, 'kind' => $place->kind]);
        } catch (Throwable $e) {
            $this->logger->warning('Rules were not written to MEMORY.md', ['run' => $run->id, 'error' => $e::class]);
        }
    }

    /** @return list<string> at most MAX_RULES standing instructions about how to work; nothing when the answer is not the JSON asked */
    public static function rules(string $answer): array {
        if (preg_match('~\{.*\}~s', trim($answer), $m) !== 1) {
            return [];
        }
        try {
            /** @var mixed $data */
            $data = json_decode($m[0], true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        /** @var array<array-key, mixed> $list */
        $list = is_array($data) && isset($data['rules']) && is_array($data['rules']) ? $data['rules'] : [];
        $rules = [];
        /** @var mixed $item */
        foreach ($list as $item) {
            if (is_string($item) && trim($item) !== '' && mb_strlen($item) <= 300) {
                $rules[] = trim($item);
            }
            if (count($rules) >= self::MAX_RULES) {
                break;
            }
        }
        return $rules;
    }

    /** @return list<array{text: string, reason: string, sensitive: ?bool}> at most MAX_FACTS; nothing when the answer is not the JSON asked */
    public static function facts(string $answer): array {
        $answer = trim($answer);
        if (preg_match('~\{.*\}~s', $answer, $m) !== 1) {
            return [];
        }
        try {
            /** @var mixed $data */
            $data = json_decode($m[0], true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        /** @var array<array-key, mixed> $list */
        $list = is_array($data) && isset($data['facts']) && is_array($data['facts']) ? $data['facts'] : [];
        $facts = [];
        /** @var mixed $item */
        foreach ($list as $item) {
            if (is_array($item) && isset($item['text']) && is_string($item['text']) && trim($item['text']) !== '') {
                $reason = isset($item['reason']) && is_string($item['reason']) ? trim($item['reason']) : '';
                $facts[] = ['text' => trim($item['text']), 'reason' => mb_substr($reason, 0, 300), 'sensitive' => isset($item['sensitive']) && is_bool($item['sensitive']) ? $item['sensitive'] : null];
            }
            if (count($facts) >= self::MAX_FACTS) {
                break;
            }
        }
        return $facts;
    }
}
