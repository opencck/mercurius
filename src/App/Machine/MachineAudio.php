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
 * The microphone of a machine shared with --audio: a recording comes through a stream after the answer and is taken
 * only in the one format — WAV PCM 16 bit, mono, 16 kHz — of exactly the seconds asked, with the size and the sum the
 * machine named. The level tells silence from sound: a microphone the system denies gives zeros, not an error.
 *
 * spec: brief/connections.md#звук-с-машины
 * ref: references/hermes-agent/tools/voice_mode.py@e96221fa:L32-L36 (SAMPLE_RATE, CHANNELS, SILENCE_RMS_THRESHOLD) —
 *      the format; silence here is a peak below -60 dBFS rather than an RMS threshold, since a quiet room is not a
 *      denied microphone
 */
final class MachineAudio {
    public const MAX_SECONDS = 120;
    public const RATE = 16000;
    public const HEADER = 44;
    /** below this peak a recording is silence */
    public const SILENCE_DBFS = -60.0;

    public function __construct(private readonly MachineHub $hub) {}

    /**
     * @throws MachineFailure
     * @throws \Amp\CancelledException
     */
    public function record(Machine $machine, int $seconds, Cancellation $cancellation): string {
        $session = $this->hub->await($machine->id, MachineConsole::COME_BACK, $cancellation) ?? throw new MachineFailure(sprintf(t('machine.console.not_online'), $machine->name, $machine->id));
        try {
            $stream = $this->hub->openStream($session);
        } catch (Throwable) {
            throw new MachineFailure(t('machine.console.busy'));
        }
        try {
            /** @var mixed $answer */
            $answer = $session->request('audio.record', ['stream' => $stream->id, 'seconds' => $seconds], (float) $seconds + 30.0, $cancellation);
        } catch (RpcError $e) {
            $stream->reset('refused');
            throw new MachineFailure(sprintf(t('machine.console.refused'), mb_substr($e->getMessage(), 0, 300)), true);
        } catch (SessionClosed) {
            throw new MachineFailure(sprintf(t('machine.console.dropped'), $machine->name));
        }
        $size = self::HEADER + $seconds * self::RATE * 2;
        /** @var mixed $sum */
        $sum = is_array($answer) ? ($answer['sha256'] ?? null) : null;
        if (!is_array($answer) || ($answer['seconds'] ?? null) !== $seconds || ($answer['size'] ?? null) !== $size
            || !is_string($sum) || preg_match('/^[0-9a-f]{64}$/', $sum) !== 1) {
            $stream->reset('bad answer');
            throw new MachineFailure(t('machine.console.bad_answer'));
        }
        $wav = '';
        try {
            while (($chunk = $stream->read($cancellation)) !== null) {
                $wav .= $chunk;
                if (strlen($wav) > $size) {
                    throw new MachineFailure(t('machine.files.broken'));
                }
            }
            $stream->closeWrite();
        } catch (Throwable $e) {
            $stream->reset('failed');
            throw $e instanceof MachineFailure ? $e : new MachineFailure(t('machine.files.broken'));
        }
        if (strlen($wav) !== $size || hash('sha256', $wav) !== $sum || !self::format($wav)) {
            throw new MachineFailure(t('machine.files.broken'));
        }
        return $wav;
    }

    /** The header of the one format, with the length of its data matching the file. */
    public static function format(string $wav): bool {
        if (strlen($wav) < self::HEADER || substr($wav, 0, 4) !== 'RIFF' || substr($wav, 8, 8) !== 'WAVEfmt ' || substr($wav, 36, 4) !== 'data') {
            return false;
        }
        /** @var array{riff: int, fmt: int, tag: int, ch: int, rate: int, bps: int, align: int, bits: int}|false $h */
        $h = unpack('Vriff/x8/Vfmt/vtag/vch/Vrate/Vbps/valign/vbits', substr($wav, 4, 32));
        /** @var array{1: int}|false $data */
        $data = unpack('V', substr($wav, 40, 4));
        return $h !== false && $data !== false && $h['riff'] === strlen($wav) - 8 && $h['fmt'] === 16 && $h['tag'] === 1
            && $h['ch'] === 1 && $h['rate'] === self::RATE && $h['bps'] === self::RATE * 2 && $h['align'] === 2
            && $h['bits'] === 16 && $data[1] === strlen($wav) - self::HEADER;
    }

    /**
     * The peak and the RMS of the samples in dBFS; null — silence (all zeros).
     *
     * @return array{peak: ?float, rms: ?float}
     */
    public static function level(string $wav): array {
        $peak = 0;
        $sum = 0.0;
        $n = intdiv(strlen($wav) - self::HEADER, 2);
        // by blocks: a recording of 120 s is 1.9 million samples, unpacked a block at a time
        for ($off = 0; $off < $n; $off += 65536) {
            /** @var array<int, int>|false $samples */
            $samples = unpack('v*', substr($wav, self::HEADER + 2 * $off, 2 * min(65536, $n - $off)));
            foreach ($samples === false ? [] : $samples as $u) {
                $v = $u >= 0x8000 ? 0x10000 - $u : $u;
                $peak = max($peak, $v);
                $sum += (float) ($v * $v);
            }
        }
        $db = static fn(float $v): ?float => $v <= 0 ? null : round(20.0 * log10($v / 32768.0), 1);
        return ['peak' => $db((float) $peak), 'rms' => $n === 0 ? null : $db(sqrt($sum / (float) $n))];
    }

    /** @param array{peak: ?float, rms: ?float} $level */
    public static function silent(array $level): bool {
        return $level['peak'] === null || $level['peak'] < self::SILENCE_DBFS;
    }
}
