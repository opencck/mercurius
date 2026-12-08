<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Config;

use OpenCCK\Infrastructure\Config\ConfigException;
use OpenCCK\Infrastructure\Config\TelegramSettings;
use PHPUnit\Framework\TestCase;

/**
 * How the application reaches Telegram: directly, through a proxy, through VLESS; the cloud Bot API or a local server.
 */
final class TelegramRouteTest extends TestCase {
    private const BASE = ['TELEGRAM_BOT_TOKEN' => '123456:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA', 'TELEGRAM_AGENT_OWNER_ID' => '42'];

    /** @param array<string, string> $env */
    private static function settings(array $env): TelegramSettings {
        return TelegramSettings::fromEnv(self::BASE + $env, null);
    }

    public function testDirectAndTheCloudByDefault(): void {
        $telegram = self::settings([]);

        self::assertNull($telegram->route());
        self::assertNull($telegram->apiUrl);
        self::assertSame(20_000_000, $telegram->fileLimit, 'the cloud gives a bot files up to 20 MB');
    }

    /**
     * spec: brief/channels.md#telegram-прокси-и-локальный-сервер-bot-api — a local server is a neighbour in the network
     *       of the installation: the app reaches it directly; the proxy is for the cloud only (found on F: through VLESS
     *       the name telegram-api was out of reach, and the bot stopped answering)
     */
    public function testALocalServerIsReachedDirectlyAndTheCloudThroughTheRoute(): void {
        $vless = ['TELEGRAM_PROXY' => 'vless', 'VLESS_URI' => 'vless://id@vpn.example:443?security=tls'];

        self::assertNull(self::settings($vless + ['TELEGRAM_API_URL' => 'http://telegram-api:8081'])->apiRoute(), 'the local server directly');
        self::assertSame('vless://id@vpn.example:443?security=tls', self::settings($vless + ['TELEGRAM_API_URL' => 'http://telegram-api:8081'])->route(), 'the cloud (its logOut) still through the route');
        self::assertSame('vless://id@vpn.example:443?security=tls', self::settings($vless)->apiRoute(), 'without a local server the API is the cloud');
    }

    /**
     * spec: brief/channels.md#telegram-прокси-и-локальный-сервер-bot-api — a local server calls the webhook at an address
     *       of the installation's network: an instance without a domain gets one (decision of the owner for F)
     */
    public function testALocalServerCallsTheWebhookAtAnInternalAddress(): void {
        $local = ['TELEGRAM_API_URL' => 'http://telegram-api:8081', 'TELEGRAM_WEBHOOK_SECRET' => str_repeat('s', 32)];

        $telegram = self::settings($local + ['TELEGRAM_WEBHOOK_URL' => 'http://app:8080']);
        self::assertSame('http://app:8080/telegram/webhook', $telegram->webhookUrl, 'no APP_URL is needed');

        try {
            self::settings(['TELEGRAM_WEBHOOK_SECRET' => str_repeat('s', 32), 'TELEGRAM_WEBHOOK_URL' => 'http://app:8080']);
            self::fail('the cloud Bot API calls only https');
        } catch (ConfigException $e) {
            self::assertStringContainsString('TELEGRAM_WEBHOOK_URL', $e->getMessage());
        }
        self::assertNull(self::settings($local + ['TELEGRAM_WEBHOOK_URL' => 'http://app:8080', 'TELEGRAM_MODE' => 'polling'])->webhookUrl, 'polling when asked');
    }

    public function testTheDefaultProxyWhenTelegramHasNoneOfItsOwn(): void {
        $default = ['DEFAULT_PROXY' => 'http://all.example:3128'];

        self::assertSame('http://all.example:3128', self::settings($default)->route());
        self::assertSame('socks5h://tg.example:1080', self::settings($default + ['TELEGRAM_PROXY' => 'socks5h://tg.example:1080'])->route(), 'its own proxy wins');
        self::assertSame('vless://id@vpn.example:443?security=tls', self::settings($default + ['TELEGRAM_PROXY' => 'vless', 'VLESS_URI' => 'vless://id@vpn.example:443?security=tls'])->route());
        self::assertNull(self::settings($default + ['TELEGRAM_PROXY' => 'direct'])->route(), 'the word direct keeps Telegram off the default proxy');
        self::assertNull(self::settings(['TELEGRAM_PROXY' => 'Direct'])->route());
        try {
            self::settings(['DEFAULT_PROXY' => 'vless']);
            self::fail('the default is a proxy, not a word');
        } catch (ConfigException $e) {
            self::assertStringContainsString('DEFAULT_PROXY', $e->getMessage());
        }
    }

    public function testAProxyOrVless(): void {
        self::assertSame('socks5h://user:pass@proxy.example:1080', self::settings(['TELEGRAM_PROXY' => 'socks5h://user:pass@proxy.example:1080'])->route());
        self::assertSame('http://10.0.0.2:3128', self::settings(['TELEGRAM_PROXY' => 'http://10.0.0.2:3128'])->route());
        self::assertSame('vless://id@vpn.example:443?security=tls', self::settings(['TELEGRAM_PROXY' => 'vless', 'VLESS_URI' => 'vless://id@vpn.example:443?security=tls'])->route(), 'the same VLESS as the models');
        self::assertStringNotContainsString('pass', print_r(self::settings(['TELEGRAM_PROXY' => 'socks5h://user:pass@proxy.example:1080']), true), 'a proxy password is not printed');

        foreach ([['TELEGRAM_PROXY' => 'vless'], ['TELEGRAM_PROXY' => 'ftp://x:1'], ['TELEGRAM_PROXY' => 'proxy.example:1080']] as $bad) {
            try {
                self::settings($bad);
                self::fail(json_encode($bad, JSON_THROW_ON_ERROR) . ' was taken');
            } catch (ConfigException $e) {
                self::assertStringContainsString('TELEGRAM_PROXY', $e->getMessage());
            }
        }
    }

    public function testALocalServerTakesBiggerFiles(): void {
        $local = self::settings(['TELEGRAM_API_URL' => 'http://telegram-api:8081/']);

        self::assertSame('http://telegram-api:8081', $local->apiUrl);
        self::assertSame(200_000_000, $local->fileLimit, '200 MB by default: the disk is not endless');
        self::assertSame('/var/lib/telegram-bot-api', $local->filesRoot);
        self::assertSame(1_000_000_000, self::settings(['TELEGRAM_API_URL' => 'http://telegram-api:8081', 'TELEGRAM_FILE_LIMIT_MB' => '1000'])->fileLimit);
        self::assertSame(20_000_000, self::settings(['TELEGRAM_FILE_LIMIT_MB' => '1000'])->fileLimit, 'the cloud stays at 20 MB whatever is set');

        $this->expectException(ConfigException::class);
        self::settings(['TELEGRAM_API_URL' => 'telegram-api:8081']);
    }

    public function testPollingWithAPublicAddressKeepsTheAddressForOtherUses(): void {
        $env = self::BASE + ['TELEGRAM_WEBHOOK_SECRET' => 'secret-secret-secret'];

        self::assertSame('https://bot.example/telegram/webhook', TelegramSettings::fromEnv($env, 'https://bot.example')->webhookUrl, 'a webhook by default with APP_URL');
        $polling = TelegramSettings::fromEnv(self::BASE + ['TELEGRAM_MODE' => 'polling'], 'https://bot.example');
        self::assertNull($polling->webhookUrl, 'long polling though APP_URL is set: the agent network still uses it');
        self::assertNull($polling->webhookSecret(), 'no secret needed for polling');

        $this->expectException(ConfigException::class);
        TelegramSettings::fromEnv(self::BASE + ['TELEGRAM_MODE' => 'webhook'], null);
    }

    /** spec: brief/connections.md#вход-клиента-без-мессенджеров — the bot token is not required any more */
    public function testWithoutABotTokenTelegramIsOff(): void {
        $off = TelegramSettings::fromEnv([], 'https://agent.example');

        self::assertFalse($off->enabled);
        self::assertSame('', $off->ownerId);
        self::assertNull($off->webhookUrl);
        self::assertNull($off->webhookSecret());
        self::assertTrue(TelegramSettings::fromEnv(self::BASE, null)->enabled);
    }

    public function testAnAgentOwnerIdWithoutATokenIsAMistakeNamedAsSuch(): void {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('TELEGRAM_BOT_TOKEN');
        TelegramSettings::fromEnv(['TELEGRAM_AGENT_OWNER_ID' => '42'], null);
    }

    public function testATokenStillNeedsTheAgentOwner(): void {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('TELEGRAM_AGENT_OWNER_ID');
        TelegramSettings::fromEnv(['TELEGRAM_BOT_TOKEN' => self::BASE['TELEGRAM_BOT_TOKEN']], null);
    }
}
