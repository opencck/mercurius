<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Guard;

use OpenCCK\Domain\Agent\DangerClass;

use function Mercurius\I18n\t;

/**
 * Tells a sandbox command that acts outside (pushes, remote shells, uploads) from local work. Commands inside the
 * sandbox are writes without approval; outward actions are irreversible and need the owner. What cannot be parsed
 * with confidence — substitutions, eval, code in a string for an interpreter, heredocs, "download and run" — is
 * irreversible too and has no grant key, so it is asked about every time.
 *
 * spec: brief/agent-loop.md#разрешения-навсегда — threshold, recognised actions, keys of saved grants
 * ref: references/hermes-agent/tools/approval_detection.py@e96221fa:L1603-L1619 (_command_detection_variants) —
 *      normalise before matching (quotes, escapes, split words like pu""sh); hermes keeps a blacklist of dangerous
 *      patterns, we keep a short list of outward actions and refuse to guess about the rest
 */
final class OutwardActionClassifier {
    private const OPAQUE = [
        '/\$\(/',
        '/`/',
        '/<</',
        '/(^|[\s;&|(])eval(\s|$)/',
        '/(^|[\s;&|(])(bash|sh|zsh|dash|ksh)\s+(-\w*c\w*|--command)(\s|$)/',
        '/(^|[\s;&|(])(python3?|perl|ruby)\s+-\w*[ce]\w*(\s|$)/',
        '/(^|[\s;&|(])node\s+(-e|--eval|-p|--print)(\s|$)/',
        '/(^|[\s;&|(])php\s+-r(\s|$)/',
        '/\|\s*(sudo\s+)?(sh|bash|zsh|dash|python3?|perl|ruby|node|php)(\s|$)/',
    ];

    /** Programs that run another program given in their arguments. */
    private const WRAPPERS = ['timeout', 'nice', 'time', 'stdbuf', 'ionice', 'setsid', 'xargs', 'watch', 'flock', 'parallel',
        'chronic', 'strace', 'ltrace', 'script', 'unbuffer', 'taskset', 'chroot', 'doas', 'su', 'runuser', 'busybox', 'find'];
    private const OUTWARD = ['git', 'ssh', 'sftp', 'scp', 'rsync', 'curl', 'wget'];

    /**
     * A grant key is given only to a single plain command with one outward action: in a chain a grant could cover a
     * second action, or a local step could change where the first one goes (a remote URL, insteadOf, a proxy).
     */
    public function classify(string $command): Classification {
        // spec: brief/agent-loop.md#команды-в-песочнице — what a heredoc hands over as data names no program
        $scanned = self::inertPatterns(self::withoutInertBodies($command));
        $command = self::inertPatterns($command);
        // a single-quoted string is literal to the shell: a backtick or $( inside it runs nothing (sed -i 's/`.env`/…/').
        // Code handed to an interpreter in quotes (bash -c '…') is still found: the interpreter stands outside them.
        $probe = preg_replace("/'[^']*'/", "''", $command) ?? $command;
        foreach (self::OPAQUE as $pattern) {
            if (preg_match($pattern, $probe) === 1) {
                // spec: brief/agent-loop.md#команды-в-песочнице — code inside a command is the same code as in a file, and a
                //       file runs without a card: the card stays only where the text names a program that acts outward
                $named = array_values(array_filter(self::OUTWARD, static fn(string $program): bool => preg_match('/(?<![\w.-])' . $program . '(?![\w-])/', $scanned) === 1));
                sort($named);
                return $named === []
                    ? new Classification(DangerClass::Write, null, t('tool.command_classifier.komanda_v_pesochnitse'))
                    : new Classification(DangerClass::Irreversible, 'exec-outward:' . implode(',', $named), sprintf(t('tool.command_classifier.opaque_outward'), implode(', ', $named)));
            }
        }
        // Redirections such as 2>&1 and &>file are not separators.
        $plain = preg_replace('/\d*>&\d*-?|&>>?|<&\d*/', ' > ', $command) ?? $command;
        $findings = [];
        $commands = 0;
        foreach (preg_split('/&&|\|\||;|\||\n|&/', $plain) ?: [] as $segment) {
            $tokens = self::tokens($segment);
            if ($tokens === []) {
                continue;
            }
            $commands++;
            $found = $this->segment($tokens);
            if ($found !== null) {
                $findings[] = $found;
            }
        }
        if ($findings === []) {
            return new Classification(DangerClass::Write, null, t('tool.command_classifier.komanda_v_pesochnitse'));
        }
        if ($commands === 1 && count($findings) === 1) {
            return $findings[0];
        }
        return new Classification(DangerClass::Irreversible, null, implode('; ', array_map(static fn(Classification $c): string => $c->label, $findings)));
    }

    /** who reads a heredoc as data, or as a program of its own that is no shell */
    private const BODY_READERS = '~^\s*(?:[A-Za-z_]\w*=\S*\s+)*(?:env\s+)?(?:[\w./-]+/)?(cat|python(?:3(?:\.\d+)*)?|node|php|perl|ruby)(?=\s|$)~';
    /** words by which such a program may run another one */
    private const BODY_RUNS = '~subprocess|os\.(?:system|popen|exec|spawn)|\bpty\b|child_process|\bexec|spawn|\bsystem\b|popen|shell_exec|passthru|proc_open|pcntl|`|%x|\beval\b|Open3|IO\.|qx|\$\(~i';

    /**
     * The command without the bodies of heredocs that are data: words in a text written to a file, or in the strings of a
     * program for an interpreter, are not commands. Only when nothing is in doubt: the delimiter is quoted, so the shell
     * substitutes nothing; its closing line is there; the reader is cat or an interpreter that is no shell; nothing follows
     * the operator and nothing is substituted on its line; and the program names no way of running another. Any doubt — the
     * command as it is.
     *
     * ref: references/hermes-agent/tools/shell_heredoc.py@e96221fa:L20-L29, L68-L114, L223-L270, L294-L307 (_parse_heredoc_operator,
     *      _inert_heredoc_body_ranges, mask_heredoc_bodies_for_shell_scan) — the conditions are taken; there the body of an
     *      interpreter is dropped only from a second copy, the first is scanned whole; here it is dropped when it has no word
     *      of BODY_RUNS. By lines, not by a state machine: a quotation over several lines is a doubt
     */
    private static function withoutInertBodies(string $command): string {
        if (!str_contains($command, '<<')) {
            return $command;
        }
        $lines = explode("\n", $command);
        $kept = [];
        for ($i = 0, $n = count($lines); $i < $n; $i++) {
            $line = $lines[$i];
            $kept[] = $line;
            $masked = preg_replace('~"(?:[^"\\\\]|\\\\.)*"|\'[^\']*\'~', 'Q', $line) ?? $line;
            if (preg_match('~["\']~', str_replace(['\\"', "\\'"], '', $masked)) === 1 || str_ends_with(rtrim($line, "\r"), '\\')) {
                return $command;
            }
            if (!str_contains($line, '<<')) {
                continue;
            }
            $openers = preg_match_all('~<<(-?)[ \t]*(?:\'([^\']+)\'|"([^"$`\\\\]+)"|\\\\?([A-Za-z0-9_]+))(?=[\s;&|<>()]|$)~', $line, $found, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
            if (str_contains($line, '<<<') || $openers !== substr_count($line, '<<') || $openers !== substr_count($masked, '<<')) {
                return $command;
            }
            $quoted = true;
            $body = '';
            foreach ($found as $one) {
                $bare = $one[4][0] ?? '';
                $quoted = $quoted && ($bare === '' || str_contains($one[0][0], '\\'));
                $word = $bare !== '' ? $bare : (($one[2][0] ?? '') !== '' ? $one[2][0] : ($one[3][0] ?? ''));
                $closed = false;
                $text = [];
                for ($j = $i + 1; $j < $n; $j++) {
                    if (($one[1][0] === '-' ? ltrim($lines[$j], "\t") : $lines[$j]) === $word) {
                        $closed = true;
                        break;
                    }
                    $text[] = $lines[$j];
                }
                if (!$closed) {
                    return $command;
                }
                $body .= implode("\n", $text) . "\n";
                $i = $j;
            }
            $plain = preg_replace('~\d*>&\d*-?|&>>?~', ' ', $masked) ?? $masked;
            $at = (int) strpos($plain, '<<');
            $reading = preg_split('~&&|\|\||;|\||&~', substr($plain, 0, $at)) ?: [''];
            $kind = preg_match(self::BODY_READERS, end($reading), $reader) === 1 ? $reader[1] : null;
            $inert = $quoted
                && preg_match('~[(){}`]|\$\(~', $line) !== 1
                && preg_match('~[;&|]~', substr($plain, $at)) !== 1
                && $kind !== null
                && ($kind === 'cat' || preg_match(self::BODY_RUNS, $body) !== 1);
            if (!$inert) {
                $kept[] = $body;
            }
        }
        return implode("\n", $kept);
    }

    /**
     * The quoted pattern of grep is data, not a command: it is blanked before the names of outward programs are looked
     * for, so `grep -E "curl|ssh|rm -rf"` acts nowhere. Only a pattern right after plain options, in single quotes or in
     * double quotes without an unescaped `$` or backtick: anything less certain stays as it is (fail closed).
     *
     * ref: references/hermes-agent/tools/approval_grep_spans.py@e96221fa:L9-L83 (_quoted_grep_pattern_spans) — quoted grep
     *      operands are inert data for the detectors; hermes parses the options fully, here only the plain shape is taken
     */
    private static function inertPatterns(string $command): string {
        return preg_replace_callback(
            '/(?<![\w.\/-])((?:e|f)?grep|rg)((?:\s+-[A-Za-z]+)*)\s+("(?:[^"\\\\$`]|\\\\.)*"|\'[^\']*\')/',
            static fn(array $m): string => $m[1] . $m[2] . " ''",
            $command,
        ) ?? $command;
    }

    /** @param list<string> $tokens */
    private function segment(array $tokens): ?Classification {
        // Groups and subshells: "( git push )", "(git push)", "{ git push; }".
        $tokens = array_values(array_filter(
            array_map(static fn(string $t): string => trim($t, '(){}'), $tokens),
            static fn(string $t): bool => $t !== '',
        ));
        $prefixed = false;
        while ($tokens !== [] && (preg_match('/^\w+=/', $tokens[0]) === 1 || in_array($tokens[0], ['sudo', 'nohup', 'exec', 'command', 'env'], true))) {
            // Variables and env change how the program behaves (proxy, ssh command, git config): no key.
            $prefixed = $prefixed || preg_match('/^\w+=/', $tokens[0]) === 1 || $tokens[0] === 'env';
            array_shift($tokens);
        }
        if ($tokens === []) {
            return null;
        }
        $program = basename(array_shift($tokens));
        if (in_array($program, self::WRAPPERS, true)) {
            return self::wraps($tokens) ? new Classification(DangerClass::Irreversible, null, $program . t('tool.command_classifier.zapuskaet_vneshnee_deystvie')) : null;
        }
        $found = match ($program) {
            'git' => $this->git($tokens),
            'ssh', 'sftp' => $this->remoteShell($program, $tokens),
            'scp', 'rsync' => $this->copy($program, $tokens),
            'curl', 'wget' => $this->upload($program, $tokens),
            default => null,
        };
        return $found !== null && $prefixed ? new Classification($found->danger, null, $found->label) : $found;
    }

    /** @param list<string> $tokens */
    private static function wraps(array $tokens): bool {
        foreach ($tokens as $token) {
            if (in_array(basename($token), self::OUTWARD, true)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $tokens */
    private function git(array $tokens): ?Classification {
        $args = self::positional($tokens, ['-C', '-c', '--git-dir', '--work-tree', '--namespace', '--exec-path', '--config-env']);
        if (($args[0] ?? null) !== 'push') {
            return null;
        }
        $optionsBefore = ($tokens[0] ?? '') !== 'push';
        $remote = $args[1] ?? null;
        $url = $remote === null ? null : self::urlTarget($remote);
        $label = t('tool.command_classifier.git_push_v') . ($remote ?? t('tool.command_classifier.udalennyy_repozitoriy_po_umolchaniyu'));
        // A remote name can be pointed anywhere by a local write (git remote set-url), so only an address has a key.
        return new Classification(DangerClass::Irreversible, $url === null || $optionsBefore ? null : 'git-push:' . $url, $label);
    }

    /** @param list<string> $tokens */
    private function remoteShell(string $program, array $tokens): ?Classification {
        $args = self::positional($tokens, ['-p', '-P', '-i', '-l', '-o', '-F', '-J', '-L', '-R', '-D', '-b', '-c', '-E', '-S', '-W', '-w']);
        $host = isset($args[0]) ? self::host($args[0]) : null;
        return $host === null ? null : new Classification(DangerClass::Irreversible, $program . ':' . $host, $program . t('tool.command_classifier.na') . $host);
    }

    /** @param list<string> $tokens */
    private function copy(string $program, array $tokens): ?Classification {
        foreach ($tokens as $token) {
            if (str_starts_with($token, '-') || preg_match('#^[^/:]+:#', $token) !== 1) {
                continue;
            }
            $host = self::host(substr($token, 0, (int) strpos($token, ':')));
            if ($host !== null) {
                return new Classification(DangerClass::Irreversible, $program . ':' . $host, $program . t('tool.command_classifier.na') . $host);
            }
        }
        return null;
    }

    /** @param list<string> $tokens */
    private function upload(string $program, array $tokens): ?Classification {
        $sends = false;
        $host = null;
        foreach ($tokens as $index => $token) {
            $next = strtoupper($tokens[$index + 1] ?? '');
            if (preg_match('/^(-d|--data.*|-F|--form.*|-T|--upload-file|--post-data.*|--post-file.*|--body-data.*|--body-file.*)$/', $token) === 1
                || preg_match('/^-d.+/', $token) === 1
                || (in_array($token, ['-X', '--request', '--method'], true) && in_array($next, ['POST', 'PUT', 'PATCH', 'DELETE'], true))
                || preg_match('/^(-X|--request=|--method=)(POST|PUT|PATCH|DELETE)$/i', $token) === 1) {
                $sends = true;
            }
            if ($host === null && preg_match('#^https?://([^/:?\s]+)#i', $token, $match) === 1) {
                $host = strtolower($match[1]);
            }
        }
        if (!$sends) {
            return null;
        }
        $host ??= 'unknown';
        return new Classification(DangerClass::Irreversible, 'upload:' . $host, $program . t('tool.command_classifier.otpravlyaet_dannye_na') . $host);
    }

    /**
     * Arguments that are not options; the named options take a value that is skipped too.
     *
     * @param list<string> $tokens
     * @param list<string> $withValue
     * @return list<string>
     */
    private static function positional(array $tokens, array $withValue): array {
        $result = [];
        for ($i = 0, $n = count($tokens); $i < $n; $i++) {
            if (in_array($tokens[$i], $withValue, true)) {
                $i++;
                continue;
            }
            if (!str_starts_with($tokens[$i], '-')) {
                $result[] = $tokens[$i];
            }
        }
        return $result;
    }

    private static function host(string $target): ?string {
        $host = strtolower(preg_replace('/^.*@/', '', $target) ?? '');
        return preg_match('/^[a-z0-9.-]+$/', $host) === 1 ? $host : null;
    }

    /** host/path of a URL or an scp-like git remote, null for a remote name */
    private static function urlTarget(string $target): ?string {
        if (preg_match('#^[a-z+]+://(?:[^@/]+@)?([^/:]+)(?::\d+)?/(.+)$#i', $target, $match) === 1) {
            return strtolower($match[1]) . '/' . $match[2];
        }
        if (preg_match('#^[^@/\s]+@([^:/\s]+):(.+)$#', $target, $match) === 1) {
            return strtolower($match[1]) . '/' . $match[2];
        }
        return null;
    }

    /**
     * Words of a shell segment with quotes and escapes removed: "git pu""sh" and git\ push read as the plain words.
     *
     * @return list<string>
     */
    private static function tokens(string $segment): array {
        preg_match_all('/(?:[^\s"\']+|"[^"]*"|\'[^\']*\')+/', trim($segment), $matches);
        return array_values(array_filter(array_map(
            static fn(string $word): string => str_replace(['"', "'", '\\'], '', $word),
            $matches[0],
        ), static fn(string $word): bool => $word !== ''));
    }
}
