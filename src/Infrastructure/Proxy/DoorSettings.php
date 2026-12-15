<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Proxy;

use OpenCCK\Infrastructure\Config\ConfigException;
use OpenCCK\Infrastructure\Config\Env;

use function Mercurius\I18n\t;

/**
 * Where the door of the installation's way out leads and whether it is open. With VLESS_URI the door is the VLESS
 * tunnel; else it leads to the owner's proxy: SANDBOX_PROXY, or DEFAULT_PROXY when that one is empty; none of the
 * three — there is no door, and a command in the sandbox goes out directly, as it always could. The word direct in
 * SANDBOX_PROXY means the same whatever else is set: the agent is told there is no door.
 *
 * spec: brief/agent-loop.md#прокси-для-команд-песочницы
 */
final class DoorSettings {
    /** the doors as a command in the sandbox reaches them: the name of the service in the network of the sandbox */
    public const HTTP = 'http://vless-proxy:8080';
    public const SOCKS = 'socks5h://vless-proxy:1080';
    /** SANDBOX_PROXY with this word: no door for the sandbox, whatever the installation has */
    public const DIRECT = 'direct';

    /**
     * The proxy behind the door when the installation has no VLESS; null — none is set.
     *
     * @param array<array-key, mixed> $env
     * @throws ConfigException
     */
    public static function proxy(array $env): ?string {
        foreach (['SANDBOX_PROXY', 'DEFAULT_PROXY'] as $name) {
            $proxy = Env::raw($env, $name);
            if ($proxy === null) {
                continue;
            }
            if ($name === 'SANDBOX_PROXY' && strtolower($proxy) === self::DIRECT) {
                return null;
            }
            if (preg_match('#^(http|socks5h?)://[^\s/]+$#i', $proxy) !== 1) {
                throw ConfigException::invalid($name, 'a proxy like socks5h://user:pass@host:1080 or http://host:3128');
            }
            return $proxy;
        }
        return null;
    }

    /**
     * What the agent tells about the door now: its addresses and where it leads, or that there is none. The address
     * of the owner's proxy is not told: it stays with the door.
     *
     * @param array<array-key, mixed> $env
     */
    public static function about(array $env): string {
        // spec: brief/internet.md#сброс-профиля-браузера-и-маршруты-выхода — every path has its own route: a command in the
        //      sandbox without the door shows the direct address of the server, not the one of VLESS
        $routes = sprintf(t('self.proxy.routes'), self::routeName(self::modelsRoute($env)), self::routeName(self::browserRoute($env)), self::routeName(self::telegramRoute($env)))
            // spec: brief/agent-loop.md#dns-при-vless — what the DNS of this server sees with VLESS on
            . (self::modelsRoute($env) === 'vless' ? "\n" . t('self.proxy.vless_dns') : '')
            . "\n" . t(self::webTunnel($env) ? 'self.proxy.web_tunnel' : 'self.proxy.web_direct')
            . "\n" . t('self.proxy.direct_address') . "\n\n";
        if (!self::open($env)) {
            return $routes . t('self.proxy.off');
        }
        return $routes . sprintf(t('self.proxy'), self::HTTP, self::SOCKS, t(Env::raw($env, 'VLESS_URI') !== null ? 'self.proxy.vless' : 'self.proxy.owner'));
    }

    /**
     * Whether the web tools go through the tunnel: WEB_TOOLS_ROUTE=vless with VLESS_URI set.
     *
     * spec: brief/agent-loop.md#dns-при-vless
     *
     * @param array<array-key, mixed> $env
     */
    public static function webTunnel(array $env): bool {
        return strtolower(trim(Env::raw($env, 'WEB_TOOLS_ROUTE') ?? 'direct')) === 'vless' && Env::raw($env, 'VLESS_URI') !== null;
    }

    /** @param array<array-key, mixed> $env */
    private static function modelsRoute(array $env): string {
        return Env::raw($env, 'VLESS_URI') !== null ? 'vless' : self::DIRECT;
    }

    /**
     * As the browser service picks it: the word direct, then VLESS of the installation, then its proxy or the default one.
     *
     * @param array<array-key, mixed> $env
     */
    private static function browserRoute(array $env): string {
        $proxy = Env::raw($env, 'BROWSER_PROXY') ?? Env::raw($env, 'DEFAULT_PROXY');
        if (strtolower(trim(Env::raw($env, 'BROWSER_PROXY') ?? '')) === self::DIRECT) {
            return self::DIRECT;
        }
        if (Env::raw($env, 'VLESS_URI') !== null) {
            return 'vless';
        }
        return $proxy === null ? self::DIRECT : 'proxy';
    }

    /**
     * As TelegramSettings picks it: TELEGRAM_PROXY (vless, direct or a proxy), else the default proxy.
     *
     * @param array<array-key, mixed> $env
     */
    private static function telegramRoute(array $env): string {
        $own = Env::raw($env, 'TELEGRAM_PROXY');
        if ($own === null) {
            return Env::raw($env, 'DEFAULT_PROXY') === null ? self::DIRECT : 'proxy';
        }
        return match (strtolower($own)) {
            'vless' => 'vless',
            self::DIRECT => self::DIRECT,
            default => 'proxy',
        };
    }

    private static function routeName(string $route): string {
        return t('self.proxy.route.' . $route);
    }

    /**
     * Whether the door is open: the installation has VLESS or a proxy for the sandbox.
     *
     * @param array<array-key, mixed> $env
     */
    public static function open(array $env): bool {
        try {
            if (strtolower(Env::raw($env, 'SANDBOX_PROXY') ?? '') === self::DIRECT) {
                return false;
            }
            return Env::raw($env, 'VLESS_URI') !== null || self::proxy($env) !== null;
        } catch (ConfigException) {
            // a proxy that cannot be read: the door does not start with it
            return false;
        }
    }
}
