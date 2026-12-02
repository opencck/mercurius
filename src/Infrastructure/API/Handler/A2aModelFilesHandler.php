<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\API\Handler;

use Amp\Http\Server\Request;
use Amp\Http\Server\RequestHandler;
use Amp\Http\Server\Response;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\App\Peer\A2aServer;
use Throwable;

/**
 * POST /a2a/model-files — a file of a model call over HTTP: one stream, written to the disk as it comes, up to the
 * limit the owner set. The sender signed the sha256 of the body, so the signature is checked after the body: a file it
 * does not hold is dropped. Only an agent this one knows is read at all, and only with the token of the entrance.
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 */
final class A2aModelFilesHandler implements RequestHandler {
    public function __construct(private readonly A2aServer $server) {}

    public function handleRequest(Request $request): Response {
        $headers = [];
        foreach ($request->getHeaders() as $name => $values) {
            $headers[strtolower($name)] = $values[0] ?? '';
        }
        $nonce = $headers['x-a2a-nonce'] ?? '';
        if (!$this->server->entrance($headers['authorization'] ?? '')) {
            return self::json(401, ['error' => 'unauthorized'], []);
        }
        $agent = $this->server->agentOfKey($headers['x-a2a-key'] ?? '');
        if ($agent === null) {
            return self::json(403, ['error' => 'not a known agent'], []);
        }
        $models = $this->server->models();
        $files = $models?->files();
        if ($models === null || $files === null) {
            return self::json(404, ['error' => 'files of model calls are not taken here'], []);
        }
        if (!$models->mayPut($agent)) {
            return self::json(403, ['error' => 'no model is given to this agent'], []);
        }
        $size = $headers['x-a2a-file-size'] ?? '';
        if (!ctype_digit($size)) {
            return self::json(400, ['error' => 'the size of the file is not given'], []);
        }
        try {
            $request->getBody()->increaseSizeLimit((int) $size);
            [$id, $hash] = $files->receive($agent->id, $request->getBody(), rawurldecode($headers['x-a2a-file-name'] ?? ''), $headers['content-type'] ?? '', (int) $size);
        } catch (ModelCallError $e) {
            return self::json($e->reason === 'too_large' ? 413 : 400, ['error' => $e->getMessage()] + $e->data(), $this->server->sign($nonce, ''));
        } catch (Throwable) {
            return self::json(400, ['error' => 'the file was not read'], []);
        }
        [$who, $status, $why] = $this->server->authenticateHash($headers, 'POST', $request->getUri()->getPath(), $hash);
        if ($who === null || $who->id !== $agent->id) {
            $files->discard($agent->id, $id);
            return self::json($who === null ? $status : 401, ['error' => $who === null ? $why : 'the request is not signed by an agent key'], []);
        }
        $json = json_encode(['file' => $id], JSON_THROW_ON_ERROR);
        return new Response(200, ['content-type' => 'application/json'] + $this->server->sign($nonce, $json), $json);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<non-empty-string, string> $extra
     */
    private static function json(int $status, array $data, array $extra): Response {
        return new Response($status, ['content-type' => 'application/json'] + $extra, json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
