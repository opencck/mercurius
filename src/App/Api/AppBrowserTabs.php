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
 * The tabs of the browser profile of a context for the client app: the member's own profile, or the profile of a
 * project (that of its owner — the one the jobs and the members of the project use). Each tab tells whose it is (a
 * chat, a job, a daemon), whether it waits for a person and how long it stands idle. Who manages the context may close
 * a tab or release the tabs of its holder; the shared context has no profile of its own.
 *
 * spec: brief/client-app.md#задания-и-службы-в-приложении
 * spec: brief/internet.md#вкладки-браузера
 */
final class AppBrowserTabs {
    public const ACTIONS = ['close', 'release'];
    private const PROFILE = 'main';
    private const TIMEOUT = 20;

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
        foreach ($this->tabs($profile) as $tab) {
            $items[] = [
                'id' => self::str($tab, 'id', 80),
                'name' => self::str($tab, 'name', 80),
                'holder' => self::str($tab, 'holder', 100),
                'handoff' => self::str($tab, 'mark', 20) !== '',
                'idleMinutes' => is_int($tab['idleMinutes'] ?? null) ? $tab['idleMinutes'] : 0,
                'url' => SecretMasker::mask(self::str($tab, 'url', 400)),
                'title' => SecretMasker::mask(self::str($tab, 'title', 200)),
                'actions' => $may ? self::ACTIONS : [],
            ];
        }
        return ['context' => $context, 'items' => $items, 'note' => ''];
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
        foreach ($this->tabs($profile) as $tab) {
            if (($tab['id'] ?? null) === $id) {
                $found = $tab;
            }
        }
        if ($found === null) {
            throw new AppChatError(AppChatError::NOT_FOUND);
        }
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

    /** @return list<array<array-key, mixed>> */
    private function tabs(string $profile): array {
        try {
            $list = $this->browser->call('tabs', ['profile' => $profile, 'holders' => [], 'all' => true], new TimeoutCancellation(self::TIMEOUT));
        } catch (Throwable) {
            return [];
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
