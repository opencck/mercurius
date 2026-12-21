<?php

declare(strict_types=1);

namespace OpenCCK\App\Service;

use Closure;
use OpenCCK\Domain\Agent\WorkContext;

use function Mercurius\I18n\t;

/**
 * The command that saves a secret where the run that missed it would find it: a run of a project takes the project's
 * secret, a run of the owners' shared context — the agent's, any other — the member's own. The agent copies the line
 * it is given instead of making one up: before, a run of a project told people to save a personal secret, which that
 * run never sees.
 *
 * spec: brief/servers.md#команда-секрета-по-контексту
 */
final class SecretCommand {
    /** @var (Closure(int): ?string)|null the name of a project by its number */
    private static ?Closure $projectName = null;

    /** @param Closure(int): ?string $projectName */
    public static function useProjects(Closure $projectName): void {
        self::$projectName = $projectName;
    }

    /** The line to save the secret in a work context ("project:3", "global", "member:5" or none). */
    public static function line(?string $context, string $name): string {
        $name = preg_match('/^[A-Za-z0-9_.-]{1,100}$/', $name) === 1 ? $name : t('secret.command.name');
        $value = t('secret.command.value');
        if ($context === WorkContext::GLOBAL) {
            return sprintf('/secret *: %s %s', $name, $value);
        }
        if ($context !== null && preg_match('/^project:(\d+)$/', $context, $m) === 1) {
            $project = self::$projectName === null ? null : (self::$projectName)((int) $m[1]);
            return sprintf('/secret %s: %s %s', $project ?? t('secret.command.project'), $name, $value);
        }
        return sprintf('/secret %s %s', $name, $value);
    }

    /** The sentence a tool adds when a secret is missing: where and how to save it. */
    public static function hint(?string $context, string $name): string {
        return sprintf(t('secret.command.hint'), self::line($context, $name));
    }
}
