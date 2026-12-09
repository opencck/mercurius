<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer\Models;

use Closure;
use InvalidArgumentException;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\Effort;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\MediaPart;
use Mercurius\Llm\Message;
use Mercurius\Llm\ReasoningDelta;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\StreamEvent;
use Mercurius\Llm\TextDelta;
use Mercurius\Llm\ToolCall;
use Mercurius\Llm\ToolCallDelta;
use Mercurius\Llm\ToolDefinition;
use Mercurius\Llm\Usage;
use Mercurius\Peer\Models\ModelCallError;

use function Mercurius\I18n\t;

/**
 * A request to a text model and its answer on the wire between agents. What goes: the messages (with the calls of
 * tools, their signatures and the reasoning of a turn — opaque strings that pass the whole chain unchanged), the
 * tools, the ceiling of the answer, the temperature, the effort and a label of the conversation for the cache of the
 * prompt. What does not: the fields of a provider and the marks of the cache — the giving side sets them by its own
 * provider. Files go apart from the request, as references.
 *
 * Both sides read what the other wrote as untrusted data: the giving side checks the size and the shape of the
 * request, the receiving side keeps only the calls of the tools it offered and cleans the text.
 *
 * spec: brief/network.md#запрос-к-текстовой-модели
 */
final class ChatWire {
    public const MESSAGES_MAX = 2000;
    public const TOOLS_MAX = 256;
    public const TOOL_CALLS_MAX = 16;
    /** a label of the conversation, at most */
    public const SESSION_MAX = 200;
    /** tokens and dollars of one call past reason: such a count is not read */
    private const TOKENS_SANE = 100_000_000;
    private const USD_SANE = 10_000.0;
    private const ROLES = ['system' => MessageRole::System, 'user' => MessageRole::User, 'assistant' => MessageRole::Assistant, 'tool' => MessageRole::Tool];
    private const TEXT_MAX = 28_000_000;
    /** a rough token, where nobody counted: the same at the giver and at the receiver */
    public const CHARS_PER_TOKEN = 4;

    /**
     * The request the receiver sent, for the model here.
     *
     * @param array<array-key, mixed> $request
     * @param (Closure(string, string, string): ?MediaPart)|null $media a file the receiver gave before the call, by its
     *        reference, kind and type; null — no file is taken
     * @throws ModelCallError kind bad_request
     */
    public static function request(array $request, string $model, ?Closure $media = null): ChatRequest {
        $messages = self::listOf($request['messages'] ?? null);
        if ($messages === [] || count($messages) > self::MESSAGES_MAX) {
            throw self::bad('messages');
        }
        $tools = self::listOf($request['tools'] ?? []);
        if (count($tools) > self::TOOLS_MAX) {
            throw self::bad('tools');
        }
        /** @var mixed $maxTokens */
        $maxTokens = $request['maxTokens'] ?? null;
        /** @var mixed $temperature */
        $temperature = $request['temperature'] ?? null;
        $effort = $request['effort'] ?? null;
        if (($maxTokens !== null && (!is_int($maxTokens) || $maxTokens < 1))
            || ($temperature !== null && (!is_int($temperature) && !is_float($temperature) || $temperature < 0 || $temperature > 2))
            || ($effort !== null && (!is_string($effort) || !in_array($effort, Effort::LADDER, true)))) {
            throw self::bad('parameters');
        }
        try {
            return new ChatRequest(
                $model,
                array_map(static fn(mixed $m): Message => self::message($m, $media), $messages),
                array_map(self::tool(...), $tools),
                is_int($maxTokens) ? $maxTokens : null,
                $temperature === null ? null : (float) $temperature,
                $effort,
            );
        } catch (InvalidArgumentException) {
            throw self::bad('shape');
        }
    }

    /**
     * The request of this agent for the model of a peer.
     *
     * @param Closure(MediaPart): array{kind: string, mime: string, file: string} $media gives a file to the peer
     *        before the call and names it
     * @return array<string, mixed>
     */
    public static function fromRequest(ChatRequest $request, string $session, Closure $media): array {
        $messages = [];
        foreach ($request->messages as $message) {
            $wire = ['role' => $message->role->value, 'content' => $message->content];
            if ($message->toolCalls !== []) {
                $wire['toolCalls'] = array_map(self::callOut(...), $message->toolCalls);
            }
            if ($message->toolCallId !== null) {
                $wire['toolCallId'] = $message->toolCallId;
            }
            if ($message->reasoning !== '') {
                $wire['reasoning'] = $message->reasoning;
            }
            if ($message->media !== []) {
                $wire['media'] = array_map($media, $message->media);
            }
            $messages[] = $wire;
        }
        return array_filter([
            'messages' => $messages,
            'tools' => array_map(static fn(ToolDefinition $t): array => ['name' => $t->name, 'description' => $t->description, 'parameters' => (object) $t->parameters], $request->tools),
            'maxTokens' => $request->maxTokens,
            'temperature' => $request->temperature,
            'effort' => $request->reasoningEffort,
            'session' => mb_substr($session, 0, self::SESSION_MAX),
        ], static fn(mixed $v): bool => $v !== null && $v !== '' && $v !== []);
    }

    /**
     * The answer the giving side sends: the name of the model is the one the receiver called it by.
     *
     * @return array<string, mixed>
     */
    public static function response(ChatResponse $response, string $servedAs, float $usd, string $paid): array {
        $usage = $response->usage;
        return [
            'text' => $response->text,
            'toolCalls' => array_map(self::callOut(...), $response->toolCalls),
            'finish' => $response->finishReason->value,
            'reasoning' => $response->reasoning,
            'usage' => ['input' => $usage->inputTokens, 'output' => $usage->outputTokens, 'cacheRead' => $usage->cacheReadTokens, 'cacheWrite' => $usage->cacheWriteTokens, 'reasoning' => $usage->reasoningTokens],
            'usd' => $usd,
            'paid' => $paid,
            'model' => $servedAs,
        ];
    }

    /**
     * The answer of a peer, read as untrusted: calls only of the tools offered, with an object of arguments, at
     * most 16; the text without invisible characters; a count of spend that is negative or past reason is not read
     * and the call says so.
     *
     * @param array<array-key, mixed> $result
     * @param list<string> $offered the names of the tools of the request
     * @return array{response: ChatResponse, usd: ?float, paid: string, usageUnreadable: bool}
     */
    public static function toResponse(array $result, array $offered): array {
        $calls = [];
        /** @var mixed $call */
        foreach (self::listOf($result['toolCalls'] ?? []) as $call) {
            if (count($calls) >= self::TOOL_CALLS_MAX) {
                break;
            }
            $call = is_array($call) ? $call : [];
            $name = self::string($call, 'name');
            $arguments = self::string($call, 'arguments');
            /** @var mixed $decoded */
            $decoded = json_decode($arguments, false);
            if (!in_array($name, $offered, true) || !$decoded instanceof \stdClass) {
                continue;
            }
            $id = self::string($call, 'id');
            /** @var mixed $signature */
            $signature = $call['signature'] ?? null;
            $calls[] = new ToolCall($id === '' ? 'call-' . count($calls) : mb_substr($id, 0, 200), $name, $arguments, is_string($signature) && $signature !== '' ? $signature : null);
        }
        $unreadable = false;
        $usage = isset($result['usage']) && is_array($result['usage']) ? $result['usage'] : [];
        $counts = [];
        foreach (['input', 'output', 'cacheRead', 'cacheWrite', 'reasoning'] as $field) {
            /** @var mixed $value */
            $value = $usage[$field] ?? 0;
            if (!is_int($value) || $value < 0 || $value > self::TOKENS_SANE) {
                $unreadable = true;
                $value = 0;
            }
            $counts[$field] = $value;
        }
        /** @var mixed $usd */
        $usd = $result['usd'] ?? null;
        if ($usd !== null && (!is_int($usd) && !is_float($usd) || $usd < 0 || $usd > self::USD_SANE)) {
            $unreadable = true;
            $usd = null;
        }
        if ($unreadable) {
            $counts = array_fill_keys(array_keys($counts), 0);
        }
        $paid = ($result['paid'] ?? null) === 'none' ? 'none' : 'key';
        $finish = FinishReason::tryFrom(self::string($result, 'finish')) ?? ($calls === [] ? FinishReason::Stop : FinishReason::ToolCalls);
        $response = new ChatResponse(
            self::clean(self::string($result, 'text')),
            $calls,
            $finish,
            // the receiver does not pay: the cost of the peer is told apart
            new Usage($counts['input'], $counts['output'], $counts['cacheRead'], $counts['cacheWrite'], $counts['reasoning'], 0.0, $usd === null ? null : (float) $usd),
            mb_substr(self::clean(self::string($result, 'model')), 0, 200),
            '',
            self::clean(self::string($result, 'reasoning')),
        );
        return ['response' => $response, 'usd' => $usd === null ? null : (float) $usd, 'paid' => $paid, 'usageUnreadable' => $unreadable];
    }

    /**
     * A piece of a stream as a ModelDelta carries it; the end is the answer itself.
     *
     * @return array<string, mixed>|null
     */
    public static function delta(StreamEvent $event): ?array {
        return match (true) {
            $event instanceof TextDelta => ['text' => $event->text],
            $event instanceof ReasoningDelta => ['reasoning' => $event->text],
            $event instanceof ToolCallDelta => ['tool' => ['index' => $event->index, 'id' => $event->id, 'name' => $event->name, 'args' => $event->argumentsFragment]],
            default => null,
        };
    }

    /**
     * Tokens of a text or of a request on the wire by its size, where no provider counted them: both sides of a call
     * count the same way.
     *
     * @param string|array<array-key, mixed> $wire
     */
    public static function tokensOf(string|array $wire): int {
        if (is_array($wire)) {
            $json = json_encode($wire, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $wire = $json === false ? '' : $json;
        }
        return (int) ceil(strlen($wire) / self::CHARS_PER_TOKEN);
    }

    /** Text from another agent without invisible format characters and controls other than the line breaks. */
    public static function clean(string $text): string {
        $text = mb_substr($text, 0, self::TEXT_MAX);
        return preg_replace('~[\p{Cf}\x{2028}\x{2029}]|[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]~u', '', $text) ?? '';
    }

    /** @param (Closure(string, string, string): ?MediaPart)|null $media */
    private static function message(mixed $wire, ?Closure $media): Message {
        $wire = is_array($wire) ? $wire : [];
        $role = self::ROLES[self::string($wire, 'role')] ?? throw self::bad('role');
        $content = self::string($wire, 'content');
        $calls = array_map(self::callIn(...), self::listOf($wire['toolCalls'] ?? []));
        $toolCallId = $role === MessageRole::Tool ? self::string($wire, 'toolCallId') : null;
        if ($toolCallId === '') {
            throw self::bad('toolCallId');
        }
        $parts = [];
        /** @var mixed $part */
        foreach (self::listOf($wire['media'] ?? []) as $part) {
            $part = is_array($part) ? $part : [];
            $found = $media === null ? null : $media(self::string($part, 'file'), self::string($part, 'kind'), self::string($part, 'mime'));
            $parts[] = $found ?? throw new ModelCallError('bad_request', 'gone', null, null, t('peer.models.file_not_given'));
        }
        return new Message($role, $content, $calls, $toolCallId, false, $parts, $role === MessageRole::Assistant ? self::string($wire, 'reasoning') : '');
    }

    private static function callIn(mixed $wire): ToolCall {
        $wire = is_array($wire) ? $wire : [];
        /** @var mixed $arguments */
        $arguments = $wire['arguments'] ?? '{}';
        $arguments = is_string($arguments) ? $arguments : json_encode($arguments, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        /** @var mixed $signature */
        $signature = $wire['signature'] ?? null;
        $id = self::string($wire, 'id');
        $name = self::string($wire, 'name');
        if ($id === '' || $name === '') {
            throw self::bad('toolCalls');
        }
        return new ToolCall($id, $name, $arguments, is_string($signature) && $signature !== '' ? $signature : null);
    }

    /** @return array{id: string, name: string, arguments: string, signature?: string} */
    private static function callOut(ToolCall $call): array {
        return ['id' => $call->id, 'name' => $call->name, 'arguments' => $call->argumentsJson] + ($call->signature === null ? [] : ['signature' => $call->signature]);
    }

    private static function tool(mixed $wire): ToolDefinition {
        $wire = is_array($wire) ? $wire : [];
        $name = self::string($wire, 'name');
        $parameters = $wire['parameters'] ?? [];
        if ($name === '' || !is_array($parameters)) {
            throw self::bad('tools');
        }
        /** @var array<string, mixed> $parameters */
        return new ToolDefinition($name, self::string($wire, 'description'), $parameters);
    }

    /** @return list<mixed> */
    private static function listOf(mixed $value): array {
        return is_array($value) && array_is_list($value) ? $value : [];
    }

    /** @param array<array-key, mixed> $from */
    private static function string(array $from, string $key): string {
        /** @var mixed $value */
        $value = $from[$key] ?? '';
        return is_string($value) ? $value : '';
    }

    private static function bad(string $what): ModelCallError {
        return new ModelCallError('bad_request', null, null, null, sprintf(t('peer.models.bad_request'), $what));
    }
}
