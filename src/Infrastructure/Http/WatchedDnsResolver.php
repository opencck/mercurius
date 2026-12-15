<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Http;

use Amp\Cancellation;
use Amp\Dns\DnsResolver;
use Psr\Log\LoggerInterface;

/**
 * The resolver of the application while VLESS is on: every name still asked of the local DNS is told in the journal of
 * the application, once per name — so a path to a provider that slipped past the route shows itself, and the owner sees
 * what goes directly. Expected and not told: the server of VLESS itself, services of the compose project and localhost
 * (names without a dot), literal addresses. What is resolved does not change.
 *
 * spec: brief/agent-loop.md#dns-при-vless — сторож в работе
 */
final class WatchedDnsResolver implements DnsResolver {
    /** names remembered as told; past it nothing more is told */
    public const NAMES_MAX = 200;

    /** @var array<string, true> */
    private array $told = [];

    /** @param list<string> $expected names asked locally by design (the server of VLESS) */
    public function __construct(
        private readonly DnsResolver $inner,
        private readonly LoggerInterface $logger,
        private readonly array $expected,
    ) {}

    public function resolve(string $name, ?int $typeRestriction = null, ?Cancellation $cancellation = null): array {
        $this->watch($name);
        return $this->inner->resolve($name, $typeRestriction, $cancellation);
    }

    public function query(string $name, int $type, ?Cancellation $cancellation = null): array {
        $this->watch($name);
        return $this->inner->query($name, $type, $cancellation);
    }

    private function watch(string $name): void {
        $name = strtolower(rtrim($name, '.'));
        if (isset($this->told[$name]) || count($this->told) >= self::NAMES_MAX || !str_contains($name, '.')
            || filter_var($name, FILTER_VALIDATE_IP) !== false || in_array($name, $this->expected, true)) {
            return;
        }
        $this->told[$name] = true;
        $this->logger->info('Local DNS lookup with VLESS on', ['name' => $name]);
    }
}
