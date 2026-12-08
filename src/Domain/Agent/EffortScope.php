<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Agent;

/**
 * Where the owner overrides the thinking effort of the roles: the common context of the owners, a project, or the
 * personal context of a member. Kept on a run as text: "owners", "project:12", "member:7".
 *
 * spec: brief/models.md#усилие-мышления
 */
final class EffortScope {
    public const AGENT_OWNERS = 'owners';
    public const PROJECT = 'project';
    public const MEMBER = 'member';

    private function __construct(
        public readonly string $kind,
        public readonly int $id,
    ) {}

    public static function agentOwners(): self {
        return new self(self::AGENT_OWNERS, 0);
    }

    public static function project(int $id): self {
        return new self(self::PROJECT, $id);
    }

    public static function member(int $id): self {
        return new self(self::MEMBER, $id);
    }

    public function toString(): string {
        return $this->kind === self::AGENT_OWNERS ? self::AGENT_OWNERS : $this->kind . ':' . $this->id;
    }

    /** null — no scope: nothing kept, or text that is not a scope */
    public static function parse(?string $text): ?self {
        if ($text === self::AGENT_OWNERS) {
            return self::agentOwners();
        }
        if ($text === null || preg_match('/^(project|member):(\d{1,18})$/', $text, $m) !== 1) {
            return null;
        }
        return new self($m[1], (int) $m[2]);
    }
}
