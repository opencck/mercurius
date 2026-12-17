<?php

declare(strict_types=1);

/**
 * The channel: Telegram (directly, by proxy or VLESS; the cloud Bot API or a local server) and the WebSocket API.
 *
 * A part of the start of the agent: bootstrap/index.php includes the parts in order, in one scope. A part reads what the parts
 * before it made and leaves what it makes to the parts after it.
 */

use Mercurius\Messenger\Telegram\TelegramApi;
use Mercurius\Messenger\Telegram\TelegramMessenger;
use OpenCCK\Infrastructure\Http\HttpClients;

/**
 * Made by the parts before this one:
 *
 * @var Monolog\Logger $logger
 * @var OpenCCK\App\Settings\SettingsService $settingsService
 * @var OpenCCK\Infrastructure\Config\TelegramSettings $telegram
 * @var Amp\Postgres\PostgresConnectionPool $db
 * @var OpenCCK\App\Service\AgentOwnerAccounts $agentOwnerAccounts
 * @var OpenCCK\App\Service\AgentOwnerDirectory $agentOwnerDirectory
 */

// Messenger: Telegram — directly, through a proxy or VLESS (TELEGRAM_PROXY); the cloud Bot API or a local server.
// spec: brief/channels.md#telegram-прокси-и-локальный-сервер-bot-api
// a local server is reached directly, the cloud through the route (its logOut too)
$telegramHttp = HttpClients::create($telegram->apiRoute(), $logger);
$telegramCloudHttp = $telegram->apiUrl === null ? $telegramHttp : HttpClients::create($telegram->route(), $logger);
$telegramFiles = rtrim($telegram->filesRoot, '/') . '/';
// a local server keeps files on its disk; they are read only inside its folder, up to the limit
$telegramLocalFile = static function (string $path, int $maxBytes) use ($telegramFiles): ?string {
    if (!str_starts_with($path, $telegramFiles) || str_contains($path, '..')) {
        return null;
    }
    try {
        return \Amp\File\getSize($path) > $maxBytes ? null : \Amp\File\read($path);
    } catch (\Amp\File\FilesystemException) {
        return null;
    }
};
// the same file copied by parts: gigabytes are never held whole
$telegramLocalCopy = static function (string $path, string $to, int $maxBytes) use ($telegramFiles): bool {
    if (!str_starts_with($path, $telegramFiles) || str_contains($path, '..')) {
        return false;
    }
    try {
        if (\Amp\File\getSize($path) > $maxBytes) {
            return false;
        }
        $in = \Amp\File\openFile($path, 'r');
        $out = \Amp\File\openFile($to, 'w');
        try {
            \Amp\ByteStream\pipe($in, $out);
        } finally {
            $in->close();
            $out->close();
        }
        return true;
    } catch (\Amp\File\FilesystemException | \Amp\ByteStream\StreamException) {
        return false;
    }
};
// spec: brief/connections.md#вход-клиента-без-мессенджеров — no bot token, no Bot API client: nothing calls Telegram
$telegramApi = $telegram->enabled ? new TelegramApi($telegram->token(), $telegramHttp, $telegram->apiUrl ?? TelegramApi::DEFAULT_BASE_URL, localFile: $telegramLocalFile, localCopy: $telegramLocalCopy) : null;
if ($telegramApi === null) {
    $logger->notice('Telegram is off: no TELEGRAM_BOT_TOKEN; people reach the agent in the desktop client');
}
// Once, when moving to a local server, the bot leaves the cloud Bot API (logOut): updates then go to the local one.
// Back to the cloud — the marker is removed; Telegram lets a bot back only 10 minutes after logOut.
$cloudLoggedOut = PATH_ROOT . '/storage/telegram-cloud-logged-out';
if ($telegram->enabled && $telegram->apiUrl !== null && !is_file($cloudLoggedOut)) {
    try {
        (new TelegramApi($telegram->token(), $telegramCloudHttp))->call('logOut');
        $logger->notice('The bot left the cloud Bot API for the local server');
    } catch (\Mercurius\Messenger\Telegram\TelegramException $e) {
        $logger->notice('Cloud logOut', ['result' => mb_substr($e->getMessage(), 0, 200)]);
    }
    @file_put_contents($cloudLoggedOut, date('c'));
} elseif ($telegram->apiUrl === null && is_file($cloudLoggedOut)) {
    @unlink($cloudLoggedOut);
}
$logger->info('Telegram route', ['proxy' => $telegram->route() === null ? 'direct' : (str_starts_with($telegram->route(), 'vless') ? 'vless' : 'proxy'), 'api' => $telegram->apiUrl ?? 'cloud']);
// spec: brief/operations.md#второй-мессенджер-websocket-api — chats ws:… go to the WebSocket API, the rest to Telegram
$wsMessenger = new \Mercurius\Messenger\Websocket\WebsocketMessenger();
// spec: brief/channels.md#slack-подключение — Slack is on when both tokens are set; its chats are slack:…; the route is
// SLACK_PROXY (direct — none), else the proxy of the installation
$slackGateway = null;
$slackBotToken = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SLACK_BOT_TOKEN');
$slackAppToken = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SLACK_APP_TOKEN');
if ($slackBotToken !== null && $slackAppToken !== null) {
    $slackProxy = \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SLACK_PROXY') ?? \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'DEFAULT_PROXY');
    $slackApi = new \Mercurius\Messenger\Slack\SlackApi(HttpClients::create($slackProxy === null || strtolower($slackProxy) === 'direct' ? null : $slackProxy, $logger), $slackBotToken, $logger);
    $slackGateway = new \Mercurius\Messenger\Slack\SlackGateway($slackApi, $slackAppToken, $logger, replyInThread: $settingsService->current('SLACK_REPLY_IN_THREAD') !== '0');
}
unset($slackBotToken, $slackAppToken);
// SLACK_MODE=webhook with SLACK_SIGNING_SECRET — Slack comes over HTTP (POST /slack/events) instead of Socket Mode
$slackSigningSecret = $slackGateway !== null && strtolower(\OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SLACK_MODE') ?? '') === 'webhook'
    ? \OpenCCK\Infrastructure\Config\Env::raw($_ENV, 'SLACK_SIGNING_SECRET')
    : null;
// spec: brief/connections.md#вход-клиента-без-мессенджеров — Telegram off: its place in the routing is a channel that
//       refuses, so a message for a Telegram chat fails instead of going out
$telegramMessenger = $telegramApi !== null ? new TelegramMessenger($telegramApi, logger: $logger) : null;
$messenger = new \Mercurius\Messenger\RoutingMessenger($telegramMessenger ?? new \OpenCCK\Infrastructure\Messenger\OffMessenger(TelegramMessenger::NAME), [\Mercurius\Messenger\Websocket\WebsocketMessenger::PREFIX => $wsMessenger, ...($slackGateway === null ? [] : [\Mercurius\Messenger\Slack\SlackMessenger::PREFIX => $slackGateway->messenger])]);
// the names of the messenger channels of the instance (not the agent network, not jobs)
$connectedMessengers = [...($telegram->enabled ? [TelegramMessenger::NAME] : []), \Mercurius\Messenger\Websocket\WebsocketMessenger::NAME, ...($slackGateway === null ? [] : [\Mercurius\Messenger\Slack\SlackMessenger::NAME])];
// spec: brief/channels.md#домашний-мессенджер — where a member is reached when no chat is given
$homeMessenger = \OpenCCK\App\Service\HomeMessenger::choose($settingsService->current('HOME_MESSENGER'), $connectedMessengers);
\OpenCCK\App\Service\HomeMessenger::usePrefixes([\Mercurius\Messenger\Websocket\WebsocketMessenger::NAME => \Mercurius\Messenger\Websocket\WebsocketMessenger::PREFIX, \Mercurius\Messenger\Slack\SlackMessenger::NAME => \Mercurius\Messenger\Slack\SlackMessenger::PREFIX]);
$agentOwnerDirectory->useHome($homeMessenger, $agentOwnerAccounts->in($homeMessenger), $connectedMessengers);
// spec: brief/channels.md#место-и-вид-чата — whether a place is shared is the word of its channel
\OpenCCK\App\Service\PlaceKind::use($messenger->kindOf(...));
// spec: brief/channels.md#slack-каналы-и-треды — a forum topic is a place of its own, a thread of Slack is its channel
\OpenCCK\App\Service\PlaceKind::useTopics(static fn(string $chatId): bool => $messenger->capabilitiesOf($chatId)->topics);
// spec: brief/members.md#свои-роли — the chat of the owners: a card or a notice for the owner reaches every owner
$messenger = new \OpenCCK\App\Service\AgentOwnersBroadcast($messenger, $agentOwnerDirectory, new \OpenCCK\Infrastructure\Repository\PostgresAgentOwnerCardRepository($db), $logger);
