<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Amp\Http\Client\HttpClient;
use Amp\Http\Client\Request;
use Amp\Postgres\PostgresLink;
use Amp\TimeoutCancellation;
use DateTimeZone;
use OpenCCK\Infrastructure\Config\Env;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Checks of an installation: settings, the database and its migrations, the disk, the sandbox and the browser. Each
 * check says what is wrong and what to do; values of secrets are never shown.
 *
 * spec: brief/operations.md#как-сделано-поставка — doctor finds typical mistakes of an installation
 * ref: references/hermes-agent/hermes_cli/doctor.py@e96221fa:L114-L134 (DOCTOR_CHECKS) — an ordered list of checks;
 *      here the ones that matter for a Docker install: .env, database and migrations, disk, services
 */
final class Doctor {
    public const OK = 'ok';
    public const WARN = 'warn';
    public const FAIL = 'fail';

    /**
     * @param array<array-key, mixed> $env
     */
    public function __construct(
        private readonly array $env,
        private readonly ?PostgresLink $db,
        private readonly string $migrations,
        private readonly string $storage,
        private readonly ?HttpClient $http = null,
        private readonly ?\OpenCCK\Domain\Repository\CommandAuditRepository $audit = null,
        /** @var (\Closure(): list<string>)|null the stored settings the catalog no longer has */
        private readonly ?\Closure $unknownSettings = null,
        /** @var (\Closure(): list<\OpenCCK\Domain\Mcp\McpConnection>)|null the MCP connections of every context */
        private readonly ?\Closure $mcp = null,
        /** @var (\Closure(): bool)|null whether Slack knows the bot token (auth.test); null — Slack is off */
        private readonly ?\Closure $slack = null,
        /** @var (\Closure(): array{off: ?string, online: int, live: int})|null the entrance of machines; null — not built */
        private readonly ?\Closure $machines = null,
        /** @var (\Closure(): list<\OpenCCK\Domain\Daemon\Daemon>)|null the daemons of the sandbox; null — no sandbox */
        private readonly ?\Closure $daemons = null,
        /** @var (\Closure(): list<\OpenCCK\Domain\Ops\CleanupMark>)|null when the daily cleanups ran */
        private readonly ?\Closure $cleanups = null,
    ) {}

    /** @return list<array{string, string, string}> status, what, details */
    public function run(): array {
        return [...$this->settings(), $this->database(), $this->disk(), ...$this->cleanups(), $this->writable(), ...$this->outdated(), ...$this->judge(), ...$this->audit(), ...$this->services(), ...$this->web(), ...$this->botApi(), ...$this->slack(), ...$this->mcp(), ...$this->machines(), ...$this->daemons()];
    }

    /**
     * spec: brief/operations.md#суточные-чистки — the works that have not succeeded for two days, by name
     *
     * @return list<array{string, string, string}>
     */
    private function cleanups(): array {
        try {
            $marks = $this->cleanups === null ? [] : ($this->cleanups)();
        } catch (Throwable) {
            // the database check says what is wrong with the base
            return [];
        }
        if ($marks === []) {
            return [];
        }
        $now = new \DateTimeImmutable();
        $hours = static fn(\DateTimeImmutable $at): int => intdiv(max(0, $now->getTimestamp() - $at->getTimestamp()), 3600);
        $late = DailyCleanup::overdue($marks, $now);
        if ($late === []) {
            $oldest = max(array_map(static fn(\OpenCCK\Domain\Ops\CleanupMark $m): int => $m->doneAt === null ? 0 : $hours($m->doneAt), $marks));
            return [[self::OK, t('service.doctor.cleanups'), sprintf(t('service.doctor.cleanups_ok'), count($marks), $oldest)]];
        }
        return [[self::WARN, t('service.doctor.cleanups'), sprintf(t('service.doctor.cleanups_overdue'), implode('; ', array_map(
            static fn(\OpenCCK\Domain\Ops\CleanupMark $m): string => ($m->doneAt === null ? sprintf(t('service.doctor.cleanup_never'), $m->name) : sprintf(t('service.doctor.cleanup_item'), $m->name, $hours($m->doneAt)))
                . ($m->error === null ? '' : sprintf(t('service.doctor.cleanup_error'), $m->error)),
            $late,
        )))]];
    }

    /**
     * spec: brief/agent-loop.md#службы-песочницы — how many daemons run; those stopped after their failures, by name
     *
     * @return list<array{string, string, string}>
     */
    private function daemons(): array {
        try {
            $all = $this->daemons === null ? [] : ($this->daemons)();
        } catch (Throwable) {
            return [];
        }
        if ($all === []) {
            return [];
        }
        $running = count(array_filter($all, static fn(\OpenCCK\Domain\Daemon\Daemon $d): bool => $d->state === \OpenCCK\Domain\Daemon\Daemon::RUNNING));
        $failed = array_values(array_filter($all, static fn(\OpenCCK\Domain\Daemon\Daemon $d): bool => $d->state === \OpenCCK\Domain\Daemon\Daemon::FAILED));
        $line = sprintf(t('service.doctor.daemons'), $running, count($all));
        if ($failed === []) {
            return [[self::OK, 'daemons', $line]];
        }
        return [[self::WARN, 'daemons', $line . '; ' . implode('; ', array_map(static fn(\OpenCCK\Domain\Daemon\Daemon $d): string => sprintf('%s (%s): %s', $d->name, $d->context, $d->note), $failed))]];
    }

    /**
     * spec: brief/connections.md#наблюдаемость-машин — whether machines can connect (and which setting is missing), how
     *       many are on the line; a missing setting with machines kept is a warning: they cannot come back
     *
     * @return list<array{string, string, string}>
     */
    private function machines(): array {
        if ($this->machines === null) {
            return [];
        }
        try {
            $now = ($this->machines)();
        } catch (Throwable) {
            return [];
        }
        $what = t('service.doctor.machines');
        if ($now['off'] !== null) {
            return [[$now['live'] > 0 ? self::WARN : self::OK, $what, sprintf(t('service.doctor.machines_off'), $now['off'])]];
        }
        return [[self::OK, $what, sprintf(t('service.doctor.machines_on'), $now['online'], $now['live'])]];
    }

    /**
     * spec: brief/channels.md#slack-подключение — the bot token answers auth.test
     *
     * @return list<array{string, string, string}>
     */
    private function slack(): array {
        if ($this->slack === null) {
            return [];
        }
        return [($this->slack)() ? [self::OK, 'Slack', t('service.doctor.otvechaet')] : [self::FAIL, 'Slack', t('service.doctor.ne_otvechaet') . 'auth.test) — SLACK_BOT_TOKEN']];
    }

    /**
     * spec: brief/skills-mcp.md#три-слоя-установленный-mcp-запись-подключение — connections in error, changed or with
     *       taken names are named with their context and why
     *
     * @return list<array{string, string, string}>
     */
    private function mcp(): array {
        try {
            $all = $this->mcp === null ? [] : ($this->mcp)();
        } catch (Throwable) {
            // the database check says what is wrong with the base
            return [];
        }
        if ($all === []) {
            return [];
        }
        $bad = array_values(array_filter($all, static fn(\OpenCCK\Domain\Mcp\McpConnection $s): bool => in_array($s->status, [\OpenCCK\Domain\Mcp\McpConnection::ERROR, \OpenCCK\Domain\Mcp\McpConnection::CHANGED, \OpenCCK\Domain\Mcp\McpConnection::NAMES], true)));
        if ($bad === []) {
            return [[self::OK, 'mcp', sprintf(t('service.doctor.mcp_ok'), count($all))]];
        }
        return [[self::WARN, 'mcp', implode('; ', array_map(static fn(\OpenCCK\Domain\Mcp\McpConnection $s): string => sprintf(
            '%s (%s): %s%s',
            $s->name,
            $s->context,
            t('service.mcp_commands.state.' . $s->status),
            $s->note === '' ? '' : ' — ' . $s->note,
        ), $bad))]];
    }

    /**
     * The local Bot API server answers for the bot: getMe in 10 s. Its root page answers even when it hung.
     *
     * spec: brief/channels.md#здоровье-локального-сервера-bot-api
     *
     * @return list<array{string, string, string}>
     */
    private function botApi(): array {
        $url = Env::raw($this->env, 'TELEGRAM_API_URL');
        $token = Env::raw($this->env, 'TELEGRAM_BOT_TOKEN');
        if ($url === null || $token === null || $this->http === null) {
            return [];
        }
        $up = (new \OpenCCK\Infrastructure\Services\BotApiProbe($this->http, $url, $token))();
        return [$up ? [self::OK, 'telegram-api', t('service.doctor.otvechaet')] : [self::FAIL, 'telegram-api', t('service.doctor.ne_otvechaet') . 'getMe) — docker compose ps' . t('service.doctor.profile')]];
    }

    /**
     * spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — the chain of hashes of the command journal holds
     *
     * @return list<array{string, string, string}>
     */
    private function audit(): array {
        if ($this->audit === null) {
            return [];
        }
        try {
            $broken = $this->audit->verify();
        } catch (Throwable $e) {
            return [[self::WARN, t('service.doctor.audit'), t('service.doctor.zapros_ne_proshel') . $e::class]];
        }
        return [$broken === null
            ? [self::OK, t('service.doctor.audit'), t('service.doctor.audit_whole')]
            : [self::FAIL, t('service.doctor.audit'), sprintf(t('service.doctor.audit_broken'), $broken)]];
    }

    /** @param list<array{string, string, string}> $results */
    public static function render(array $results): string {
        $icon = [self::OK => '✅', self::WARN => '⚠️', self::FAIL => '❌'];
        $lines = array_map(static fn(array $r): string => sprintf('%s %s: %s', $icon[$r[0]] ?? '?', $r[1], $r[2]), $results);
        $failed = count(array_filter($results, static fn(array $r): bool => $r[0] === self::FAIL));
        $warned = count(array_filter($results, static fn(array $r): bool => $r[0] === self::WARN));
        return implode("\n", $lines) . "\n\n" . ($failed + $warned === 0 ? t('service.doctor.vse_v_poryadke') : sprintf(t('service.doctor.oshibok_preduprezhdeniy'), $failed, $warned));
    }

    /**
     * The first provider of the profiles whose key is set, as a line of the check.
     *
     * @param \Closure(string): ?string $raw
     * @return ?array{string, string, string}
     */
    private static function anyKey(\Closure $raw): ?array {
        foreach (\OpenCCK\Domain\Agent\ProviderProfile::all() as $profile) {
            if ($raw($profile->keyEnv) !== null) {
                return [self::OK, t('service.doctor.modeli'), sprintf(t('service.doctor.klyuch_provaydera_zadan'), $profile->label, $profile->keyEnv)];
            }
        }
        return null;
    }

    /** @return list<array{string, string, string}> */
    private function settings(): array {
        $raw = fn(string $name): ?string => Env::raw($this->env, $name);
        $out = [];
        // spec: brief/connections.md#вход-клиента-без-мессенджеров — without a bot token and an owner id Telegram is off;
        //       then the desktop entrance (APP_URL and SECRETS_MASTER_KEY) or Slack has to reach the agent
        $telegramOff = $raw('TELEGRAM_BOT_TOKEN') === null && $raw('TELEGRAM_AGENT_OWNER_ID') === null;
        if ($telegramOff) {
            $reachable = ($raw('APP_URL') !== null && $raw('SECRETS_MASTER_KEY') !== null) || ($raw('SLACK_BOT_TOKEN') !== null && $raw('SLACK_APP_TOKEN') !== null);
            $out[] = $reachable ? [self::OK, 'Telegram', t('service.doctor.telegram_off')] : [self::FAIL, 'Telegram', t('service.doctor.no_channel')];
        } else {
            $out[] = $raw('TELEGRAM_BOT_TOKEN') !== null && preg_match('~^\d+:[\w-]{30,}$~', (string) $raw('TELEGRAM_BOT_TOKEN')) === 1
                ? [self::OK, t('service.doctor.token_bota'), t('service.doctor.zadan')]
                : [self::FAIL, t('service.doctor.token_bota'), t('service.doctor.telegram_bot_token_pust_ili')];
            $out[] = ctype_digit((string) $raw('TELEGRAM_AGENT_OWNER_ID'))
                ? [self::OK, t('service.doctor.vladelets'), t('service.doctor.telegram_admin_id_zadan')]
                : [self::FAIL, t('service.doctor.vladelets'), t('service.doctor.telegram_admin_id_chislovoy_id')];
        }
        $out[] = match (true) {
            $raw('OPENROUTER_API_KEY') !== null => [self::OK, t('service.doctor.modeli'), t('service.doctor.klyuch_openrouter_zadan')],
            $raw('OPENAI_API_KEY') !== null => [self::OK, t('service.doctor.modeli'), t('service.doctor.klyuch_openai_zadan')],
            $raw('ANTHROPIC_API_KEY') !== null => [self::OK, t('service.doctor.modeli'), t('service.doctor.klyuch_anthropic_zadan')],
            $raw('AWS_BEARER_TOKEN_BEDROCK') !== null => [self::OK, t('service.doctor.modeli'), t('service.doctor.klyuch_bedrock_zadan')],
            $raw('GEMINI_API_KEY') !== null => [self::OK, t('service.doctor.modeli'), t('service.doctor.klyuch_gemini_zadan')],
            $raw('VERTEX_CREDENTIALS') !== null => [self::OK, t('service.doctor.modeli'), t('service.doctor.klyuch_vertex_zadan')],
            $raw('MOONSHOT_API_KEY') !== null => [self::OK, t('service.doctor.modeli'), t('service.doctor.klyuch_moonshot_zadan')],
            $raw('KIMI_CODE_API_KEY') !== null => [self::OK, t('service.doctor.modeli'), t('service.doctor.klyuch_kimi_zadan')],
            // spec: brief/models.md#провайдеры-по-списку-hermes — a key of another provider of the profiles is enough too
            default => self::anyKey($raw) ?? [self::FAIL, t('service.doctor.modeli'), t('service.doctor.nuzhen_openrouter_api_key_ili')],
        };
        // spec: brief/models.md#проверка-ключей-и-состояние-kimi — a key of the subscription starts with sk-kimi- and answers 401 on
        // the platform
        // ref: references/hermes-agent/hermes_cli/auth_zai_kimi.py@e96221f:L22-L33 (_resolve_kimi_base_url) — the prefix
        //      of a key of Kimi Code
        // spec: brief/agent-loop.md#dns-при-vless — the web tools through the tunnel need the tunnel
        if (strtolower(trim((string) $raw('WEB_TOOLS_ROUTE'))) === 'vless' && $raw('VLESS_URI') === null) {
            $out[] = [self::WARN, 'WEB_TOOLS_ROUTE', t('service.doctor.web_tools_route')];
        }
        if (str_starts_with(ltrim((string) $raw('MOONSHOT_API_KEY')), 'sk-kimi-')) {
            $out[] = [self::FAIL, 'MOONSHOT_API_KEY', t('service.doctor.moonshot_klyuch_podpiski')];
        }
        // spec: brief/models.md#провайдер-nvidia — the list of models answers without a key: a key of another kind is
        //       named here, before the first call is refused
        $nvidia = $raw('NVIDIA_API_KEY');
        if ($nvidia !== null && !str_starts_with(trim($nvidia), 'nvapi-')) {
            $out[] = [self::WARN, 'NVIDIA_API_KEY', t('service.doctor.nvidia_klyuch_vid')];
        }
        // spec: brief/models.md#провайдеры-gemini-и-vertex — a key of the wrong kind is named before the first call fails
        $gemini = $raw('GEMINI_API_KEY');
        if ($gemini !== null && str_starts_with(ltrim($gemini), '{')) {
            $out[] = [self::FAIL, 'GEMINI_API_KEY', t('service.doctor.gemini_klyuch_ne_json')];
        }
        if ($raw('VERTEX_CREDENTIALS') !== null) {
            try {
                \OpenCCK\Infrastructure\Config\LlmSettings::fromEnv(['VERTEX_CREDENTIALS' => $raw('VERTEX_CREDENTIALS'), 'VERTEX_PROJECT_ID' => $raw('VERTEX_PROJECT_ID'), 'VERTEX_REGION' => $raw('VERTEX_REGION')]);
                $out[] = [self::OK, 'Vertex', t('service.doctor.vertex_akkaunt_chitaetsya')];
            } catch (\OpenCCK\Infrastructure\Config\ConfigException $e) {
                $out[] = [self::FAIL, 'Vertex', $e->getMessage()];
            }
        }
        $key = $raw('SECRETS_MASTER_KEY');
        $out[] = match (true) {
            $key === null => [self::WARN, t('service.doctor.hranilische_sekretov'), t('service.doctor.secrets_key_pust_sekrety_ssh')],
            strlen((string) base64_decode($key, true)) === 32 => [self::OK, t('service.doctor.hranilische_sekretov'), t('service.doctor.klyuch_32_bayta')],
            default => [self::FAIL, t('service.doctor.hranilische_sekretov'), t('service.doctor.secrets_key_32_bayta_v')],
        };
        // the webhook goes to TELEGRAM_WEBHOOK_URL when it is set (a local server, an address of the installation), else APP_URL
        $appUrl = $raw('TELEGRAM_MODE') === 'polling' ? null : ($raw('TELEGRAM_WEBHOOK_URL') ?? $raw('APP_URL'));
        $out[] = $telegramOff ? null : ($appUrl !== null
            ? ($raw('TELEGRAM_WEBHOOK_SECRET') !== null ? [self::OK, 'Telegram', t('service.doctor.webhook_na') . $appUrl] : [self::FAIL, 'Telegram', t('service.doctor.app_url_zadan_a_telegram')])
            : [self::OK, 'Telegram', t('service.doctor.long_polling_app_url_pust')]);
        $out = array_values(array_filter($out, static fn(?array $line): bool => $line !== null));
        $zone = $raw('AGENT_OWNER_TIMEZONE') ?? '+03:00';
        try {
            new DateTimeZone($zone);
            $out[] = [self::OK, t('service.doctor.chasovoy_poyas'), $zone];
        } catch (Throwable) {
            $out[] = [self::FAIL, t('service.doctor.chasovoy_poyas'), t('service.doctor.owner_timezone_ne_raspoznan') . $zone];
        }
        $quiet = $raw('QUIET_HOURS');
        if ($quiet !== null && preg_match('~^\d{1,2}-\d{1,2}$~', $quiet) !== 1) {
            $out[] = [self::WARN, t('service.doctor.tihie_chasy'), t('service.doctor.quiet_hours_s_do_naprimer')];
        }
        return $out;
    }

    /** @return array{string, string, string} */
    private function database(): array {
        $files = glob(rtrim($this->migrations, '/') . '/*.sql');
        $files = $files === false ? [] : $files;
        $latest = 0;
        foreach ($files as $file) {
            $latest = max($latest, (int) basename($file));
        }
        if ($this->db === null) {
            return [self::FAIL, t('service.doctor.baza'), t('service.doctor.net_soedineniya')];
        }
        try {
            $row = $this->db->query('SELECT coalesce(max(version), 0) AS v FROM schema_migrations')->fetchRow();
        } catch (Throwable $e) {
            return [self::FAIL, t('service.doctor.baza'), t('service.doctor.zapros_ne_proshel') . $e::class];
        }
        $applied = isset($row['v']) && is_int($row['v']) ? $row['v'] : 0;
        return $applied === $latest
            ? [self::OK, t('service.doctor.baza'), sprintf(t('service.doctor.migratsii_primeneny'), $applied)]
            : [self::FAIL, t('service.doctor.baza'), sprintf(t('service.doctor.primeneno_iz_migratsiy_perezapustite_pri'), $applied, $latest)];
    }

    /**
     * Stored settings a release renamed or removed: they are not applied, the owner should know and may remove them.
     *
     * spec: brief/operations.md#настройки-агента
     * @return list<array{string, string, string}>
     */
    private function outdated(): array {
        try {
            $keys = $this->unknownSettings === null ? [] : ($this->unknownSettings)();
        } catch (Throwable) {
            return [];
        }
        return $keys === [] ? [] : [[self::WARN, t('service.doctor.settings_unknown'), sprintf(t('service.doctor.settings_unknown_list'), implode(', ', $keys))]];
    }

    /**
     * Without a judge a rule of the prompt the agent proposes cannot be checked, so it is never switched on.
     *
     * spec: brief/self-improvement.md#границы
     * @return list<array{string, string, string}>
     */
    private function judge(): array {
        return Env::raw($this->env, 'EVAL_JUDGE_MODEL') !== null ? [] : [[self::WARN, t('service.doctor.judge'), t('service.doctor.judge_missing')]];
    }

    /**
     * The data folder is a mount of the host: the application writes its archives and marks there as its own user.
     *
     * @return array{string, string, string}
     */
    private function writable(): array {
        return is_dir($this->storage) && is_writable($this->storage)
            ? [self::OK, t('service.doctor.storage'), t('service.doctor.storage_ok')]
            : [self::FAIL, t('service.doctor.storage'), t('service.doctor.storage_readonly')];
    }

    /** @return array{string, string, string} */
    private function disk(): array {
        $free = @disk_free_space($this->storage);
        $total = @disk_total_space($this->storage);
        if ($free === false || $total === false || $total <= 0.0) {
            return [self::WARN, t('service.doctor.disk'), t('service.doctor.mesto_ne_uznat')];
        }
        $share = $free / $total;
        $text = sprintf(t('service.doctor.svobodno_gb'), $free / 1e9, $share * 100.0);
        return match (true) {
            $share < 0.05 => [self::FAIL, t('service.doctor.disk'), $text . t('service.doctor.uberite_starye_obrazy_docker_image')],
            $share < 0.15 => [self::WARN, t('service.doctor.disk'), $text],
            default => [self::OK, t('service.doctor.disk'), $text],
        };
    }

    /** What the module of the Claude subscription says of itself: the CLI, the sign-in, the route. */
    private static function claudeState(string $name, string $body): string {
        if ($name !== 'claude-code' && $name !== 'antigravity') {
            return '';
        }
        /** @var mixed $data */
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return '';
        }
        $parts = [];
        foreach (['cli', 'auth', 'route'] as $key) {
            /** @var mixed $value */
            $value = $data[$key] ?? null;
            if (is_string($value) && preg_match('~^[A-Za-z0-9._-]{1,32}$~', $value) === 1) {
                $parts[] = $key . ': ' . $value;
            }
        }
        return $parts === [] ? '' : ' (' . implode(', ', $parts) . ')';
    }

    /** How many files of the top of the workspace the sandbox says belong to a user of the host. */
    private static function hostFiles(string $body): int {
        /** @var mixed $data */
        $data = json_decode($body, true);
        /** @var mixed $count */
        $count = is_array($data) ? ($data['host_files'] ?? null) : null;
        return is_int($count) && $count > 0 ? $count : 0;
    }

    /** @return list<array{string, string, string}> */
    private function services(): array {
        $out = [];
        foreach ([
            t('service.doctor.sandbox') => ['SANDBOX_TOKEN', Env::raw($this->env, 'SANDBOX_URL') ?? 'http://sandbox:9000'],
            t('service.doctor.browser') => ['BROWSER_TOKEN', Env::raw($this->env, 'BROWSER_URL') ?? 'http://browser:3000'],
            // spec: brief/skills-mcp.md#сервис-профиль-и-инструмент — modules in their compose profiles
            'media-video' => ['MEDIA_VIDEO_TOKEN', Env::raw($this->env, 'MEDIA_VIDEO_URL') ?? 'http://media-video:8091'],
            'media-docs' => ['MEDIA_DOCS_TOKEN', Env::raw($this->env, 'MEDIA_DOCS_URL') ?? 'http://media-docs:8092'],
            // spec: brief/models.md#сервис-claude-code-и-шлюз-допуска — healthy is the CLI found and new enough; the sign-in and the route are said
            'claude-code' => ['CLAUDE_CODE_TOKEN', Env::raw($this->env, 'CLAUDE_CODE_URL') ?? 'http://claude-code:8094'],
            // spec: brief/models.md#google-по-подписке — the same words of health: the CLI, the sign-in, the route
            'antigravity' => ['ANTIGRAVITY_TOKEN', Env::raw($this->env, 'ANTIGRAVITY_URL') ?? 'http://antigravity:8095'],
        ] as $name => [$token, $url]) {
            if (Env::raw($this->env, $token) === null) {
                $out[] = [self::WARN, $name, $token . t('service.doctor.pust_vyklyuchen')];
                continue;
            }
            if ($this->http === null) {
                continue;
            }
            try {
                $response = $this->http->request(new Request($url . '/health'), new TimeoutCancellation(5));
                $body = $response->getBody()->buffer(limit: 10_000);
                $hostFiles = $name === t('service.doctor.sandbox') ? self::hostFiles($body) : 0;
                $out[] = match (true) {
                    $response->getStatus() !== 200 => [self::FAIL, $name, t('service.doctor.otvet') . $response->getStatus()],
                    // spec: brief/agent-loop.md#раскладка-каталогов — files of a user of the host in the folders of members
                    $hostFiles > 0 => [self::WARN, $name, t('service.doctor.otvechaet') . '; ' . sprintf(t('service.doctor.host_files'), $hostFiles)],
                    default => [self::OK, $name, t('service.doctor.otvechaet') . self::claudeState($name, $body)],
                };
            } catch (Throwable $e) {
                $out[] = [self::FAIL, $name, t('service.doctor.ne_otvechaet') . $e::class . ') — docker compose ps' . ($name === t('service.doctor.sandbox') ? '' : t('service.doctor.profile'))];
            }
        }
        return $out;
    }

    /**
     * spec: brief/connections.md#веб-приложение — the web app is optional: without it / answers with the name and the
     *       version of the agent, so a silent container is a warning, not a failure
     *
     * @return list<array{string, string, string}>
     */
    private function web(): array {
        $url = Env::raw($this->env, 'WEB_URL') ?? 'http://web:8080';
        if (strtolower($url) === 'off') {
            return [[self::WARN, 'web', t('service.doctor.web_off')]];
        }
        if ($this->http === null) {
            return [];
        }
        try {
            $response = $this->http->request(new Request(rtrim($url, '/') . '/'), new TimeoutCancellation(5));
            $response->getBody()->buffer(limit: 100_000);
            $ok = $response->getStatus() === 200;
        } catch (Throwable) {
            $ok = false;
        }
        return $ok ? [[self::OK, 'web', t('service.doctor.otvechaet')], $this->webLogin()] : [[self::WARN, 'web', t('service.doctor.web_down')]];
    }

    /**
     * How one signs in to the web app here: the mdc1. line always; with Telegram the Mini App and the link to the bot;
     * Telegram OpenID Connect only with the secret of BotFather and https — what is missing is named.
     * spec: brief/client-app.md#вход-в-клиентское-приложение
     *
     * @return array{string, string, string}
     */
    private function webLogin(): array {
        $ways = [t('service.doctor.web_login_line')];
        if (Env::raw($this->env, 'TELEGRAM_BOT_TOKEN') === null) {
            return [self::OK, 'web login', implode('; ', $ways)];
        }
        $ways[] = t('service.doctor.web_login_telegram');
        $https = str_starts_with(Env::raw($this->env, 'APP_URL') ?? '', 'https://');
        $ways[] = $https && Env::raw($this->env, 'TELEGRAM_LOGIN_CLIENT_SECRET') !== null
            ? t('service.doctor.web_login_oidc')
            : t('service.doctor.web_login_no_oidc');
        return [self::OK, 'web login', implode('; ', $ways)];
    }
}
