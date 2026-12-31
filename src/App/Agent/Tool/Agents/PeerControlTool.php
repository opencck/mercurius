<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Agents;

use DomainException;
use Mercurius\Llm\ToolDefinition;
use OpenCCK\App\Agent\Media\MediaNames;
use OpenCCK\App\Agent\Sandbox\Sandbox;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Peer\PeerControl;
use OpenCCK\App\Peer\PeerNetwork;
use OpenCCK\Domain\Agent\DangerClass;
use RuntimeException;
use stdClass;
use Throwable;

use function Mercurius\I18n\t;

/**
 * What a member does in the client app, done by this agent at a peer that let it in: tabs of the browser, daemons, jobs,
 * subagents, files and git, skills, machines, cards. The rights are those the peer gave this agent. A call that deletes
 * or cannot be undone asks here first, as the same thing at home does.
 *
 * spec: brief/network.md#управление-по-a2a
 */
final class PeerControlTool implements Tool, GrantKeyed {
    public const NAME = 'peer_control';
    private const JSON = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
    private const TEXT_MAX = 60_000;
    /** how many times more a tab without a picture yet is asked */
    private const LOOKS = 3;
    /** methods and actions that take away what is there */
    private const TAKES_AWAY = ['explorer.drop', 'git.drop', 'browser.answer'];
    private const ENDS = ['delete', 'cancel', 'revoke', 'forget'];
    private const DEEDS = ['push', 'restore', 'remote.drop'];

    public function __construct(private readonly PeerNetwork $network, private readonly ?Sandbox $sandbox = null) {}

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.peer_control.about'), [
            'type' => 'object',
            'properties' => [
                'peer' => ['type' => 'string', 'maxLength' => 40, 'description' => t('tool.peer_places.peer')],
                'method' => ['type' => 'string', 'maxLength' => 60, 'description' => t('tool.peer_control.method')],
                'params' => ['type' => 'object', 'description' => t('tool.peer_control.params')],
            ],
            'required' => ['method'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        $method = Args::string($args, 'method') ?? '';
        $params = self::params($args);
        $deed = self::string($params, 'action');
        $op = self::string($params, 'op');
        if (in_array($method, self::TAKES_AWAY, true) || in_array($deed, self::ENDS, true) || ($params['agreed'] ?? false) === true || ($method === 'git.act' && in_array($op, self::DEEDS, true))) {
            return DangerClass::Irreversible;
        }
        return $method === 'help' || $method === 'about' || $method === 'events.subscribe' || PeerControl::reads($method) ? DangerClass::Read : DangerClass::Write;
    }

    /** Each such call is asked about: its target is at the peer, and the same number there may be another thing later. */
    public function grantKey(array $args): ?string {
        return null;
    }

    public function describe(array $args): string {
        $params = array_diff_key(self::params($args), ['password' => 1, 'raw' => 1]);
        return sprintf(t('tool.peer_control.card'), Args::string($args, 'peer') ?? '', Args::string($args, 'method') ?? '', mb_substr((string) json_encode($params, self::JSON), 0, 500));
    }

    /** @param array<string, mixed> $args */
    public function readsOutside(array $args): bool {
        return ($args['method'] ?? null) !== 'help';
    }

    public function untrusted(): bool {
        return true;
    }

    public function timeout(): int {
        return 60;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        $method = trim(Args::string($args, 'method') ?? '');
        if ($method === 'help' || $method === '') {
            return ToolResult::ok(t('tool.peer_control.help') . "\n" . implode(', ', array_keys(PeerControl::METHODS)));
        }
        $peer = trim(Args::string($args, 'peer') ?? '');
        if ($peer === '') {
            return ToolResult::error(t('tool.peer_places.no_peer'));
        }
        try {
            $params = self::params($args);
            /** @var mixed $answer */
            $answer = $this->network->control($context->member, $peer, $method, $params);
            for ($i = 0; $method === 'browser.frame' && $i < self::LOOKS && is_array($answer) && is_array($answer['state'] ?? null) && !isset($answer['state']['ask']) && self::string($answer, 'jpeg') === ''; $i++) {
                // nobody watched the tab: its first picture is on the way
                /** @var mixed $next */
                $next = $this->network->control($context->member, $peer, $method, ['hash' => self::string($answer, 'hash'), 'wait' => 3] + $params);
                // the state is told only when it changed
                /** @var mixed $answer */
                $answer = !is_array($next) || is_array($next['state'] ?? null) || self::string($next, 'text') !== '' ? $next : ['state' => $answer['state']] + $next;
            }
            /** @var mixed $url */
            $url = is_array($answer) ? $answer['url'] ?? null : null;
            if (is_array($answer) && is_string($url) && $method !== 'browser.upload' && str_starts_with($url, '/api/app/files/')) {
                unset($answer['url']);
                /** @var mixed $file */
                $file = $this->network->control($context->member, $peer, 'file.take', ['url' => $url]);
                $answer['file'] = is_array($file) ? $file : null;
            }
            return ToolResult::ok($this->told($answer, $peer, $context));
        } catch (DomainException | RuntimeException $e) {
            return ToolResult::error($e->getMessage());
        }
    }

    /** The answer as text: a file with words is read here, a picture or another file goes to the sandbox of the member. */
    private function told(mixed $answer, string $peer, ToolContext $context): string {
        if (is_array($answer)) {
            $jpeg = self::string($answer, 'jpeg');
            if ($jpeg !== '') {
                $answer['jpeg'] = $this->kept('tab-' . date('His') . '.jpg', $jpeg, $peer, $context);
            }
            if (self::string($answer, 'raw') !== '') {
                $answer = ['file' => $answer];
            }
            /** @var mixed $file */
            $file = $answer['file'] ?? null;
            if (is_array($file) && self::string($file, 'raw') !== '') {
                $bytes = (string) base64_decode(self::string($file, 'raw'), true);
                $name = self::string($file, 'filename', 'file');
                unset($file['raw']);
                $file += mb_check_encoding($bytes, 'UTF-8') && !str_contains($bytes, "\0") && strlen($bytes) <= self::TEXT_MAX
                    ? ['text' => $bytes]
                    : ['saved' => $this->kept($name, base64_encode($bytes), $peer, $context)];
                $answer['file'] = $file;
            }
        }
        $json = (string) json_encode($answer ?? new stdClass(), self::JSON | JSON_PRETTY_PRINT);
        return mb_strlen($json) > self::TEXT_MAX * 2 ? mb_substr($json, 0, self::TEXT_MAX * 2) . "\n…" : $json;
    }

    private function kept(string $name, string $raw, string $peer, ToolContext $context): string {
        $bytes = base64_decode($raw, true);
        $limits = $context->policy?->sandbox;
        if ($bytes === false || $this->sandbox === null || $limits === null) {
            return t('tool.peer_control.not_kept');
        }
        $path = 'inbox/' . MediaNames::clean($peer) . '/' . MediaNames::clean($name);
        try {
            $this->sandbox->put($context->member->id, $limits, $path, $bytes, $context->cancellation);
        } catch (Throwable) {
            return t('tool.peer_control.not_kept');
        }
        return $path;
    }

    /** @param array<array-key, mixed> $data */
    private static function string(array $data, string $key, string $otherwise = ''): string {
        /** @var mixed $value */
        $value = $data[$key] ?? null;
        return is_string($value) && $value !== '' ? $value : $otherwise;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<array-key, mixed>
     */
    private static function params(array $args): array {
        /** @var mixed $params */
        $params = $args['params'] ?? null;
        return is_array($params) ? $params : [];
    }
}
