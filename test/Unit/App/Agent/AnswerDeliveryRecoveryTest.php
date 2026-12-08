<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Agent;

use Amp\PHPUnit\AsyncTestCase;
use Mercurius\Messenger\SendErrorKind;
use Mercurius\Messenger\SendResult;
use OpenCCK\App\Agent\MessengerRunObserver;
use OpenCCK\App\Agent\AnswerDeliveryRecovery;
use OpenCCK\Domain\Agent\AnswerDelivery;
use OpenCCK\Domain\Agent\Run;
use OpenCCK\Domain\Agent\RunLimits;
use OpenCCK\Domain\Agent\RunStatus;
use OpenCCK\Domain\Agent\StopReason;
use OpenCCK\Test\Support\FakeMessenger;
use OpenCCK\Test\Support\InMemoryAnswerDeliveryRepository;
use Psr\Log\NullLogger;

/**
 * A final answer that did not reach the chat is sent again after a restart, from the part that was not delivered.
 */
final class AnswerDeliveryRecoveryTest extends AsyncTestCase {
    private float $now = 1000.0;

    private static function finishedRun(): Run {
        return new Run(7, 1, 1, null, 'm', RunStatus::Done, StopReason::Answered, new RunLimits(30, 1000, 900, 120));
    }

    private function observer(FakeMessenger $messenger, InMemoryAnswerDeliveryRepository $deliveries): MessengerRunObserver {
        return new MessengerRunObserver($messenger, '42', null, 0.0, fn(): float => $this->now, maxFloodWait: 0.0, deliveries: $deliveries);
    }

    public function testADeliveredAnswerLeavesNothingToRecover(): void {
        $deliveries = new InMemoryAnswerDeliveryRepository();
        $messenger = new FakeMessenger();
        $observer = $this->observer($messenger, $deliveries);
        $observer->start();
        $observer->finished(self::finishedRun(), 'Итог', StopReason::Answered);

        self::assertSame(AnswerDelivery::DELIVERED, $deliveries->all()[0]->status);
        $later = new FakeMessenger();
        (new AnswerDeliveryRecovery($deliveries, $later, new NullLogger()))->recover();
        self::assertSame([], $later->texts('send'));
    }

    public function testAnAnswerCutShortGoesOnFromThePartThatWasLost(): void {
        $deliveries = new InMemoryAnswerDeliveryRepository();
        $messenger = new FakeMessenger(maxLength: 20);
        $messenger->editResults = [SendResult::failed(SendErrorKind::Transient, 'down')];
        $messenger->sendResults = [SendResult::ok('1'), SendResult::failed(SendErrorKind::Transient, 'down')];
        $observer = $this->observer($messenger, $deliveries);
        $observer->start();
        $messenger->sendResults = [SendResult::ok('1'), SendResult::failed(SendErrorKind::Transient, 'down'), SendResult::failed(SendErrorKind::Transient, 'down')];

        $observer->finished(self::finishedRun(), 'первая часть ответа второй кусок третий хвост', StopReason::Answered);

        $delivery = $deliveries->all()[0];
        self::assertSame([AnswerDelivery::FAILED, 1], [$delivery->status, $delivery->sent]);

        $later = new FakeMessenger(maxLength: 20);
        (new AnswerDeliveryRecovery($deliveries, $later, new NullLogger()))->recover();

        $sent = $later->texts('send');
        self::assertStringStartsWith('♻', $sent[0], 'a resent answer may be a duplicate and says so');
        self::assertStringNotContainsString('первая', implode(' ', $sent), 'the part that arrived is not sent again');
        self::assertStringContainsString('хвост', implode(' ', $sent));
        self::assertSame(AnswerDelivery::DELIVERED, $deliveries->all()[0]->status);
    }

    public function testOldOrTooOftenTriedAnswersAreGivenUp(): void {
        $deliveries = new InMemoryAnswerDeliveryRepository();
        $deliveries->open(7, 'telegram', '42', null, null, 'старый ответ', 'markdown', time() - 2 * 86400);
        $tried = $deliveries->open(8, 'telegram', '42', null, null, 'много попыток', 'markdown');
        for ($i = 0; $i < 3; $i++) {
            $deliveries->failed($tried, 'down');
        }
        $messenger = new FakeMessenger();

        (new AnswerDeliveryRecovery($deliveries, $messenger, new NullLogger()))->recover();

        self::assertSame([], $messenger->texts('send'));
        self::assertSame([AnswerDelivery::ABANDONED, AnswerDelivery::ABANDONED], array_map(static fn(AnswerDelivery $d): string => $d->status, $deliveries->all()));
    }
}
