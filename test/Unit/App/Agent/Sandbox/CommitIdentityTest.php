<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Sandbox;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\CommitIdentity;
use OpenCCK\App\Agent\Tool\Sandbox\RunCommandTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Git\CommitAuthor;
use OpenCCK\Test\Support\FakeSandbox;
use OpenCCK\Test\Support\InMemoryGitPersonRepository;

/** spec: brief/client-app.md#автор-коммитов-участника */
final class CommitIdentityTest extends AsyncTestCase {
    public function testACommitOfTheAgentIsOfTheOneWhoAsked(): void {
        $people = new InMemoryGitPersonRepository();
        $people->saveAuthor(4, CommitAuthor::of('Ann', 'ann@x.test'));
        $sandbox = new FakeSandbox();
        $tool = new RunCommandTool($sandbox, 60);
        $tool->useIdentity($sandbox, new CommitIdentity($people));
        $policy = new MemberPolicy(null, new RunLimits(30, 1000, 900, 120), new SandboxLimits(100_000_000, 64, 60, 1_000_000_000, 4), true);
        $by = static fn(int $id): ToolContext => new ToolContext(3, 9, new Member(max(1, $id), MemberType::Human, Role::user(), null), new NullCancellation(), $policy);

        $tool->execute(['command' => 'cd web && git commit -m x'], $by(4));
        self::assertSame(['GIT_AUTHOR_NAME' => 'Ann', 'GIT_AUTHOR_EMAIL' => 'ann@x.test', 'GIT_COMMITTER_NAME' => 'Ann', 'GIT_COMMITTER_EMAIL' => 'ann@x.test'], $sandbox->env);

        $sandbox->env = [];
        $tool->execute(['command' => 'ls'], $by(4));
        $tool->execute(['command' => 'git commit -m x'], $by(5));
        self::assertSame([], $sandbox->env, 'not about git, and a member without a name');
        self::assertTrue(CommitIdentity::unknown("Author identity unknown\n\n*** Please tell me who you are.\n"));
    }

    public function testANameGitWritesAsItIs(): void {
        foreach ([['', 'a@b'], ['Ann', ''], ['Ann', 'a b@c'], ["An\nn", 'a@b'], ['A<b', 'a@b'], [' . ', 'a@b'], [str_repeat('a', 101), 'a@b']] as [$name, $mail]) {
            self::assertNull(CommitAuthor::of($name, $mail), $name . '|' . $mail);
        }
        self::assertSame('Анна О’Нил', CommitAuthor::of('Анна О’Нил', 'a@b')?->name);
    }
}
