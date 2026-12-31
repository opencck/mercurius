<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Amp\TimeoutCancellation;
use Closure;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Browser\BrowserClient;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The tabs of the browser profiles of a context for the client app: the member's own profiles, or those of a project
 * (they are its owner's — the ones the jobs and the members of the project use). Each tab tells whose it is (a chat, a
 * job, a daemon), what the agent did in it, whether it waits for a person and how long it stands idle. Who manages the
 * context may watch the page, close a tab or release the tabs of its holder; the shared context has no profile of its own.
 *
 * spec: brief/internet.md#просмотр-вкладки
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 * spec: brief/internet.md#вкладки-браузера
 */
final class AppBrowserTabs {
    public const ACTIONS = ['close', 'release'];
    private const PROFILE = 'main';
    private const TIMEOUT = 20;
    private const NAME = '/^[a-z0-9][a-z0-9_-]{0,31}$/D';
    /** a frame of the socket holds a megabyte */
    private const JPEG_MAX = 900_000;

    /**
     * @param Closure(Member, string): bool $sees whether a member sees a context
     * @param Closure(Member, string): bool $manages whether a member manages a context
     * @param Closure(int): ?int $profileOwner whose profiles a project uses: its owner, else the owner of the agent
     */
    public function __construct(
        private readonly BrowserClient $browser,
        private readonly Closure $sees,
        private readonly Closure $manages,
        private readonly Closure $profileOwner,
        /** @var (Closure(string): void)|null told the context whose tabs were closed or released */
        private readonly ?Closure $changed = null,
        /** @var (Closure(Member, string): string)|null what a holder is called, as far as the member may know it */
        private readonly ?Closure $called = null,
    ) {}

    /**
     * @return array{context: string, items: list<array<string, mixed>>, note: string}
     * @throws AppChatError not_found — a context the member does not see
     */
    public function list(Member $m, string $context): array {
        $profile = $this->profileOf($m, $context);
        if ($profile === null) {
            return ['context' => $context, 'items' => [], 'note' => t('app.browser_tabs.no_profile')];
        }
        $may = ($this->manages)($m, $context);
        $items = [];
        $tabs = $this->tabs($profile);
        foreach ($tabs ?? [] as $tab) {
            $holder = self::str($tab, 'holder', 100);
            $items[] = [
                'id' => self::str($tab, 'id', 80),
                'name' => self::str($tab, 'name', 80),
                'holder' => $holder,
                'who' => $this->called === null ? '' : mb_substr(($this->called)($m, $holder), 0, 200),
                'profile' => self::str($tab, 'profile', 32),
                // the page of a sign-in shows more than its address: only who may act there sees it
                'watch' => $may,
                'steps' => self::steps($tab),
                'windows' => is_int($tab['windows'] ?? null) ? $tab['windows'] : 1,
                'handoff' => self::str($tab, 'mark', 20) !== '',
                'idleMinutes' => is_int($tab['idleMinutes'] ?? null) ? $tab['idleMinutes'] : 0,
                'url' => SecretMasker::mask(self::str($tab, 'url', 400)),
                'title' => SecretMasker::mask(self::str($tab, 'title', 200)),
                'actions' => $may ? self::ACTIONS : [],
            ];
        }
        return ['context' => $context, 'items' => $items, 'note' => $tabs === null ? t('app.browser_tabs.failed') : ''];
    }

    /**
     * The path of the profile of a tab the member may watch and act in: who manages the context. Whether there is such
     * a tab in it the browser says.
     *
     * spec: brief/internet.md#управление-вкладкой
     *
     * @throws AppChatError not_found — one answer for a tab of someone else and for none
     */
    public function place(Member $m, TabAddress $at): string {
        $own = $this->profileOf($m, $at->context);
        if ($own === null || !($this->manages)($m, $at->context) || preg_match(self::NAME, $at->profile) !== 1 || preg_match('/^[a-z0-9]{1,16}$/D', $at->id) !== 1) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        return self::beside($own, $at->profile);
    }

    /**
     * How a tab looks now, as a JPEG in base64; `$small` — for a line of the list. Watching neither moves the page nor
     * counts as work in it.
     *
     * spec: brief/internet.md#просмотр-вкладки
     *
     * @return array{jpeg: ?string, url: string} null — the page does not draw now
     * @throws AppChatError not_found — no such tab the member may watch
     */
    public function shot(Member $m, string $context, string $profile, string $id, bool $small): array {
        $path = $this->place($m, new TabAddress($context, $profile, $id));
        try {
            $got = $this->browser->call('tabs/shot', ['profile' => $path, 'id' => $id, 'width' => $small ? 480 : 1280], new TimeoutCancellation(self::TIMEOUT));
        } catch (Throwable) {
            return ['jpeg' => null, 'url' => ''];
        }
        $jpeg = self::str($got, 'jpeg', self::JPEG_MAX + 1);
        return [
            'jpeg' => $jpeg !== '' && strlen($jpeg) <= self::JPEG_MAX && preg_match('~^[A-Za-z0-9+/]+={0,2}$~D', $jpeg) === 1 ? $jpeg : null,
            'url' => SecretMasker::mask(self::str($got, 'url', 400)),
        ];
    }

    /**
     * What was done in a tab, the last calls, oldest first; `human` — a person acted, `who` and `acts` say who and how.
     *
     * @param array<array-key, mixed> $tab
     * @return list<array{op: string, ago: int, host: string, state: string, who?: string, acts?: list<string>}>
     */
    private static function steps(array $tab): array {
        $out = [];
        /** @var mixed $steps */
        $steps = $tab['steps'] ?? null;
        /** @var mixed $step */
        foreach (is_array($steps) ? array_slice($steps, -20) : [] as $step) {
            $op = is_array($step) ? self::str($step, 'op', 20) : '';
            if (is_array($step) && preg_match('/^[a-z]+$/D', $op) === 1) {
                $state = self::str($step, 'state', 10);
                /** @var mixed $ago */
                $ago = $step['ago'] ?? null;
                /** @var mixed $acts */
                $acts = $step['acts'] ?? null;
                $out[] = [
                    'op' => $op,
                    'ago' => is_int($ago) ? $ago : 0,
                    'host' => self::str($step, 'host', 253),
                    'state' => in_array($state, ['running', 'failed'], true) ? $state : 'done',
                ] + ($op !== 'human' ? [] : [
                    'who' => self::str($step, 'who', 80),
                    'acts' => array_values(array_filter(is_array($acts) ? array_slice($acts, 0, 12) : [], static fn(mixed $a): bool => is_string($a) && preg_match('/^[a-z]{1,20}$/D', $a) === 1)),
                ]);
            }
        }
        return $out;
    }

    /** The path of another profile of the same set. */
    private static function beside(string $path, string $name): string {
        return substr($path, 0, (int) strrpos($path, '/') + 1) . $name;
    }

    /**
     * @return array{ok: bool, text: string}
     * @throws AppChatError not_found — no such tab the member may act on
     */
    public function act(Member $m, string $context, string $id, string $action): array {
        $profile = $this->profileOf($m, $context);
        if ($profile === null || !in_array($action, self::ACTIONS, true) || !($this->manages)($m, $context)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $found = null;
        foreach ($this->tabs($profile) ?? [] as $tab) {
            if (($tab['id'] ?? null) === $id) {
                $found = $tab;
            }
        }
        if ($found === null) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        $name = self::str($found, 'profile', 32);
        $profile = preg_match(self::NAME, $name) === 1 ? self::beside($profile, $name) : $profile;
        try {
            if ($action === 'close') {
                $this->browser->call('tabs/act', ['profile' => $profile, 'op' => 'close', 'id' => $id], new TimeoutCancellation(self::TIMEOUT));
                $this->changed !== null && ($this->changed)($context);
                return ['ok' => true, 'text' => sprintf(t('tool.browser.tab_closed'), self::str($found, 'name', 80))];
            }
            $data = $this->browser->call('tabs/act', ['profile' => $profile, 'op' => 'release', 'holder' => self::str($found, 'holder', 100)], new TimeoutCancellation(self::TIMEOUT));
            $this->changed !== null && ($this->changed)($context);
            /** @var mixed $count */
            $count = $data['count'] ?? null;
            return ['ok' => true, 'text' => sprintf(t('tool.browser.tabs_released'), is_int($count) ? $count : 0)];
        } catch (Throwable) {
            return ['ok' => false, 'text' => t('app.browser_tabs.failed')];
        }
    }

    /** The path of the profile of a context, or null — none (the shared context). */
    private function profileOf(Member $m, string $context): ?string {
        if (preg_match('/^(member|project):(\d{1,10})$|^global$/D', $context) !== 1 || !($this->sees)($m, $context)) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
        if (preg_match('/^(member|project):(\d{1,10})$/D', $context, $p) !== 1) {
            return null;
        }
        if ($p[1] === 'member') {
            return 'p' . $p[2] . '/' . self::PROFILE;
        }
        $holder = ($this->profileOwner)((int) $p[2]);
        return $holder === null ? null : 'p' . $holder . '/projects/' . $p[2] . '/' . self::PROFILE;
    }

    /** @return list<array<array-key, mixed>>|null the tabs of every open profile of the set; null — the browser did not answer */
    private function tabs(string $profile): ?array {
        try {
            $list = $this->browser->call('tabs', ['profile' => $profile, 'all' => true, 'set' => true], new TimeoutCancellation(self::TIMEOUT));
        } catch (Throwable) {
            return null;
        }
        /** @var mixed $tabs */
        $tabs = $list['tabs'] ?? null;
        return is_array($tabs) ? array_values(array_filter($tabs, 'is_array')) : [];
    }

    /** @param array<array-key, mixed> $row */
    private static function str(array $row, string $key, int $max): string {
        /** @var mixed $value */
        $value = $row[$key] ?? null;
        return is_string($value) ? mb_substr($value, 0, $max) : '';
    }
}
