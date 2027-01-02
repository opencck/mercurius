<?php

declare(strict_types=1);

/**
 * An import the owner confirmed, the database and its migrations, members, the vault, settings over .env, the language.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\Telegram\TelegramMessenger;
use OpenCCK\App\Agent\Tool\Guard\SecretMasker;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Infrastructure\Config\AgentSettings;
use OpenCCK\Infrastructure\Config\Config;
use OpenCCK\Infrastructure\Config\ConfigException;
use OpenCCK\Infrastructure\Config\LlmSettings;
use OpenCCK\Infrastructure\Config\MemorySettings;
use OpenCCK\Infrastructure\Config\SandboxSettings;
use OpenCCK\Infrastructure\Config\TelegramSettings;
use OpenCCK\Infrastructure\Config\TraceSettings;
use OpenCCK\Infrastructure\Config\VaultSettings;
use OpenCCK\Infrastructure\Database\Database;
use OpenCCK\Infrastructure\Database\Migrator;
use OpenCCK\Infrastructure\Http\HttpClients;
use OpenCCK\Infrastructure\Repository\PostgresMemberRepository;
use OpenCCK\Infrastructure\Repository\PostgresSecretRepository;

/**
 * Made by the parts before this one:
 *
 * @var OpenCCK\Infrastructure\Config\Config $config
 * @var Monolog\Logger $logger
 * @var OpenCCK\Infrastructure\Config\TelegramSettings $telegram
 * @var OpenCCK\Infrastructure\Config\VaultSettings $vaultSettings
 */

// spec: brief/operations.md#экспорт-и-импорт-агента — an import the owner confirmed is applied before the database is used
$postgresAccess = ['host' => $config->postgres->host, 'port' => $config->postgres->port, 'user' => $config->postgres->user, 'password' => $config->postgres->password(), 'name' => $config->postgres->database];
$agentImport = new \OpenCCK\App\Export\AgentImport(\OpenCCK\App\Export\ProcessRunner::closure(), $postgresAccess, PATH_ROOT . '/storage');
$imported = null;
$importFailed = false;
try {
    $imported = $agentImport->apply();
    if ($imported !== null) {
        $logger->notice('Import applied', ['commit' => $imported['commit']]);
    }
} catch (Throwable $e) {
    $importFailed = true;
    $logger->critical('Import not applied', ['error' => $e::class, 'message' => mb_substr($e->getMessage(), 0, 300)]);
}
// the vault key an import brought: the secrets of its dump are sealed by it
$importedKey = \OpenCCK\App\Export\AgentImport::secretsKey(PATH_ROOT . '/storage');
if ($importedKey !== null && $importedKey !== ($_ENV['SECRETS_MASTER_KEY'] ?? null)) {
    SecretMasker::remember($importedKey);
    try {
        $vaultSettings = VaultSettings::fromEnv(['SECRETS_MASTER_KEY' => $importedKey] + $_ENV);
        $logger->notice('The vault key of an imported archive is used instead of SECRETS_MASTER_KEY');
    } catch (ConfigException $e) {
        $logger->error('The vault key of an imported archive is not valid', ['error' => $e->getMessage()]);
    }
}
$db = Database::pool($config->postgres);
$applied = (new Migrator($db, $logger))->migrate(Migrator::loadDirectories(...\OpenCCK\Infrastructure\Database\MigrationFolders::of(PATH_ROOT)));
$logger->info('Migrations checked', ['applied' => $applied]);
// spec: brief/members.md#свои-роли — a running instance moves to roles with the permission owner before anything reads a role
// spec: brief/members.md#связь-аккаунтов — the owner's accounts from .env, one per messenger
$agentOwnerAccounts = new \OpenCCK\App\Service\AgentOwnerAccounts([TelegramMessenger::NAME => $telegram->ownerId, \Mercurius\Messenger\Slack\SlackMessenger::NAME => \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SLACK_AGENT_OWNER_ID') ?? '']);
// spec: brief/connections.md#вход-клиента-без-мессенджеров — with no messenger account at all the first owner has a
//       neutral identity, and is reached in the private chat of the desktop client (`ws:p<id>`)
$messengerless = !$telegram->enabled && $agentOwnerAccounts->first() === null;
[$firstAgentOwnerMessenger, $firstAgentOwnerId] = $agentOwnerAccounts->first() ?? ($telegram->enabled ? [TelegramMessenger::NAME, $telegram->ownerId] : ['local', 'owner']);
$upgraded = (new \OpenCCK\App\Service\AgentOwnerRoleUpgrade($db))->run($firstAgentOwnerMessenger, $firstAgentOwnerId);
if ($upgraded > 0) {
    $logger->notice('Owner roles upgraded', ['members' => $upgraded]);
}

// spec: brief/operations.md#настройки-агента — settings from the dialog over .env; a stored value is checked by the start checks
// when it is kept, and once more here: if they fail, the agent starts on .env and says why.
// spec: brief/operations.md#суточные-чистки — the parts add their works, the last one starts them
$cleanupMarks = new \OpenCCK\Infrastructure\Repository\PostgresCleanupMarkRepository($db);
$dailyCleanup = new \OpenCCK\App\Service\DailyCleanup($cleanupMarks, $logger);
$members = new PostgresMemberRepository($db);
// spec: brief/members.md#несколько-пользователей — TELEGRAM_AGENT_OWNER_ID is the first owner; ownership may pass on, the owner is asked here
// spec: brief/members.md#связь-аккаунтов — the configured accounts are the owner's at once; whoever wrote from one
// before is merged into the owner
$configAgentOwner = $agentOwnerAccounts->ensure($members, new \OpenCCK\Infrastructure\Repository\PostgresMemberMerge($db))
    // an instance that already has an owner and switched its messengers off keeps that owner, not a second one
    ?? ($messengerless ? $members->agentOwner() : null)
    ?? $members->ensureAgentOwner($firstAgentOwnerMessenger, $firstAgentOwnerId, null);
if ($messengerless) {
    $members->bindMessengerAccount($configAgentOwner->id, \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, 'p' . $configAgentOwner->id);
    [$firstAgentOwnerMessenger, $firstAgentOwnerId] = [\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, 'p' . $configAgentOwner->id];
}
$agentOwnerDirectory = new \OpenCCK\App\Service\AgentOwnerDirectory($members, $firstAgentOwnerMessenger, $firstAgentOwnerId);
// spec: brief/members.md#несколько-пользователей — the owner reads every secret but a former owner's
$vault = new Vault(new PostgresSecretRepository($db), $vaultSettings->key(), hidden: $agentOwnerDirectory->isFormerAgentOwner(...));
$restarter = new \OpenCCK\App\Settings\Restarter();
$validateSettings = static function (array $env): ?string {
    try {
        $checked = Config::fromEnv($env);
        TelegramSettings::fromEnv($env, $checked->appUrl);
        LlmSettings::fromEnv($env);
        AgentSettings::fromEnv($env);
        SandboxSettings::fromEnv($env);
        TraceSettings::fromEnv($env);
        MemorySettings::fromEnv($env);
        VaultSettings::fromEnv($env);
        \OpenCCK\Infrastructure\Config\MediaSettings::fromEnv($env);
        \OpenCCK\Infrastructure\Config\SearchSettings::build($env, HttpClients::create(), ['openrouter' => \OpenCCK\Infrastructure\Config\Env::raw($env, 'OPENROUTER_API_KEY')]);
        try {
            new DateTimeZone(\OpenCCK\Infrastructure\Config\Env::raw($env, 'AGENT_OWNER_TIMEZONE') ?? '+03:00');
        } catch (Throwable) {
            return 'AGENT_OWNER_TIMEZONE: неизвестный часовой пояс — пример: Europe/Moscow или +03:00';
        }
        $quiet = \OpenCCK\Infrastructure\Config\Env::raw($env, 'QUIET_HOURS');
        if ($quiet !== null && preg_match('~^([01]?\d|2[0-3])-([01]?\d|2[0-3])$~', $quiet) !== 1) {
            return 'QUIET_HOURS: «с-до» в часах, например 23-8';
        }
    } catch (ConfigException $e) {
        return $e->getMessage();
    } catch (Throwable $e) {
        return $e::class;
    }
    return null;
};
$settingsService = new \OpenCCK\App\Settings\SettingsService(
    new \OpenCCK\Infrastructure\Repository\PostgresSettingRepository($db),
    $vault,
    $_ENV,
    $validateSettings,
    static fn(): ?Member => $agentOwnerDirectory->member(),
);
$overlay = $settingsService->overlay();
// spec: brief/operations.md#настройки-агента — a stored key the release no longer has is not applied; it is named
if (($outdated = $settingsService->unknown()) !== []) {
    $logger->warning('Stored settings this version does not know', ['keys' => $outdated]);
}
$settingsProblem = $validateSettings($overlay);
if ($settingsProblem === null) {
    $_ENV = $overlay;
} else {
    $logger->error('Stored settings ignored: the agent starts on .env', ['problem' => $settingsProblem]);
}
// spec: brief/operations.md#язык-агента — the language of everything the agent writes itself; Russian by default
/** @var mixed $agentLanguage */
$agentLanguage = $_ENV['AGENT_LANGUAGE'] ?? 'ru';
$languages = new \OpenCCK\Infrastructure\I18n\ScopedTranslator(new \Mercurius\I18n\CatalogTranslator(is_string($agentLanguage) ? $agentLanguage : 'ru', \Mercurius\I18n\Catalogs::bundled()), \Mercurius\I18n\Catalogs::bundled());
\Mercurius\I18n\Lang::use($languages);
$logger->info('Agent language', ['language' => \Mercurius\I18n\Lang::current()->language()]);
try {
    $llmSettings = LlmSettings::fromEnv($_ENV);
    $agentSettings = AgentSettings::fromEnv($_ENV);
    $sandboxSettings = SandboxSettings::fromEnv($_ENV);
    $traceSettings = TraceSettings::fromEnv($_ENV);
    $memorySettings = MemorySettings::fromEnv($_ENV);
} catch (ConfigException $e) {
    $logger->critical('Configuration error', ['message' => $e->getMessage()]);
    exit(78); // EX_CONFIG
}
