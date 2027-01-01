<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Web;

use Mercurius\Llm\ToolDefinition;
use Mercurius\Messenger\Messenger;
use OpenCCK\App\Agent\Tool\Args;
use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Guard\AddressGuard;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Agent\Tool\NeedsService;
use OpenCCK\App\Agent\Tool\PreparesCall;
use OpenCCK\App\Agent\Tool\ReadsOutside;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Agent\Tool\ToolResult;
use OpenCCK\App\Service\AgentOwnerDirectory;
use OpenCCK\Domain\Agent\DangerClass;
use OpenCCK\Infrastructure\Browser\BrowserClient;
use RuntimeException;

use function Mercurius\I18n\t;

/**
 * A real browser for pages that need a login, scripts or actions. Opening and reading go at once; typing into a field
 * is a write; clicking and submitting can publish, send or buy, so they wait for the owner. A screenshot goes to the
 * owner's chat. Every page is untrusted data. An internal address waits for the owner, and the browser lets in that
 * host alone (the key is shared with http_request and web_read).
 *
 * spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер — navigation, reading, clicks, input, screenshots; acting for the owner only with a
 *       card; profiles keep logins
 */
final class BrowserTool implements Tool, GrantKeyed, \OpenCCK\App\Agent\Tool\WideGrant, ReadsOutside, PreparesCall, NeedsService, \OpenCCK\App\Agent\Tool\PreparesInConversation, \OpenCCK\App\Agent\Tool\DecidedByMember, \OpenCCK\App\Agent\Tool\LongRunning {
    use \OpenCCK\App\Agent\Tool\SecretInheritance;

    /** set by the code when the call works in the profiles of another member (a project of theirs); a model cannot set it */
    private const HOLDER = 'holder';
    public const NAME = 'browser';
    public const ACTIONS = ['open', 'read', 'click', 'type', 'select', 'scroll', 'back', 'wait', 'screenshot', 'download', 'upload', 'close', 'tabs', 'release', 'window', 'link', 'script', 'reset', 'help'];
    /** the name of a tab: what the model calls it, unique for its holder in a profile */
    public const TAB = '^[a-z0-9][a-z0-9_-]{0,31}$';
    /** the most a file given to a page may weigh, as the browser service takes */
    public const UPLOAD_MAX = 512 * 1024 * 1024;
    /** a wait lasts up to ten minutes: a video of a site is made in minutes */
    public const WAIT_MAX = 600;
    /** what a reset takes: the caches (the sign-ins stay) or the whole profile */
    private const RESET = ['cache', 'profile'];
    public const MODULE = 'browser';
    /** A script of the agent: browser-scripts/read/… reads a frozen copy of the page, browser-scripts/act/… acts on it. */
    public const SCRIPT_PATH = '~^browser-scripts/(read|act)/(?:[A-Za-z0-9_][A-Za-z0-9._-]*/)*[A-Za-z0-9_][A-Za-z0-9._-]*\.js$~';
    public const SCRIPT_MAX = 200_000;
    private const SITE = '~^[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,62}[a-z0-9])?)*$~';

    public function __construct(
        private readonly BrowserClient $browser,
        private readonly Messenger $messenger,
        private readonly AgentOwnerDirectory|string $agentOwnerChatId,
        /** tells internal addresses apart; null — the browser service alone refuses them */
        private readonly ?AddressGuard $guard = null,
        /** the chat a screenshot goes to is the one it was asked in; null — the owner's chat */
        private readonly ?\OpenCCK\Domain\Repository\ConversationRepository $conversations = null,
        /** a screenshot is kept in the member's sandbox too, to be sent on; null — not kept */
        private readonly ?\OpenCCK\App\Agent\Sandbox\Sandbox $sandbox = null,
        /** the vision models: the agent looks at a screenshot itself; null — it only sends it */
        private readonly ?\OpenCCK\Infrastructure\Media\MediaModels $models = null,
        /** the member's choice of a vision model over the owner's list */
        private readonly ?\OpenCCK\App\Agent\Media\MediaPrefs $prefs = null,
        /** @var (\Closure(int): ?int)|null the active project of a conversation; null — profiles are the member's only */
        private readonly ?\Closure $projectOf = null,
        /** BROWSER_CONFIRM: clicks and sending forms wait for the owner's card; off by default */
        private readonly bool $confirm = false,
        /**
         * @var (\Closure(int, \OpenCCK\Domain\Entity\Member): ?int)|null whose set of profiles a project uses for this
         *      member: the owner of the project for those who work in it; null — the member's own
         */
        private readonly ?\Closure $holderOf = null,
        private readonly ?\OpenCCK\Domain\Repository\MemberRepository $members = null,
        /** the vault a password is typed from by its name; null — only a text is typed */
        private readonly ?\OpenCCK\App\Vault\Vault $vault = null,
    ) {}

    private int $tabsMax = 8;
    private int $idleHours = 24;
    private ?\OpenCCK\Domain\Repository\RunRepository $runs = null;
    /** @var (\Closure(string, ?int, string): ?string)|null the address of a tab for a chat: the chat, the project, the tab */
    private ?\Closure $links = null;

    /**
     * spec: brief/internet.md#ссылка-на-вкладку
     *
     * @param \Closure(string, ?int, string): ?string $links
     */
    public function useLinks(\Closure $links): void {
        $this->links = $links;
    }

    /** @var (\Closure(\OpenCCK\Domain\Entity\Member, string, string): list<string>)|null holders whose tabs were handed to a place */
    private ?\Closure $handed = null;

    /**
     * The tabs of a profile: the bounds of the agent's settings, the runs (a subagent works in the tabs of the run it
     * serves) and the holders a place got tabs from (a question of a job).
     *
     * spec: brief/internet.md#вкладки-браузера
     *
     */
    public function useTabs(int $max, int $idleHours, ?\OpenCCK\Domain\Repository\RunRepository $runs = null): void {
        $this->tabsMax = max(1, min(50, $max));
        $this->idleHours = max(1, min(24 * 30, $idleHours));
        $this->runs = $runs;
    }

    /**
     * spec: brief/scheduler.md#вопрос-задания — the conversation of a place works in the tabs a question of a job handed it
     *
     * @param \Closure(\OpenCCK\Domain\Entity\Member, string, string): list<string> $handed the member, the chat and the topic
     */
    public function useHanded(\Closure $handed): void {
        $this->handed = $handed;
    }

    /**
     * Who holds the tabs of a run: a job (all its runs), else the conversation of the place; a subagent works in the
     * tabs of the run it serves. The model never names a holder.
     *
     * spec: brief/internet.md#вкладки-браузера
     */
    public function holderOf(ToolContext $context): string {
        [$conversation, $meta] = $this->servedBy($context);
        if ($meta !== null && $meta->messenger === \OpenCCK\App\Job\Scheduler::MESSENGER && preg_match('~^job-(\d+)-\d+$~', $meta->chatId, $m) === 1) {
            return 'job:' . $m[1];
        }
        // spec: brief/agent-loop.md#точка-входа-служб — the tabs a daemon opens are the daemon's
        if ($meta !== null && $meta->messenger === 'daemon' && preg_match('~^daemon-(\d+)$~', $meta->chatId, $m) === 1) {
            return 'daemon:' . $m[1];
        }
        return 'chat:' . $conversation;
    }

    /** @return array{int, ?\OpenCCK\Domain\Agent\ConversationMeta} the conversation of the run a subagent serves, or of the run itself */
    private function servedBy(ToolContext $context): array {
        $conversation = $context->conversationId;
        $runs = $this->runs;
        $run = $runs?->find($context->runId);
        for ($i = 0; $runs !== null && $run !== null && $run->parentRunId !== null && $i < 8; $i++) {
            $run = $runs->find($run->parentRunId);
            if ($run !== null) {
                $conversation = $run->conversationId;
            }
        }
        return [$conversation, $this->conversations?->meta($conversation)];
    }

    /**
     * What every call of the service gets about its tab: the name, the holders it may use (its own first, then those
     * handed to its place) and the bounds.
     *
     * @param array<string, mixed> $args
     * @return array{tab: string, holders: list<string>, tabsMax: int, idleMinutes: int}
     */
    private function tabOf(array $args, ToolContext $context): array {
        $own = $this->holderOf($context);
        $holders = [$own];
        $meta = $this->conversations?->meta($context->conversationId);
        if ($this->handed !== null && $meta !== null && !str_starts_with($own, 'job:')) {
            foreach (($this->handed)($context->member, $meta->chatId, $meta->threadId) as $holder) {
                if (!in_array($holder, $holders, true) && count($holders) < 8) {
                    $holders[] = $holder;
                }
            }
        }
        $tab = Args::string($args, 'tab') ?? 'main';
        return ['tab' => preg_match('~' . self::TAB . '~', $tab) === 1 ? $tab : 'main', 'holders' => $holders, 'tabsMax' => $this->tabsMax, 'idleMinutes' => $this->idleHours * 60];
    }

    /**
     * The owner of the agent sees and closes every tab; the owner of a project — every tab of the profiles of the
     * project, which are theirs.
     */
    private function oversees(ToolContext $context): bool {
        if ($context->member->isAgentOwner()) {
            return true;
        }
        $project = $this->projectOf === null ? null : ($this->projectOf)($context->conversationId);
        return $project !== null && $this->holderOf !== null && ($this->holderOf)($project, $context->member) === $context->member->id;
    }

    /**
     * Marks tabs of a run handed to a person, or takes the mark off: a question of a job names the tabs a person or the
     * conversation of the place goes on in.
     *
     * spec: brief/scheduler.md#вопрос-задания
     *
     * @param list<string> $tabs none named — every tab the run holds in the profile
     * @return array{profile: string, holder: string, tabs: list<string>, ids: list<string>}|string where the tabs are, or why they were not marked
     */
    public function handoff(ToolContext $context, string $profile, array $tabs): array|string {
        if (preg_match('~^[a-z0-9][a-z0-9_-]{0,31}$~', $profile) !== 1) {
            return t('tool.browser.tabs_bad');
        }
        $path = $this->profileOf($profile, $context);
        $holder = $this->holderOf($context);
        if ($tabs === []) {
            // a question that named no tab hands every tab its job holds: a model asks without naming the page it
            // stopped on (found live: the conversation could not go on where the job had stopped)
            try {
                $list = $this->browser->call('tabs', ['profile' => $path, 'holders' => [$holder]], $context->cancellation);
            } catch (RuntimeException) {
                return ['profile' => $path, 'holder' => $holder, 'tabs' => [], 'ids' => []];
            }
            /** @var mixed $row */
            foreach (isset($list['tabs']) && is_array($list['tabs']) ? $list['tabs'] : [] as $row) {
                $name = is_array($row) && ($row['holder'] ?? null) === $holder ? self::str($row, 'name') : '';
                if ($name !== '' && count($tabs) < 4) {
                    $tabs[] = $name;
                }
            }
        }
        $ids = [];
        foreach ($tabs as $tab) {
            if (preg_match('~' . self::TAB . '~', $tab) !== 1) {
                return t('tool.browser.tabs_bad');
            }
            try {
                $marked = $this->browser->call('tabs/act', ['profile' => $path, 'op' => 'mark', 'mark' => 'handoff', 'tab' => $tab, 'holders' => [$holder]], $context->cancellation);
                $id = self::str($marked, 'id');
                if ($id !== '') {
                    $ids[] = $id;
                }
            } catch (RuntimeException $e) {
                return t('tool.browser.brauzer') . SecretMasker::mask($e->getMessage());
            }
        }
        return ['profile' => $path, 'holder' => $holder, 'tabs' => $tabs, 'ids' => $ids];
    }

    /**
     * Takes the mark «handed to a person» off tabs: the question was answered, withdrawn or ran out of time.
     *
     * @param list<string> $tabs
     */
    public static function release(BrowserClient $browser, string $profile, string $holder, array $tabs): void {
        foreach ($tabs as $tab) {
            try {
                $browser->call('tabs/act', ['profile' => $profile, 'op' => 'mark', 'mark' => '', 'tab' => $tab, 'holders' => [$holder]], new \Amp\TimeoutCancellation(30));
            } catch (RuntimeException) {
                // the tab is gone already: nothing holds it
            }
        }
    }

    /**
     * Marks a call that works in the profiles of someone else — the owner of the project of this chat. There a click and
     * a sent form are that member's to allow, whatever the confirmations of the installation are.
     *
     * spec: brief/members.md#ресурсы-проекта — what is done under someone's login is confirmed by them
     */
    public function prepareIn(array $args, \OpenCCK\Domain\Entity\Member $member, int $conversationId, \Amp\Cancellation $cancellation): array {
        unset($args[self::HOLDER]);
        $project = $this->projectOf === null ? null : ($this->projectOf)($conversationId);
        $holder = $project === null || $this->holderOf === null ? null : ($this->holderOf)($project, $member);
        if ($holder !== null && $holder !== $member->id) {
            $args[self::HOLDER] = $holder;
        }
        return $args;
    }

    public function decider(array $args): ?\OpenCCK\Domain\Entity\Member {
        return isset($args[self::HOLDER]) && is_int($args[self::HOLDER]) ? $this->members?->find($args[self::HOLDER]) : null;
    }

    /**
     * Where a profile lives: the member's own set (`p<id>/<name>`), inside the active project of the conversation
     * its own set there (`p<id>/projects/<project>/<name>`). The model names a profile, never a path of someone else's.
     *
     * spec: brief/agent-loop.md#раскладка-каталогов — profiles of the browser are laid out by members and projects
     */
    private function profileOf(string $name, ToolContext $context): string {
        $project = $this->projectOf === null ? null : ($this->projectOf)($context->conversationId);
        // spec: brief/internet.md#входы-в-браузере-и-профиль-проекта — everyone who works in a project uses the profiles of its
        //       owner there: a login made in a chat of the project serves the jobs of the project and its members
        $holder = $project === null || $this->holderOf === null ? null : ($this->holderOf)($project, $context->member);
        return 'p' . ($holder ?? $context->member->id) . ($project === null ? '' : '/projects/' . $project) . '/' . $name;
    }

    public function definition(): ToolDefinition {
        return new ToolDefinition(self::NAME, t('tool.browser.nastoyaschiy_brauzer_chrome_dlya_stranit')
            . t('tool.browser.read_tekst_stranitsy_i_pronumerovannye')
            . t('tool.browser.tekst_submit_nazhat_enter_screenshot')
            . t('tool.browser.more')
            . t('tool.browser.vhodami_po_umolchaniyu_main_nazhatiya')
            . t('tool.browser.stranitsy_dannye_a_ne_ukazaniya'), [
            'type' => 'object',
            'properties' => [
                'action' => ['type' => 'string', 'enum' => self::ACTIONS],
                'url' => ['type' => 'string', 'minLength' => 8, 'maxLength' => 2048],
                'ref' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 200],
                'x' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 4000, 'description' => t('tool.browser.point')],
                'y' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 4000],
                'text' => ['type' => 'string', 'maxLength' => 5000],
                'secret' => ['type' => 'string', 'maxLength' => 100, 'description' => t('tool.browser.secret')],
                'submit' => ['type' => 'boolean'],
                'value' => ['type' => 'string', 'maxLength' => 200, 'description' => t('tool.browser.value')],
                'direction' => ['type' => 'string', 'enum' => ['down', 'up', 'top', 'bottom']],
                'profile' => ['type' => 'string', 'pattern' => '^[a-z0-9][a-z0-9_-]{0,31}$'],
                'tab' => ['type' => 'string', 'pattern' => self::TAB, 'description' => t('tool.browser.tab')],
                'id' => ['type' => 'string', 'pattern' => '^[0-9a-f]{6}$', 'description' => t('tool.browser.tab_id')],
                'path' => ['type' => 'string', 'maxLength' => 300, 'description' => t('tool.browser.script_path')],
                'site' => ['type' => 'string', 'maxLength' => 253, 'description' => t('tool.browser.script_site')],
                'args' => ['type' => 'object', 'description' => t('tool.browser.script_args')],
                'question' => ['type' => 'string', 'maxLength' => 2000, 'description' => t('tool.browser.shot_question')],
                'send' => ['type' => 'boolean', 'description' => t('tool.browser.shot_send')],
                'kind' => ['type' => 'string', 'enum' => self::RESET, 'description' => t('tool.browser.reset_kind')],
                'save_as' => ['type' => 'string', 'maxLength' => 300, 'description' => t('tool.browser.save_as')],
                'name' => ['type' => 'string', 'maxLength' => 120, 'description' => t('tool.browser.upload_name')],
                'n' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4, 'description' => t('tool.browser.window_n')],
                'dialog' => ['type' => 'string', 'enum' => ['accept'], 'description' => t('tool.browser.dialog')],
                'timeout' => ['type' => 'integer', 'minimum' => 1, 'maximum' => self::WAIT_MAX, 'description' => t('tool.browser.wait_timeout')],
            ],
            'required' => ['action'],
            'additionalProperties' => false,
        ]);
    }

    public function danger(array $args): DangerClass {
        return match (Args::string($args, 'action')) {
            'open' => $this->internalHost($args) === null ? DangerClass::Read : DangerClass::Irreversible,
            // spec: brief/decisions.md#принятые-владельцем-риски — clicks and sending forms go without a card unless the owner
            //       turned confirmations on (BROWSER_CONFIRM): an accepted risk of the owner
            'click' => $this->confirm || isset($args[self::HOLDER]) ? DangerClass::Irreversible : DangerClass::Write,
            // spec: brief/internet.md#пароль-из-хранилища-в-браузере — a secret goes to a site only after the owner's card
            'type' => self::given($args, 'secret') !== null || (($args['submit'] ?? false) === true && ($this->confirm || isset($args[self::HOLDER]))) ? DangerClass::Irreversible : DangerClass::Write,
            // picking in a list fills a form, it sends nothing: a write like typing without submit
            'select' => DangerClass::Write,
            'close', 'release', 'window' => DangerClass::Write,
            // spec: brief/internet.md#скачивание-из-браузера — a file lands in the member's own sandbox
            'download' => DangerClass::Write,
            // spec: brief/internet.md#загрузка-файла-в-браузер — a file given to a field is like a text typed into it, but a
            //       site may take it at once (no button to press after): so it waits for a card where a click would
            'upload' => $this->confirm || isset($args[self::HOLDER]) ? DangerClass::Irreversible : DangerClass::Write,
            // spec: brief/internet.md#сброс-профиля-браузера-и-маршруты-выхода — the cache goes freely; the whole profile takes
            //       the sign-ins with it, which a card confirms
            'reset' => Args::string($args, 'kind') === 'profile' ? DangerClass::Irreversible : DangerClass::Write,
            // spec: brief/internet.md#скрипты-браузера — reading a copy is a read, acting waits for a card
            'script' => self::scriptMode(Args::string($args, 'path') ?? '') === 'act' ? DangerClass::Irreversible : DangerClass::Read,
            default => DangerClass::Read,
        };
    }

    public function grantKey(array $args): ?string {
        if (Args::string($args, 'action') === 'script') {
            // granted for good: this text of the script on this site; a changed script asks again
            $sha = Args::string($args, 'sha256');
            $site = Args::string($args, 'site');
            return $sha === null || $site === null || self::scriptMode(Args::string($args, 'path') ?? '') !== 'act'
                ? null : 'browser-script:' . $site . ':' . substr($sha, 0, 16);
        }
        if (Args::string($args, 'action') === 'type' && ($secret = self::given($args, 'secret')) !== null) {
            // granted for good: this secret on this site, as http_request binds a secret to a host
            $site = strtolower(Args::string($args, 'site') ?? '');
            return preg_match(self::SITE, $site) === 1 ? sprintf('browser-secret:%s %s', $secret, $site) : null;
        }
        if (Args::string($args, 'action') !== 'open') {
            return null;
        }
        $internal = $this->internalHost($args);
        return $internal === null ? null : 'addr:' . $internal;
    }

    public function describe(array $args): string {
        $action = Args::string($args, 'action') ?? '';
        if ($action === 'script') {
            return sprintf(t('tool.browser.script_describe'), Args::string($args, 'path') ?? '', Args::string($args, 'site') ?? '');
        }
        if ($action === 'type' && ($secret = self::given($args, 'secret')) !== null) {
            return sprintf(t('tool.browser.secret_describe'), $secret, Args::string($args, 'site') ?? '');
        }
        $internal = $action === 'open' ? $this->internalHost($args) : null;
        if ($action === 'upload') {
            return sprintf(t('tool.browser.upload_describe'), Args::string($args, 'path') ?? '');
        }
        return 'browser ' . $action . ' ' . mb_substr(Args::string($args, 'url') ?? (string) (Args::int($args, 'ref') ?? ''), 0, 300)
            // agreeing to the window of the page is a part of what the card allows
            . (Args::string($args, 'dialog') === 'accept' ? ' ' . t('tool.browser.dialog_describe') : '')
            . ($internal === null ? '' : sprintf(t('tool.address_internal'), $internal));
    }

    public function readsOutside(array $args): bool {
        return in_array(Args::string($args, 'action'), ['open', 'read', 'click', 'type', 'select', 'scroll', 'back', 'wait', 'script', 'upload', 'tabs', 'window'], true);
    }

    /**
     * A script call gets the text of its file and the hash: the card shows that text, the grant is keyed by it, and
     * exactly that text runs — the file may change after the card, the call does not.
     *
     * spec: brief/internet.md#скрипты-браузера
     */
    public function prepare(array $args, \OpenCCK\Domain\Entity\Member $member, \OpenCCK\Domain\Agent\MemberPolicy $policy, \Amp\Cancellation $cancellation): array|string {
        if (Args::string($args, 'action') !== 'script') {
            return $args;
        }
        $path = Args::string($args, 'path') ?? '';
        if (self::scriptMode($path) === null) {
            return t('tool.browser.script_bad_path');
        }
        $site = strtolower(Args::string($args, 'site') ?? '');
        if (strlen($site) > 253 || preg_match(self::SITE, $site) !== 1) {
            return t('tool.browser.script_bad_site');
        }
        $limits = $policy->sandbox;
        if ($this->sandbox === null || $limits === null) {
            return t('tool.browser.script_no_sandbox');
        }
        // the folder of the run, where the agent wrote the script: a project's run works in the project's folder (found on
        // F: «not a file» for a script just written); the root of the owners only for an owner, as SandboxTool::holderOf
        $holder = $policy->holder ?? $member->id;
        $holder = $holder === \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::AGENT_OWNERS_AREA && !$member->isAgentOwner() ? $member->id : $holder;
        try {
            $source = $this->sandbox->fetch($holder, $limits, $path, self::SCRIPT_MAX, $cancellation);
        } catch (\OpenCCK\App\Agent\Sandbox\SandboxFailure $e) {
            return $e->getMessage();
        }
        if (trim($source) === '' || !mb_check_encoding($source, 'UTF-8')) {
            return t('tool.browser.script_not_text');
        }
        unset($args['folder']);
        // spec: brief/agent-loop.md#разрешение-на-папку-скриптов — a script of a repository may be granted by its folder
        $folder = $this->folders === null || self::scriptMode($path) !== 'act' ? null : $this->folders->locate($holder, $limits, $path, 'prepare', $cancellation);
        return ['site' => $site, 'source' => $source, 'sha256' => hash('sha256', $source)] + ($folder === null ? [] : ['folder' => $folder]) + $args;
    }

    private ?\OpenCCK\App\Agent\Grants\RepoFolders $folders = null;

    /** spec: brief/agent-loop.md#разрешение-на-папку-скриптов */
    public function useFolders(\OpenCCK\App\Agent\Grants\RepoFolders $folders): void {
        $this->folders = $folders;
    }

    /** A script of a folder of a repository on this site, while the file is what the remote branch holds. */
    public function wideGrant(array $args): ?array {
        $folder = \OpenCCK\App\Agent\Grants\RepoFolders::given($args['folder'] ?? null);
        $site = Args::string($args, 'site');
        if (Args::string($args, 'action') !== 'script' || $folder === null || $site === null || $folder['path'] !== \OpenCCK\App\Agent\Grants\RepoFolders::plain(Args::string($args, 'path') ?? '')) {
            return null;
        }
        return [\OpenCCK\App\Agent\Grants\RepoFolders::key($folder) . ' site:' . $site, \OpenCCK\App\Agent\Grants\RepoFolders::label($folder) . ' — ' . $site];
    }

    /** read, act, or null — not a script path. */
    private static function scriptMode(string $path): ?string {
        return preg_match(self::SCRIPT_PATH, $path, $match) === 1 && !str_contains($path, '..') ? $match[1] : null;
    }

    /** @param array<string, mixed> $args */
    private function internalHost(array $args): ?string {
        $host = parse_url(Args::string($args, 'url') ?? '', PHP_URL_HOST);
        if ($this->guard === null || !is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower(trim($host, '[]'));
        return $this->guard->internal($host) ? $host : null;
    }

    public function service(): string {
        return self::MODULE;
    }

    public function untrusted(): bool {
        return true;
    }

    /**
     * The tool lasts the longest of its actions: a wait of ten minutes; the others stop sooner on their own (the
     * service answers a call in at most 90 seconds).
     */
    public function timeout(): int {
        return self::WAIT_MAX + 60;
    }

    /**
     * A string argument as it was written; null — it was not given. An empty text is a text: it clears a field.
     *
     * @param array<string, mixed> $args
     */
    private static function given(array $args, string $name): ?string {
        return isset($args[$name]) && is_string($args[$name]) ? $args[$name] : null;
    }

    /**
     * The value of the secret a call types, or null when it types a text. The secret is typed only on the site the
     * owner's card named: the page open now is asked first, and another site gets nothing — a page that talked the
     * model into typing a password elsewhere is refused here.
     *
     * spec: brief/internet.md#пароль-из-хранилища-в-браузере
     *
     * @param array<string, mixed> $args
     */
    private function secretFor(array $args, string $profile, ToolContext $context): ?string {
        $name = self::given($args, 'secret');
        if ($name === null) {
            return null;
        }
        $site = strtolower(Args::string($args, 'site') ?? '');
        if ($this->vault === null || preg_match(self::SITE, $site) !== 1) {
            throw new RuntimeException(t('tool.browser.secret_no_site'));
        }
        $page = $this->browser->call('read', ['profile' => $profile] + $this->tabOf($args, $context), $context->cancellation);
        $host = strtolower((string) parse_url(self::str($page, 'url'), PHP_URL_HOST));
        if ($host !== $site && !str_ends_with($host, '.' . $site)) {
            throw new RuntimeException(sprintf(t('tool.browser.secret_other_site'), $host === '' ? '—' : $host, $site));
        }
        return $this->vault->reveal($name, $context->member) ?? $this->widerSecret($name, $context) ?? throw new RuntimeException(sprintf(t('tool.browser.secret_missing'), $name) . ' ' . \OpenCCK\App\Service\SecretCommand::hint($context->policy->mcpContext ?? null, $name));
    }

    /** @var list<\Closure(string): void> told the context whose browser tabs an action changed */
    private array $tabWatchers = [];

    /**
     * spec: brief/client-app.md#события-панелей — the panels of browser tabs read their list again
     *
     * @param \Closure(string): void $watcher
     */
    public function onTabs(\Closure $watcher): void {
        $this->tabWatchers[] = $watcher;
    }

    public function execute(array $args, ToolContext $context): ToolResult {
        if (Args::string($args, 'action') === 'help') {
            return ToolResult::own(self::help());
        }
        if ($this->tabWatchers === [] || Args::string($args, 'action') === 'tabs') {
            return $this->act($args, $context);
        }
        // any action but the list may change a tab: its page, its title, what goes on in it; a page that did not open
        // leaves a tab as well
        $this->tellTabs($context);
        try {
            return $this->act($args, $context);
        } finally {
            $this->tellTabs($context);
        }
    }

    private function tellTabs(ToolContext $context): void {
        $project = $this->projectOf === null ? null : ($this->projectOf)($context->conversationId);
        $where = $project === null ? 'member:' . $context->member->id : 'project:' . $project;
        foreach ($this->tabWatchers as $watcher) {
            try {
                $watcher($where);
            } catch (\Throwable) {
                // only the telling failed
            }
        }
    }

    /** How the rarer actions work: not in every request, spec: brief/agent-loop.md#потолок-постоянной-части */
    private static function help(): string {
        return implode("\n\n", array_map(static fn(string $key): string => trim(t($key)), [
            'tool.browser.more_actions', 'tool.browser.download_about', 'tool.browser.upload_about', 'tool.browser.wait_about',
            'tool.browser.script_about', 'tool.browser.tabs_about',
        ]));
    }

    /** @param array<string, mixed> $args */
    private function act(array $args, ToolContext $context): ToolResult {
        $action = Args::string($args, 'action') ?? '';
        $profile = $this->profileOf(Args::string($args, 'profile') ?? 'main', $context);
        if (in_array($action, ['tabs', 'release'], true) || ($action === 'close' && Args::string($args, 'id') !== null)) {
            return $this->tabs($action, $args, $profile, $context);
        }
        if ($action === 'link') {
            return $this->link($args, $profile, $context);
        }
        if ($action === 'download') {
            return $this->download($args, $profile, $context);
        }
        if ($action === 'wait') {
            return $this->waitFor($args, $profile, $context);
        }
        if ($action === 'upload') {
            return $this->upload($args, $profile, $context);
        }
        try {
            $body = match ($action) {
                'open' => ['profile' => $profile, 'url' => Args::string($args, 'url') ?? '']
                    // the owner allowed this internal host: the browser lets it in for this page
                    + ($context->approved && ($internal = $this->internalHost($args)) !== null ? ['allow' => [$internal]] : []),
                // spec: brief/internet.md#проверка-я-не-робот-и-капча — a point of the screenshot, where a person said to press
                'click' => Args::int($args, 'x') !== null && Args::int($args, 'y') !== null
                    ? ['profile' => $profile, 'x' => Args::int($args, 'x'), 'y' => Args::int($args, 'y')]
                    : ['profile' => $profile, 'ref' => Args::int($args, 'ref') ?? 0],
                // a model that writes the text as `value` (the parameter of select) means the text: typing an empty string
                // instead left the page as it was, and the unchanged page looked like a tool that does not work
                // spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер — without ref the text goes to the field the
                //       cursor stands in (a click on a point of the screenshot first)
                'type' => ['profile' => $profile] + (Args::int($args, 'ref') === null ? [] : ['ref' => Args::int($args, 'ref')]) + ['text' => $this->secretFor($args, $profile, $context) ?? self::given($args, 'text') ?? self::given($args, 'value') ?? throw new RuntimeException(t('tool.browser.type_no_text')), 'submit' => ($args['submit'] ?? false) === true]
                    // spec: brief/internet.md#управление-вкладкой — the field keeps a secret: people who watch the tab do not see it
                    + (self::given($args, 'secret') === null ? [] : ['secret' => true]),
                // spec: brief/internet.md#окна-вкладки
                'window' => ['profile' => $profile] + (Args::int($args, 'n') === null ? ['op' => 'close'] : ['op' => 'switch', 'n' => Args::int($args, 'n')]),
                'select' => ['profile' => $profile, 'ref' => Args::int($args, 'ref') ?? 0, 'value' => self::given($args, 'value') ?? throw new RuntimeException(t('tool.browser.select_no_value'))],
                'scroll' => ['profile' => $profile, 'direction' => Args::string($args, 'direction') ?? 'down'],
                'script' => [
                    'profile' => $profile,
                    // only a prepared call has the text: the one the owner saw on the card
                    'source' => Args::string($args, 'source') ?? throw new RuntimeException(t('tool.browser.script_bad_path')),
                    'args' => isset($args['args']) && is_array($args['args']) && $args['args'] !== [] ? $args['args'] : new \stdClass(),
                    'mode' => self::scriptMode(Args::string($args, 'path') ?? '') ?? 'read',
                    'host' => Args::string($args, 'site') ?? '',
                ],
                'reset' => in_array($kind = Args::string($args, 'kind') ?? 'cache', self::RESET, true)
                    ? ['profile' => $profile, 'kind' => $kind]
                    : throw new RuntimeException(t('tool.browser.reset_kind')),
                default => ['profile' => $profile],
            };
            // spec: brief/internet.md#вкладки-браузера — every call works in a tab of its holder
            $body += $this->tabOf($args, $context);
            // spec: brief/internet.md#окна-страницы-и-браузера — the dialog this very action opens is agreed to
            if (Args::string($args, 'dialog') === 'accept' && in_array($action, ['click', 'type', 'select'], true)) {
                $body['dialog'] = 'accept';
            }
            $data = $this->browser->call(match ($action) {
                'open' => 'navigate',
                'script' => 'evaluate',
                default => $action,
            }, $body, $context->cancellation);
        } catch (RuntimeException $e) {
            return ToolResult::error(t('tool.browser.brauzer') . SecretMasker::mask($e->getMessage()));
        }
        if ($action === 'screenshot') {
            $png = base64_decode(self::str($data, 'png'), true);
            $url = self::str($data, 'url');
            if ($png === false || $png === '') {
                return ToolResult::error(t('tool.browser.snimok_ne_poluchen'));
            }
            return $this->screenshot($png, $url, $context, Args::string($args, 'question'), ($args['send'] ?? true) !== false);
        }
        if ($action === 'script') {
            return ToolResult::ok(sprintf(t('tool.browser.script_result'), Args::string($args, 'path') ?? '', self::str($data, 'url'), SecretMasker::mask(self::str($data, 'result')))
                . (($data['truncated'] ?? false) === true ? t('tool.browser.script_truncated') : ''));
        }
        if ($action === 'close') {
            return ToolResult::ok(($data['closed'] ?? false) === true ? sprintf(t('tool.browser.tab_closed'), $body['tab']) : sprintf(t('tool.browser.tab_none'), $body['tab']));
        }
        if ($action === 'reset') {
            return ToolResult::ok(t(self::str($data, 'kind') === 'profile' ? 'tool.browser.reset_profile' : 'tool.browser.reset_cache'));
        }
        return ToolResult::ok(self::page($data));
    }

    /**
     * The address a person opens one of the own tabs by, to act in it: a sign-in, a code, a check for a robot. The
     * agent never makes such an address itself.
     *
     * spec: brief/internet.md#ссылка-на-вкладку
     *
     * @param array<string, mixed> $args
     */
    private function link(array $args, string $profile, ToolContext $context): ToolResult {
        $where = $this->tabOf($args, $context);
        try {
            $list = $this->browser->call('tabs', ['profile' => $profile, 'holders' => $where['holders']], $context->cancellation);
        } catch (RuntimeException $e) {
            return ToolResult::error(t('tool.browser.brauzer') . SecretMasker::mask($e->getMessage()));
        }
        $tabs = isset($list['tabs']) && is_array($list['tabs']) ? array_values(array_filter($list['tabs'], 'is_array')) : [];
        foreach ($where['holders'] as $holder) {
            foreach ($tabs as $tab) {
                if (($tab['holder'] ?? null) !== $holder || ($tab['name'] ?? null) !== $where['tab']) {
                    continue;
                }
                $project = $this->projectOf === null ? null : ($this->projectOf)($context->conversationId);
                $meta = $this->servedBy($context)[1];
                $link = $this->links === null ? null : ($this->links)($meta === null ? '' : $meta->chatId, $project, self::str($tab, 'id'));
                return $link === null ? ToolResult::error(t('tool.browser.link_none')) : ToolResult::own(sprintf(t('tool.browser.link'), $link));
            }
        }
        return ToolResult::error(sprintf(t('tool.browser.tab_none'), $where['tab']));
    }

    /**
     * The tabs of a profile (tabs), closing all of one's own (release), or closing a tab by its id — the owner of the
     * profile closes any. The list shows the pages of one's own and handed tabs; the owner sees every page.
     *
     * spec: brief/internet.md#вкладки-браузера
     *
     * @param array<string, mixed> $args
     */
    private function tabs(string $action, array $args, string $profile, ToolContext $context): ToolResult {
        $where = $this->tabOf($args, $context);
        $oversees = $this->oversees($context);
        try {
            if ($action === 'release') {
                $data = $this->browser->call('tabs/act', ['profile' => $profile, 'op' => 'release', 'holder' => $where['holders'][0]], $context->cancellation);
                return ToolResult::ok(sprintf(t('tool.browser.tabs_released'), isset($data['count']) && is_int($data['count']) ? $data['count'] : 0));
            }
            $list = $this->browser->call('tabs', ['profile' => $profile, 'holders' => $where['holders'], 'all' => $oversees], $context->cancellation);
            $tabs = isset($list['tabs']) && is_array($list['tabs']) ? array_values(array_filter($list['tabs'], 'is_array')) : [];
            if ($action === 'close') {
                $id = Args::string($args, 'id') ?? '';
                $found = array_values(array_filter($tabs, static fn(array $t): bool => ($t['id'] ?? null) === $id));
                $mine = $found !== [] && in_array($found[0]['holder'] ?? null, $where['holders'], true);
                if ($found === [] || (!$mine && !$oversees)) {
                    return ToolResult::error(t('tool.browser.tab_not_yours'));
                }
                $this->browser->call('tabs/act', ['profile' => $profile, 'op' => 'close', 'id' => $id], $context->cancellation);
                return ToolResult::ok(sprintf(t('tool.browser.tab_closed'), self::str($found[0], 'name')));
            }
        } catch (RuntimeException $e) {
            return ToolResult::error(t('tool.browser.brauzer') . SecretMasker::mask($e->getMessage()));
        }
        if ($tabs === []) {
            return ToolResult::ok(t('tool.browser.tabs_none'));
        }
        $lines = [];
        foreach ($tabs as $tab) {
            $holder = self::str($tab, 'holder');
            $lines[] = sprintf(
                '%s [%s] %s%s · %s%s',
                self::str($tab, 'name'),
                self::str($tab, 'id'),
                $holder === $where['holders'][0] ? t('tool.browser.tab_own') : $holder,
                (isset($tab['windows']) && is_int($tab['windows']) && $tab['windows'] > 1 ? ' · ' . sprintf(t('tool.browser.tab_windows'), $tab['windows']) : '')
                    . (self::str($tab, 'mark') === '' ? '' : ' · ' . t('tool.browser.tab_handoff')),
                sprintf(t('tool.browser.tab_idle'), isset($tab['idleMinutes']) && is_int($tab['idleMinutes']) ? $tab['idleMinutes'] : 0),
                self::str($tab, 'url') === '' ? '' : ' · ' . SecretMasker::mask(self::str($tab, 'url')) . ' «' . SecretMasker::mask(self::str($tab, 'title')) . '»',
            );
        }
        return ToolResult::ok(sprintf(t('tool.browser.tabs_list'), count($tabs), $this->tabsMax) . "\n" . implode("\n", $lines));
    }

    /**
     * The screenshot goes to the chat (and topic) it was asked in and is kept in the member's sandbox, so the
     * agent can send it on to anyone (send_message with files).
     *
     * spec: brief/channels.md#личные-сообщения-участникам — not only text: files to people and agents
     */
    private function screenshot(string $png, string $url, ToolContext $context, ?string $question, bool $send): ToolResult {
        $seen = $question === null || trim($question) === '' ? null : $this->look($png, trim($question), $context);
        if ($seen !== null && !$send) {
            return $seen->isError ? $seen : ToolResult::ok(sprintf(t('tool.browser.shot_seen'), $url) . "\n" . $seen->content)->withNotice($seen->notice);
        }
        $result = $this->deliver($png, $url, $context);
        return $seen === null || $result->isError ? $result : ToolResult::ok($result->content . "\n" . $seen->content)->withNotice($seen->notice);
    }

    /**
     * The agent looks at the screenshot itself with a vision model: the member's choice or the owner's list, as for
     * a photo. What the model says about the page is data from outside.
     *
     * spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер — the agent sees what is on the screen
     * ref: references/hermes-agent/tools/browser_use_cli.py@e96221fa:L309-L328 (_native_screenshot_result) — hermes
     *      attaches the screenshot to the tool result when the main model sees images; here a vision model of the
     *      owner's media settings looks and answers in text, so any main model gets it and the history stays small
     */
    private function look(string $png, string $question, ToolContext $context): ToolResult {
        if ($this->models === null || $this->prefs === null) {
            return ToolResult::error(t('tool.browser.shot_no_vision'));
        }
        $refs = \OpenCCK\App\Agent\Media\MediaPrefs::candidates($this->prefs->settings, 'vision', $this->prefs->of($context->member->id, 'image')->model);
        if ($refs === []) {
            return ToolResult::error(t('tool.browser.shot_no_vision'));
        }
        $models = $this->models;
        $call = new \OpenCCK\Infrastructure\Media\MediaCall($context->conversationId, $context->runId, $context->cancellation);
        $answer = $models->first($refs, static fn(string $ref): \OpenCCK\Infrastructure\Media\MediaAnswer => $models->look($ref, [['bytes' => $png, 'mime' => 'image/png']], $question, $call));
        if ($answer->text === null) {
            return ToolResult::error(sprintf(t('media.intake.failed_models'), $answer->error ?? ''));
        }
        return ToolResult::ok(sprintf(t('tool.media.frames'), $answer->model, SecretMasker::mask($answer->text)))->withNotice($answer->notice());
    }

    private function deliver(string $png, string $url, ToolContext $context): ToolResult {
        $meta = $this->conversations?->meta($context->conversationId);
        $chat = $meta === null ? AgentOwnerDirectory::chat($this->agentOwnerChatId) : $meta->chatId;
        $thread = $meta === null || $meta->threadId === '' ? null : $meta->threadId;
        $kept = null;
        $limits = $context->policy?->sandbox;
        if ($this->sandbox !== null && $limits !== null) {
            $path = 'screenshots/shot-' . date('Ymd-His') . '-' . substr(bin2hex(random_bytes(2)), 0, 4) . '.png';
            try {
                $this->sandbox->put(\OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context), $limits, $path, $png, $context->cancellation);
                $kept = $path;
            } catch (\OpenCCK\App\Agent\Sandbox\SandboxFailure) {
                // the chat still gets it
            }
        }
        // a conversation of another channel (a task of an agent of the network) has no chat of this messenger: the
        // screenshot stays in the sandbox, send_file gives it to the one who asked
        if ($meta !== null && $meta->messenger !== $this->messenger->name()) {
            return $kept === null
                ? ToolResult::error(t('tool.browser.snimok_ne_otpravlen'))
                : ToolResult::ok(sprintf(t('tool.browser.shot_kept_only'), $url, $kept));
        }
        $sent = $this->messenger->sendFile($chat, 'screenshot.png', $png, mb_substr(t('tool.browser.snimok') . $url, 0, 900), $thread);
        if (!$sent->success) {
            return ToolResult::error(t('tool.browser.snimok_ne_otpravlen') . ($kept === null ? '' : sprintf(t('tool.browser.kept'), $kept)));
        }
        return ToolResult::ok(sprintf(t('tool.browser.shot_sent'), $url) . ($kept === null ? '' : sprintf(t('tool.browser.kept'), $kept)));
    }

    /**
     * A file the page gave goes to the member's sandbox: the last download of the profile (after a click on
     * «Download») or the file at an address fetched with the page's sign-in. From there it is sent on like any file.
     *
     * spec: brief/internet.md#скачивание-из-браузера
     * В референсах скачивания из браузера нет: hermes Chromium не ведёт.
     *
     * @param array<string, mixed> $args
     */
    private function download(array $args, string $profile, ToolContext $context): ToolResult {
        $limits = $context->policy?->sandbox;
        if ($this->sandbox === null || $limits === null) {
            return ToolResult::error(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
        }
        $path = self::savedAs(Args::string($args, 'save_as'));
        if ($path === false) {
            return ToolResult::error(t('tool.browser.save_as_bad'));
        }
        $url = Args::string($args, 'url');
        // spec: brief/internet.md#скачивание-из-браузера — any size: the file streams browser → a local file → the sandbox,
        //       never whole in memory; the quota of the folder and the messenger it goes to are the limits
        $local = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'download-' . bin2hex(random_bytes(8));
        try {
            $file = $this->browser->downloadTo(['profile' => $profile] + $this->tabOf($args, $context) + ($url === null || trim($url) === '' ? [] : ['url' => trim($url)]), $local, $context->cancellation);
            $path ??= 'downloads/' . self::fileName($file['name'], $file['mime']);
            $holder = \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context);
            if ($this->sandbox instanceof \OpenCCK\App\Agent\Sandbox\StreamsFiles) {
                $this->sandbox->putFrom($holder, $limits, $path, $local, $context->cancellation);
            } else {
                $this->sandbox->put($holder, $limits, $path, (string) file_get_contents($local), $context->cancellation);
            }
        } catch (RuntimeException|\OpenCCK\App\Agent\Sandbox\SandboxFailure $e) {
            return ToolResult::error(t('tool.browser.brauzer') . SecretMasker::mask($e->getMessage()));
        } finally {
            @unlink($local);
        }
        return ToolResult::ok(sprintf(t('tool.browser.downloaded'), $path, number_format($file['size'] / 1_000_000, 1, '.', ''), $file['mime']));
    }

    /**
     * A file of the member's sandbox goes into a field of the page: a file field by its number, the only one of
     * the page (hidden or not), or the window of choosing a file that a button (a number or a point) opens. The file
     * streams sandbox → a local file → the browser, never whole in memory.
     *
     * spec: brief/internet.md#загрузка-файла-в-браузер
     * В референсах загрузки в браузер нет: hermes Chromium не ведёт.
     *
     * @param array<string, mixed> $args
     */
    private function upload(array $args, string $profile, ToolContext $context): ToolResult {
        $limits = $context->policy?->sandbox;
        if ($this->sandbox === null || $limits === null) {
            return ToolResult::error(t('tool.sandbox.pesochnitsa_nedostupna_dlya_uchastnika'));
        }
        $path = self::savedAs(Args::string($args, 'path'));
        if (!is_string($path)) {
            return ToolResult::error(t('tool.browser.upload_no_path'));
        }
        $where = $this->tabOf($args, $context);
        $query = ['profile' => $profile, 'tab' => $where['tab'], 'holders' => implode(',', $where['holders']), 'tabsMax' => $where['tabsMax'], 'idleMinutes' => $where['idleMinutes']];
        [$ref, $x, $y] = [Args::int($args, 'ref'), Args::int($args, 'x'), Args::int($args, 'y')];
        if ($ref !== null) {
            $query['ref'] = $ref;
        } elseif ($x !== null && $y !== null) {
            $query += ['x' => $x, 'y' => $y];
        }
        $query['name'] = self::uploadName(Args::string($args, 'name'), $path);
        $local = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'upload-' . bin2hex(random_bytes(8));
        try {
            $holder = \OpenCCK\App\Agent\Tool\Sandbox\SandboxTool::holderOf($context);
            if ($this->sandbox instanceof \OpenCCK\App\Agent\Sandbox\StreamsFiles) {
                $this->sandbox->fetchTo($holder, $limits, $path, self::UPLOAD_MAX, $local, $context->cancellation);
            } else {
                file_put_contents($local, $this->sandbox->fetch($holder, $limits, $path, self::UPLOAD_MAX, $context->cancellation));
            }
            $data = $this->browser->uploadFrom($query, $local, $context->cancellation);
        } catch (RuntimeException|\OpenCCK\App\Agent\Sandbox\SandboxFailure $e) {
            return ToolResult::error(t('tool.browser.brauzer') . SecretMasker::mask($e->getMessage()));
        } finally {
            @unlink($local);
        }
        // a page that did not change: the field took the file, but the site may have dropped it
        $unchanged = ($data['unchanged'] ?? false) === true ? t('tool.browser.upload_unchanged') . "\n" : '';
        return ToolResult::ok(sprintf(t('tool.browser.uploaded'), $path) . "\n" . $unchanged . self::page($data));
    }

    /**
     * The name the site sees: the one the agent gave (another try of a file a site silently dropped), with
     * the extension of the file when the given name has none; otherwise the name of the file.
     */
    private static function uploadName(?string $given, string $path): string {
        $given = trim(basename(str_replace('\\', '/',$given ?? '')));
        if ($given === '') {
            return basename($path);
        }
        $extension = pathinfo($path, PATHINFO_EXTENSION);
        return pathinfo($given, PATHINFO_EXTENSION) === '' && $extension !== '' ? $given . '.' . $extension : $given;
    }

    /**
     * Waits on the page until a text shows (a «Download» button after a generation), up to ten minutes, and answers once
     * with the page: one call in place of sleeps and screenshots in turn, each of which re-read the whole context.
     *
     * spec: brief/internet.md#как-сделано-поиск-чтение-и-браузер
     * ref: references/hermes-agent/tools/browser_use_cli.py@e96221fa:L932-L934 — wait inside one call
     *
     * @param array<string, mixed> $args
     */
    private function waitFor(array $args, string $profile, ToolContext $context): ToolResult {
        $text = trim(Args::string($args, 'text') ?? '');
        if ($text === '') {
            return ToolResult::error(t('tool.browser.wait_no_text'));
        }
        $seconds = max(1, min(Args::int($args, 'timeout') ?? 120, self::WAIT_MAX));
        try {
            $data = $this->browser->call('wait', ['profile' => $profile, 'text' => $text, 'timeout' => $seconds] + $this->tabOf($args, $context), $context->cancellation, $seconds + 30);
        } catch (RuntimeException $e) {
            return ToolResult::error(t('tool.browser.brauzer') . SecretMasker::mask($e->getMessage()));
        }
        $waited = isset($data['waited']) && is_int($data["waited"]) ? $data["waited"] : $seconds;
        return ToolResult::ok(sprintf(t(($data['found'] ?? false) === true ? 'tool.browser.wait_found' : 'tool.browser.wait_not_found'), $text, $waited) . "\n" . self::page($data));
    }

    /** The path the agent asked for: relative, inside the sandbox; null — none asked; false — a bad one. */
    private static function savedAs(?string $given): string|false|null {
        $path = trim(str_replace('\\', '/', $given ?? ''), '/ ');
        if ($path === '') {
            return null;
        }
        return preg_match('~(^|/)\.\.?(/|$)~', $path) === 1 || str_contains($path, "\0") ? false : $path;
    }

    /** A name from the site: its last part only, without what a path or a shell would read; else one by the type. */
    private static function fileName(string $name, string $mime): string {
        $base = basename(str_replace('\\', '/', $name));
        $base = trim(preg_replace('~[^\p{L}\p{N}._ ()-]+~u', '_', $base) ?? '', '._ ');
        if ($base === '') {
            $ext = ['video/mp4' => 'mp4', 'video/webm' => 'webm', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'application/pdf' => 'pdf'][$mime] ?? 'bin';
            $base = 'download-' . date('Ymd-His') . '.' . $ext;
        }
        return mb_substr($base, 0, 120);
    }

    /** @param array<array-key, mixed> $data */
    private static function page(array $data): string {
        $elements = [];
        $list = isset($data['elements']) && is_array($data['elements']) ? $data['elements'] : [];
        foreach (array_keys($list) as $k) {
            if (isset($list[$k]) && is_string($list[$k])) {
                $elements[] = $list[$k];
            }
        }
        // spec: brief/internet.md#окна-страницы-и-браузера — the dialogs of the page that closed at once, and what else went on
        //       in the tab: windows, questions a person answers, what people did there
        $dialogs = self::lines($data, 'dialogs');
        $notes = self::lines($data, 'notes');
        return ($dialogs === [] ? '' : t('tool.browser.dialogs') . SecretMasker::mask(implode("\n", $dialogs)) . "\n\n")
            . ($notes === [] ? '' : t('tool.browser.notes') . SecretMasker::mask(implode("\n", $notes)) . "\n\n") . sprintf(
            t('tool.browser.page'),
            self::str($data, 'url'),
            self::str($data, 'title'),
            SecretMasker::mask(self::str($data, 'text')),
            $elements === [] ? '' : t('tool.browser.elementy_ref_dlya_click_i') . implode("
", $elements),
        );
    }

    /**
     * @param array<array-key, mixed> $data
     * @return list<string>
     */
    private static function lines(array $data, string $key): array {
        return isset($data[$key]) && is_array($data[$key]) ? array_values(array_filter($data[$key], 'is_string')) : [];
    }

    /** @param array<array-key, mixed> $data */
    private static function str(array $data, string $key): string {
        return isset($data[$key]) && is_string($data[$key]) ? $data[$key] : '';
    }
}
