<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Peer\Models;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ChatResponse;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\MediaPart;
use Mercurius\Llm\Message;
use Mercurius\Llm\ReasoningDelta;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\TextDelta;
use Mercurius\Llm\ToolCall;
use Mercurius\Llm\ToolCallDelta;
use Mercurius\Llm\ToolDefinition;
use Mercurius\Llm\Usage;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\App\Peer\Models\ChatWire;

/**
 * A request to a text model and its answer on the wire between agents: what the giving side accepts, what the
 * receiving side trusts.
 *
 * spec: brief/network.md#запрос-к-текстовой-модели
 */
final class ChatWireTest extends AsyncTestCase {
    public function testRoundTripKeepsSignatureAndReasoning(): void {
        $request = new ChatRequest('peer-north:opus', [
            Message::system('be brief'),
            Message::user('look', [MediaPart::image('image/png', 'PNG-BYTES')]),
            Message::assistant('', [new ToolCall('call-1', 'search', '{"q":"x"}', 'sig-abc')], 'thought it over'),
            Message::toolResult('call-1', 'found'),
        ], [new ToolDefinition('search', 'Search', ['type' => 'object', 'properties' => ['q' => ['type' => 'string']]])], 500, 0.3, 'high');

        $files = [];
        $wire = ChatWire::fromRequest($request, 'conversation-7', static function (MediaPart $part) use (&$files): array {
            $files['a2a-file:f1'] = $part;
            return ['kind' => $part->kind, 'mime' => $part->mime, 'file' => 'a2a-file:f1'];
        });
        $json = json_decode(json_encode($wire, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($json);
        self::assertSame('conversation-7', $json['session'] ?? null);
        self::assertStringNotContainsString('PNG-BYTES', json_encode($json, JSON_THROW_ON_ERROR), 'a file goes apart from the request');

        $back = ChatWire::request($json, 'claude-opus-5', static fn(string $file, string $kind, string $mime): ?MediaPart => $files[$file] ?? null);

        self::assertSame('claude-opus-5', $back->model);
        self::assertSame([500, 0.3, 'high'], [$back->maxTokens, $back->temperature, $back->reasoningEffort]);
        self::assertSame('sig-abc', $back->messages[2]->toolCalls[0]->signature);
        self::assertSame('{"q":"x"}', $back->messages[2]->toolCalls[0]->argumentsJson);
        self::assertSame('thought it over', $back->messages[2]->reasoning);
        self::assertSame('call-1', $back->messages[3]->toolCallId);
        self::assertSame('PNG-BYTES', $back->messages[1]->media[0]->bytes);
        self::assertSame(['type' => 'object', 'properties' => ['q' => ['type' => 'string']]], $back->tools[0]->parameters);
        self::assertSame([], $back->extra);
    }

    public function testExtraAndCacheMarksAreNotAccepted(): void {
        $back = ChatWire::request([
            'messages' => [['role' => 'user', 'content' => 'hi', 'cacheMark' => true]],
            'extra' => ['provider' => ['order' => ['x']]],
            'cache_control' => ['type' => 'ephemeral'],
        ], 'opus');
        self::assertSame([], $back->extra);
        self::assertFalse($back->messages[0]->cacheMark);
    }

    public function testLimitsOfTheRequest(): void {
        $tool = ['name' => 't', 'description' => '', 'parameters' => ['type' => 'object']];
        $bad = [
            'too many messages' => ['messages' => array_fill(0, ChatWire::MESSAGES_MAX + 1, ['role' => 'user', 'content' => 'x'])],
            'too many tools' => ['messages' => [['role' => 'user', 'content' => 'x']], 'tools' => array_map(static fn(int $i): array => ['name' => 't' . $i, 'description' => '', 'parameters' => ['type' => 'object']], range(1, ChatWire::TOOLS_MAX + 1))],
            'one name twice' => ['messages' => [['role' => 'user', 'content' => 'x']], 'tools' => [$tool, $tool]],
            'no messages' => ['messages' => []],
            'a role not known' => ['messages' => [['role' => 'root', 'content' => 'x']]],
            'a tool answer without its call' => ['messages' => [['role' => 'tool', 'content' => 'x']]],
            'a bad temperature' => ['messages' => [['role' => 'user', 'content' => 'x']], 'temperature' => 9],
            'a bad effort' => ['messages' => [['role' => 'user', 'content' => 'x']], 'effort' => 'ultra'],
            'a file nobody gave' => ['messages' => [['role' => 'user', 'content' => 'x', 'media' => [['kind' => 'image', 'mime' => 'image/png', 'file' => 'a2a-file:none']]]]],
        ];
        foreach ($bad as $why => $request) {
            try {
                ChatWire::request($request, 'opus', static fn(): ?MediaPart => null);
                self::fail($why);
            } catch (ModelCallError $e) {
                self::assertSame('bad_request', $e->kind, $why);
            }
        }
    }

    public function testResponseIsUntrusted(): void {
        $calls = [['id' => 'c0', 'name' => 'unknown_tool', 'arguments' => '{}']];
        for ($i = 1; $i <= 20; $i++) {
            $calls[] = ['id' => 'c' . $i, 'name' => 'search', 'arguments' => '{"q":"' . $i . '"}'];
        }
        $calls[] = ['id' => 'cx', 'name' => 'search', 'arguments' => '[1,2]'];
        $answer = ChatWire::toResponse([
            'text' => "hello\u{200B} world\nnext",
            'toolCalls' => $calls,
            'finish' => 'tool_calls',
            'reasoning' => 'why',
            'usage' => ['input' => -5, 'output' => 7],
            'usd' => 0.25,
            'paid' => 'key',
            'model' => 'opus',
        ], ['search']);

        self::assertSame("hello world\nnext", $answer['response']->text);
        self::assertCount(ChatWire::TOOL_CALLS_MAX, $answer['response']->toolCalls);
        self::assertSame('search', $answer['response']->toolCalls[0]->name);
        self::assertSame(FinishReason::ToolCalls, $answer['response']->finishReason);
        self::assertTrue($answer['usageUnreadable']);
        self::assertSame(0, $answer['response']->usage->inputTokens);
        self::assertSame(0.0, $answer['response']->usage->costUsd, 'the receiver does not pay');
        self::assertSame(0.25, $answer['usd']);

        $clean = ChatWire::toResponse(['text' => 'ok', 'usage' => ['input' => 3, 'output' => 4, 'cacheRead' => 1], 'usd' => 0, 'paid' => 'none', 'finish' => 'stop'], []);
        self::assertFalse($clean['usageUnreadable']);
        self::assertSame([3, 4, 1], [$clean['response']->usage->inputTokens, $clean['response']->usage->outputTokens, $clean['response']->usage->cacheReadTokens]);
        self::assertSame('none', $clean['paid']);
        self::assertTrue(ChatWire::toResponse(['text' => 'x', 'usd' => 1e9], [])['usageUnreadable'], 'a cost past reason is not read');
    }

    public function testResponseAndDeltas(): void {
        $response = new ChatResponse('done', [new ToolCall('c1', 'search', '{"q":1}', 'sig')], FinishReason::ToolCalls, new Usage(10, 5, 2, 1, 3, 0.5), 'claude:claude-opus-5', 'gen', 'thinking');
        $wire = ChatWire::response($response, 'opus', 0.5, 'key');
        self::assertSame('opus', $wire['model'], 'the name the receiver called it by, not the model behind');
        self::assertSame(['input' => 10, 'output' => 5, 'cacheRead' => 2, 'cacheWrite' => 1, 'reasoning' => 3], $wire['usage']);
        self::assertSame([['id' => 'c1', 'name' => 'search', 'arguments' => '{"q":1}', 'signature' => 'sig']], $wire['toolCalls']);
        $decoded = json_decode(json_encode($wire, JSON_THROW_ON_ERROR), true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);
        $back = ChatWire::toResponse($decoded, ['search']);
        self::assertSame('sig', $back['response']->toolCalls[0]->signature);
        self::assertSame('thinking', $back['response']->reasoning);

        self::assertSame(['text' => 'a'], ChatWire::delta(new TextDelta('a')));
        self::assertSame(['reasoning' => 'b'], ChatWire::delta(new ReasoningDelta('b')));
        self::assertSame(['tool' => ['index' => 0, 'id' => 'c1', 'name' => 'search', 'args' => '{"q']], ChatWire::delta(new ToolCallDelta(0, 'c1', 'search', '{"q')));
        self::assertNull(ChatWire::delta(new StreamEnd($response)));
        self::assertSame(MessageRole::User, ChatWire::request(['messages' => [['role' => 'user', 'content' => 'x']]], 'm')->messages[0]->role);
    }
}
