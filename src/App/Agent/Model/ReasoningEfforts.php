<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use Closure;
use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Agent\ModelRole;
use OpenCCK\Domain\Repository\ReasoningEffortRepository;
use Throwable;

/**
 * The effort of thinking a request of a run goes with: the one the orchestrator gave a part, then the effort of the role
 * the owner set in the context of the run, then the setting of the role, then the common LLM_REASONING_EFFORT. Settings
 * are read at every request: a change in the dialog works at once. Null — the field is not sent, as before.
 *
 * spec: brief/models.md#усилие-мышления
 */
final class ReasoningEfforts {
    public const LEVELS = ['none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max'];
    /** the roles with their own setting; any other role is main */
    public const ROLES = [ModelRole::CHEAP, ModelRole::MAIN, ModelRole::STRONG];
    public const COMMON = 'LLM_REASONING_EFFORT';

    /** @param Closure(string): ?string $setting the value of a setting now */
    public function __construct(
        private readonly Closure $setting,
        private readonly ReasoningEffortRepository $overrides,
    ) {}

    public static function settingOf(string $role): string {
        return 'LLM_' . strtoupper(self::role($role)) . '_REASONING_EFFORT';
    }

    public static function role(string $role): string {
        return in_array($role, self::ROLES, true) ? $role : ModelRole::MAIN;
    }

    public function effective(?string $explicit, string $role, ?EffortScope $scope): ?string {
        $explicit = self::level($explicit);
        return $explicit ?? $this->explain($role, $scope)['effort'];
    }

    /** @return array{effort: ?string, source: 'context'|'role'|'default'} */
    public function explain(string $role, ?EffortScope $scope): array {
        $role = self::role($role);
        if ($scope !== null) {
            try {
                $context = self::level($this->overrides->get($scope)[$role] ?? null);
            } catch (Throwable) {
                // the base is down: the settings still answer
                $context = null;
            }
            if ($context !== null) {
                return ['effort' => $context, 'source' => 'context'];
            }
        }
        $own = self::level(($this->setting)(self::settingOf($role)));
        if ($own !== null) {
            return ['effort' => $own, 'source' => 'role'];
        }
        // the common none of an instance from before meant "no field": it keeps meaning that, a role's none turns thinking off
        $common = self::level(($this->setting)(self::COMMON));
        return ['effort' => $common === 'none' ? null : $common, 'source' => 'default'];
    }

    /** A known level, or null for empty and unknown text. */
    public static function level(?string $text): ?string {
        $text = strtolower(trim((string) $text));
        return in_array($text, self::LEVELS, true) ? $text : null;
    }
}
