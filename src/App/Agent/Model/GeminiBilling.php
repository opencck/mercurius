<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Model;

use Closure;
use OpenCCK\Domain\Repository\SettingRepository;
use Throwable;

/**
 * The billing of the key of the provider `gemini`: the free tier of Google AI Studio costs nothing and is limited by
 * requests, a project with billing linked pays for every call. Google reports neither the cost of a call nor the tier
 * of a key, so the tier is what the owner of the agent set, or, on `auto`, what the answers of Google gave away: a
 * refusal by a quota of the free tier makes the key free; an answer of a model the free tier refused with a limit of
 * zero makes it paid. What was seen is kept over a restart.
 *
 * spec: brief/models.md#тариф-ключа-gemini
 */
final class GeminiBilling {
    public const AUTO = 'auto';
    public const FREE = 'free';
    public const PAID = 'paid';
    public const VALUES = [self::AUTO, self::FREE, self::PAID];

    /** the setting of the owner of the agent */
    public const SETTING = 'GEMINI_BILLING';
    /** what the application saw itself; not a setting, kept in the same store */
    public const SEEN = 'GEMINI_BILLING_SEEN';

    /** models remembered as closed on the free tier: enough to notice the key became paid, bounded for the store */
    private const MAX_CLOSED = 50;

    /** @var array{tier: ?string, closed: list<string>}|null */
    private ?array $seen = null;

    /** @param Closure(): ?string $setting the value of GEMINI_BILLING now */
    public function __construct(private readonly Closure $setting, private readonly SettingRepository $store) {}

    /** free, paid, or null while the owner left `auto` and nothing was seen yet */
    public function tier(): ?string {
        $setting = strtolower(trim((string) ($this->setting)()));
        if ($setting === self::FREE || $setting === self::PAID) {
            return $setting;
        }
        return $this->seen()['tier'];
    }

    /** Whether the tier is the word of the owner of the agent, not what was seen. */
    public function byOwner(): bool {
        return in_array(strtolower(trim((string) ($this->setting)())), [self::FREE, self::PAID], true);
    }

    /** Whether a call costs nothing; an unknown tier is not free: a paid key must not look free. */
    public function free(): bool {
        return $this->tier() === self::FREE;
    }

    /** What the application saw itself, whatever the setting says. */
    public function detected(): ?string {
        return $this->seen()['tier'];
    }

    /**
     * A refusal of Google: one that names a quota of the free tier gives the tier away.
     *
     * ref: references/hermes-agent/agent/error_classifier.py@e96221fa:L141 (_WALL_WORDS) — "free tier" in a refusal
     *      marks a wall of the billing; hermes only classifies the error, here the words also say what a call costs
     */
    public function refused(string $model, string $message): void {
        if (preg_match('~free[_ ]tier~i', $message) !== 1) {
            return;
        }
        $seen = $this->seen();
        $closed = $seen['closed'];
        // a limit of zero: the free tier does not serve this model at all, only a paid key gets an answer of it
        if (preg_match('~limit:\s*0(?![\d.])~i', $message) === 1 && !in_array($model, $closed, true)) {
            $closed = array_slice([...$closed, $model], -self::MAX_CLOSED);
        }
        $this->keep(['tier' => self::FREE, 'closed' => $closed]);
    }

    /** An answer of a model: of one the free tier refused with a limit of zero — the key is paid now. */
    public function answered(string $model): void {
        $seen = $this->seen();
        if (in_array($model, $seen['closed'], true)) {
            $this->keep(['tier' => self::PAID, 'closed' => []]);
        }
    }

    /** @return array{tier: ?string, closed: list<string>} */
    private function seen(): array {
        if ($this->seen !== null) {
            return $this->seen;
        }
        $seen = ['tier' => null, 'closed' => []];
        try {
            $raw = $this->store->all()[self::SEEN]['value'] ?? null;
            /** @var mixed $data */
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($data)) {
                /** @var mixed $tier */
                $tier = $data['tier'] ?? null;
                $seen['tier'] = $tier === self::FREE || $tier === self::PAID ? $tier : null;
                /** @var mixed $closed */
                $closed = $data['closed'] ?? [];
                /** @var mixed $model */
                foreach (is_array($closed) ? $closed : [] as $model) {
                    if (is_string($model)) {
                        $seen['closed'][] = $model;
                    }
                }
            }
        } catch (Throwable) {
            // the store is away: the tier is unknown until the next answer of Google
        }
        return $this->seen = $seen;
    }

    /** @param array{tier: ?string, closed: list<string>} $seen */
    private function keep(array $seen): void {
        if ($seen === $this->seen()) {
            return;
        }
        $this->seen = $seen;
        try {
            $this->store->set(self::SEEN, json_encode($seen, JSON_THROW_ON_ERROR), false, null);
        } catch (Throwable) {
            // kept in memory: a call must not fail because the note of the tier was not written
        }
    }
}
