<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\ByteStream\ReadableIterableStream;
use Amp\DeferredCancellation;
use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Amp\Pipeline\Queue;
use Mercurius\Peer\A2a;
use OpenCCK\App\Peer\A2aServer;
use OpenCCK\Domain\Entity\Member;
use Throwable;

use function Amp\async;

/**
 * POST /a2a — JSON-RPC of A2A v1.0 for neighbouring agents, signed both ways; GET /.well-known/agent-card.json — the
 * agent card with its public key.
 *
 * spec: brief/network.md#протокол-a2a-v10
 */
final class A2aHandler implements RequestHandler {
    private const BODY_MAX = 262_144;
    /** a JSON-RPC request is shallow; a call of a model carries tool schemas, a little deeper */
    private const DEPTH = 64;
    private const JSON = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(private readonly A2aServer $server) {}

    public function handleRequest(Request $request): Response {
        if ($request->getMethod() === 'GET') {
            parse_str($request->getUri()->getQuery(), $query);
            $nonce = isset($query['nonce']) && is_string($query['nonce']) ? $query['nonce'] : null;
            return self::json(200, $this->server->card($nonce), []);
        }
        // spec: brief/network.md#запрос-к-текстовой-модели — a call of a model is up to 28 MB, but only from an agent
        //       the owner let in (the entrance token and a known key); everyone else gets the limit of tasks
        $limit = $this->server->models() !== null && $this->server->entrance($request->getHeader('authorization') ?? '')
            && $this->server->knows($request->getHeader('x-a2a-key') ?? '') ? A2a::MODEL_BODY_MAX : self::BODY_MAX;
        try {
            $request->getBody()->increaseSizeLimit($limit);
            $body = $request->getBody()->buffer(limit: $limit);
        } catch (Throwable) {
            return self::json(413, A2aServer::error(null, A2aServer::ERR_PARSE, 'payload too large'), []);
        }
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = $values[0] ?? '';
        }
        [$agent, $status, $why] = $this->server->authenticate($headers, $request->getMethod(), $request->getUri()->getPath(), $body);
        if ($agent === null) {
            return self::json($status, A2aServer::error(null, A2aServer::ERR_UNAUTHORIZED, $why), []);
        }
        try {
            /** @var mixed $data */
            $data = json_decode($body, true, self::DEPTH, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $data = null;
        }
        $nonce = $headers['x-a2a-nonce'] ?? '';
        if (is_array($data) && $this->streamed($data, $headers['accept'] ?? '')) {
            return $this->stream($agent, $data, $nonce);
        }
        $gone = new DeferredCancellation();
        [$code, $answer] = is_array($data)
            ? $this->server->handle($agent, $data, 'http', null, $gone->getCancellation())
            : [400, A2aServer::error(null, A2aServer::ERR_PARSE, 'parse error')];
        $json = json_encode($answer, self::JSON);
        return new Response($code, ['content-type' => 'application/json'] + $this->server->sign($nonce, $json), $json);
    }

    /** @param array<array-key, mixed> $data */
    private function streamed(array $data, string $accept): bool {
        /** @var mixed $params */
        $params = $data['params'] ?? null;
        return $this->server->models() !== null && ($data['method'] ?? null) === A2a::CALL_MODEL
            && is_array($params) && ($params['stream'] ?? false) === true
            && str_contains(strtolower($accept), 'text/event-stream');
    }

    /**
     * A call of a model with a stream over HTTP: `delta` events as the model writes, a comment as a sign of life, then
     * the whole JSON-RPC answer as `result` and its signature by this agent's key as `signature` — the neighbour
     * checks it as it checks the header of a plain answer. A client that leaves stops the call at the provider.
     *
     * spec: brief/network.md#запрос-к-текстовой-модели
     * ref: references/hermes-agent/gateway/platforms/api_server_openai_routes.py@e96221fa:L1155 (_write_sse_chat_completion) — events of a stream and a comment to keep it open; here the last event is signed and a client that leaves cancels the call
     *
     * @param array<array-key, mixed> $data
     */
    private function stream(Member $agent, array $data, string $nonce): Response {
        /** @var Queue<string> $queue */
        $queue = new Queue(64);
        $gone = new DeferredCancellation();
        $done = false;
        $send = static function (string $text) use ($queue, $gone): void {
            if ($queue->isComplete() || $queue->isDisposed()) {
                return;
            }
            try {
                $queue->push($text);
            } catch (Throwable) {
                if (!$gone->isCancelled()) {
                    $gone->cancel();
                }
            }
        };
        $notify = static function (string $method, array $params) use ($send): void {
            if ($method !== A2a::MODEL_DELTA) {
                return;
            }
            $send(($params['alive'] ?? false) === true ? ": alive\n\n" : "event: delta\ndata: " . json_encode($params, self::JSON) . "\n\n");
        };
        async(function () use ($agent, $data, $nonce, $notify, $send, $queue, $gone, &$done): void {
            try {
                $answer = $this->server->handle($agent, $data, 'http', $notify, $gone->getCancellation())[1];
            } catch (Throwable) {
                /** @var mixed $id */
                $id = $data['id'] ?? null;
                $answer = A2aServer::error($id, -32603, 'internal error');
            }
            $done = true;
            $json = json_encode($answer, self::JSON);
            $send("event: result\ndata: " . $json . "\n\n");
            $send("event: signature\ndata: " . $this->server->sign($nonce, $json)['x-a2a-signature'] . "\n\n");
            if (!$queue->isComplete()) {
                $queue->complete();
            }
        })->ignore();
        $body = new ReadableIterableStream($queue->pipe());
        $body->onClose(static function () use ($gone, &$done): void {
            if (!$done && !$gone->isCancelled()) {
                $gone->cancel();
            }
        });
        return new Response(200, ['content-type' => 'text/event-stream', 'cache-control' => 'no-cache', 'x-accel-buffering' => 'no'], $body);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<non-empty-string, string> $extra
     */
    private static function json(int $status, array $data, array $extra): Response {
        return new Response($status, ['content-type' => 'application/json'] + $extra, json_encode($data, self::JSON));
    }
}
