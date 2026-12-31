<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\ByteStream\ReadableStream;
use Amp\TimeoutCancellation;
use Closure;
use OpenCCK\App\Agent\Tool\Web\BrowserTool;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Browser\BrowserClient;
use OpenCCK\Infrastructure\Browser\BrowserRefused;
use Psr\Log\LoggerInterface;
use Revolt\EventLoop;
use RuntimeException;
use SensitiveParameter;
use Throwable;

use function Mercurius\I18n\t;

/**
 * A member acts in a tab of the browser beside the agent: frames as the page changes, presses and typing, addresses,
 * copying, answers to what the page asks, files both ways, the windows of the tab. Who may watch a tab may act in it;
 * that is asked at every call. What was typed, answered, copied or given is passed on and kept nowhere: the log says
 * who acted in which tab and how many times.
 *
 * spec: brief/internet.md#управление-вкладкой
 * ref: references/hermes-agent/tools/browser_supervisor_dialogs.py@e96221f — a dialog waits for an answer within a
 *      bound; here a person who watches the tab answers, not the model
 */
final class AppBrowserControl {
    public const EVENTS_MAX = 64;
    /** a file a person gives a page: as much as the agent may */
    public const FILE_MAX = BrowserTool::UPLOAD_MAX;
    /** seconds a call waits for the next frame at most */
    public const WAIT_MAX = 8;
    private const TIMEOUT = 20;
    private const FILE_TIMEOUT = 3600;
    /** a frame of the socket holds a megabyte */
    private const JPEG_MAX = 900_000;
    private const ASK = '/^[A-Za-z0-9_-]{1,40}$/D';
    /** seconds of actions told to the log in one line */
    private const LOG_EVERY = 60;

    /** @var array<string, array{member: int, context: string, tab: string, events: int, kinds: array<string, true>}> */
    private array $acted = [];

    /** @param (Closure(string): void)|null $changed told the context whose tabs were changed */
    public function __construct(
        private readonly BrowserClient $browser,
        private readonly AppBrowserTabs $tabs,
        private readonly LoggerInterface $logger,
        private readonly ?Closure $changed = null,
    ) {}

    /**
     * The next frame after the one the member has, or none when the page stands still for `$wait` seconds, with what
     * stands around it: the address, the windows, who watches, what the page asks. The call itself keeps the member
     * among those who watch; `$viewer` tells two panels of one member apart.
     *
     * @return array<string, mixed> `text` is not empty when the browser refused: why
     * @throws AppChatError not_found — no such tab the member may act in
     */
    public function frame(Member $m, TabAddress $at, string $viewer, bool $control, int $after, string $hash, int $wait): array {
        $profile = $this->tabs->place($m, $at);
        $none = ['n' => $after, 'jpeg' => null, 'hash' => $hash, 'state' => null];
        try {
            $got = $this->browser->call('tabs/frame', [
                'profile' => $profile, 'id' => $at->id, 'who' => self::nameOf($m), 'viewer' => $viewer, 'control' => $control,
                'after' => max(0, $after), 'hash' => $hash, 'wait' => max(0, min(self::WAIT_MAX, $wait)),
            ], new TimeoutCancellation(self::TIMEOUT));
        } catch (RuntimeException $e) {
            return $none + ['text' => self::why($e)];
        }
        $jpeg = self::text($got, 'jpeg');
        /** @var mixed $state */
        $state = $got['state'] ?? null;
        return [
            'n' => is_int($got['n'] ?? null) ? $got['n'] : $after,
            'jpeg' => $jpeg !== '' && strlen($jpeg) <= self::JPEG_MAX && preg_match('~^[A-Za-z0-9+/]+={0,2}$~D', $jpeg) === 1 ? $jpeg : null,
            'hash' => self::text($got, 'hash'),
            'state' => is_array($state) ? $state : null,
            'text' => '',
        ];
    }

    /**
     * Presses, keys and text, in their order; the service refuses the whole pack when it does not know one of them.
     *
     * @param list<array<array-key, mixed>> $events
     * @return array{ok: bool, text: string}
     */
    public function input(Member $m, TabAddress $at, #[SensitiveParameter] array $events): array {
        if ($events === [] || count($events) > self::EVENTS_MAX) {
            return ['ok' => false, 'text' => t('app.browser_tabs.failed')];
        }
        return $this->send($m, $at, 'input', ['events' => $events], count($events));
    }

    /**
     * back, forward, reload or open with an address, which is checked as the agent's own.
     *
     * @return array{ok: bool, text: string}
     */
    public function go(Member $m, TabAddress $at, string $op, string $url): array {
        return $this->send($m, $at, 'go', ['op' => $op] + ($url === '' ? [] : ['url' => $url]));
    }

    /**
     * close the current window of the tab (or the one of a number) or switch to another.
     *
     * @return array{ok: bool, text: string}
     */
    public function window(Member $m, TabAddress $at, string $op, ?int $number): array {
        return $this->send($m, $at, 'window', ['op' => $op] + ($number === null ? [] : ['n' => $number]));
    }

    /**
     * What a member said to a question of the page: a dialog, a sign-in, a value of a list.
     *
     * @param array<string, string|bool> $answer
     * @return array{ok: bool, text: string}
     */
    public function answer(Member $m, TabAddress $at, string $ask, #[SensitiveParameter] array $answer): array {
        return $this->send($m, $at, 'answer', ['ask' => $ask] + $answer);
    }

    /**
     * The text the member selected in the page; with `$cut` it leaves the page.
     *
     * @return array{ok: bool, text: string, copied: string}
     */
    public function copy(Member $m, TabAddress $at, bool $cut): array {
        $profile = $this->tabs->place($m, $at);
        try {
            $got = $this->browser->call('tabs/copy', ['profile' => $profile, 'id' => $at->id, 'who' => self::nameOf($m), 'cut' => $cut], new TimeoutCancellation(self::TIMEOUT));
        } catch (RuntimeException $e) {
            return ['ok' => false, 'text' => self::why($e), 'copied' => ''];
        }
        $this->count($m, $at, $cut ? 'cut' : 'copy', 1);
        return ['ok' => true, 'text' => '', 'copied' => self::text($got, 'text')];
    }

    /**
     * What a ticket of an upload carries: the file goes to this question of the page. `$more` — another file follows.
     *
     * @throws AppChatError not_found, file — it is larger than a page takes
     */
    public function announce(Member $m, TabAddress $at, string $ask, string $name, int $size, bool $more): string {
        $this->tabs->place($m, $at);
        if (preg_match(self::ASK, $ask) !== 1) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        if ($size > self::FILE_MAX) {
            throw new AppChatError(AppChatError::FILE);
        }
        return json_encode(['profile' => $at->profile, 'id' => $at->id, 'ask' => $ask, 'name' => mb_strcut($name, 0, 200), 'size' => $size, 'more' => $more], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /** The size an upload announced; null — not a ticket of an upload. */
    public static function announced(string $carried): ?int {
        /** @var mixed $size */
        $size = self::carried($carried)['size'] ?? null;
        return is_int($size) && $size >= 0 && $size <= self::FILE_MAX ? $size : null;
    }

    /**
     * The bytes of an announced file, passed to the page as they come; the right is asked again.
     *
     * @return bool false — the page does not wait for it any more
     * @throws AppChatError not_found
     */
    public function receive(Member $m, string $context, string $carried, ReadableStream $body): bool {
        $file = self::carried($carried);
        $at = self::addressOf($context, $file);
        $profile = $this->tabs->place($m, $at);
        try {
            $this->browser->give([
                'profile' => $profile, 'id' => $at->id, 'who' => self::nameOf($m), 'ask' => self::text($file, 'ask'),
                'name' => self::text($file, 'name'), 'more' => ($file['more'] ?? false) === true ? '1' : '0',
            ], $body, self::announced($carried) ?? 0, new TimeoutCancellation(self::FILE_TIMEOUT));
        } catch (RuntimeException) {
            return false;
        }
        $this->count($m, $at, 'file', 1);
        return true;
    }

    /**
     * What a ticket of a download carries: the file this tab downloaded.
     *
     * @throws AppChatError not_found
     */
    public function saved(Member $m, TabAddress $at, string $guid): string {
        $this->tabs->place($m, $at);
        if (preg_match('/^[A-Za-z0-9-]{1,64}$/D', $guid) !== 1) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return json_encode(['profile' => $at->profile, 'id' => $at->id, 'guid' => $guid], JSON_THROW_ON_ERROR);
    }

    /**
     * The bytes of a file the tab downloaded; the right is asked again. The file stays for the agent.
     *
     * @return array{name: string, body: ReadableStream}|null null — it is not there any more
     * @throws AppChatError not_found
     */
    public function fetch(Member $m, string $context, string $carried): ?array {
        $file = self::carried($carried);
        $at = self::addressOf($context, $file);
        $profile = $this->tabs->place($m, $at);
        try {
            $got = $this->browser->take(['profile' => $profile, 'id' => $at->id, 'who' => self::nameOf($m), 'guid' => self::text($file, 'guid')], new TimeoutCancellation(self::FILE_TIMEOUT));
        } catch (RuntimeException) {
            return null;
        }
        $this->count($m, $at, 'save', 1);
        return $got;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{ok: bool, text: string}
     * @throws AppChatError not_found — no such tab the member may act in
     */
    private function send(Member $m, TabAddress $at, string $kind, #[SensitiveParameter] array $body, int $events = 1): array {
        $profile = $this->tabs->place($m, $at);
        try {
            $this->browser->call('tabs/' . $kind, ['profile' => $profile, 'id' => $at->id, 'who' => self::nameOf($m)] + $body, new TimeoutCancellation(self::TIMEOUT));
        } catch (RuntimeException $e) {
            return ['ok' => false, 'text' => self::why($e)];
        }
        $this->count($m, $at, $kind, $events);
        // the list shows the address and the windows of a tab; typing changes neither
        if ($kind !== 'input' && $this->changed !== null) {
            ($this->changed)($at->context);
        }
        return ['ok' => true, 'text' => ''];
    }

    /** One line of the log for the actions of a member in a tab within a minute: who, where and how many. */
    private function count(Member $m, TabAddress $at, string $kind, int $events): void {
        $key = $m->id . ' ' . $at->context . ' ' . $at->id;
        $told = $this->acted[$key] ?? null;
        if ($told === null) {
            $told = ['member' => $m->id, 'context' => $at->context, 'tab' => $at->id, 'events' => 0, 'kinds' => []];
            EventLoop::unreference(EventLoop::delay(self::LOG_EVERY, function () use ($key): void {
                $told = $this->acted[$key] ?? null;
                unset($this->acted[$key]);
                if ($told !== null) {
                    $this->logger->info('A member acted in a browser tab', ['kinds' => array_keys($told['kinds'])] + $told);
                }
            }));
        }
        $told['events'] += $events;
        $told['kinds'][$kind] = true;
        $this->acted[$key] = $told;
    }

    /** What a person is told when the browser refused; its own words are for the model. */
    private static function why(Throwable $e): string {
        return match ($e instanceof BrowserRefused ? $e->status : 0) {
            404 => t('app.browser_tabs.gone'),
            403 => t('app.browser_tabs.address'),
            429 => t('app.browser_tabs.busy'),
            default => t('app.browser_tabs.failed'),
        };
    }

    private static function nameOf(Member $m): string {
        return trim($m->displayName ?? '') === '' ? '#' . $m->id : (string) $m->displayName;
    }

    /** @return array<array-key, mixed> */
    private static function carried(string $carried): array {
        /** @var mixed $file */
        $file = json_decode($carried, true, 4);
        return is_array($file) ? $file : [];
    }

    /** @param array<array-key, mixed> $file */
    private static function addressOf(string $context, array $file): TabAddress {
        return new TabAddress($context, self::text($file, 'profile'), self::text($file, 'id'));
    }

    /** @param array<array-key, mixed> $file */
    private static function text(array $file, string $key): string {
        /** @var mixed $value */
        $value = $file[$key] ?? null;
        return is_string($value) ? $value : '';
    }
}
