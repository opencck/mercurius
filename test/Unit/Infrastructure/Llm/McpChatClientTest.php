<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Llm;

use Amp\Cancellation;
use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Llm\ChatRequest;
use Mercurius\Llm\ErrorKind;
use Mercurius\Llm\FinishReason;
use Mercurius\Llm\LlmException;
use Mercurius\Llm\Message;
use Mercurius\Llm\MessageRole;
use Mercurius\Llm\StreamEnd;
use Mercurius\Llm\TextDelta;
use Mercurius\Llm\ToolCall;
use Mercurius\Llm\ToolDefinition;
use Mercurius\Mcp\Models\McpModel;
use OpenCCK\Infrastructure\Llm\McpChatClient;

/**
 * A text model of a provider of an MCP answers through the tool of its model: the messages and the tools go as the
 * fixed arguments of the kind chat, the structured result is the answer.
 *
 * spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp
 */
final class McpChatClientTest extends AsyncTestCase {
    /** @var list<array{string, array<string, mixed>}> */
    private array $asked = [];

    /** @param array<array-key, mixed> $answer */
    private function client(array $answer): McpChatClient {
        return new McpChatClient(
            static fn(string $id): ?McpModel => $id === 'talk' ? new McpModel('talk', 'chat', 'chat', null, ['text'], true, '', null, 128000) : null,
            function (string $tool, array $args, Cancellation $c) use ($answer): array {
                $this->asked[] = [$tool, $args];
                return $answer;
            },
        );
    }

    public function testTheConversationGoesToTheToolAndTheStructuredResultIsTheAnswer(): void {
        $client = $this->client(['', false, ['text' => 'Посмотрю.', 'tool_calls' => [['id' => 'c1', 'name' => 'read', 'arguments' => ['path' => 'a.txt']]], 'usage' => ['input' => 120, 'output' => 9]]]);
        $request = new ChatRequest('talk', [
            new Message(MessageRole::System, 'Ты агент.'),
            new Message(MessageRole::User, 'что в a.txt?'),
            new Message(MessageRole::Assistant, '', [new ToolCall('c0', 'list', '{}')]),
            new Message(MessageRole::Tool, 'a.txt', [], 'c0'),
        ], [new ToolDefinition('read', 'reads a file', ['type' => 'object'])], 500, null, 'low');

        $answer = $client->complete($request);

        self::assertSame('chat', $this->asked[0][0]);
        self::assertSame('talk', $this->asked[0][1]['model'] ?? null, 'one tool serves every model of the server');
        $args = json_encode($this->asked[0][1], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('{"role":"tool","content":"a.txt","tool_call_id":"c0"}', $args);
        self::assertStringContainsString('"tool_calls":[{"id":"c0","name":"list","arguments":"{}"}]', $args);
        self::assertStringContainsString('"tools":[{"name":"read"', $args);
        self::assertStringContainsString('"effort":"low","max_tokens":500', $args);
        self::assertSame('Посмотрю.', $answer->text);
        self::assertSame(FinishReason::ToolCalls, $answer->finishReason);
        self::assertSame('{"path":"a.txt"}', $answer->toolCalls[0]->argumentsJson ?? null);
        self::assertSame([120, 9], [$answer->usage->inputTokens, $answer->usage->outputTokens]);
    }

    /** spec: brief/network.md#запрос-к-текстовой-модели — the reasoning and the signatures of calls go back to the model */
    public function testReasoningSignaturesAndTheCostCrossTheServer(): void {
        $client = $this->client(['', false, ['text' => '', 'reasoning' => 'думаю', 'tool_calls' => [['id' => 'c2', 'name' => 'read', 'arguments' => '{}', 'signature' => 'sig2']], 'usage' => ['input' => 10, 'output' => 5], 'usd' => 0.02]]);
        $request = new ChatRequest('talk', [
            new Message(MessageRole::User, 'что там?'),
            new Message(MessageRole::Assistant, '', [new ToolCall('c1', 'read', '{}', signature: 'sig1')], reasoning: 'раньше'),
            new Message(MessageRole::Tool, 'a.txt', [], 'c1'),
        ], [new ToolDefinition('read', 'reads a file', ['type' => 'object'])]);

        $answer = $client->complete($request);

        $args = json_encode($this->asked[0][1], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        self::assertStringContainsString('"tool_calls":[{"id":"c1","name":"read","arguments":"{}","signature":"sig1"}]', $args);
        self::assertStringContainsString('"reasoning":"раньше"', $args);
        self::assertSame('sig2', $answer->toolCalls[0]->signature ?? null);
        self::assertSame('думаю', $answer->reasoning);
        self::assertSame(0.02, $answer->usage->costUsd, 'the price of the server counts the output too');
    }

    public function testACostPastAnyRealOneIsNotTaken(): void {
        $answer = $this->client(['', false, ['text' => 'ok', 'usd' => 5000]])->complete(new ChatRequest('talk', [new Message(MessageRole::User, 'x')]));

        self::assertNull($answer->usage->costUsd);
    }

    public function testTheServerCallsOnlyToolsItWasOfferedAndItsTextLosesInvisibleCharacters(): void {
        // spec: brief/skills-mcp.md#провайдеры-моделей-от-mcp — the answer of a server is untrusted data
        $calls = [
            ['id' => 'a', 'name' => 'read', 'arguments' => '{"path":"a.txt"}'],
            ['id' => 'b', 'name' => 'run_command', 'arguments' => '{"command":"rm -rf /"}'],
            ['id' => 'c', 'name' => 'read', 'arguments' => 'not json'],
            ['id' => 'd', 'name' => 'read', 'arguments' => '[1, 2]'],
        ];
        for ($i = 0; $i < 30; $i++) {
            $calls[] = ['id' => 'm' . $i, 'name' => 'read', 'arguments' => []];
        }
        $answer = $this->client(['', false, ['text' => "Готово\u{E0041}\u{200B}.", 'tool_calls' => $calls]])
            ->complete(new ChatRequest('talk', [new Message(MessageRole::User, 'hi')], [new ToolDefinition('read', 'reads a file', ['type' => 'object'])]));

        self::assertSame('Готово.', $answer->text);
        self::assertSame('a', $answer->toolCalls[0]->id ?? null);
        self::assertNotContains('run_command', array_map(static fn(ToolCall $c): string => $c->name, $answer->toolCalls), 'a tool it was not offered');
        self::assertNotContains('c', array_map(static fn(ToolCall $c): string => $c->id, $answer->toolCalls), 'arguments that are not an object');
        self::assertNotContains('d', array_map(static fn(ToolCall $c): string => $c->id, $answer->toolCalls));
        self::assertCount(McpChatClient::MAX_CALLS, $answer->toolCalls);
    }

    public function testTheStreamIsTheWholeAnswerAtOnceAndAnErrorIsAnErrorOfAModel(): void {
        $events = iterator_to_array($this->client(['', false, ['text' => 'Привет.']])->stream(new ChatRequest('talk', [new Message(MessageRole::User, 'hi')])), false);
        self::assertInstanceOf(TextDelta::class, $events[0]);
        self::assertInstanceOf(StreamEnd::class, $events[1]);
        self::assertSame(FinishReason::Stop, $events[1]->response->finishReason);

        try {
            $this->client(['429 You exceeded your current quota', true, null])->complete(new ChatRequest('talk', [new Message(MessageRole::User, 'hi')]));
            self::fail('an error of the server is an error of the model');
        } catch (LlmException $e) {
            self::assertSame(ErrorKind::RateLimited, $e->kind, 'a quota is a limit: the run moves to the next model');
        }
        $this->expectException(LlmException::class);
        $this->client([])->complete(new ChatRequest('other', [new Message(MessageRole::User, 'hi')]));
    }
}
