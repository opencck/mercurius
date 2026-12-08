<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use DateTimeImmutable;
use Mercurius\Messenger\IncomingCallback;
use OpenCCK\App\Agent\RunFeedback;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryMemberRepository;
use OpenCCK\Test\Support\InMemoryRunFeedbackRepository;
use OpenCCK\Test\Support\InMemoryRunRepository;
use PHPUnit\Framework\TestCase;

use function Mercurius\I18n\t;

/** spec: brief/channels.md#slack-ответ-статус-и-стрим — the person who asked rates the answer, the vote goes to the traces */
final class RunFeedbackTest extends TestCase {
    public function testThePersonWhoAskedRatesTheAnswer(): void {
        $members = new InMemoryMemberRepository();
        $agentOwner = $members->ensureAgentOwner('slack', 'U1', 'Owner');
        $anna = $members->createVisitor('slack', 'U2', 'Анна');
        $members->setRole($anna->id, Role::user(), \OpenCCK\Domain\Entity\MemberStatus::Active);
        $visitor = $members->createVisitor('slack', 'U3', 'Гость');
        $runs = new InMemoryRunRepository();
        $run = $runs->start(1, $anna->id, 'm', new \OpenCCK\Domain\Agent\RunLimits(30, 1000, 900, 120));
        self::assertNotNull($run);
        $store = new InMemoryRunFeedbackRepository();
        $messenger = new FakeMessenger();
        $feedback = new RunFeedback($runs, $members, $store, $messenger);

        $feedback->handleCallback(new IncomingCallback('slack', 'slack:1', 'slack:C1', 'U2', null, '7.0', 'fb:' . $run->id . ':down', 'u1'));
        $feedback->handleCallback(new IncomingCallback('slack', 'slack:2', 'slack:C1', 'U3', null, '7.0', 'fb:' . $run->id . ':up', 'u2'));
        $feedback->handleCallback(new IncomingCallback('slack', 'slack:3', 'slack:C1', 'U1', null, '7.0', 'fb:' . $run->id . ':up', 'u3'));

        self::assertSame(['up' => 1, 'down' => 1], $store->summary(new DateTimeImmutable('-1 hour')), 'the visitor does not vote');
        self::assertSame([t('feedback.thanks'), t('feedback.not_yours'), t('feedback.thanks')], array_map(static fn(array $a): ?string => $a[1], $messenger->answers));
        unset($agentOwner, $visitor);
    }
}
