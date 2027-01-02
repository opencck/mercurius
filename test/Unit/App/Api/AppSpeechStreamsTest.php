<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Api;

use Amp\Cancellation;
use Amp\PHPUnit\AsyncTestCase;
use OpenCCK\App\Api\AppChatError;
use OpenCCK\App\Api\AppSpeechStreams;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Entity\MemberType;
use OpenCCK\Domain\Entity\Role;
use OpenCCK\Infrastructure\Media\SpeechStream;
use OpenCCK\Infrastructure\Media\SpeechStreamError;
use Psr\Log\NullLogger;

/** spec: brief/client-app.md#потоковая-диктовка */
final class AppSpeechStreamsTest extends AsyncTestCase {
    /** @var list<FakeStream> */
    private array $opened = [];
    /** @var list<array{string, int, ?string}> */
    private array $spent = [];
    private ?string $model = 'openai:gpt-live-transcribe';
    private bool $allowed = true;

    private function streams(): AppSpeechStreams {
        return new AppSpeechStreams(
            fn(): ?string => $this->model,
            function (Member $m, string $ref): SpeechStream {
                $s = new FakeStream();
                $this->opened[] = $s;
                return $s;
            },
            fn(Member $m): bool => $this->allowed,
            function (string $ref, int $ms, ?string $error): void {
                $this->spent[] = [$ref, $ms, $error];
            },
            new NullLogger(),
        );
    }

    /** @param positive-int $id */
    private static function member(int $id): Member {
        return new Member($id, MemberType::Human, Role::user(), 'M' . $id);
    }

    public function testTheSoundGoesInAndTheTextComesBackMasked(): void {
        $streams = $this->streams();
        $vera = self::member(5);
        $id = $streams->open($vera, 1);
        $this->opened[0]->heard = 'мой ключ sk-or-v1-' . str_repeat('a', 64);
        $partial = $streams->audio($vera, 1, $id, str_repeat("\x00", 32000));
        self::assertStringNotContainsString(str_repeat('a', 64), $partial);
        self::assertSame(32000, strlen($this->opened[0]->pushed));
        $this->opened[0]->whole = ' Привет ';
        self::assertSame('Привет', $streams->close($vera, 1, $id));
        // one second of sound at 16 kHz
        self::assertSame([['openai:gpt-live-transcribe', 1000, null]], $this->spent);
        $this->expectExceptionObject(new AppChatError(AppChatError::NOT_FOUND));
        $streams->audio($vera, 1, $id, 'x');
    }

    public function testOnlyTheDeviceThatOpenedItAndOneStreamADevice(): void {
        $streams = $this->streams();
        $vera = self::member(5);
        $id = $streams->open($vera, 1);
        foreach ([[self::member(6), 1], [$vera, 2]] as [$sender, $device]) {
            try {
                $streams->audio($sender, $device, $id, 'xx');
                self::fail('another device fed the stream');
            } catch (AppChatError $e) {
                self::assertSame(AppChatError::NOT_FOUND, $e->reason);
            }
        }
        $streams->open($vera, 1);
        self::assertTrue($this->opened[0]->cancelled, 'a new stream of the device drops the old one');
    }

    public function testBoundsAndRefusals(): void {
        $streams = $this->streams();
        $vera = self::member(5);
        $id = $streams->open($vera, 1);
        try {
            $streams->audio($vera, 1, $id, str_repeat("\x00", AppSpeechStreams::PIECE_MAX + 2));
            self::fail('a piece too large');
        } catch (AppChatError $e) {
            self::assertSame(AppChatError::LIMIT, $e->reason);
        }
        $this->opened[0]->fails = true;
        self::assertNull($streams->close($vera, 1, $id));
        self::assertSame('the model failed', $this->spent[0][2]);

        $this->allowed = false;
        try {
            $streams->open($vera, 1);
            self::fail('speech is off for the member');
        } catch (AppChatError $e) {
            self::assertSame(AppChatError::FORBIDDEN, $e->reason);
        }
        $this->allowed = true;
        $this->model = null;
        self::assertFalse($streams->available());
        $this->expectExceptionObject(new AppChatError(AppChatError::NOT_FOUND));
        $streams->open($vera, 1);
    }

    public function testAStreamTheDeviceStoppedFeedingEnds(): void {
        $streams = $this->streams();
        $vera = self::member(5);
        $id = $streams->open($vera, 1);
        $streams->cancel($vera, 1, $id);
        self::assertTrue($this->opened[0]->cancelled);
        self::assertSame('cancelled', $this->spent[0][2]);
        self::assertGreaterThan(5.0, AppSpeechStreams::IDLE_SECONDS);
    }
}

final class FakeStream implements SpeechStream {
    public string $pushed = '';
    public string $heard = '';
    public string $whole = '';
    public bool $fails = false;
    public bool $cancelled = false;

    public function push(string $pcm): void {
        $this->pushed .= $pcm;
    }

    public function partial(): string {
        return $this->heard;
    }

    public function finish(Cancellation $cancellation): string {
        if ($this->fails) {
            throw new SpeechStreamError('the model failed');
        }
        return $this->whole;
    }

    public function cancel(): void {
        $this->cancelled = true;
    }
}
