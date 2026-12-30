<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use Closure;

/**
 * Texts that come to the server by parts, for one message of a device is bounded: kept in memory for a short while, one
 * text of a device at a time and a few of all of them. A part that is not the next one ends the text.
 *
 * spec: brief/client-app.md#протокол-обозревателя
 */
final class TextParts {
    /** the longest part, bytes */
    public const PART_MAX = 524_288;
    /** texts of all devices at once */
    public const HELD = 6;
    public const SECONDS = 60.0;
    /** @var array<int, array{id: string, parts: list<string>, bytes: int, till: float}> */
    private array $held = [];
    /** @var Closure(): float */
    private readonly Closure $clock;

    /** @param (Closure(): float)|null $clock */
    public function __construct(?Closure $clock = null) {
        $this->clock = $clock ?? static fn(): float => microtime(true);
    }

    /**
     * @param int $number of the part, from 0; the first one begins the text anew
     * @throws AppChatError
     */
    public function add(int $device, string $id, int $number, string $text): void {
        $now = ($this->clock)();
        $this->held = array_filter($this->held, static fn(array $h): bool => $h['till'] > $now);
        if ($number === 0) {
            unset($this->held[$device]);
            if (count($this->held) >= self::HELD) {
                throw new AppChatError(AppChatError::BUSY);
            }
        }
        $was = $number === 0 ? ['id' => $id, 'parts' => [], 'bytes' => 0, 'till' => 0.0] : $this->held[$device] ?? null;
        unset($this->held[$device]);
        $bytes = ($was['bytes'] ?? 0) + strlen($text);
        if ($was === null || $was['id'] !== $id || count($was['parts']) !== $number || $text === '' || strlen($text) > self::PART_MAX || $bytes > SourceEdits::TEXT_MAX) {
            throw new AppChatError(AppChatError::LIMIT);
        }
        $was['parts'][] = $text;
        $this->held[$device] = ['id' => $id, 'parts' => $was['parts'], 'bytes' => $bytes, 'till' => $now + self::SECONDS];
        if (!$this->sweeping) {
            $this->sweeping = true;
            \Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(self::SECONDS + 1.0, $this->sweep(...)));
        }
    }

    /**
     * The whole text; it is kept no more.
     *
     * @throws AppChatError
     */
    public function take(int $device, string $id): string {
        $was = $this->held[$device] ?? null;
        unset($this->held[$device]);
        if ($was === null || $was['id'] !== $id || $was['till'] <= ($this->clock)()) {
            throw new AppChatError(AppChatError::LIMIT);
        }
        return implode('', $was['parts']);
    }

    private bool $sweeping = false;

    /** A text nobody finished does not stay in memory until the next one comes. */
    private function sweep(): void {
        $now = ($this->clock)();
        $this->held = array_filter($this->held, static fn(array $h): bool => $h['till'] > $now);
        $this->sweeping = $this->held !== [];
        if ($this->sweeping) {
            \Revolt\EventLoop::unreference(\Revolt\EventLoop::delay(self::SECONDS / 4.0, $this->sweep(...)));
        }
    }
}
