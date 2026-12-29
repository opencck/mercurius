<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Sandbox;

use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Repository\GitPersonRepository;

/**
 * Whose name stands in a commit the agent makes: of the member who asked, in the environment of that one command — the
 * settings of the repository, which others commit in too, stay as they are. A command that has nothing to do with git
 * gets nothing.
 *
 * spec: brief/client-app.md#автор-коммитов-участника
 */
final class CommitIdentity {
    public function __construct(private readonly GitPersonRepository $people) {}

    /** @return array<string, string> */
    public function env(Member $m, string $command): array {
        return preg_match('/\bgit\b/', $command) === 1 ? $this->people->author($m->id)?->env() ?? [] : [];
    }

    /** Whether git stopped because it does not know whose the commit is. */
    public static function unknown(string $stderr): bool {
        return preg_match('/Please tell me who you are|empty ident name|unable to auto-detect email address/', $stderr) === 1;
    }
}
