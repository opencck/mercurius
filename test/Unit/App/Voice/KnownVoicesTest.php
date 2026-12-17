<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Voice;

use DomainException;
use OpenCCK\App\Voice\KnownVoices;
use OpenCCK\Test\Support\InMemoryKnownVoiceRepository;
use PHPUnit\Framework\TestCase;

final class KnownVoicesTest extends TestCase {
    private InMemoryKnownVoiceRepository $repo;

    private function voices(?string $key = null, string $model = 'campplus'): KnownVoices {
        return new KnownVoices($this->repo, $key ?? str_repeat('k', 32), $model);
    }

    /** @return list<float> */
    private static function print(float $a, float $b): array {
        $v = array_fill(0, 192, 0.0);
        $v[0] = $a;
        $v[1] = $b;
        return $v;
    }

    protected function setUp(): void {
        $this->repo = new InMemoryKnownVoiceRepository();
    }

    public function testAVoiceIsKeptSealedAndGivenOnlyToItsMember(): void {
        $voices = $this->voices();
        self::assertSame(1, $voices->remember(7, 'Иван', self::print(3.0, 4.0)));
        $row = $this->repo->ofMember(7)[0];
        self::assertStringNotContainsString(pack('g', 0.6), $row['ciphertext'], 'the print is not kept in the clear');
        [$known, $names] = $voices->forMatching(7);
        self::assertSame('voice:1', $known[0]['id']);
        self::assertEqualsWithDelta(0.6, $known[0]['vector'][0], 1e-6);
        self::assertEqualsWithDelta(0.8, $known[0]['vector'][1], 1e-6);
        self::assertSame(['voice:1' => 'Иван'], $names);
        self::assertSame([[], []], $voices->forMatching(8), 'another member does not get it');
        self::assertSame([[], []], $this->voices(str_repeat('x', 32))->forMatching(7), 'another key does not open it');
    }

    public function testSamplesAverageUpToThreeAndAnotherModelStartsAgain(): void {
        $voices = $this->voices();
        $voices->remember(7, 'Иван', self::print(1.0, 0.0));
        self::assertSame(2, $voices->remember(7, 'иван', self::print(0.0, 1.0)));
        $v = $voices->forMatching(7)[0][0]['vector'];
        self::assertEqualsWithDelta($v[0], $v[1], 1e-6);
        self::assertSame(3, $voices->remember(7, 'Иван', self::print(1.0, 0.0)));
        try {
            $voices->remember(7, 'Иван', self::print(1.0, 0.0));
            self::fail('a fourth sample');
        } catch (DomainException) {
        }
        $next = $this->voices(model: 'titanet');
        self::assertSame([[], []], $next->forMatching(7), 'prints of another model do not compare');
        self::assertFalse($next->names(7)[0]['current']);
        self::assertSame(1, $next->remember(7, 'Иван', self::print(0.0, 1.0)));
        self::assertCount(1, $next->forMatching(7)[0]);
    }

    public function testLimitsNamesAndForgetting(): void {
        $voices = $this->voices();
        for ($i = 0; $i < KnownVoices::PER_MEMBER; $i++) {
            $voices->remember(7, 'v' . $i, self::print(1.0, 0.0));
        }
        $this->expectException(DomainException::class);
        try {
            $voices->remember(7, 'one more', self::print(1.0, 0.0));
        } finally {
            self::assertTrue($voices->forget(7, 'V3'));
            self::assertFalse($voices->forget(7, 'V3'));
            self::assertCount(KnownVoices::PER_MEMBER - 1, $voices->names(7));
            foreach (['', str_repeat('a', 65), "a\nb"] as $bad) {
                try {
                    $voices->remember(8, $bad, self::print(1.0, 0.0));
                    self::fail('a bad name');
                } catch (DomainException) {
                }
            }
        }
    }

    public function testWithoutTheMasterKeyNothingIsKept(): void {
        $voices = new KnownVoices($this->repo, null, 'campplus');
        self::assertFalse($voices->enabled());
        $this->expectException(DomainException::class);
        $voices->remember(7, 'Иван', self::print(1.0, 0.0));
    }
}
