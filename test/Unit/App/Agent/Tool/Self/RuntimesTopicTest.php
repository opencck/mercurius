<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent\Tool\Self;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Agent\Sandbox\CommandOutcome;
use OpenCCK\App\Agent\Tool\Self\RuntimesTopic;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\SandboxLimits;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeSandbox;

use function Mercurius\I18n\t;

/**
 * The topic runtimes: how another Node is installed and chosen, and what the folder of the one who asks has.
 *
 * spec: brief/agent-loop.md#версии-nodejs
 */
final class RuntimesTopicTest extends AsyncTestCase {
    private static function context(bool $withPolicy = true): ToolContext {
        $member = new Member(5, MemberType::Human, Role::user(), 'Аня');
        return $withPolicy
            ? new ToolContext(1, 1, $member, new NullCancellation(), new MemberPolicy([], new RunLimits(30, 1000, 900, 120), new SandboxLimits(1024, 64, 60, 0, 4), false))
            : new ToolContext(1, 1, $member, new NullCancellation());
    }

    public function testTheWayAndTheVersionsOfTheOneWhoAsksAreTold(): void {
        $sandbox = new FakeSandbox();
        $sandbox->outcome = new CommandOutcome(0, "Node here: v24.3.0 (the version of the image)\nPHP 8.2.0\n", '', false, false, 1);

        $text = (new RuntimesTopic($sandbox))->text(self::context());

        foreach (['node-install 22', '.nvmrc', '.node-version', 'MERCURIUS_NODE='] as $word) {
            self::assertStringContainsString($word, $text);
        }
        self::assertStringEndsWith("Node here: v24.3.0 (the version of the image)\nPHP 8.2.0", $text);
        self::assertStringStartsWith('exec 5 node-install; ', $sandbox->calls[0] ?? '', 'asked as the one who asks');
    }

    public function testWithoutASandboxItIsSaidSo(): void {
        self::assertSame(t('self.resources.no_sandbox'), (new RuntimesTopic(null))->text(self::context()));
        self::assertSame(t('self.resources.no_sandbox'), (new RuntimesTopic(new FakeSandbox()))->text(self::context(false)));
    }
}
