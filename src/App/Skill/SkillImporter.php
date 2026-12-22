<?php

declare(strict_types=1);

namespace OpenCCK\App\Skill;

use Amp\Cancellation;
use Amp\CancelledException;
use InvalidArgumentException;
use Throwable;

use function Mercurius\I18n\t;

/**
 * Brings an ordinary skill of another agent in — from a GitHub directory, an archive at an address or an archive the
 * agent already has (sent to the chat) — and checks it: a critical finding refuses the skill. Where it goes is the
 * caller's choice (the member's or the project's folder); the findings that do not refuse are returned to show.
 *
 * spec: brief/skills-mcp.md#принятые-скиллы-импорт — a skill from git or an archive, in the folder of the member or the project
 */
final class SkillImporter {
    /**
     * @param list<SkillSource> $sources
     * @param int $maxFiles the owner's cap on the files of a skill (SKILL_MAX_FILES); 0 — none
     */
    public function __construct(private readonly array $sources, private readonly int $maxFiles = 0) {}

    /**
     * @return array{ImportedSkill, list<string>} the skill and what the check found
     * @throws InvalidArgumentException with a reason the owner or the agent can read
     */
    public function fetch(string $url, Cancellation $cancellation, bool $agentOwnerSaidYes = false): array {
        $source = null;
        foreach ($this->sources as $candidate) {
            if ($candidate->supports($url)) {
                $source = $candidate;
                break;
            }
        }
        if ($source === null) {
            throw new InvalidArgumentException(t('skill.import.unknown_source'));
        }
        try {
            $bundle = $source->fetch($url, $cancellation);
        } catch (InvalidArgumentException | CancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            // the network, a body over the limit, a broken answer: the reason goes back to whoever asked
            throw new InvalidArgumentException(sprintf(t('skill.import.fetch_failed'), $e->getMessage()));
        }
        return [$bundle, self::check($bundle, $agentOwnerSaidYes)];
    }

    /**
     * A skill in an archive the agent already has: sent to the chat or made in the sandbox.
     *
     * @return array{ImportedSkill, list<string>}
     * @throws InvalidArgumentException
     */
    public function archive(string $bytes, string $fileName, bool $agentOwnerSaidYes = false): array {
        if (!ArchiveSkillSource::supportsName($fileName)) {
            throw new InvalidArgumentException(t('skill.import.unknown_source'));
        }
        $bundle = ArchiveSkillSource::bundle($bytes, $fileName, 'file:' . basename($fileName), $this->maxFiles);
        return [$bundle, self::check($bundle, $agentOwnerSaidYes)];
    }

    /** What the check did not read: the binary files taken as they are, the programs left out; empty — none. */
    public static function unread(ImportedSkill $bundle): string {
        return ($bundle->assets === [] ? '' : sprintf(t('skill.import.assets'), self::some(array_keys($bundle->assets))))
            . ($bundle->skipped === [] ? '' : sprintf(t('skill.import.skipped'), self::some($bundle->skipped)));
    }

    /** @param list<string> $names */
    private static function some(array $names): string {
        return implode(', ', array_slice($names, 0, 20)) . (count($names) > 20 ? ', …' : '');
    }

    /**
     * @return list<string> the findings, worst first
     * @throws InvalidArgumentException when a finding refuses the skill
     */
    private static function check(ImportedSkill $bundle, bool $agentOwnerSaidYes = false): array {
        $findings = SkillGuard::scan($bundle);
        // spec: brief/skills-mcp.md#принятые-скиллы-импорт — one line a rule and a file, with its lines
        $lines = SkillGuard::report($findings);
        if (SkillGuard::blocks($findings, $agentOwnerSaidYes)) {
            // spec: brief/skills-mcp.md#принятые-скиллы-импорт — a refusal the owner may lift says how to ask
            throw new InvalidArgumentException(sprintf(t('skill.import.blocked'), $bundle->name, implode("\n", $lines))
                . (!$agentOwnerSaidYes && SkillGuard::forceable($findings) ? "\n" . t('skill.import.forceable') : ''));
        }
        return $lines;
    }
}
