<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Media;

use Amp\PHPUnit\AsyncTestCase;
use Amp\TimeoutCancellation;
use OpenCCK\Infrastructure\Media\NemotronSpeechStream;
use OpenCCK\Infrastructure\Media\SpeechStreamError;

use function Amp\delay;

/** spec: brief/internet.md#сервис-nemotron-без-настройки */
final class NemotronSpeechStreamTest extends AsyncTestCase {
    /** @param array<string, mixed> $v */
    private static function j(array $v): string {
        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    public function testTheSoundGoesAsItIsAndTheTextIsTheWholeHeardSoFar(): void {
        $s = new FakeSpeechSocket();
        $stream = new NemotronSpeechStream($s, 'ru');
        self::assertSame(['type' => 'start', 'language' => 'ru'], $s->sentJson(0));

        $pcm = str_repeat("\x10\x00", 1600);
        $stream->push($pcm);
        self::assertSame([$pcm], $s->binary);
        self::assertSame('', $stream->partial());

        $s->incoming->push(self::j(['type' => 'partial', 'text' => 'Привет']));
        $s->incoming->push(self::j(['type' => 'partial', 'text' => 'Привет, мир']));
        delay(0.01);
        // each event carries the whole text, it replaces the one before
        self::assertSame('Привет, мир', $stream->partial());

        $s->onSend = static function (string $text) use ($s): void {
            if (str_contains($text, '"end"')) {
                $s->incoming->push(self::j(['type' => 'final', 'text' => ' Привет, мир. ']));
            }
        };
        self::assertSame('Привет, мир.', $stream->finish(new TimeoutCancellation(1)));
        self::assertSame(['type' => 'end'], $s->sentJson(1));
        self::assertTrue($s->closed);
    }

    public function testNoLanguageLeavesItToTheService(): void {
        $s = new FakeSpeechSocket();
        new NemotronSpeechStream($s);
        self::assertSame(['type' => 'start'], $s->sentJson(0));
    }

    public function testNothingSaidIsAnEmptyTextWithoutAsking(): void {
        $s = new FakeSpeechSocket();
        $stream = new NemotronSpeechStream($s);
        self::assertSame('', $stream->finish(new TimeoutCancellation(1)));
        self::assertCount(1, $s->sent);
        self::assertTrue($s->closed);
    }

    public function testAnErrorOfTheServiceIsTheErrorOfTheStream(): void {
        $s = new FakeSpeechSocket();
        $stream = new NemotronSpeechStream($s);
        $stream->push("\x01\x00");
        $s->incoming->push(self::j(['type' => 'error', 'message' => 'the speech is over the limit']));
        delay(0.01);
        $this->expectException(SpeechStreamError::class);
        $this->expectExceptionMessage('the speech is over the limit');
        $stream->finish(new TimeoutCancellation(1));
    }

    public function testALinkThatClosedGivesNoText(): void {
        $s = new FakeSpeechSocket();
        $stream = new NemotronSpeechStream($s);
        $stream->push("\x01\x00");
        $s->incoming->complete();
        delay(0.01);
        // the sound after the end of the link goes nowhere
        $stream->push("\x02\x00");
        self::assertCount(1, $s->binary);
        $this->expectException(SpeechStreamError::class);
        $stream->finish(new TimeoutCancellation(1));
    }

    public function testASilentServiceIsWaitedForNoLongerThanAsked(): void {
        $s = new FakeSpeechSocket();
        $stream = new NemotronSpeechStream($s);
        $stream->push("\x01\x00");
        try {
            // a timeout alone does not keep the loop alive, so the wait is ended by a timer that does
            $stop = new \Amp\DeferredCancellation();
            \Revolt\EventLoop::delay(0.05, static fn() => $stop->cancel());
            $stream->finish($stop->getCancellation());
            self::fail('no error');
        } catch (SpeechStreamError $e) {
            self::assertSame('the model gave no text in time', $e->getMessage());
        }
        self::assertTrue($s->closed);
    }

    public function testCancelClosesTheLink(): void {
        $s = new FakeSpeechSocket();
        $stream = new NemotronSpeechStream($s);
        $stream->push("\x01\x00");
        $stream->cancel();
        self::assertTrue($s->closed);
        $stream->push("\x01\x00");
        self::assertCount(1, $s->binary);
    }

    public function testTheAddressOfTheStream(): void {
        self::assertSame('ws://nemotron:8000/v1/stream', NemotronSpeechStream::url('http://nemotron:8000/'));
        self::assertSame('wss://speech.example/v1/stream', NemotronSpeechStream::url('https://speech.example'));
    }
}
