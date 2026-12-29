<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\Domain\Git\CommitAuthor;
use OpenCCK\Domain\Git\GitAccess;
use OpenCCK\Domain\Repository\GitPersonRepository;

/** Behaviour every store of what git knows of a member must have: the in-memory fake locally, PostgreSQL on the server. */
abstract class GitPersonRepositoryContract extends AsyncTestCase {
    protected GitPersonRepository $people;
    protected int $member = 1;
    protected int $other = 2;

    public function testAnAuthorIsOfOneMember(): void {
        self::assertNull($this->people->author($this->member));
        $this->people->saveAuthor($this->member, CommitAuthor::of('Ann', 'ann@x.test'));
        $this->people->saveAuthor($this->member, CommitAuthor::of('Анна', 'anna@x.test'));
        $author = $this->people->author($this->member);
        self::assertSame(['Анна', 'anna@x.test'], [$author?->name, $author?->mail]);
        self::assertNull($this->people->author($this->other));
        $this->people->saveAuthor($this->member, null);
        self::assertNull($this->people->author($this->member));
    }

    public function testAnAccessIsOfAMemberAContextAndAnAddress(): void {
        $this->people->saveAccess($this->member, 'project:5', new GitAccess('ssh://b.test', GitAccess::KEY, 'deploy'));
        $this->people->saveAccess($this->member, 'project:5', new GitAccess('https://a.test', GitAccess::SECRET, 'old'));
        $this->people->saveAccess($this->member, 'project:5', new GitAccess('https://a.test', GitAccess::SECRET, 'new', 'ann'));
        self::assertEquals(
            [new GitAccess('https://a.test', GitAccess::SECRET, 'new', 'ann'), new GitAccess('ssh://b.test', GitAccess::KEY, 'deploy')],
            $this->people->accesses($this->member, 'project:5'),
        );
        self::assertSame([], $this->people->accesses($this->member, 'project:6'));
        self::assertSame([], $this->people->accesses($this->other, 'project:5'));
        $this->people->dropAccess($this->member, 'project:5', 'https://a.test');
        self::assertCount(1, $this->people->accesses($this->member, 'project:5'));
    }
}
