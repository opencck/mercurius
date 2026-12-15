<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\Infrastructure\Media;

use Amp\Cancellation;
use Amp\Pipeline\ConcurrentIterator;
use Amp\Pipeline\Queue;
use OpenCCK\Infrastructure\Media\SpeechSocket;

/** A socket of a model of speech for tests: what was sent is kept, what comes is put into the queue. */
final class FakeSpeechSocket implements SpeechSocket {
    /** @var list<string> */
    public array $sent = [];
    /** @var list<string> */
    public array $binary = [];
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

    public function sendBinary(string $bytes): void {
        $this->binary[] = $bytes;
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
