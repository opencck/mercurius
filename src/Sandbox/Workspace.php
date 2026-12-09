<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use function Mercurius\I18n\t;

/**
 * Members' homes in the sandbox: user p<id>, uid 20000 + id, home /workspace/p<id>. The owners' area is the
 * holder 0: user owners, uid 19999, home the root itself, where every member's folder lies.
 * resolve() is the first line of defence (lexical); the second is the kernel, because every operation runs as
 * the member's user and homes are 0700.
 *
 * spec: brief/agent-loop.md#участники-и-лимиты-в-песочнице — a home and a Unix user per member
 * spec: brief/agent-loop.md#раскладка-каталогов — the owners' area is the root
 */
final class Workspace {
    public const UID_BASE = 20000;
    /** the holder of the owners' area */
    public const AGENT_OWNERS = 0;
    public const AGENT_OWNERS_UID = 19999;
    private const MAX_PATH = 4096;

    public function __construct(public readonly string $root = '/workspace') {}

    /** the uid of a project: 3000000 + its number, apart from the members' */
    public const PROJECT_UID_BASE = 3_000_000;
    /** a member's number fits below it in the holder of a project */
    private const AGENT_OWNER_SPAN = 2_097_152;

    /**
     * The holder of a project: its own user, its home its folder in its owner's. Negative, so it is never a member's;
     * the owner is in it, so the folder is found without a lookup and a transfer gives a new holder.
     *
     * spec: brief/agent-loop.md#папка-контекста
     */
    public static function projectHolder(int $projectId, int $ownerId): int {
        if ($projectId < 1 || $ownerId < 1 || $ownerId >= self::AGENT_OWNER_SPAN || $projectId > intdiv(PHP_INT_MAX, self::AGENT_OWNER_SPAN) - 1) {
            throw new SandboxError(t('sandbox.workspace.nedopustimyy_put'));
        }
        return -($projectId * self::AGENT_OWNER_SPAN + $ownerId);
    }

    public static function isProject(int $holder): bool {
        return $holder < 0;
    }

    public static function projectOf(int $holder): int {
        return intdiv(-$holder, self::AGENT_OWNER_SPAN);
    }

    public static function memberOf(int $holder): int {
        return -$holder % self::AGENT_OWNER_SPAN;
    }

    public function user(int $memberId): string {
        if (self::isProject($memberId)) {
            return 'j' . self::projectOf($memberId);
        }
        return $memberId === self::AGENT_OWNERS ? 'owners' : 'p' . $memberId;
    }

    public function uid(int $memberId): int {
        if (self::isProject($memberId)) {
            return self::PROJECT_UID_BASE + self::projectOf($memberId);
        }
        return $memberId === self::AGENT_OWNERS ? self::AGENT_OWNERS_UID : self::UID_BASE + $memberId;
    }

    public function home(int $memberId): string {
        if (self::isProject($memberId)) {
            return $this->home(self::memberOf($memberId)) . '/projects/' . self::projectOf($memberId);
        }
        return $memberId === self::AGENT_OWNERS ? $this->root : $this->root . '/' . $this->user($memberId);
    }

    /**
     * An absolute path inside the member's home; relative paths start from the home.
     *
     * @throws SandboxError
     */
    public function resolve(int $memberId, string $path): string {
        if (str_contains($path, "\0") || strlen($path) > self::MAX_PATH) {
            throw new SandboxError(t('sandbox.workspace.nedopustimyy_put'));
        }
        $home = $this->home($memberId);
        $full = str_starts_with($path, '/') ? $path : $home . '/' . $path;

        $parts = [];
        foreach (explode('/', $full) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                if ($parts === []) {
                    throw $this->outside($path);
                }
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $normalized = '/' . implode('/', $parts);
        if ($normalized !== $home && !str_starts_with($normalized, $home . '/')) {
            throw $this->outside($path);
        }
        return $normalized;
    }

    private function outside(string $path): SandboxError {
        return new SandboxError(sprintf(t('sandbox.workspace.put_vne_rabochego_kataloga_uchastnika'), mb_substr($path, 0, 200)), 403);
    }
}
