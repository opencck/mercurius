<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberStatus;

/**
 * What this agent has to work with, by groups: a group that needs a service (the browser, the sandbox, the entrance of
 * machines) stands only while the service does, the rest always. Asked at the moment of a call, so a service started or
 * stopped later comes and goes without a restart. The client app draws no panel of a missing group, a peer is told no
 * method of it, and a call of one names the service that is not there. The rights inside a group stay with its methods.
 *
 * spec: brief/client-app.md#группы-возможностей
 * ref: references/hermes-agent/tools/registry.py@e96221fa:L260-L270 — hermes offers a tool while its check passes; here
 *      one list serves the app, the peers and MCP
 */
final class CapabilityGroups {
    public const BROWSER = 'browser';
    public const DAEMONS = 'daemons';
    public const FILES = 'files';
    public const MACHINES = 'machines';
    /** groups of the core itself */
    private const ALWAYS = ['chats', 'runs', 'jobs', 'subagents', 'projects', 'skills', 'mcp', 'models'];
    private const METHODS = [
        'browser' => self::BROWSER,
        'daemon' => self::DAEMONS, 'daemons' => self::DAEMONS,
        'explorer' => self::FILES, 'git' => self::FILES,
        'machine' => self::MACHINES, 'machines' => self::MACHINES,
    ];

    /** @param array<string, Closure(): bool> $services whether the service of a group works now; a group not named is off */
    public function __construct(private readonly array $services) {}

    public function up(string $group): bool {
        return in_array($group, self::ALWAYS, true) || (isset($this->services[$group]) && ($this->services[$group])());
    }

    /** @return list<string> the groups a member finds here now */
    public function of(Member $m): array {
        return $m->status !== MemberStatus::Active ? [] : array_values(array_filter([...self::ALWAYS, self::FILES, self::DAEMONS, self::BROWSER, self::MACHINES], $this->up(...)));
    }

    /** The group of a method that needs a service; null — the core answers it. */
    public static function ofMethod(string $method): ?string {
        if ($method === 'projects.files') {
            return self::FILES;
        }
        $dot = strpos($method, '.');
        return $dot === false ? null : self::METHODS[substr($method, 0, $dot)] ?? null;
    }
}
