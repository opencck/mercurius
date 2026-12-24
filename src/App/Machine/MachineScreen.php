<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Mercurius\Device\RpcError;
use Mercurius\Device\SessionClosed;
use OpenCCK\Domain\Machine\Machine;
use Throwable;

use function Mercurius\I18n\t;

/**
 * The screen of a machine shared with --screen: a screenshot comes through a stream after the answer and is checked
 * here by size, sum and the size of the PNG it claims (Б42); an action is one request. Coordinates stay in pixels of
 * the shot the machine named (`space`): the machine recounts them into its screen.
 *
 * spec: brief/connections.md#экран-и-ввод
 */
final class MachineScreen {
    public const SIDE_DEFAULT = 1568;
    private const ANSWER_TIMEOUT = 30.0;

    public function __construct(private readonly MachineHub $hub) {}

    /**
     * @param array{space: array{w: int, h: int, region?: list<int>}, box: list<int>}|null $zoom
     * @return array{png: string, width: int, height: int, space: array{w: int, h: int, region: list<int>}}
     * @throws MachineFailure
     */
    public function shot(Machine $machine, int $maxSide, ?array $zoom, Cancellation $cancellation, int $display = 0): array {
        try {
            return $this->shotOnce($machine, $maxSide, $zoom, $cancellation, $display);
        } catch (MachineFailure $e) {
            // looking changes nothing: once more when the machine is back
            if (!$e->lost || $this->hub->await($machine->id, MachineConsole::COME_BACK, $cancellation) === null) {
                throw $e;
            }
            return $this->shotOnce($machine, $maxSide, $zoom, $cancellation, $display);
        }
    }

    /**
     * @param array{space: array{w: int, h: int, region?: list<int>}, box: list<int>}|null $zoom
     * @return array{png: string, width: int, height: int, space: array{w: int, h: int, region: list<int>}}
     * @throws MachineFailure
     */
    private function shotOnce(Machine $machine, int $maxSide, ?array $zoom, Cancellation $cancellation, int $display): array {
        $session = $this->hub->await($machine->id, MachineConsole::COME_BACK, $cancellation) ?? throw new MachineFailure(sprintf(t('machine.console.not_online'), $machine->name, $machine->id));
        try {
            $stream = $this->hub->openStream($session);
        } catch (Throwable) {
            throw new MachineFailure(t('machine.console.busy'));
        }
        try {
            /** @var mixed $answer */
            $answer = $session->request('screen.shot', ['stream' => $stream->id, 'max_side' => $maxSide] + ($zoom === null ? [] : ['zoom' => $zoom]) + ($display > 0 ? ['display' => $display] : []), self::ANSWER_TIMEOUT, $cancellation);
        } catch (RpcError $e) {
            $stream->reset('refused');
            throw new MachineFailure(sprintf(t('machine.console.refused'), mb_substr($e->getMessage(), 0, 300)), true);
        } catch (SessionClosed) {
            throw new MachineFailure(sprintf(t('machine.console.dropped'), $machine->name), lost: true);
        }
        $meta = self::meta($answer);
        // a shot is no bigger than its pixels allow: what a machine claims beyond that is not taken into memory
        if ($meta !== null && (max($meta['width'], $meta['height']) > $maxSide || $meta['size'] > $meta['width'] * $meta['height'] * 4 + (1 << 20))) {
            $meta = null;
        }
        if ($meta === null) {
            $stream->reset('bad answer');
            throw new MachineFailure(t('machine.console.bad_answer'));
        }
        $png = '';
        try {
            while (($chunk = $stream->read($cancellation)) !== null) {
                $png .= $chunk;
                if (strlen($png) > $meta['size']) {
                    throw new MachineFailure(t('machine.files.broken'));
                }
            }
            $stream->closeWrite();
        } catch (Throwable $e) {
            $stream->reset('failed');
            throw $e instanceof MachineFailure ? $e : new MachineFailure(t('machine.files.broken'), lost: $session->isClosed());
        }
        if (strlen($png) !== $meta['size'] || hash('sha256', $png) !== $meta['sha256'] || self::pngSize($png) !== [$meta['width'], $meta['height']]) {
            throw new MachineFailure(t('machine.files.broken'));
        }
        return ['png' => $png, 'width' => $meta['width'], 'height' => $meta['height'], 'space' => $meta['space']];
    }

    /**
     * @param array<string, mixed> $params the action, its coordinates in `space`, text or keys
     * @throws MachineFailure
     */
    public function act(Machine $machine, array $params, Cancellation $cancellation): void {
        $session = $this->hub->await($machine->id, MachineConsole::COME_BACK, $cancellation) ?? throw new MachineFailure(sprintf(t('machine.console.not_online'), $machine->name, $machine->id));
        try {
            $session->request('screen.act', $params, self::ANSWER_TIMEOUT, $cancellation);
        } catch (RpcError $e) {
            throw new MachineFailure(sprintf(t('machine.console.refused'), mb_substr($e->getMessage(), 0, 300)), $e->getCode() === -32010);
        } catch (SessionClosed) {
            throw new MachineFailure(sprintf(t('machine.console.dropped'), $machine->name));
        }
    }

    /** @return array{width: int, height: int, size: int, sha256: string, space: array{w: int, h: int, region: list<int>}}|null */
    private static function meta(mixed $answer): ?array {
        if (!is_array($answer)) {
            return null;
        }
        /** @var mixed $w */
        $w = $answer['width'] ?? null;
        /** @var mixed $h */
        $h = $answer['height'] ?? null;
        /** @var mixed $size */
        $size = $answer['size'] ?? null;
        /** @var mixed $sum */
        $sum = $answer['sha256'] ?? null;
        /** @var mixed $space */
        $space = $answer['space'] ?? null;
        if (!is_int($w) || !is_int($h) || $w < 1 || $h < 1 || $w > 20000 || $h > 20000 || !is_int($size) || $size < 1
            || !is_string($sum) || preg_match('/^[0-9a-f]{64}$/', $sum) !== 1 || !is_array($space)) {
            return null;
        }
        /** @var mixed $sw */
        $sw = $space['w'] ?? null;
        /** @var mixed $sh */
        $sh = $space['h'] ?? null;
        /** @var mixed $region */
        $region = $space['region'] ?? [];
        if (!is_int($sw) || !is_int($sh) || !is_array($region)) {
            return null;
        }
        $box = [];
        /** @var mixed $v */
        foreach (array_slice($region, 0, 4) as $v) {
            if (!is_int($v)) {
                return null;
            }
            $box[] = $v;
        }
        if ($box !== [] && count($box) !== 4) {
            return null;
        }
        return ['width' => $w, 'height' => $h, 'size' => $size, 'sha256' => $sum, 'space' => ['w' => $sw, 'h' => $sh, 'region' => $box]];
    }

    /** @return array{int, int}|null the width and height of a PNG by its header */
    public static function pngSize(string $png): ?array {
        if (strlen($png) < 24 || !str_starts_with($png, "\x89PNG\r\n\x1a\n") || substr($png, 12, 4) !== 'IHDR') {
            return null;
        }
        /** @var array{1: int, 2: int}|false $wh */
        $wh = unpack('N2', substr($png, 16, 8));
        return $wh === false ? null : [$wh[1], $wh[2]];
    }
}
