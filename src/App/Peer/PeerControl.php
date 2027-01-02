<?php

declare(strict_types=1);

namespace OpenCCK\App\Peer;

use Closure;
use Mercurius\Device\MethodNotFound;
use Mercurius\Device\RpcError;
use Mercurius\Peer\A2a;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Api\CapabilityGroups;
use OpenCCK\Domain\Entity\Member;
use Psr\Log\LoggerInterface;
use SensitiveParameter;

/**
 * A peer does here what a person does in the client app: the A2A method `Control {method, params}` hands the call to the
 * protocol of the app with the peer as the member, so the rights are the same code. What is not in the list is refused
 * before that; a new method of the app is in no list till someone decides. In place of a device stands the number of the
 * peer below zero, which no machine has: the bounds and the tickets of files go by it.
 *
 * Texts go masked for agents; the content of files and pictures as a person sees them. What a call changed is in the
 * log: who, the method and the target, without the content.
 *
 * spec: brief/network.md#управление-по-a2a
 * ref: references/hermes-agent/plugins/platforms/a2a/adapter.py@e96221fa:L379-L396 — a peer of hermes gets only the end
 *      of its task; nothing there lets it act beside the agent
 */
final class PeerControl {
    /** calls of one peer a minute: frames and typing in a tab go often; each kind has the bounds of the app besides */
    public const RATE = 600;
    public const ERR_METHOD = -32601;
    public const ERR_RATE = A2a::ERR_RATE_LIMITED;
    public const ERR_PARAMS = -32602;

    private const READ = 'read';
    private const WRITE = 'write';
    /** goes to the log by the class that serves it, not call by call */
    private const TOLD = 'told';

    /** @var array<string, string> what a peer may call: whether it changes something */
    public const METHODS = [
        // history and runs
        'chats.list' => self::READ, 'chats.members' => self::READ, 'chats.rename' => self::WRITE, 'chats.archive' => self::WRITE,
        'chat.info' => self::READ, 'chat.settings' => self::READ, 'chat.history' => self::READ, 'chat.since' => self::READ, 'chat.step' => self::READ,
        'run.steps' => self::READ, 'run.step' => self::READ, 'chat.stop' => self::WRITE, 'chat.press' => self::WRITE,
        'chat.models' => self::READ, 'chat.model' => self::WRITE, 'chat.effort' => self::WRITE, 'chat.compaction' => self::WRITE, 'chat.contexts' => self::READ, 'chat.context' => self::WRITE,
        // projects
        'projects.list' => self::READ, 'projects.get' => self::READ, 'projects.files' => self::READ, 'projects.create' => self::WRITE,
        'project.edit' => self::WRITE, 'manage.project' => self::READ,
        // files and git
        'explorer.sources' => self::READ, 'explorer.list' => self::READ, 'explorer.find' => self::READ, 'explorer.read' => self::READ, 'explorer.watch' => self::READ,
        'explorer.part' => self::READ, 'explorer.write' => self::WRITE, 'explorer.make' => self::WRITE, 'explorer.move' => self::WRITE, 'explorer.drop' => self::WRITE,
        'git.repos' => self::READ, 'git.status' => self::READ, 'git.diff' => self::READ, 'git.file' => self::READ, 'git.log' => self::READ, 'git.commit' => self::READ,
        'git.branches' => self::READ, 'git.compare' => self::READ, 'git.blame' => self::READ, 'git.create' => self::WRITE, 'git.drop' => self::WRITE,
        'git.act' => self::WRITE, 'git.author' => self::WRITE, 'files.get' => self::READ,
        // jobs, daemons, subagents
        'jobs.contexts' => self::READ, 'jobs.list' => self::READ, 'jobs.runs' => self::READ, 'job.act' => self::WRITE,
        'daemons.list' => self::READ, 'daemon.log' => self::READ, 'daemon.act' => self::WRITE,
        'subagents.list' => self::READ, 'subagent.act' => self::WRITE,
        // machines
        'machines.list' => self::READ, 'machine.act' => self::WRITE, 'machine.displays' => self::READ, 'machine.watch.open' => self::WRITE,
        'machine.watch.next' => self::READ, 'machine.watch.close' => self::READ, 'machine.watcher.forget' => self::WRITE,
        // tabs of the browser
        'browser.tabs' => self::READ, 'browser.shot' => self::READ, 'browser.tab' => self::WRITE, 'browser.frame' => self::READ, 'browser.input' => self::TOLD,
        'browser.go' => self::TOLD, 'browser.copy' => self::TOLD, 'browser.answer' => self::TOLD, 'browser.window' => self::TOLD, 'browser.upload' => self::TOLD, 'browser.saved' => self::TOLD,
        // skills, MCP and what only an owner of the agent opens
        'manage.skills' => self::READ, 'manage.skill' => self::READ, 'manage.skill.turn' => self::WRITE, 'manage.mcp' => self::READ,
        'manage.agent' => self::READ, 'manage.catalog' => self::READ, 'manage.models' => self::READ, 'manage.settings' => self::READ,
    ];

    /**
     * What a peer may not, method by method: ways in as the agent (devices, codes), the look of the app, voice, what
     * spends money on a hint, and what has a safer way: a message goes by SendMessage, PostMessage and AskMessage, whose
     * chain keeps two agents from talking in a circle. A chat or a project is deleted or opened to others by a person.
     */
    public const CLOSED = [
        // commands in the background: a peer has those of its own runs by the tool, the panel is for people
        'background.list', 'background.log', 'background.act',
        'app.hello', 'app.ping', 'commands.list', 'devices.list', 'devices.rename', 'devices.revoke', 'devices.invite', 'machines.code',
        'chats.create', 'chats.delete', 'chats.invite', 'chats.share', 'chats.join', 'chats.leave', 'chats.mentionOnly', 'chats.mirror', 'chats.read', 'chats.pin',
        'projects.delete', 'chat.submit', 'chat.withdraw', 'chat.suggest', 'suggest.models', 'files.upload',
        'layout.get', 'layout.put', 'windows.list', 'windows.put', 'windows.remove', 'sidebar.get', 'sidebar.put',
        'speech.models', 'speech.text', 'speech.stream.open', 'speech.stream.audio', 'speech.stream.close', 'speech.stream.cancel', 'speech.voices',
        'conversation.open', 'conversation.audio', 'conversation.close', 'conversation.speak', 'conversation.model',
    ];

    /** whose content goes as a person sees it: files, differences, pictures and what was selected in a page */
    private const AS_IS = '~^(?:explorer|git|files|projects\.files|browser\.(?:shot|frame|copy|upload|saved)|machine\.watch)(?:\.|$)~';
    /** names of things in an answer: a mask would break the next call */
    private const NAMES = ['id', 'chat', 'context', 'source', 'path', 'hash', 'sha', 'epoch', 'cursor', 'before', 'after', 'guid', 'file', 'ask', 'message', 'reply_to', 'profile'];
    /** what the log says of the target of a change */
    private const TARGET = ['context', 'chat', 'project', 'source', 'path', 'id', 'job', 'machine', 'op', 'action'];
    private const TICKET = '~^/api/app/files/([A-Za-z0-9_-]{1,64})$~D';

    private ?PeerWatch $watch = null;
    /** @var array<int, list<float>> times of calls by the peer */
    private array $hits = [];
    /** @var Closure(): float */
    private readonly Closure $now;
    /** @var (Closure(string): ?array{name: string, mediaType: string, bytes: string})|null */
    private ?Closure $take = null;
    /** @var (Closure(string, string): int)|null */
    private ?Closure $give = null;

    /**
     * @param Closure(Member, int, string, array<array-key, mixed>): mixed $protocol the protocol of the client app
     * @param (Closure(): float)|null $now seconds
     */
    public function __construct(
        private readonly Closure $protocol,
        private readonly CapabilityGroups $groups,
        private readonly LoggerInterface $logger,
        ?Closure $now = null,
    ) {
        $this->now = $now ?? static fn(): float => microtime(true);
    }

    /**
     * The bytes behind the one-time address of a file, both ways: a peer without a way to the address of this agent
     * takes and gives them over its connection.
     *
     * @param Closure(string): ?array{name: string, mediaType: string, bytes: string} $take by the ticket; null — no such file, or it is too big
     * @param Closure(string, string): int $give the ticket and the bytes; the status of HTTP
     */
    public function useFiles(Closure $take, Closure $give): void {
        $this->take = $take;
        $this->give = $give;
    }

    /** What changes here reaches the peers that call: their cards at once, the rest by `events.subscribe`. */
    public function useWatch(PeerWatch $watch): void {
        $this->watch = $watch;
    }

    /** Whether a method changes nothing. */
    public static function reads(string $method): bool {
        return $method === 'file.take' || (self::METHODS[$method] ?? null) === self::READ;
    }

    /** The number a peer has where a device of a person has its own. */
    public static function deviceOf(int $memberId): int {
        return -$memberId;
    }

    /** The peer of such a number; null — a real device. */
    public static function memberOf(int $deviceId): ?int {
        return $deviceId < 0 ? -$deviceId : null;
    }

    /** @return list<string> the groups this agent has now, for the card a peer reads */
    public function groups(Member $agent): array {
        return $this->groups->of($agent);
    }

    /**
     * @param array<array-key, mixed> $params
     * @throws PeerControlRefused
     */
    public function call(Member $agent, string $method, #[SensitiveParameter] array $params): mixed {
        if (!$this->allow($agent->id)) {
            throw new PeerControlRefused(self::ERR_RATE, 'too many calls: at most ' . self::RATE . ' a minute');
        }
        $this->watch?->met($agent);
        if ($method === 'events.subscribe' && $this->watch !== null) {
            /** @var mixed $contexts */
            $contexts = $params['contexts'] ?? null;
            if (!is_array($contexts)) {
                throw new PeerControlRefused(self::ERR_PARAMS, 'contexts is a list like ["project:3"]; an empty one ends the subscription');
            }
            return ['contexts' => $this->watch->subscribe($agent, $contexts)];
        }
        if ($method === 'about') {
            // whose things are its own there: the context member:<n> and the chat its cards come to
            return ['groups' => $this->groups($agent), 'member' => $agent->id, 'chat' => 'ws:p' . $agent->id];
        }
        if ($method === 'file.take' || $method === 'file.give') {
            return $this->file($method, $params);
        }
        $kind = self::METHODS[$method] ?? null;
        if ($kind === null) {
            throw new PeerControlRefused(self::ERR_METHOD, 'not a method for peers: ' . mb_substr($method, 0, 60));
        }
        try {
            /** @var mixed $answer */
            $answer = ($this->protocol)($agent, self::deviceOf($agent->id), $method, $params);
        } catch (MethodNotFound) {
            throw new PeerControlRefused(self::ERR_METHOD, 'this agent does not serve ' . $method);
        } catch (RpcError $e) {
            throw new PeerControlRefused($e->getCode(), $e->getMessage());
        } finally {
            if ($kind === self::WRITE) {
                $target = array_filter(array_intersect_key($params, array_flip(self::TARGET)), is_scalar(...));
                $this->logger->info('A peer called a method that changes something', ['agent' => $agent->id, 'method' => $method, 'ok' => isset($answer), 'target' => $target]);
            }
        }
        return preg_match(self::AS_IS, $method) === 1 ? $answer : self::masked($answer);
    }

    /**
     * file.take {url} and file.give {url, raw}: the bytes of an address another method answered with.
     *
     * @param array<array-key, mixed> $params
     * @return array<string, mixed>
     */
    private function file(string $method, #[SensitiveParameter] array $params): array {
        $url = isset($params['url']) && is_string($params['url']) ? $params['url'] : '';
        if (preg_match(self::TICKET, $url, $m) !== 1 || $this->take === null || $this->give === null) {
            throw new PeerControlRefused(self::ERR_PARAMS, 'url is the address files.get, explorer.read, browser.saved or browser.upload answered with');
        }
        if ($method === 'file.take') {
            $file = ($this->take)($m[1]);
            if ($file === null) {
                throw new PeerControlRefused(RpcError::SERVER, 'the file is gone or bigger than ' . A2a::FILE_MAX . ' bytes; an address serves once');
            }
            return ['filename' => $file['name'], 'mediaType' => $file['mediaType'], 'size' => strlen($file['bytes']), 'raw' => base64_encode($file['bytes'])];
        }
        $bytes = isset($params['raw']) && is_string($params['raw']) ? base64_decode($params['raw'], true) : false;
        if ($bytes === false || strlen($bytes) > A2a::FILE_MAX) {
            throw new PeerControlRefused(self::ERR_PARAMS, 'raw is the file in base64, up to ' . A2a::FILE_MAX . ' bytes');
        }
        $status = ($this->give)($m[1], $bytes);
        if ($status >= 300) {
            throw new PeerControlRefused(RpcError::SERVER, 'the file was not taken (' . $status . '); an address serves once');
        }
        return ['ok' => true];
    }

    /** The answer with its texts masked for agents; names of things stay as they are. */
    public static function masked(mixed $value, string $key = ''): mixed {
        if (is_string($value)) {
            return in_array($key, self::NAMES, true) ? $value : SecretMasker::forAgents($value);
        }
        if ($value instanceof \stdClass) {
            $value = get_object_vars($value);
            return (object) self::each($value);
        }
        return is_array($value) ? self::each($value) : $value;
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private static function each(array $values): array {
        $out = [];
        /** @var mixed $value */
        foreach ($values as $key => $value) {
            /** @psalm-suppress MixedAssignment */
            $out[$key] = self::masked($value, (string) $key);
        }
        return $out;
    }

    private function allow(int $agentId): bool {
        $now = ($this->now)();
        $recent = array_values(array_filter($this->hits[$agentId] ?? [], static fn(float $t): bool => $t > $now - 60.0));
        $fits = count($recent) < self::RATE;
        $this->hits[$agentId] = $fits ? [...$recent, $now] : $recent;
        return $fits;
    }
}
