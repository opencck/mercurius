<?php

declare(strict_types=1);

namespace OpenCCK\App\Job;

use DateTimeZone;
use OpenCCK\Domain\Repository\MemberPrefRepository;
use Throwable;

/**
 * Whose clock a job keeps: the member's own time zone and quiet hours when they set them, the owner's from .env
 * otherwise.
 *
 * spec: brief/participants.md#несколько-пользователей — each member has their own time zone and quiet hours
 */
final class MemberClock {
    /** @param array{int, int}|null $agentOwnerQuiet */
    public function __construct(
        private readonly MemberPrefRepository $prefs,
        private readonly DateTimeZone $agentOwnerZone,
        private readonly ?array $agentOwnerQuiet,
    ) {}

    private ?\OpenCCK\Domain\Repository\ProjectPrefRepository $projects = null;

    /** spec: brief/scheduler.md#часовой-пояс-проекта — a project keeps its own clock */
    public function useProjects(\OpenCCK\Domain\Repository\ProjectPrefRepository $projects): void {
        $this->projects = $projects;
    }

    /** The zone of a place: a project's own, else the environment's; without a project — the member's. */
    public function zoneFor(?int $memberId, ?int $projectId): DateTimeZone {
        if ($projectId === null || $this->projects === null) {
            return $this->zone($memberId);
        }
        $name = $this->projects->get($projectId)['timezone'];
        return ($name === null ? null : self::parseZone($name)) ?? $this->agentOwnerZone;
    }

    /** @return array{int, int}|null the quiet hours of a place, as zoneFor() picks its zone */
    public function quietFor(?int $memberId, ?int $projectId): ?array {
        if ($projectId === null || $this->projects === null) {
            return $this->quiet($memberId);
        }
        $raw = $this->projects->get($projectId)['quiet'];
        return $raw === null ? $this->agentOwnerQuiet : self::parseQuiet($raw);
    }

    public function zone(?int $memberId): DateTimeZone {
        $name = $memberId === null ? null : $this->prefs->get($memberId)['timezone'];
        if ($name === null) {
            return $this->agentOwnerZone;
        }
        return self::parseZone($name) ?? $this->agentOwnerZone;
    }

    /** @return array{int, int}|null [from, to) hours; null — no quiet hours */
    public function quiet(?int $memberId): ?array {
        $raw = $memberId === null ? null : $this->prefs->get($memberId)['quiet'];
        if ($raw === null) {
            return $this->agentOwnerQuiet;
        }
        return self::parseQuiet($raw);
    }

    public static function parseZone(string $name): ?DateTimeZone {
        $name = trim($name);
        if ($name === '') {
            return null;
        }
        try {
            return new DateTimeZone($name);
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{int, int}|null hours "from-to"; null for anything else */
    public static function parseQuiet(string $raw): ?array {
        if (preg_match('~^(\d{1,2})-(\d{1,2})$~', trim($raw), $m) !== 1 || (int) $m[1] > 23 || (int) $m[2] > 23) {
            return null;
        }
        return [(int) $m[1], (int) $m[2]];
    }
}
