<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Service;

use OpenCCK\App\Service\ConversationSpend;
use OpenCCK\Domain\Repository\SpendRepository;
use PHPUnit\Framework\TestCase;

/** spec: brief/client-app.md#расход-беседы */
final class ConversationSpendTest extends TestCase {
    public function testASumIsKeptForAMomentAndDroppedWhenACallIsRecorded(): void {
        $store = new class implements SpendRepository {
            /** @var list<int> */
            public array $asked = [];

            public function spentSince(\DateTimeImmutable $since): float {
                return 0.0;
            }

            public function spentBy(int $memberId, \DateTimeImmutable $since): float {
                return 0.0;
            }

            public function spentIn(int $conversationId): array {
                $this->asked[] = $conversationId;
                return ['usd' => $conversationId / 100, 'unknown' => 0];
            }
        };
        $clock = new \ArrayObject([100.0]);
        $spend = new ConversationSpend($store, static fn(): float => $clock[0] ?? 0.0);
        self::assertSame(0.07, $spend->of(7)['usd']);
        self::assertSame(0.08, $spend->of(8)['usd'], 'one conversation is not given for another');
        $spend->of(7);
        self::assertSame('7,8', implode(',', $store->asked));
        $clock[0] = 106.0;
        $spend->of(7);
        $spend->forget();
        $spend->of(7);
        self::assertSame('7,8,7,7', implode(',', $store->asked));
        for ($i = 100; $i < 301; $i++) {
            $spend->of($i);
        }
        $spend->of(7);
        self::assertStringEndsWith(',300,7', implode(',', $store->asked), 'the kept sums are bounded: the oldest left');
    }
}
