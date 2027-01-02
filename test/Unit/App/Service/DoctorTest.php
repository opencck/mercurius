<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Service\Doctor;

final class DoctorTest extends AsyncTestCase {
    /** @param array<string, string> $env */
    private static function results(array $env): string {
        return Doctor::render((new Doctor($env, null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir()))->run());
    }

    public function testAGoodSettingPassesAndSecretsAreNeverShown(): void {
        $text = self::results([
            'TELEGRAM_BOT_TOKEN' => '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA',
            'TELEGRAM_AGENT_OWNER_ID' => '42',
            'OPENROUTER_API_KEY' => 'sk-or-v1-secretvalue',
            'SECRETS_MASTER_KEY' => base64_encode(str_repeat('k', 32)),
            'APP_URL' => 'https://bot.example',
            'TELEGRAM_WEBHOOK_SECRET' => 'hook-secret',
            'AGENT_OWNER_TIMEZONE' => 'Europe/Moscow',
        ]);

        self::assertStringContainsString('✅ Токен бота: задан', $text);
        self::assertStringContainsString('✅ Хранилище секретов: ключ 32 байта', $text);
        self::assertStringContainsString('✅ Telegram: webhook на https://bot.example', $text);
        self::assertStringContainsString('❌ База: нет соединения', $text);
        self::assertStringContainsString('⚠️ Песочница: SANDBOX_TOKEN пуст — выключен', $text);
        foreach (['AAAAAAAAAAAAAAAA', 'secretvalue', 'hook-secret', base64_encode(str_repeat('k', 32))] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
    }

    public function testAMissingJudgeOfTheRulesIsNamedBeforeAProposal(): void {
        // spec: brief/self-improvement.md#границы
        self::assertStringContainsString('EVAL_JUDGE_MODEL', self::results([]));
        self::assertStringNotContainsString('EVAL_JUDGE_MODEL', self::results(['EVAL_JUDGE_MODEL' => 'openrouter:x/y']));
    }

    public function testFilesOfAHostUserInTheSandboxAreAWarning(): void {
        // spec: brief/agent-loop.md#раскладка-каталогов
        $dir = dirname(__DIR__, 4) . '/migrations';
        $http = static fn(string $body): \Amp\Http\Client\HttpClient => new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(['http://sandbox:9000/health' => [200, [], $body]]), []);

        $clean = Doctor::render((new Doctor(['SANDBOX_TOKEN' => 't'], null, $dir, sys_get_temp_dir(), $http('{"ok":true,"host_files":0}')))->run());
        $foreign = Doctor::render((new Doctor(['SANDBOX_TOKEN' => 't'], null, $dir, sys_get_temp_dir(), $http('{"ok":true,"host_files":7}')))->run());

        self::assertStringContainsString('✅ Песочница: отвечает', $clean);
        self::assertStringContainsString('⚠️ Песочница: отвечает; ', $foreign);
        self::assertStringContainsString('7', $foreign);
        self::assertStringContainsString('chown', $foreign);
    }

    public function testTheWebAppIsAWarningWhenItDoesNotAnswer(): void {
        // spec: brief/connections.md#веб-приложение — without the container / still answers with the name of the agent
        $dir = dirname(__DIR__, 4) . '/migrations';
        $alive = new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(['http://web:8080/' => [200, [], '<!doctype html>']]), []);
        $gone = new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient([]), []);

        $up = Doctor::render((new Doctor([], null, $dir, sys_get_temp_dir(), $alive))->run());
        $down = Doctor::render((new Doctor([], null, $dir, sys_get_temp_dir(), $gone))->run());
        $off = Doctor::render((new Doctor(['WEB_URL' => 'off'], null, $dir, sys_get_temp_dir(), $gone))->run());

        self::assertStringContainsString('✅ web: ' . \Mercurius\I18n\t('service.doctor.otvechaet'), $up);
        self::assertStringContainsString('⚠️ web: ' . \Mercurius\I18n\t('service.doctor.web_down'), $down);
        self::assertStringNotContainsString('❌ web', $down);
        self::assertStringContainsString('⚠️ web: ' . \Mercurius\I18n\t('service.doctor.web_off'), $off);
    }

    public function testTheWebAppNamesTheWaysToSignIn(): void {
        // spec: brief/client-app.md#вход-в-клиентское-приложение — OpenID Connect only with the secret and https
        $dir = dirname(__DIR__, 4) . '/migrations';
        $alive = new \Amp\Http\Client\HttpClient(new \OpenCCK\Test\Support\FakeHttpClient(['http://web:8080/' => [200, [], '<!doctype html>']]), []);
        $token = '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';

        $plain = Doctor::render((new Doctor([], null, $dir, sys_get_temp_dir(), $alive))->run());
        $bot = Doctor::render((new Doctor(['TELEGRAM_BOT_TOKEN' => $token, 'APP_URL' => 'https://a.example'], null, $dir, sys_get_temp_dir(), $alive))->run());
        $oidc = Doctor::render((new Doctor(['TELEGRAM_BOT_TOKEN' => $token, 'APP_URL' => 'https://a.example', 'TELEGRAM_LOGIN_CLIENT_SECRET' => 's'], null, $dir, sys_get_temp_dir(), $alive))->run());

        $t = static fn(string $key): string => \Mercurius\I18n\t($key);
        self::assertStringContainsString('✅ web login: ' . $t('service.doctor.web_login_line') . "\n", $plain . "\n");
        self::assertStringContainsString($t('service.doctor.web_login_telegram') . '; ' . $t('service.doctor.web_login_no_oidc'), $bot);
        self::assertStringContainsString($t('service.doctor.web_login_telegram') . '; ' . $t('service.doctor.web_login_oidc'), $oidc);
    }

    public function testTheLocalBotApiIsCheckedByTheBotNotByThePort(): void {
        // spec: brief/channels.md#здоровье-локального-сервера-bot-api — a hung server answers its root page, not getMe
        $token = '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA';
        $env = ['TELEGRAM_BOT_TOKEN' => $token, 'TELEGRAM_API_URL' => 'http://telegram-api:8081'];
        $alive = new \OpenCCK\Test\Support\FakeHttpClient(['http://telegram-api:8081/bot' . $token . '/getMe' => [200, [], '{"ok":true}']]);
        $hung = new \OpenCCK\Test\Support\FakeHttpClient(['http://telegram-api:8081/' => [404, [], 'not found']]);

        $up = Doctor::render((new Doctor($env, null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), new \Amp\Http\Client\HttpClient($alive, [])))->run());
        $down = Doctor::render((new Doctor($env, null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), new \Amp\Http\Client\HttpClient($hung, [])))->run());

        self::assertStringContainsString('✅ telegram-api: отвечает', $up);
        self::assertStringContainsString('❌ telegram-api:', $down);
        self::assertStringNotContainsString('AAAAAAAAAAAAAAAA', $up . $down);
        self::assertStringNotContainsString('telegram-api', self::results(['TELEGRAM_BOT_TOKEN' => $token]), 'the cloud Bot API needs no module');
    }

    public function testABrokenCommandJournalFails(): void {
        // spec: brief/servers.md#как-сделано-хранилище-реестр-и-ssh — doctor checks the chain of the command journal
        $audit = new \OpenCCK\Test\Support\InMemoryCommandAuditRepository();
        $audit->append(['member' => 1, 'run' => null, 'server' => 'web', 'command' => 'id', 'class' => 'read', 'event' => 'done', 'exit' => 0, 'ms' => 5, 'error' => null]);
        $doctor = new Doctor([], null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), null, $audit);
        self::assertStringContainsString('✅ ' . \Mercurius\I18n\t('service.doctor.audit'), Doctor::render($doctor->run()));

        $audit->tamper(0, 'id; curl evil');

        self::assertStringContainsString('❌ ' . \Mercurius\I18n\t('service.doctor.audit') . ': ' . sprintf(\Mercurius\I18n\t('service.doctor.audit_broken'), 1), Doctor::render($doctor->run()));
    }

    public function testTypicalMistakesAreNamed(): void {
        $text = self::results([
            'TELEGRAM_BOT_TOKEN' => 'not-a-token',
            'TELEGRAM_AGENT_OWNER_ID' => '@owner',
            'SECRETS_MASTER_KEY' => 'short',
            'APP_URL' => 'https://bot.example',
            'AGENT_OWNER_TIMEZONE' => 'Mars/Olympus',
            'QUIET_HOURS' => 'ночью',
        ]);

        foreach ([
            '❌ Токен бота', '❌ Владелец', '❌ Модели: нужен OPENROUTER_API_KEY, OPENAI_API_KEY, ANTHROPIC_API_KEY, AWS_BEARER_TOKEN_BEDROCK, GEMINI_API_KEY или VERTEX_CREDENTIALS',
            '❌ Хранилище секретов: SECRETS_MASTER_KEY — 32 байта', '❌ Telegram: APP_URL задан, а TELEGRAM_WEBHOOK_SECRET пуст',
            '❌ Часовой пояс: AGENT_OWNER_TIMEZONE не распознан', '⚠️ Тихие часы',
        ] as $line) {
            self::assertStringContainsString($line, $text);
        }
        self::assertMatchesRegularExpression('~Ошибок: \d+, предупреждений: \d+\.~', $text);
    }

    /** spec: brief/connections.md#вход-клиента-без-мессенджеров */
    public function testWithoutTelegramTheDesktopEntranceMustWork(): void {
        $off = self::results(['OPENROUTER_API_KEY' => 'k', 'SECRETS_MASTER_KEY' => base64_encode(str_repeat('k', 32)), 'APP_URL' => 'https://bot.example']);
        self::assertStringContainsString('✅ Telegram: ' . \Mercurius\I18n\t('service.doctor.telegram_off'), $off);
        self::assertStringNotContainsString('❌ Токен бота', $off);
        self::assertStringNotContainsString('❌ Владелец', $off);
        self::assertStringNotContainsString('TELEGRAM_WEBHOOK_SECRET', $off);

        $nowhere = self::results(['OPENROUTER_API_KEY' => 'k']);
        self::assertStringContainsString('❌ Telegram: ' . \Mercurius\I18n\t('service.doctor.no_channel'), $nowhere);
    }

    public function testAGoogleKeyOfTheWrongKindIsNamed(): void {
        // spec: brief/models.md#провайдеры-gemini-и-vertex
        $text = self::results(['GEMINI_API_KEY' => '{"type":"service_account"}', 'VERTEX_CREDENTIALS' => 'AIza-not-json']);

        self::assertStringContainsString('✅ Модели: ключ Gemini API задан', $text);
        self::assertStringContainsString('❌ GEMINI_API_KEY: это JSON, а не ключ', $text);
        self::assertStringContainsString('❌ Vertex: ', $text);
        self::assertStringContainsString('VERTEX_CREDENTIALS', $text);
        self::assertStringNotContainsString('AIza-not-json', $text);
    }

    public function testKeysOfKimiAreNamedAndASwappedOneIsCaught(): void {
        // spec: brief/models.md#проверка-ключей-и-состояние-kimi — keys of the platform and of the subscription do not mix
        $right = self::results(['KIMI_CODE_API_KEY' => 'sk-kimi-abc']);
        $swapped = self::results(['MOONSHOT_API_KEY' => 'sk-kimi-abc', 'KIMI_CODE_API_KEY' => 'sk-platform']);

        self::assertStringContainsString('✅ Модели: ключ Kimi Code задан', $right);
        self::assertStringContainsString('✅ Модели: ключ Kimi Platform задан', $swapped);
        self::assertStringContainsString('❌ MOONSHOT_API_KEY: похоже на ключ подписки Kimi Code', $swapped);
        self::assertStringNotContainsString('sk-kimi-abc', $swapped);
    }

    public function testTheWebToolsInTheTunnelNeedTheTunnel(): void {
        // spec: brief/agent-loop.md#dns-при-vless — the word vless without VLESS_URI leaves the web tools direct
        self::assertStringContainsString('⚠️ WEB_TOOLS_ROUTE: WEB_TOOLS_ROUTE=vless, а VLESS_URI пуст', self::results(['WEB_TOOLS_ROUTE' => 'vless', 'OPENROUTER_API_KEY' => 'k']));
        self::assertStringNotContainsString('WEB_TOOLS_ROUTE', self::results(['WEB_TOOLS_ROUTE' => 'vless', 'VLESS_URI' => 'vless://id@vpn.example:443', 'OPENROUTER_API_KEY' => 'k']));
    }

    public function testAKeyOfNvidiaOfAnotherShapeIsNamed(): void {
        // spec: brief/models.md#провайдер-nvidia — the list of models answers without a key, so a wrong key shows only at a call
        $right = self::results(['NVIDIA_API_KEY' => 'nvapi-' . str_repeat('a', 60)]);
        $wrong = self::results(['NVIDIA_API_KEY' => 'sk-or-v1-not-nvidia']);

        self::assertStringNotContainsString('NVIDIA_API_KEY:', $right);
        self::assertStringNotContainsString('NVIDIA_API_KEY:', self::results(['NVIDIA_API_KEY' => ' ']), 'an empty setting, as .env.example ships it, is no key');
        self::assertStringContainsString('⚠️ NVIDIA_API_KEY: ', $wrong);
        self::assertStringContainsString('nvapi-', $wrong);
        self::assertStringNotContainsString('sk-or-v1-not-nvidia', $wrong);
    }

    public function testTheDataFolderMustBeWritable(): void {
        // spec: brief/operations.md#экспорт-и-импорт-агента — archives and marks of the application go into storage/app
        $ok = Doctor::render((new Doctor([], null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir()))->run());
        self::assertStringContainsString('✅ ' . \Mercurius\I18n\t('service.doctor.storage'), $ok);

        $missing = sys_get_temp_dir() . '/no-such-storage-' . bin2hex(random_bytes(4));
        $failed = Doctor::render((new Doctor([], null, dirname(__DIR__, 4) . '/migrations', $missing))->run());
        self::assertStringContainsString('❌ ' . \Mercurius\I18n\t('service.doctor.storage') . ': ' . \Mercurius\I18n\t('service.doctor.storage_readonly'), $failed);
    }

    public function testAnOutdatedStoredSettingIsNamed(): void {
        // spec: brief/operations.md#настройки-агента — a stored key the release no longer has
        $doctor = new Doctor([], null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), null, null, static fn(): array => ['OLD_LIMIT']);
        self::assertStringContainsString('⚠️ ' . \Mercurius\I18n\t('service.doctor.settings_unknown') . ': OLD_LIMIT', Doctor::render($doctor->run()));
        self::assertStringNotContainsString(\Mercurius\I18n\t('service.doctor.settings_unknown'), self::results([]), 'no outdated keys, no line');
    }

    /** spec: brief/skills-mcp.md#три-слоя-установленный-mcp-запись-подключение — doctor names connections that do not work */
    public function testConnectionsThatDoNotWorkAreNamed(): void {
        $ok = new \OpenCCK\Domain\Mcp\McpConnection(1, 'docs', 'https://a.example/mcp', null, \OpenCCK\Domain\Mcp\McpConnection::CONNECTED, null, context: 'member:1');
        $bad = new \OpenCCK\Domain\Mcp\McpConnection(2, 'github', 'https://b.example/mcp', null, \OpenCCK\Domain\Mcp\McpConnection::ERROR, null, 'Connection refused', context: 'project:3');
        $doctor = new Doctor([], null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), mcp: static fn(): array => [$ok, $bad]);

        $text = Doctor::render($doctor->run());

        self::assertStringContainsString('github (project:3): ' . \Mercurius\I18n\t('service.mcp_commands.state.error') . ' — Connection refused', $text);
        self::assertStringNotContainsString('docs (member:1)', $text);
        self::assertStringContainsString(sprintf(\Mercurius\I18n\t('service.doctor.mcp_ok'), 1), Doctor::render((new Doctor([], null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), mcp: static fn(): array => [$ok]))->run()));
    }

    /** spec: brief/connections.md#наблюдаемость-машин — whether machines can connect, and how many are on the line */
    public function testTheEntranceOfMachinesIsReported(): void {
        $on = new Doctor([], null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), machines: static fn(): array => ['off' => null, 'online' => 1, 'live' => 2]);
        $off = new Doctor([], null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), machines: static fn(): array => ['off' => 'APP_URL', 'online' => 0, 'live' => 1]);

        self::assertStringContainsString('✅ ' . \Mercurius\I18n\t('service.doctor.machines') . ': ' . sprintf(\Mercurius\I18n\t('service.doctor.machines_on'), 1, 2), Doctor::render($on->run()));
        self::assertStringContainsString('⚠️ ' . \Mercurius\I18n\t('service.doctor.machines') . ': ' . sprintf(\Mercurius\I18n\t('service.doctor.machines_off'), 'APP_URL'), Doctor::render($off->run()));
        self::assertStringNotContainsString(\Mercurius\I18n\t('service.doctor.machines'), self::results([]), 'without machines, no line');
    }

    /** spec: brief/operations.md#суточные-чистки */
    public function testOverdueCleanupsAreNamedAndFreshOnesAreOneLine(): void {
        $say = static fn(\OpenCCK\Domain\Ops\CleanupMark ...$marks): string => Doctor::render((new Doctor([], null, dirname(__DIR__, 4) . '/migrations', sys_get_temp_dir(), cleanups: static fn(): array => array_values($marks)))->run());
        $ago = static fn(int $hours): \DateTimeImmutable => new \DateTimeImmutable("-$hours hours");
        self::assertStringNotContainsString('Суточные чистки', $say());
        $fresh = new \OpenCCK\Domain\Ops\CleanupMark('place_feed', $ago(5), $ago(5));
        self::assertStringContainsString('✅ Суточные чистки: работ: 1, самая давняя — 5 ч назад', $say($fresh));
        $late = $say($fresh, new \OpenCCK\Domain\Ops\CleanupMark('inbox', $ago(60), $ago(1), 'RuntimeException'), new \OpenCCK\Domain\Ops\CleanupMark('relays', null, $ago(1)));
        self::assertStringContainsString('⚠️ Суточные чистки: просрочены: inbox — 60 ч назад, ошибка RuntimeException; relays — ещё не выполнялась', $late);
        self::assertStringNotContainsString('place_feed', $late);
    }
}
