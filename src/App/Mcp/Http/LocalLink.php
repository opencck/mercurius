<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp\Http;

use Closure;
use Mercurius\Peer\A2a;
use Mercurius\Peer\A2aClient;
use Mercurius\Peer\Mcp\Link;
use Mercurius\Peer\Models\ModelCallError;
use RuntimeException;

/**
 * The link of the entrance /mcp: the tools of the network call the server of A2A of this very instance, in the name
 * of the agent the token belongs to — the same rights, limits and masking a neighbour gets.
 *
 * spec: brief/network.md#как-устроен-вход-mcp
 * ref: mcp/a2a/src/Connection.php@4745e72:L47-L100 — the same methods the bridge sends over A2A; here they go to
 *      A2aServer::handle directly, and the files of a call go in the parts of PutFilePart and GetFilePart
 */
final class LocalLink implements Link {
    private const MODEL_METHODS = [A2a::LIST_MODELS, A2a::CALL_MODEL, A2a::GET_MODEL_CALL, A2a::CANCEL_MODEL_CALL, A2a::MODEL_USAGE, A2a::PUT_FILE_PART, A2a::GET_FILE_PART];

    private int $next = 0;

    /**
     * @param Closure(array<string, mixed>): array{int, array<array-key, mixed>} $handle a JSON-RPC request of the agent
     *        to the server of A2A: the HTTP status and the answer; throws RuntimeException when the agent is no longer let in
     * @param Closure(string): (array{name: string, mediaType: string, bytes: string}|null) $download a file of an answer for the agent
     * @param Closure(): array<array-key, mixed> $card the card the agent sees
     */
    public function __construct(
        private readonly Closure $handle,
        private readonly Closure $download,
        private readonly Closure $card,
    ) {}

    public function card(): array {
        return ($this->card)();
    }

    public function request(string $method, array $params): array {
        [, $answer] = ($this->handle)(['jsonrpc' => '2.0', 'id' => ++$this->next, 'method' => $method, 'params' => $params]);
        /** @var mixed $error */
        $error = $answer['error'] ?? null;
        if (is_array($error)) {
            if (in_array($method, self::MODEL_METHODS, true)) {
                throw ModelCallError::fromRpc($error);
            }
            throw new RuntimeException(isset($error['message']) && is_string($error['message']) ? $error['message'] : 'refused');
        }
        /** @var mixed $result */
        $result = $answer['result'] ?? null;
        return is_array($result) ? $result : [];
    }

    public function send(string $text, array $files, ?string $contextId): array {
        // files by path have no place here: the client of this entrance has no file system of this computer
        return $this->request('SendMessage', A2aClient::message('mcp-' . bin2hex(random_bytes(8)), $text, 0, [], [], [], $contextId));
    }

    public function download(string $id, string $name): array {
        $file = ($this->download)($id) ?? throw new RuntimeException('The file of the answer is not given: ' . $name);
        return ['name' => $file['name'], 'bytes' => $file['bytes']];
    }

    public function modelCall(string $call, string $model, string $kind, array $request): array {
        return $this->request(A2a::CALL_MODEL, ['call' => $call, 'model' => $model, 'kind' => $kind, 'request' => $request, 'path' => [], 'stream' => false]);
    }

    public function modelState(string $call): array {
        return $this->request(A2a::GET_MODEL_CALL, ['call' => $call]);
    }

    public function putFile(string $name, string $mime, string $bytes): string {
        $size = strlen($bytes);
        $id = null;
        $n = 0;
        do {
            $part = substr($bytes, $n * A2a::FILE_PART, A2a::FILE_PART);
            $last = ($n + 1) * A2a::FILE_PART >= $size;
            $params = ['file' => $id, 'n' => $n, 'last' => $last, 'raw' => base64_encode($part)];
            if ($n === 0) {
                $params += ['name' => A2a::fileName($name), 'mime' => A2a::mediaType($mime, $name), 'size' => $size];
            }
            /** @var mixed $given */
            $given = $this->request(A2a::PUT_FILE_PART, $params)['file'] ?? null;
            $id = is_string($given) && $given !== '' ? $given : throw new ModelCallError('server', null, null, null, 'the file was not taken');
            $n++;
        } while (!$last);
        return $id;
    }

    public function getFile(string $id, int $max): string {
        $bytes = '';
        while (true) {
            $part = $this->request(A2a::GET_FILE_PART, ['file' => $id, 'offset' => strlen($bytes)]);
            $raw = isset($part['raw']) && is_string($part['raw']) ? base64_decode($part['raw'], true) : false;
            $last = ($part['last'] ?? false) === true;
            if ($raw === false || ($raw === '' && !$last)) {
                throw new ModelCallError('server', null, null, null, 'the file was not given');
            }
            $bytes .= $raw;
            if (strlen($bytes) > $max) {
                throw new ModelCallError('bad_request', 'too_large', null, null, 'the file is larger than ' . $max . ' bytes');
            }
            if ($last) {
                return $bytes;
            }
        }
    }
}
