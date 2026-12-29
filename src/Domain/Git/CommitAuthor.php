<?php

declare(strict_types=1);

namespace OpenCCK\Domain\Git;

/**
 * Whose name stands in a commit.
 *
 * spec: brief/client-app.md#действия-git-и-удалённые-репозитории
 */
final class CommitAuthor {
    private function __construct(
        public readonly string $name,
        public readonly string $mail,
    ) {}

    /** null — not a name and an address git writes as they are */
    public static function of(string $name, string $mail): ?self {
        [$name, $mail] = [trim($name), trim($mail)];
        // git drops these from the ends of a name itself, and angle brackets part the name from the address
        $good = mb_check_encoding($name, 'UTF-8') && $name !== '' && mb_strlen($name) <= 100 && preg_match('/[<>\p{C}]/u', $name) !== 1 && preg_match('/[^\s.,:;"\'\\\\]/u', $name) === 1
            && strlen($mail) <= 200 && preg_match('/^[^\s<>@\x00-\x1f\x7f]+@[^\s<>@\x00-\x1f\x7f]+$/D', $mail) === 1 && mb_check_encoding($mail, 'UTF-8');
        return $good ? new self($name, $mail) : null;
    }

    /** @return array<string, string> the environment of one git command */
    public function env(): array {
        return ['GIT_AUTHOR_NAME' => $this->name, 'GIT_AUTHOR_EMAIL' => $this->mail, 'GIT_COMMITTER_NAME' => $this->name, 'GIT_COMMITTER_EMAIL' => $this->mail];
    }
}
