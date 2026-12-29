<?php

declare(strict_types=1);

namespace OpenCCK\App\Api;

use OpenCCK\App\Agent\Sandbox\Checkpoints;
use OpenCCK\App\Agent\Sandbox\GitReading;

/**
 * The commands a person changes the files of a folder of the sandbox with. A command starts in the root of the source; a
 * folder on the way is entered and must be the one named, so a link leads nowhere, and what stands there is checked in the
 * same command that changes it. A path given here has passed `AppProjects::path` and names nothing of git.
 *
 * spec: brief/client-app.md#правка-файлов
 */
final class EditShell {
    public const DONE = 'done';
    /** the file is not the one that was read */
    public const CHANGED = 'changed';
    /** there is something by this name */
    public const EXISTS = 'exists';
    /** a repository, or a folder with one, is not moved about and deleted by a press */
    public const REPOSITORY = 'repository';
    /** what is deleted cannot be kept in a snapshot */
    public const UNKEPT = 'unkept';
    /** the user of the folder may not */
    public const DENIED = 'denied';
    /** it is not there any more */
    public const GONE = 'gone';
    public const FAILED = 'failed';

    private const START = <<<'SH'
        export LC_ALL=C.UTF-8; h=$(pwd -P)
        go() { cd -P -- "$h/$1" 2>/dev/null || exit 3; [ "$(pwd -P)" = "${h%/}${1:+/$1}" ] || exit 3; }

        SH;

    /**
     * The bytes that lie in `$from` become the file; `$sum` — of the text the person began with, '' — there must be none.
     * The new file takes the place of the old one at once and keeps its rights, but no right to run as another.
     */
    public static function write(string $path, string $from, string $sum): string {
        [$dir, $name] = self::split($path);
        $start = self::START . 't=$h/' . GitReading::word($from) . "\n" . 'trap \'rm -f -- "$t"; rmdir -- "${t%/*}" 2>/dev/null\' EXIT' . "\n" . 'go ' . $dir . '; n=' . $name . "\n";
        return $start . ($sum === '' ? <<<'SH'
            [ -w . ] || exit 5
            ln -T -- "$t" "$n" 2>/dev/null || { [ -e "$n" ] || [ -L "$n" ] && exit 10; exit 1; }
            SH : 's=' . GitReading::word($sum) . "\n" . <<<'SH'
            [ -e "$n" ] || [ -L "$n" ] || exit 4
            [ -f "$n" ] && [ ! -L "$n" ] || exit 1
            [ -w "$n" ] && [ -w . ] || exit 5
            chmod --reference="$n" -- "$t" && chmod u-s,g-s -- "$t" || exit 1
            [ "$(sha256sum < "$n" | cut -c 1-64)" = "$s" ] || exit 9
            mv -fT -- "$t" "$n" || exit 1
            SH);
    }

    public static function folder(string $path): string {
        [$dir, $name] = self::split($path);
        return self::START . 'go ' . $dir . '; n=' . $name . "\n" . <<<'SH'
            [ -w . ] || exit 5
            [ ! -e "$n" ] && [ ! -L "$n" ] || exit 10
            mkdir -- "$n" || exit 1
            SH;
    }

    /** What is at the new place stays; a repository tied to another folder by its `.git` file would come apart. */
    public static function move(string $path, string $to): string {
        [$dir, $name] = self::split($path);
        [$dir2, $name2] = self::split($to);
        return self::START . 'go ' . $dir . '; n=' . $name . "\n" . <<<'SH'
            [ -e "$n" ] || [ -L "$n" ] || exit 4
            [ -w . ] || exit 5
            [ -L "$n" ] || [ -z "$(find "$n" -name .git ! -type d -print -quit 2>/dev/null)" ] || exit 6
            a=$(pwd -P)/$n

            SH . 'go ' . $dir2 . '; m=' . $name2 . "\n" . <<<'SH'
            [ -w . ] || exit 5
            [ ! -e "$m" ] && [ ! -L "$m" ] || exit 10
            mv -nT -- "$a" "$m" 2>/dev/null || exit 1
            [ ! -e "$a" ] && [ ! -L "$a" ] || exit 10
            SH;
    }

    /**
     * Deletes a file or a folder after a snapshot of the repository it lies in, when the snapshot has every file of it;
     * else only when the person agreed that it is gone for good.
     */
    public static function drop(string $path, bool $forever): string {
        [$dir, $name] = self::split($path);
        return GitReading::prelude() . Checkpoints::snap() . self::START . 'go ' . $dir . '; n=' . $name . '; p=' . GitReading::word($path) . '; snapshots=' . GitReading::SNAPSHOTS . '; forever=' . ($forever ? 'yes' : '') . "\n" . <<<'SH'
            [ -e "$n" ] || [ -L "$n" ] || exit 4
            [ -w . ] || exit 5
            [ -L "$n" ] || [ -z "$(find "$n" -name .git -print -quit 2>/dev/null)" ] || exit 6
            kept() (
              r=$p
              while :; do
                case "$r" in */*) r=${r%/*};; *) r=;; esac
                [ ! -e "$h/$r/.git" ] || break
                [ -n "$r" ] || return 1
              done
              enter "$r" || return 1
              q=${p#"${r:+$r/}"}
              s=$(snap 'before deleting in the app') && [ -n "$s" ] || return 1
              has=$(g ls-tree -r -z --name-only "$snapshots$s" -- "$q" | tr -cd '\0' | wc -c)
              all=$(find "./$q" ! -type d -printf '\0' 2>/dev/null | wc -c)
              [ "$has" -ge "$all" ]
            )
            [ -n "$forever" ] || kept >/dev/null 2>&1 || exit 8
            rm -rf --one-file-system -- "$n" 2>/dev/null || exit 1
            SH;
    }

    public static function state(int $code): string {
        return match ($code) {
            0 => self::DONE,
            4 => self::GONE,
            5 => self::DENIED,
            6 => self::REPOSITORY,
            8 => self::UNKEPT,
            9 => self::CHANGED,
            10 => self::EXISTS,
            default => self::FAILED,
        };
    }

    /** @return array{string, string} the folder as a word, the name as a word no program takes for a key */
    private static function split(string $path): array {
        $at = strrpos($path, '/');
        return [GitReading::word($at === false ? '' : substr($path, 0, $at)), GitReading::word('./' . ($at === false ? $path : substr($path, $at + 1)))];
    }
}
