<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Domain\Agent;

use OpenCCK\Domain\Agent\EffortScope;
use OpenCCK\Domain\Agent\WorkContext;
use OpenCCK\App\Service\ConversationContext;
use PHPUnit\Framework\TestCase;

final class WorkContextTest extends TestCase {
    public function testEveryContextHasOneStringForm(): void {
        self::assertSame('global', WorkContext::GLOBAL);
        self::assertSame('member:7', WorkContext::member(7));
        self::assertSame('project:12', WorkContext::project(12));
        self::assertSame('project:12', WorkContext::project('12'), 'an id as typed gives the same form');
    }

    public function testTheContextsOfAConversationAndOfTheEffortSpeakTheSameWord(): void {
        self::assertSame(WorkContext::GLOBAL, ConversationContext::global()->context());
        self::assertSame(WorkContext::GLOBAL, EffortScope::global()->toString());
        self::assertSame(WorkContext::member(7), EffortScope::member(7)->toString());
        self::assertSame(WorkContext::project(12), EffortScope::project(12)->toString());
    }

    public function testTheOldWordOfTheGlobalContextIsNotTheNewOne(): void {
        self::assertSame('owners', WorkContext::OLD_GLOBAL);
        self::assertNotSame(WorkContext::OLD_GLOBAL, WorkContext::GLOBAL);
    }
}
