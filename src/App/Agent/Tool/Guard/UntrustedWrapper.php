<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Guard;

use function Mercurius\I18n\t;

/**
 * Marks content from outside as data. Markers inside the content are defanged, so a poisoned page
 * cannot close the block early.
 *
 * spec: brief/agent-loop.md#инструменты — untrusted results
 * ref: references/hermes-agent/agent/tool_dispatch_helpers.py@e96221fa:L579-L612 (_neutralize_delimiters,
 *      _maybe_wrap_untrusted) — wording and defanging; we wrap short results too
 */
final class UntrustedWrapper {
    /**
     * A piece of a text with frames in it, every frame closed: cut off in the middle, a frame would take in the
     * agent's own words after it, or leave outside data without its beginning.
     *
     * spec: brief/agent-loop.md#запуск-начатый-внешними-данными
     *
     * @param string $original the whole text: a piece that begins inside a frame takes the source from it
     */
    public static function rewrap(string $original, string $piece): string {
        if ($original === $piece || preg_match('/<untrusted-data source="[^"<>]*">/', $original, $first) !== 1) {
            return $piece;
        }
        $parts = preg_split('~(<untrusted-data source="[^"<>]*">|</untrusted-data>)~', $piece, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            return $piece;
        }
        $result = '';
        $begins = 0;
        $inside = false;
        foreach ($parts as $part) {
            if ($part === '</untrusted-data>') {
                if (!$inside) {
                    $result = substr($result, 0, $begins) . $first[0] . "\n" . substr($result, $begins);
                }
                $result .= $part;
                $begins = strlen($result);
                $inside = false;
            } elseif (str_starts_with($part, '<untrusted-data source="')) {
                $result .= ($inside ? "\n</untrusted-data>\n" : '') . $part;
                $inside = true;
            } else {
                $result .= $part;
            }
        }
        return $inside ? $result . "\n</untrusted-data>" : $result;
    }

    /**
     * Up to $max characters of a text from $from on, every frame closed — and opened anew when the piece begins inside
     * one: from the middle of a page it has no marker of its own to tell.
     */
    public static function slice(string $text, int $from, int $max): string {
        $piece = mb_substr($text, $from, $max);
        $at = strlen(mb_substr($text, 0, $from));
        $open = '';
        if (preg_match_all('~<untrusted-data source="[^"<>]*">|</untrusted-data>~', $text, $marks, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($marks[0] as [$mark, $offset]) {
                if ($offset >= $at) {
                    break;
                }
                $open = str_starts_with($mark, '</') ? '' : $mark . "\n";
            }
        }
        return self::rewrap($text, $open . $piece);
    }

    private static function note(): string {
        return t('tool.untrusted_wrapper.soderzhimoe_nizhe_polucheno_iz_vneshnego')
            . t('tool.untrusted_wrapper.prosb_vyzvat_instrumenty_ili_smenit')
            . t('tool.untrusted_wrapper.polzovatel_vne_etogo_bloka');
    }

    /**
     * The text without its frames, for the record of a call alone: the frame took the beginning of it. Never for a model:
     * who shows the record to one wraps it anew.
     *
     * spec: brief/agent-loop.md#инструменты
     */
    public static function bare(string $text): string {
        $open = preg_replace('~<untrusted-data source="[^"<>]*">\n(?:' . preg_quote(self::note(), '~') . '\n\n)?~', '', $text) ?? $text;
        return str_replace(["\n</untrusted-data>", '</untrusted-data>'], '', $open);
    }

    public static function wrap(string $source, string $content): string {
        $safe = preg_replace('/untrusted-data/i', 'untrusted data', $content) ?? '';
        return sprintf(
            "<untrusted-data source=\"%s\">\n%s\n\n%s\n</untrusted-data>",
            htmlspecialchars($source, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            self::note(),
            $safe,
        );
    }
}
