<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Mcp\Http;

use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\App\Mcp\Http\LocalLink;
use OpenCCK\Test\Support\Json;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The link of the entrance /mcp: each call goes to the server of A2A of this instance, as a neighbour's would.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 */
final class LocalLinkTest extends TestCase {
    /** @var list<array<string, mixed>> */
    private array $requests = [];
    /** @var array<string, array<string, mixed>> method → the JSON-RPC answer */
    private array $answers = [];

    private function link(): LocalLink {
        return new LocalLink(
            function (array $request): array {
                $this->requests[] = $request;
                $method = Json::text($request, 'method');
                return [200, ['jsonrpc' => '2.0', 'id' => $request['id'] ?? null] + ($this->answers[$method] ?? ['result' => ['ok' => $method]])];
            },
            static fn(string $id): ?array => $id === 'f-1' ? ['name' => 'a.txt', 'mediaType' => 'text/plain', 'bytes' => 'hello'] : null,
            static fn(): array => ['name' => 'Mercurius'],
        );
    }

    public function testAMethodGoesToTheServerAndItsResultComesBack(): void {
        self::assertSame(['ok' => 'ListPlaces'], $this->link()->request('ListPlaces', []));
        self::assertSame('ListPlaces', Json::at($this->requests, 0, 'method'));
        self::assertSame('2.0', Json::at($this->requests, 0, 'jsonrpc'));
    }

    public function testARefusalIsARuntimeExceptionWithItsReason(): void {
        $this->answers['PostMessage'] = ['error' => ['code' => -32602, 'message' => 'no such place']];

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no such place');
        $this->link()->request('PostMessage', ['place' => 'x', 'text' => 'hi']);
    }

    public function testARefusalOfAModelKeepsItsKind(): void {
        $this->answers[A2a::CALL_MODEL] = ['error' => ['code' => A2a::ERR_MODEL, 'message' => 'the limit is spent', 'data' => ['kind' => 'rate_limited', 'reason' => 'limit']]];

        try {
            $this->link()->modelCall('c1', 'm', 'chat', ['messages' => []]);
            self::fail('a refusal of the model');
        } catch (ModelCallError $e) {
            self::assertSame('rate_limited', $e->kind);
            self::assertSame('limit', $e->reason);
        }
        self::assertSame(['call' => 'c1', 'model' => 'm', 'kind' => 'chat', 'request' => ['messages' => []], 'path' => [], 'stream' => false], Json::at($this->requests, 0, 'params'));
    }

    public function testAMessageIsSentAsATaskOfThisAgent(): void {
        $this->link()->send('hello', [], 'ctx-1');

        self::assertSame('SendMessage', Json::at($this->requests, 0, 'method'));
        $params = Json::at($this->requests, 0, 'params');
        self::assertIsArray($params);
        self::assertSame('ctx-1', Json::at($params, 'message', 'contextId'));
        self::assertSame('hello', Json::at($params, 'message', 'parts', 0, 'text'));
    }

    public function testAFileOfAnAnswerIsTakenFromTheServer(): void {
        self::assertSame(['name' => 'a.txt', 'bytes' => 'hello'], $this->link()->download('f-1', 'a.txt'));
        $this->expectException(RuntimeException::class);
        $this->link()->download('f-2', 'b.txt');
    }

    public function testAFileOfACallGoesInPartsAndComesBackInParts(): void {
        $bytes = str_repeat('x', A2a::FILE_PART + 10);
        $this->answers[A2a::PUT_FILE_PART] = ['result' => ['file' => 'm-1']];

        self::assertSame('m-1', $this->link()->putFile('a.png', 'image/png', $bytes));
        $parts = array_values(array_filter($this->requests, static fn(array $r): bool => ($r['method'] ?? null) === A2a::PUT_FILE_PART));
        self::assertCount(2, $parts);
        self::assertSame(['file' => null, 'n' => 0, 'last' => false], array_intersect_key(Json::list($parts, 0, 'params'), ['file' => 1, 'n' => 1, 'last' => 1]));
        self::assertSame('a.png', Json::at($parts, 0, 'params', 'name'));
        self::assertSame(['file' => 'm-1', 'n' => 1, 'last' => true], array_intersect_key(Json::list($parts, 1, 'params'), ['file' => 1, 'n' => 1, 'last' => 1]));

        $this->answers[A2a::GET_FILE_PART] = ['result' => ['raw' => base64_encode('abc'), 'last' => true]];
        self::assertSame('abc', $this->link()->getFile('m-2', 10));
        $this->expectException(ModelCallError::class);
        $this->link()->getFile('m-2', 2);
    }
}
