<?php

declare(strict_types=1);

namespace OpenCCK\TextEdit;

use function Mercurius\I18n\t;

/** What came of the edits of a call, in the words of the application. */
final class EditWords {
    /** @param bool $withText false — the text is not the caller's to see: no lines of it are shown */
    public static function failure(EditFailure $failure, string $path, bool $withText = true): string {
        $n = $failure->index;
        $around = $withText && $failure->around !== '' ? "\n" . t($failure->why === Miss::Several ? 'edit.places' : 'edit.closest') . "\n" . $failure->around : '';
        return match ($failure->why) {
            Miss::Empty => sprintf(t('edit.empty'), $n),
            Miss::Blank => sprintf(t('edit.blank'), $n),
            Miss::Same => sprintf(t('edit.same'), $n),
            Miss::NotText => sprintf(t('edit.not_text'), $path),
            Miss::Several => sprintf(t('edit.several'), $n, $path, $failure->count) . $around,
            Miss::None => sprintf(t('edit.none'), $n, $path) . $around,
        };
    }

    /** @param list<array{line: int, count: int, how: string}> $spots */
    public static function done(array $spots, bool $changed, string $path): string {
        if (!$changed) {
            return sprintf(t('edit.noop'), $path);
        }
        $words = sprintf(t('edit.done'), $path, count($spots), array_sum(array_column($spots, 'count')));
        foreach ($spots as $i => $spot) {
            if ($spot['how'] === TextEdit::APPLIED) {
                $words .= ' ' . sprintf(t('edit.applied'), $i + 1);
            } elseif ($spot['how'] !== TextEdit::EXACT) {
                $words .= ' ' . sprintf(t('edit.loose'), $i + 1, t('edit.how.' . $spot['how']));
            }
        }
        return $words;
    }
}
