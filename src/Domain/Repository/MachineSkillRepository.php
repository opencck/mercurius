<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Repository;

/**
 * The machine skill list: what the server read of the skills in the folders of a machine — the working folder
 * (`work`) and the folder of a project on it (`project:<number>`). A folder is named by its kind, never by its path.
 *
 * spec: brief/skills-mcp.md#раскрытие-по-проводу
 *
 * @phpstan-type MachineSkillRow array{folder: string, name: string, description: string, hint: string, sha256: string, size: int, files: int, state: string, reason: string}
 * @psalm-type MachineSkillRow = array{folder: string, name: string, description: string, hint: string, sha256: string, size: int, files: int, state: string, reason: string}
 */
interface MachineSkillRepository {
    /**
     * The skills of a machine, of all its folders.
     *
     * @return list<MachineSkillRow>
     */
    public function of(int $machineId): array;

    /**
     * Puts the list of one folder in place of what it held.
     *
     * @param list<MachineSkillRow> $rows
     */
    public function replace(int $machineId, string $folder, array $rows): void;

    /**
     * Drops the folders a machine no longer names.
     *
     * @param list<string> $folders the folders that stay
     */
    public function keep(int $machineId, array $folders): void;

    /** Drops everything of a machine: it was revoked. */
    public function forget(int $machineId): void;

    /**
     * The decision of the holder about the skills of a folder — `asked`, `yes` or `no` — when it was made for this
     * print of the folder; null — never asked, or asked about another path.
     *
     * spec: brief/skills-mcp.md#согласие-и-проверка
     */
    public function consent(int $machineId, string $folder, string $print): ?string;

    /** Records a decision (or that the holder was asked) for the folder as it is now. */
    public function decide(int $machineId, string $folder, string $print, string $decision, ?int $by = null): void;
}
