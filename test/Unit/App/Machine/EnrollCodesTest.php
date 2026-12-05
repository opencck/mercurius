<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Machine;

use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Machine\EnrollCodes;
use OpenCCK\Test\Support\InMemoryMachineRepository;

/**
 * spec: brief/connections.md#регистрация-машины — 160 random bits, 15 minutes, once; only the hash is kept
 */
final class EnrollCodesTest extends AsyncTestCase {
    public function testACodeIsLongRandomAndOnlyItsHashIsKept(): void {
        $repo = new InMemoryMachineRepository();
        $codes = new EnrollCodes($repo);

        $code = $codes->issue(1, null, 'chat-1', null);

        self::assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $code);
        self::assertNotSame($code, $codes->issue(1, null, 'chat-1', null));
        self::assertStringNotContainsString($code, serialize($repo));
        self::assertSame(['principalId' => 1, 'projectId' => null, 'chatId' => 'chat-1', 'threadId' => null], $codes->spend($code));
        self::assertNull($codes->spend($code));
        self::assertNull($codes->spend('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'));
        self::assertNull($codes->spend('not a code'));
    }

    public function testAParticipantHoldsAtMostFiveLiveCodes(): void {
        $codes = new EnrollCodes(new InMemoryMachineRepository());
        for ($i = 0; $i < EnrollCodes::MAX_LIVE; $i++) {
            $codes->issue(3, null, 'c', null);
        }

        $this->expectException(\OverflowException::class);
        $codes->issue(3, null, 'c', null);
    }
}
