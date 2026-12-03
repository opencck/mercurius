<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

use Amp\Cancellation;
use Amp\CancelledException;
use Amp\CompositeCancellation;
use Amp\DeferredFuture;
use Amp\TimeoutCancellation;
use Closure;
use DomainException;
use Mercurius\Peer\A2a;
use Mercurius\Peer\Models\ModelCallError;
use OpenCCK\App\Agent\Model\ProviderPauses;
use OpenCCK\App\Peer\Models\ChatWire;
use OpenCCK\App\Peer\Models\PeerModelProviders;
use OpenCCK\Infrastructure\Llm\PeerChatClient;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The models of media of neighbours, called by the tools of this agent as the models of any provider of the registry:
 * the files of a request go to the neighbour ahead of the call, the files of the result are taken from the neighbour
 * itself by their references — an address in an answer is never read. A video from a description is a long call: the
 * neighbour answers at once and is asked about it every 15 seconds, or sooner when it says the call ended, up to 15
 * minutes. The call costs nothing here; what it cost the neighbour is told apart.
 *
 * spec: brief/network.md#виды-моделей-и-файлы-соседа
 * ref: references/hermes-agent/agent/video_gen_provider.py@e96221fa:L165 (_create_and_poll) — start, poll, a deadline;
 *      here the neighbour polls its provider and this side waits for its outcome
 */
final class PeerMedia implements RegistryMedia {
    public const RESULT_MAX = 100_000_000;
    /** @var array<string, DeferredFuture<null>> the calls waited for, by their keys */
    private array $waiters = [];

    /**
     * @param Closure(string): ?string $fingerprintOf the fingerprint of the neighbour of a provider; null — not a neighbour
     * @param Closure(string, string, string, string, array<string, mixed>, Cancellation, list<string>): array<array-key, mixed> $call
     *        CallModel: the fingerprint, the key of the call, the model, the kind, the request, the path of the call this
     *        one serves; its result
     * @param Closure(string, string, Cancellation): array<array-key, mixed> $state GetModelCall
     * @param Closure(string, string, string, string): string $put gives a file ahead: its path, name and type; its number
     * @param Closure(string, string, string, int): void $get takes a file of the result by its number to a path, no
     *        larger than the bytes given
     */
    public function __construct(
        private readonly Closure $fingerprintOf,
        private readonly Closure $call,
        private readonly Closure $state,
        private readonly Closure $put,
        private readonly Closure $get,
        private readonly ?ProviderPauses $pauses = null,
        private readonly float $pollEvery = 15.0,
        private readonly float $deadline = 900.0,
        /** the largest file of a result: it is read into memory whole */
        private readonly int $resultMax = self::RESULT_MAX,
    ) {}

    public function owns(string $ref): bool {
        return str_starts_with($ref, PeerModelProviders::PREFIX);
    }

    /** The neighbour said a call ended (ModelCallUpdate): its waiter asks now. */
    public function updated(string $callKey): void {
        $waiter = $this->waiters[$callKey] ?? null;
        unset($this->waiters[$callKey]);
        $waiter?->complete();
    }

    /** @return list<string> the keys of the calls waited for */
    public function waiting(): array {
        return array_keys($this->waiters);
    }

    /**
     * @param array<string, mixed> $args
     * @return array{text: string, files: list<array{name: string, type: string, bytes: string}>, cost: ?float, remote: ?float, input: int, output: int}
     */
    public function call(string $ref, string $kind, array $args, Cancellation $cancellation): array {
        [$provider, $model] = explode(':', $ref, 2) + [1 => ''];
        $fingerprint = ($this->fingerprintOf)($provider) ?? throw new DomainException(t('peer.models.no_link'));
        $key = bin2hex(random_bytes(16));
        try {
            $request = $this->request($fingerprint, $args);
            $result = ($this->call)($fingerprint, $key, $model, $kind, $request, $cancellation, \OpenCCK\App\Peer\Models\ModelChain::path());
            if (($result['state'] ?? null) === 'working') {
                $result = $this->await($fingerprint, $key, $cancellation);
            }
            $files = $this->files($fingerprint, $result);
        } catch (CancelledException $e) {
            throw $e;
        } catch (ModelCallError $e) {
            $this->refused($e, $provider, $ref);
            // the words of a neighbour are untrusted: they reach the owner cleaned
            throw new DomainException($provider . ': ' . \OpenCCK\App\Peer\Models\ChatWire::clean(mb_substr($e->getMessage(), 0, 300)));
        } catch (DomainException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new DomainException($provider . ': ' . mb_substr($e->getMessage(), 0, 300));
        }
        /** @var mixed $text */
        $text = $result['text'] ?? null;
        /** @var mixed $usd */
        $usd = $result['usd'] ?? null;
        $remote = (is_int($usd) || is_float($usd)) && is_finite((float) $usd) && $usd >= 0 ? (float) $usd : null;
        // spec: brief/network.md#расход-и-стоимость-моделей-соседа — the tokens the neighbour counted, kept here and passed on
        /** @var mixed $usage */
        $usage = $result['usage'] ?? null;
        $count = static function (string $name) use ($usage): int {
            /** @var mixed $value */
            $value = is_array($usage) ? ($usage[$name] ?? null) : null;
            return is_int($value) ? max(0, $value) : 0;
        };
        return ['text' => is_string($text) ? ChatWire::clean($text) : '', 'files' => $files, 'cost' => 0.0, 'remote' => $remote, 'input' => $count('input'), 'output' => $count('output')];
    }

    /**
     * The request of a kind: the files as the MCP contract passes them go ahead and are named by references.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function request(string $fingerprint, array $args): array {
        $request = $args;
        unset($request['files']);
        /** @var mixed $given */
        $given = $args['files'] ?? null;
        $refs = [];
        /** @var mixed $file */
        foreach (is_array($given) ? $given : [] as $file) {
            if (!is_array($file)) {
                continue;
            }
            $bytes = base64_decode(self::text($file, 'content_base64'), true);
            if ($bytes === false || $bytes === '') {
                continue;
            }
            $name = self::text($file, 'name');
            $mime = self::text($file, 'mime_type');
            $refs[] = ['file' => A2a::SCHEME . $this->put($fingerprint, $name === '' ? 'file' : $name, $mime, $bytes), 'name' => $name, 'mime' => $mime];
        }
        if ($refs !== []) {
            $request['files'] = $refs;
        }
        return $request;
    }

    private function put(string $fingerprint, string $name, string $mime, string $bytes): string {
        $path = tempnam(sys_get_temp_dir(), 'peer-media-');
        if ($path === false) {
            throw new DomainException(t('media.mcp.no_file'));
        }
        try {
            \Amp\File\write($path, $bytes);
            return ($this->put)($fingerprint, $path, $name, $mime);
        } finally {
            self::delete($path);
        }
    }

    /**
     * Waits for a long call: a notice of the neighbour or the clock asks it again, until the deadline.
     *
     * @return array<array-key, mixed>
     */
    private function await(string $fingerprint, string $key, Cancellation $cancellation): array {
        $until = microtime(true) + $this->deadline;
        try {
            while (microtime(true) < $until) {
                if (!isset($this->waiters[$key])) {
                    /** @var DeferredFuture<null> $fresh */
                    $fresh = new DeferredFuture();
                    $this->waiters[$key] = $fresh;
                }
                $waiter = $this->waiters[$key];
                $tick = new TimeoutCancellation(max(0.01, min($this->pollEvery, $until - microtime(true))));
                try {
                    $waiter->getFuture()->await(new CompositeCancellation($cancellation, $tick));
                } catch (CancelledException $e) {
                    $cancellation->throwIfRequested();
                }
                $state = ($this->state)($fingerprint, $key, $cancellation);
                if (($state['state'] ?? null) !== 'working') {
                    return $state;
                }
            }
        } finally {
            unset($this->waiters[$key]);
        }
        throw new DomainException(sprintf(t('media.mcp.still_making'), $key));
    }

    /**
     * The files of the result, taken from the neighbour by their references; anything else is dropped.
     *
     * @param array<array-key, mixed> $result
     * @return list<array{name: string, type: string, bytes: string}>
     */
    private function files(string $fingerprint, array $result): array {
        $files = [];
        /** @var mixed $given */
        $given = $result['files'] ?? null;
        /** @var mixed $file */
        foreach (is_array($given) ? array_slice($given, 0, A2a::COUNT_MAX) : [] as $file) {
            if (!is_array($file)) {
                continue;
            }
            $ref = self::text($file, 'file');
            if (!str_starts_with($ref, A2a::SCHEME)) {
                continue;
            }
            $name = A2a::fileName(self::text($file, 'name') === '' ? 'file' : self::text($file, 'name'));
            $mime = A2a::mediaType(self::text($file, 'mime'), $name);
            /** @var mixed $size */
            $size = $file['size'] ?? null;
            if (is_int($size) && $size > $this->resultMax) {
                throw new DomainException(t('peer.models.too_large'));
            }
            $path = tempnam(sys_get_temp_dir(), 'peer-result-');
            if ($path === false) {
                throw new DomainException(t('media.mcp.no_file'));
            }
            try {
                ($this->get)($fingerprint, substr($ref, strlen(A2a::SCHEME)), $path, $this->resultMax);
                if (\Amp\File\getSize($path) > $this->resultMax) {
                    throw new DomainException(t('peer.models.too_large'));
                }
                $files[] = ['name' => $name, 'type' => $mime, 'bytes' => \Amp\File\read($path)];
            } finally {
                self::delete($path);
            }
        }
        return $files;
    }

    /** A refusal of the neighbour stops what it names, as for its text models. */
    private function refused(ModelCallError $e, string $provider, string $ref): void {
        PeerChatClient::pauseOn($e, $this->pauses, $provider, $ref);
    }

    /** @param array<array-key, mixed> $data */
    private static function text(array $data, string $key): string {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_string($value) ? $value : '';
    }

    private static function delete(string $path): void {
        try {
            \Amp\File\deleteFile($path);
        } catch (Throwable) {
            // the temporary file goes with the next cleaning of the folder
        }
    }
}
