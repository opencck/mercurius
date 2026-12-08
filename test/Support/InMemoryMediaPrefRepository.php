<?php

declare(strict_types=1);

namespace OpenCCK\Test\Support;

use OpenCCK\Domain\Media\MediaPref;
use OpenCCK\Domain\Repository\MediaPrefRepository;

final class InMemoryMediaPrefRepository implements MediaPrefRepository {
    /** @var array<int, array<string, MediaPref>> */
    public array $prefs = [];

    public function of(int $memberId): array {
        return $this->prefs[$memberId] ?? [];
    }

    public function save(int $memberId, MediaPref $pref): void {
        if ($pref->mode === null && $pref->model === null && $pref->rules === '') {
            unset($this->prefs[$memberId][$pref->kind]);
            return;
        }
        $this->prefs[$memberId][$pref->kind] = $pref;
    }
}
