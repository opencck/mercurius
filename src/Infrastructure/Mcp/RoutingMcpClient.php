<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Mcp;

use Mercurius\Mcp\McpEndpoint;
use Amp\Cancellation;
use Mercurius\Mcp\McpClient;
use OpenCCK\App\Mcp\McpSessions;
use OpenCCK\Domain\Mcp\McpConnection;
use RuntimeException;
use SensitiveParameter;

use function Mercurius\I18n\t;

/**
 * The client of a server by its address: `stdio:` — a process in the sandbox, `machine:` — an entry of a machine,
 * otherwise HTTP.
 *
 * spec: brief/skills-mcp.md#mcp-серверы-подключение-и-доверие
 */
final class RoutingMcpClient implements McpClient, McpSessions, \Mercurius\Mcp\McpServerInfo {
    public function __construct(
        private readonly McpClient $http,
        /** null — the sandbox is off, stdio servers are not available */
        private readonly ?McpClient $stdio = null,
        /** null — machines do not connect here */
        private ?McpClient $machine = null,
    ) {}

    /** spec: brief/skills-mcp.md#процессы-и-вызовы — the client of the entries of machines, made with the machines */
    public function useMachine(McpClient $machine): void {
        $this->machine = $machine;
    }

    /** The prefix of the address of an entry of a machine. */
    public const MACHINE = 'machine:';

    public function tools(McpEndpoint $server, #[SensitiveParameter] ?string $token, Cancellation $cancellation): array {
        return $this->of($server)->tools($server, $token, $cancellation);
    }

    public function call(McpEndpoint $server, #[SensitiveParameter] ?string $token, string $tool, array $arguments, Cancellation $cancellation): array {
        return $this->of($server)->call($server, $token, $tool, $arguments, $cancellation);
    }

    public function resources(McpEndpoint $server, #[SensitiveParameter] ?string $token, Cancellation $cancellation): array {
        return $this->of($server)->resources($server, $token, $cancellation);
    }

    public function readResource(McpEndpoint $server, #[SensitiveParameter] ?string $token, string $uri, Cancellation $cancellation): string {
        return $this->of($server)->readResource($server, $token, $uri, $cancellation);
    }

    public function serverCapabilities(McpEndpoint $server, #[SensitiveParameter] ?string $token, Cancellation $cancellation): array {
        $client = $this->of($server);
        return $client instanceof \Mercurius\Mcp\McpServerInfo ? $client->serverCapabilities($server, $token, $cancellation) : [];
    }

    public function forget(string $server): void {
        if ($this->stdio instanceof McpSessions) {
            $this->stdio->forget($server);
        }
        if ($this->machine instanceof McpSessions) {
            $this->machine->forget($server);
        }
    }

    public function idle(string $server): bool {
        // a key has a session in one of them at most: idle where it has none
        return (!$this->stdio instanceof McpSessions || $this->stdio->idle($server))
            && (!$this->machine instanceof McpSessions || $this->machine->idle($server))
            && ($this->stdio instanceof McpSessions || $this->machine instanceof McpSessions);
    }

    /** @throws RuntimeException */
    private function of(McpEndpoint $server): McpClient {
        // spec: brief/skills-mcp.md#процессы-и-вызовы — an entry of a machine goes through its client
        if (str_starts_with($server->endpointUrl(), self::MACHINE)) {
            return $this->machine ?? throw new RuntimeException(t('machine.mcp.offline'));
        }
        if (!str_starts_with($server->endpointUrl(), StdioMcpClient::PREFIX)) {
            return $this->http;
        }
        return $this->stdio ?? throw new RuntimeException(t('mcp.mcp_manager.stdio_off'));
    }
}
