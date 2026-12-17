<?php

declare(strict_types=1);

namespace OpenCCK\App\Voice;

use DomainException;
use OpenCCK\Domain\Repository\KnownVoiceRepository;
use SensitiveParameter;

use function Mercurius\I18n\t;

/**
 * Known voices: a name a member gave and the voiceprint of that voice, encrypted with the master key of the vault
 * (XChaCha20-Poly1305, the owner and name as associated data). A voice is the member's who named it: seen by them,
 * matched only in what they bring. Up to three samples are averaged into one print. The sound of a sample is never
 * kept; prints never reach the log.
 *
 * spec: brief/internet.md#известные-голоса
 */
final class KnownVoices {
    public const PER_MEMBER = 20;
    public const TOTAL = 200;
    public const SAMPLES = 3;
    public const NAME_MAX = 64;

    private readonly ?string $key;

    public function __construct(
        private readonly KnownVoiceRepository $voices,
        #[SensitiveParameter] ?string $key,
        /** the voiceprint model of the service: prints of another one are not compared */
        public readonly string $model,
    ) {
        // a key of its own, derived from the master key: a sealed print never opens as a secret of the vault, nor back
        $this->key = $key !== null && strlen($key) === SODIUM_CRYPTO_KDF_KEYBYTES
            ? sodium_crypto_kdf_derive_from_key(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_KEYBYTES, 1, 'voices__', $key)
            : null;
    }

    public function enabled(): bool {
        return $this->key !== null;
    }

    /**
     * The member's voices, without their prints; `current` — taken by the model of the service and readable with the
     * key there is now.
     *
     * @return list<array{name: string, samples: int, current: bool}>
     */
    public function names(int $memberId): array {
        return array_map(fn(array $v): array => [
            'name' => $v['name'],
            'samples' => $v['samples'],
            'current' => $v['model'] === $this->model && $this->key !== null && $this->open($this->key, $v) !== null,
        ], $this->voices->ofMember($memberId));
    }

    /**
     * Remembers a voice under a name, or adds a sample to it: the prints are averaged, at most three samples.
     *
     * @param list<float> $print
     * @return int the samples in the voice now
     * @throws DomainException with the reason for the member
     */
    public function remember(int $memberId, string $name, #[SensitiveParameter] array $print): int {
        $key = $this->key ?? throw new DomainException(t('voices.vault_off'));
        $name = trim($name);
        // control, format and bidi characters would make a label look like other text
        if ($name === '' || mb_strlen($name) > self::NAME_MAX || preg_match('~[\p{Cc}\p{Cf}\p{Zl}\p{Zp}]~u', $name) === 1) {
            throw new DomainException(t('voices.bad_name'));
        }
        if (count($print) !== \OpenCCK\Infrastructure\Media\VoiceprintService::DIMENSION || array_filter($print, static fn(float $x): bool => !is_finite($x)) !== []) {
            throw new DomainException(t('voices.try_again'));
        }
        $existing = $this->voices->find($memberId, $name);
        if ($existing === null) {
            if (count($this->voices->ofMember($memberId)) >= self::PER_MEMBER) {
                throw new DomainException(sprintf(t('voices.too_many_member'), self::PER_MEMBER));
            }
            if ($this->voices->count() >= self::TOTAL) {
                throw new DomainException(sprintf(t('voices.too_many_total'), self::TOTAL));
            }
            [$nonce, $sealed] = $this->seal($key, $memberId, $name, self::unit($print));
            try {
                $this->voices->add($memberId, $name, $this->model, $nonce, $sealed);
            } catch (\Throwable) {
                // the same name stored a moment ago by another call
                throw new DomainException(t('voices.try_again'));
            }
            return 1;
        }
        // a print of another model is replaced, not averaged: the two do not compare
        $old = $existing['model'] === $this->model ? $this->open($key, $existing) : null;
        if ($old !== null && $existing['samples'] >= self::SAMPLES) {
            throw new DomainException(sprintf(t('voices.enough_samples'), $existing['name'], self::SAMPLES));
        }
        $samples = $old === null ? 1 : $existing['samples'] + 1;
        $merged = $old === null ? self::unit($print) : self::unit(array_map(static fn(float $a, float $b): float => $a * (float) ($samples - 1) + $b, $old, self::unit($print)));
        [$nonce, $sealed] = $this->seal($key, $memberId, $existing['name'], $merged);
        $this->voices->update($existing['id'], $this->model, $nonce, $sealed, $samples);
        return $samples;
    }

    public function forget(int $memberId, string $name): bool {
        return $this->voices->delete($memberId, trim($name));
    }

    /**
     * The member's voices for matching, prints of the current model only: `voice:<id>` with the print, and id => name.
     *
     * @return array{list<array{id: string, vector: list<float>}>, array<string, string>}
     */
    public function forMatching(int $memberId): array {
        if ($this->key === null) {
            return [[], []];
        }
        $known = [];
        $names = [];
        foreach ($this->voices->ofMember($memberId) as $voice) {
            if ($voice['model'] !== $this->model) {
                continue;
            }
            $print = $this->open($this->key, $voice);
            if ($print === null) {
                continue;
            }
            $id = 'voice:' . $voice['id'];
            $known[] = ['id' => $id, 'vector' => $print];
            $names[$id] = $voice['name'];
        }
        return [$known, $names];
    }

    /**
     * @param list<float> $print
     * @return array{string, string} nonce and ciphertext
     */
    private function seal(string $key, int $memberId, string $name, array $print): array {
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $plain = pack('g*', ...$print);
        return [$nonce, sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $this->context($memberId, $name), $nonce, $key)];
    }

    /**
     * @param array{id: int, member: int, name: string, model: string, nonce: string, ciphertext: string, samples: int} $voice
     * @return ?list<float>
     */
    private function open(string $key, array $voice): ?array {
        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt($voice['ciphertext'], $this->context($voice['member'], $voice['name'], $voice['model']), $voice['nonce'], $key);
        if (!is_string($plain) || strlen($plain) !== 4 * \OpenCCK\Infrastructure\Media\VoiceprintService::DIMENSION) {
            return null;
        }
        /** @var array<int, float> $numbers */
        $numbers = unpack('g*', $plain);
        return array_values($numbers);
    }

    /** The associated data: whose voice, its name and the model the print belongs to. */
    private function context(int $memberId, string $name, ?string $model = null): string {
        return 'voice:' . $memberId . ':' . ($model ?? $this->model) . ':' . mb_strtolower($name);
    }

    /**
     * @param list<float> $v
     * @return list<float>
     */
    private static function unit(array $v): array {
        $norm = sqrt(array_sum(array_map(static fn(float $x): float => $x * $x, $v)));
        return $norm > 0.0 ? array_map(static fn(float $x): float => $x / $norm, $v) : $v;
    }
}
