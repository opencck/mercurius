<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Config;

use OpenCCK\Domain\Agent\SandboxLimits;
use SensitiveParameter;

/**
 * Where the sandbox executor is and the owner's share of it. Without SANDBOX_TOKEN the sandbox is off and the
 * file and command tools are not registered.
 *
 * spec: brief/agent-loop.md#участники-и-лимиты-в-песочнице — limits from .env
 */
final class SandboxSettings {
    private readonly ?string $token;

    private function __construct(
        public readonly string $url,
        #[SensitiveParameter] ?string $token,
        private readonly SandboxLimits $agentOwnerLimits,
    ) {
        $this->token = $token;
    }

    /**
     * @param array<array-key, mixed> $env
     * @throws ConfigException
     */
    public static function fromEnv(array $env): self {
        $url = Env::raw($env, 'SANDBOX_URL') ?? 'http://sandbox:9000';
        if (!preg_match('#^https?://[^/\s]+$#', $url)) {
            throw ConfigException::invalid('SANDBOX_URL', 'a URL like http://sandbox:9000');
        }
        return new self(
            $url,
            Env::raw($env, 'SANDBOX_TOKEN'),
            new SandboxLimits(
                // spec: brief/agent-loop.md#значения-по-умолчанию — the folder of the reference and a quarter more
                diskBytes: Env::bytes($env, 'SANDBOX_WORKSPACE_LIMIT', 64000 * 1024 ** 2),
                // Well below the container's pids limit, so one member cannot take every process slot.
                processes: Env::positiveInt($env, 'SANDBOX_COMMAND_PROCESSES', 1024, 100_000),
                cpuSeconds: Env::positiveInt($env, 'SANDBOX_COMMAND_CPU_SECONDS', 600, 86_400),
                // spec: brief/agent-loop.md#участники-и-лимиты-в-песочнице — no address-space limit by default; 0 or empty is none
                memoryBytes: in_array(Env::raw($env, 'SANDBOX_COMMAND_MEMORY'), [null, '0'], true) ? 0 : Env::bytes($env, 'SANDBOX_COMMAND_MEMORY', 1),
                concurrentCommands: Env::positiveInt($env, 'SANDBOX_CONCURRENT_COMMANDS', 4, 64),
            ),
        );
    }

    public function token(): ?string {
        return $this->token;
    }

    public function agentOwnerLimits(): SandboxLimits {
        return $this->agentOwnerLimits;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array {
        return ['url' => $this->url, 'token' => $this->token === null ? 'none' : '***'];
    }
}
