<?php

declare(strict_types=1);

namespace OpenCCK\App\Mcp;

use Closure;
use DomainException;
use OpenCCK\App\Vault\Vault;
use OpenCCK\Domain\Agent\WorkContext;
use OpenCCK\Domain\Entity\Member;

use function Mercurius\I18n\t;

/**
 * The secrets of an entry, from the layers of its context: in a project — the project, its owner, the agent; in a
 * personal context — the member, the agent. A wider layer counts only when the context inherits it, off by default:
 * the project owner shares their own with the project, an owner of the agent shares the agent's with a project or a
 * member. The approval of the entry is the consent to the names it carries: its card says which layer each comes from.
 *
 * spec: brief/skills-mcp.md#подстановка-секретов
 */
final class McpSecrets {
    /** @param Closure(int): ?int $projectOwner the member whose secrets are the owner's layer of a project */
    public function __construct(
        private readonly Vault $vault,
        private readonly Closure $projectOwner,
        private readonly \OpenCCK\Domain\Repository\SecretInheritanceRepository $inherit,
    ) {}

    public function render(McpEntry $entry, string $context): McpRendered {
        [$project, $projectOwner, $withProjectOwner, $withAgent] = $this->layersOf($context);
        return $entry->render(fn(string $name): ?string => $this->vault->layered($name, $project, $projectOwner, $withProjectOwner, $withAgent)[0] ?? null);
    }

    /**
     * Each name of the entry and the layer it comes from, null — none has it. For the card; no value leaves.
     *
     * @return array<string, ?string>
     */
    public function layers(McpEntry $entry, string $context): array {
        [$project, $projectOwner, $withProjectOwner, $withAgent] = $this->layersOf($context);
        $layers = [];
        foreach ($entry->placeholders() as $name) {
            $layers[$name] = $this->vault->layered($name, $project, $projectOwner, $withProjectOwner, $withAgent)[1] ?? null;
        }
        return $layers;
    }

    /**
     * A value from the layers wider than the project's own: the owner of the context and the agent, each only where
     * the context inherits it. For a request to a site, where a project's secret goes only to the site it is for.
     */
    /**
     * The value of a name in a context, every layer it reads: for a daemon, which runs outside any run.
     *
     * spec: brief/agent-loop.md#службы-песочницы
     */
    public function value(string $name, string $context): ?string {
        [$project, $projectOwner, $withProjectOwner, $withAgent] = $this->layersOf($context);
        return $this->vault->layered($name, $project, $projectOwner, $withProjectOwner, $withAgent)[0] ?? null;
    }

    public function outside(string $name, string $context): ?string {
        [, $projectOwner, $withProjectOwner, $withAgent] = $this->layersOf($context);
        return $this->vault->layered($name, null, $projectOwner, $withProjectOwner, $withAgent)[0] ?? null;
    }

    /**
     * What to do about names a context has no value for: which layer the context reads, the command that fills it,
     * and where the person already keeps the name — a layer this context does not read. No value leaves.
     *
     * spec: brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки
     *
     * @param list<string> $missing
     */
    public function hint(array $missing, string $context, ?Member $sender): string {
        $first = $missing[0] ?? '';
        $lines = [sprintf(t('mcp.secrets.missing'), implode(', ', $missing), $context)];
        $lines[] = match (true) {
            $context === WorkContext::GLOBAL => sprintf(t('mcp.secrets.set_shared'), $first),
            preg_match('~^project:(\d+)$~', $context, $m) === 1 => sprintf(t('mcp.secrets.set_project'), $m[1]),
            default => sprintf(t('mcp.secrets.set_member'), $first),
        };
        if ($sender === null) {
            return implode(' ', $lines);
        }
        foreach ($missing as $name) {
            if ($this->adoptable($name, $context, $sender)) {
                $lines[] = sprintf(t('mcp.secrets.elsewhere_personal'), $name);
            } elseif ($context !== WorkContext::GLOBAL && $sender->isAgentOwner() && $this->vault->agentHas($name)) {
                $lines[] = sprintf(t('mcp.secrets.elsewhere_agent'), $name);
            }
        }
        return implode(' ', $lines);
    }

    /**
     * Whether the person may give their own secret of this name to the context: the secret is theirs, and the layer
     * of the context is theirs to fill — the agent's for an owner of the agent, a project's for its owner.
     */
    public function adoptable(string $name, string $context, Member $sender): bool {
        if ($this->vault->authorOf($name) !== $sender->id) {
            return false;
        }
        if ($context === WorkContext::GLOBAL) {
            return $sender->isAgentOwner();
        }
        return preg_match('~^project:(\d+)$~', $context, $m) === 1
            && (($this->projectOwner)((int) $m[1]) === $sender->id || ($sender->isAgentOwner() && ($this->projectOwner)((int) $m[1]) !== null));
    }

    /**
     * Gives the person's own secret to the context that misses it: a copy becomes a secret of the agent (the owners'
     * context) or a secret of the project with no site — the entries of the project get it, no request to a site does.
     *
     * spec: brief/skills-mcp.md#недостающий-секрет-и-кнопка-карточки
     *
     * @return bool false — not theirs to give, or not this context's to take
     */
    public function adopt(string $name, string $context, Member $sender): bool {
        if (!$this->adoptable($name, $context, $sender)) {
            return false;
        }
        $value = $this->vault->reveal($name, $sender);
        if ($value === null) {
            return false;
        }
        try {
            if ($context === WorkContext::GLOBAL) {
                $this->vault->putAgent($name, $value, $sender);
            } else {
                $this->vault->putProject((int) substr($context, strlen('project:')), $name, '', $value, $sender);
            }
        } catch (DomainException) {
            return false;
        }
        return true;
    }

    /** @return array{?int, int, bool, bool} the project, the owner of the context, and whether the owner's and the agent's layers count */
    private function layersOf(string $context): array {
        $inherits = $this->inherit->of($context);
        if (preg_match('~^member:(\d+)$~', $context, $m) === 1) {
            // one's own secrets always; the agent's when an owner of the agent turned them on
            return [null, (int) $m[1], true, $inherits['agent']];
        }
        if (preg_match('~^project:(\d+)$~', $context, $m) === 1) {
            $projectOwner = ($this->projectOwner)((int) $m[1]) ?? 0;
            // the owner's consent is theirs: a project that changed hands inherits nothing of the new owner
            return [(int) $m[1], $projectOwner, $inherits['projectOwner'] && $inherits['by'] === $projectOwner, $inherits['agent']];
        }
        // the owners' context: the owners keep the agent's secrets, there is nothing to switch on
        return $context === \OpenCCK\Domain\Agent\WorkContext::GLOBAL ? [null, 0, false, true] : [null, 0, false, false];
    }
}
