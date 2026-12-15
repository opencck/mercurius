<?php

declare(strict_types=1);

namespace OpenCCK\Infrastructure\Media;

/**
 * A rate converter of signed 16-bit little-endian mono PCM, linear, with the tail of one piece carried to the next.
 *
 * ref: references/hermes-agent/tools/transcription_streaming.py@e96221fa:L51-L84 (Resampler) — the same linear
 *      conversion with the carried samples and the fractional position; the box average of integer downsampling is
 *      left out: here the rate only goes up (16 kHz to the 24 kHz of the Realtime API)
 */
final class PcmResampler {
    /** @var list<int> */
    private array $carry = [];
    private float $pos = 0.0;
    /** an odd byte of the last piece */
    private string $odd = '';

    public function __construct(private readonly int $from, private readonly int $to) {}

    public function __invoke(string $pcm): string {
        $pcm = $this->odd . $pcm;
        $even = strlen($pcm) - strlen($pcm) % 2;
        $this->odd = substr($pcm, $even);
        if ($this->from === $this->to || $even === 0) {
            return substr($pcm, 0, $even);
        }
        $unpacked = unpack('v*', substr($pcm, 0, $even));
        $data = $this->carry;
        /** @var mixed $u */
        foreach ($unpacked === false ? [] : $unpacked as $u) {
            if (is_int($u)) {
                $data[] = $u >= 0x8000 ? $u - 0x10000 : $u;
            }
        }
        $ratio = (float) $this->from / (float) $this->to;
        $last = (float) (count($data) - 1);
        $out = [];
        $pos = $this->pos;
        while ($pos < $last) {
            $i = (int) $pos;
            $a = (float) $data[$i];
            $out[] = (int) round($a + ((float) $data[$i + 1] - $a) * ($pos - (float) $i));
            $pos += $ratio;
        }
        $keep = (int) $pos;
        $this->carry = array_slice($data, $keep);
        $this->pos = $pos - (float) $keep;
        return $out === [] ? '' : pack('v*', ...array_map(static fn(int $s): int => $s & 0xFFFF, $out));
    }
}
