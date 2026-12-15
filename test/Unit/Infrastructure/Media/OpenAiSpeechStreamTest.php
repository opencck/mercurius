<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Media;

use Amp\Cancellation;
use Amp\PHPUnit\AsyncTestCase;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Pipeline\Queue;
use Amp\TimeoutCancellation;
use OpenCCK\Infrastructure\Media\OpenAiSpeechStream;
use OpenCCK\Infrastructure\Media\PcmResampler;
use OpenCCK\Infrastructure\Media\SpeechSocket;
use OpenCCK\Infrastructure\Media\SpeechStreamError;

use function Amp\delay;

/** spec: brief/client-app.md#потоковая-диктовка */
final class OpenAiSpeechStreamTest extends AsyncTestCase {
    private function socket(): FakeSpeechSocket {
        return new FakeSpeechSocket();
    }

    /** @param array<string, mixed> $v */
    private static function j(array $v): string {
        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * @param array<string, mixed> $sent
     * @return array<string, mixed>
     */
    private static function input(array $sent): array {
        $session = $sent['session'] ?? null;
        self::assertIsArray($session);
        $audio = $session['audio'] ?? null;
        self::assertIsArray($audio);
        $input = $audio['input'] ?? null;
        self::assertIsArray($input);
        /** @var array<string, mixed> $input */
        return $input;
    }

    public function testTheSessionTheSoundTheDeltasAndTheWholeText(): void {
        $s = $this->socket();
        $stream = new OpenAiSpeechStream($s, 'gpt-live-transcribe', 'ru');
        $session = $s->sentJson(0);
        self::assertSame('session.update', $session['type']);
        self::assertSame(['type' => 'audio/pcm', 'rate' => 24000], self::input($session)['format']);
        self::assertSame(['model' => 'gpt-live-transcribe', 'languages' => ['ru']], self::input($session)['transcription']);
        self::assertNull(self::input($session)['turn_detection']);

        $stream->push(str_repeat("\x10\x00", 1600));
        $append = $s->sentJson(1);
        self::assertSame('input_audio_buffer.append', $append['type']);
        // 1600 samples at 16 kHz are about 2400 at 24 kHz
        self::assertIsString($append['audio']);
        self::assertEqualsWithDelta(4800, strlen((string) base64_decode($append['audio'], true)), 6);

        $s->incoming->push(self::j(['type' => 'conversation.item.input_audio_transcription.delta', 'delta' => 'Привет, ']));
        $s->incoming->push(self::j(['type' => 'conversation.item.input_audio_transcription.delta', 'delta' => 'мир']));
        delay(0.01);
        self::assertSame('Привет, мир', $stream->partial());

        $s->onSend = function (string $text) use ($s): void {
            if (str_contains($text, 'input_audio_buffer.commit')) {
                $s->incoming->push(self::j(['type' => 'conversation.item.input_audio_transcription.completed', 'transcript' => ' Привет, мир! ']));
            }
        };
        self::assertSame('Привет, мир!', $stream->finish(new TimeoutCancellation(2)));
        self::assertTrue($s->closed);
    }

    public function testNoSoundIsNoTextAndNoCommit(): void {
        $s = $this->socket();
        $stream = new OpenAiSpeechStream($s, 'gpt-4o-transcribe', 'en');
        self::assertSame(['model' => 'gpt-4o-transcribe', 'language' => 'en'], self::input($s->sentJson(0))['transcription']);
        self::assertSame('', $stream->finish(new TimeoutCancellation(1)));
        self::assertCount(1, $s->sent);
    }

    public function testAnErrorOfTheModelIsAnErrorAndATooShortBufferIsSilence(): void {
        $s = $this->socket();
        $stream = new OpenAiSpeechStream($s, 'gpt-live-transcribe');
        $stream->push("\x01\x00\x02\x00\x03\x00");
        $s->incoming->push(self::j(['type' => 'error', 'error' => ['message' => 'Invalid API key']]));
        delay(0.01);
        try {
            $stream->finish(new TimeoutCancellation(1));
            self::fail('no error');
        } catch (SpeechStreamError $e) {
            self::assertSame('Invalid API key', $e->getMessage());
        }

        $s = $this->socket();
        $stream = new OpenAiSpeechStream($s, 'gpt-live-transcribe');
        $stream->push("\x01\x00\x02\x00\x03\x00");
        $s->onSend = function (string $text) use ($s): void {
            if (str_contains($text, 'commit')) {
                $s->incoming->push(self::j(['type' => 'error', 'error' => ['message' => 'Error committing input audio buffer: buffer too small']]));
            }
        };
        self::assertSame('', $stream->finish(new TimeoutCancellation(1)));
    }

    public function testAClosedLinkOrNoAnswerInTimeIsAnError(): void {
        $s = $this->socket();
        $stream = new OpenAiSpeechStream($s, 'gpt-live-transcribe');
        $stream->push("\x01\x00\x02\x00");
        // the timeout of amphp does not hold the loop; the server does, the test holds it with a timer
        $hold = \Revolt\EventLoop::delay(1, static fn() => null);
        try {
            $stream->finish(new TimeoutCancellation(0.05));
            self::fail('no error');
        } catch (SpeechStreamError $e) {
            self::assertSame('the model gave no text in time', $e->getMessage());
        } finally {
            \Revolt\EventLoop::cancel($hold);
        }
    }

    public function testTheResamplerKeepsTheTailAndTheSign(): void {
        $r = new PcmResampler(16000, 24000);
        $samples = [];
        for ($i = 0; $i < 320; $i++) {
            $samples[] = (int) round(sin((float) $i / 10.0) * 20000.0);
        }
        $pcm = pack('v*', ...array_map(static fn(int $v): int => $v & 0xFFFF, $samples));
        // in odd pieces, as a client may send them
        $out = $r(substr($pcm, 0, 101)) . $r(substr($pcm, 101, 300)) . $r(substr($pcm, 401));
        self::assertEqualsWithDelta(480, strlen($out) / 2, 3);
        $back = [];
        $unpacked = unpack('v*', $out);
        self::assertIsArray($unpacked);
        foreach ($unpacked as $u) {
            self::assertIsInt($u);
            $back[] = $u >= 0x8000 ? $u - 0x10000 : $u;
        }
        self::assertLessThan(0, min([0, ...$back]));
        self::assertGreaterThan(19000, max([0, ...$back]));
        self::assertSame("\x01\x00", (new PcmResampler(16000, 16000))("\x01\x00\x07"));
        self::assertSame('wss://api.openai.com/v1/realtime?intent=transcription', OpenAiSpeechStream::url('https://api.openai.com/v1/'));
    }
}

final class FakeSpeechSocket implements SpeechSocket {
    /** @var list<string> */
    public array $sent = [];
    public bool $closed = false;
    /** @var Queue<string> */
    public Queue $incoming;
    /** @var ConcurrentIterator<string> */
    private ConcurrentIterator $frames;
    /** @var (\Closure(string): void)|null */
    public ?\Closure $onSend = null;

    public function __construct() {
        $this->incoming = new Queue(16);
        $this->frames = $this->incoming->iterate();
    }

    public function send(string $text): void {
        $this->sent[] = $text;
        if ($this->onSend !== null) {
            ($this->onSend)($text);
        }
    }

    public function receive(?Cancellation $cancellation = null): ?string {
        return $this->frames->continue($cancellation) ? $this->frames->getValue() : null;
    }

    public function close(): void {
        $this->closed = true;
        if (!$this->incoming->isComplete()) {
            $this->incoming->complete();
        }
    }

    /** @return array<string, mixed> */
    public function sentJson(int $i): array {
        /** @var array<string, mixed> */
        return json_decode($this->sent[$i], true, flags: JSON_THROW_ON_ERROR);
    }
}
