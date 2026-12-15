<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Http;

use Closure;

/**
 * DNS over HTTPS through the route of the models, for the web tools sent through the tunnel: the name is asked of a
 * public resolver by its address (no local DNS at all), and every address it gives is then judged by AddressGuard as a
 * locally resolved one is — so a name of the far side that points at an internal address (cloud metadata, the panel of
 * the VPN server) is refused, and the tools dial the address that was checked. An answer that is not one gives nothing
 * and the request is refused: the tools never fall back to the local DNS behind the owner's back.
 *
 * spec: brief/agent-loop.md#dns-при-vless — веб-инструменты через туннель
 */
final class DohResolver {
    /** the public resolver, by its address: asking its name would ask the local DNS */
    public const ENDPOINT = 'https://1.1.1.1/dns-query';
    private const ANSWERS_MAX = 16;
    private const KEPT_MAX = 500;
    private const TTL_MAX = 300;

    /** @var array<string, array{ips: list<string>, until: float}> */
    private array $kept = [];
    /** @var Closure(): float */
    private readonly Closure $now;

    /**
     * @param Closure(string): ?string $fetch the body of a GET (accept: application/dns-json); null — no answer
     * @param (Closure(): float)|null $now seconds, for tests
     */
    public function __construct(private readonly Closure $fetch, ?Closure $now = null) {
        $this->now = $now ?? static fn(): float => microtime(true);
    }

    /** @return list<string> the addresses of the name; [] — none or no answer */
    public function __invoke(string $host): array {
        $host = strtolower(rtrim($host, '.'));
        if (preg_match('/^(?=.{1,253}$)([a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)(\.[a-z0-9_]([a-z0-9_-]{0,61}[a-z0-9_])?)*$/D', $host) !== 1) {
            return [];
        }
        $now = ($this->now)();
        if (isset($this->kept[$host]) && $this->kept[$host]['until'] > $now) {
            return $this->kept[$host]['ips'];
        }
        /** @var list<string> $ips */
        $ips = [];
        $ttl = self::TTL_MAX;
        foreach (['A' => 1, 'AAAA' => 28] as $name => $type) {
            foreach ($this->answers($host, $name) as $answer) {
                /** @var mixed $data */
                $data = $answer['data'] ?? null;
                /** @var mixed $life */
                $life = $answer['TTL'] ?? null;
                if (($answer['type'] ?? null) !== $type || !is_string($data) || filter_var($data, FILTER_VALIDATE_IP) === false) {
                    continue;
                }
                $ips[] = $data;
                $ttl = min($ttl, is_int($life) ? max(0, $life) : 0);
            }
        }
        $ips = array_slice(array_values(array_unique($ips)), 0, self::ANSWERS_MAX);
        if ($ips !== [] && $ttl > 0) {
            if (count($this->kept) >= self::KEPT_MAX) {
                array_shift($this->kept);
            }
            $this->kept[$host] = ['ips' => $ips, 'until' => $now + (float) $ttl];
        }
        return $ips;
    }

    /** @return list<array<array-key, mixed>> */
    private function answers(string $host, string $type): array {
        $body = ($this->fetch)(self::ENDPOINT . '?name=' . rawurlencode($host) . '&type=' . $type);
        if ($body === null || strlen($body) > 65_536) {
            return [];
        }
        try {
            /** @var mixed $json */
            $json = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }
        /** @var mixed $answers */
        $answers = is_array($json) && ($json['Status'] ?? null) === 0 ? ($json['Answer'] ?? null) : null;
        return is_array($answers) ? array_values(array_filter($answers, 'is_array')) : [];
    }
}
