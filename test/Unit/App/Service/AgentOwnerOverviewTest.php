<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use Amp\NullCancellation;
use Amp\PHPUnit\AsyncTestCase;
use DateTimeImmutable;
use DateTimeZone;
use OpenCCK\App\Agent\Tool\Projects\JobManageTool;
use OpenCCK\App\Agent\Tool\ToolContext;
use OpenCCK\App\Job\JobScheduler;
use OpenCCK\App\Service\AgentOwnerOverview;
use OpenCCK\Domain\Entity\MemberStatus;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Domain\Job\Job;
use OpenCCK\Test\Support\AgentStack;
use OpenCCK\Test\Support\InMemoryJobRepository;
use OpenCCK\Test\Support\InMemoryProjectRepository;
use OpenCCK\Test\Support\ScriptedLlm;
use Psr\Log\NullLogger;

/**
 * The owner sees a member and their projects in one message and changes what is there from their own chat.
 *
 * spec: brief/participants.md#обзор-владельца-агента
 */
final class AgentOwnerOverviewTest extends AsyncTestCase {
    public function testTheAgentOwnerFindsAndCancelsAJobOfSomeoneElsesProjectWithoutGoingIntoItsChat(): void {
        $stack = new AgentStack(new ScriptedLlm([]));
        $agentOwner = $stack->members->ensureAgentOwner('telegram', '42', 'Owner');
        $anna = $stack->members->decideVisitor($stack->members->createVisitor('telegram', '7', 'Анна')->id, Role::user(), MemberStatus::Active);
        self::assertNotNull($anna);
        $projects = new InMemoryProjectRepository();
        $project = $projects->create('Сайт', '', $anna->id);
        $jobs = new InMemoryJobRepository();
        $job = $jobs->create($anna->id, 'telegram', '-100500', 'Проверка сайта', 'Проверь сайт', 'every:60', new DateTimeImmutable('+1 hour'), threadId: '4');
        $jobs->setProject($job->id, $project->id);
        $scheduler = new JobScheduler($jobs, $stack->loop, $stack->runs, $stack->transcript, $stack->conversations, $stack->members, $stack->policies, $stack->registry, $stack->messenger, 'test/model', new DateTimeZone('UTC'), null, new NullLogger());
        $overview = new AgentOwnerOverview($stack->members, $projects, $jobs, $stack->policies, $stack->approvals, $scheduler);

        self::assertStringContainsString('Анна', $overview->show($agentOwner, ''));
        $shown = $overview->show($agentOwner, 'Анна');
        self::assertStringContainsString('Проект «Сайт»', $shown);
        self::assertStringContainsString('#' . $job->id . ' «Проверка сайта»', $shown, 'the job of her project, with its number');
        self::assertStringContainsString('job_manage', $shown, 'and how to change it');
        self::assertStringContainsString('только для владельца', $overview->show($anna, 'Owner'));

        $manage = new JobManageTool($jobs, $scheduler, $projects);
        $private = $stack->conversations->openConversation($agentOwner->id, 'telegram', '42');
        $cancelled = $manage->execute(['action' => 'cancel', 'id' => $job->id], new ToolContext(1, $private, $agentOwner, new NullCancellation()));

        self::assertFalse($cancelled->isError, $cancelled->content);
        self::assertSame(Job::DONE, $jobs->find($job->id)?->status, 'cancelled from the owner\'s private chat');
    }
}
