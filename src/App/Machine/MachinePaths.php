<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

/**
 * What a path on a machine names, by its spelling: a place of secrets (taking a file from it waits for the card, Б25)
 * or a place a program starts from or a system folder (writing there is on the "never" list, Б26). Spelled the way the
 * agent asked; the client checks the real path inside its own `files` folders.
 *
 * spec: brief/connections.md#файлы-машины
 * ref: references/hermes-agent/tools/file_tools_write_guards.py@e96221fa:L33-L37 (_SENSITIVE_PATH_PREFIXES) — system
 *      folders a write is refused in; here also the places of autostart and the shell profiles of the user
 */
final class MachinePaths {
    /** parts of a path where keys, tokens and saved passwords live */
    private const SECRET_PARTS = [
        '/.ssh/', '/.aws/', '/.kube/', '/.gnupg/', '/.azure/', '/.config/gcloud/', '/.docker/config.json',
        '/.git-credentials', '/.netrc', '/_netrc', '/.pgpass', '/.npmrc', '/.pypirc', '/.config/gh/hosts.yml',
        '/login data', '/cookies', '/web data', '/key4.db', '/logins.json', '/microsoft/credentials/',
        '/microsoft/protect/', '/microsoft/vault/', '/etc/shadow', '/etc/sudoers', '/system32/config/',
        '/.password-store/', '/keychains/', '/.mercurius-connect/',
    ];
    private const SECRET_ENDINGS = ['.pem', '.key', '.kdbx', '.pfx', '.p12', '.ppk', '.keystore', '.jks', '/.env', '/id_rsa', '/id_ed25519', '/id_ecdsa', '/id_dsa'];
    /** places a program starts from by itself, or where a file changes how the system or the shell works */
    private const NEVER_PARTS = [
        '/.ssh/', '/.config/autostart/', '/library/launchagents/', '/library/launchdaemons/', '/.config/systemd/',
        '/start menu/programs/startup/', '/documents/windowspowershell/', '/documents/powershell/',
        '/.local/bin/', '/var/spool/cron/', '/.config/fish/',
    ];
    private const NEVER_PREFIXES = ['/etc/', '/boot/', '/usr/', '/bin/', '/sbin/', '/lib/', '/lib64/', '/var/', '/system/', '/library/', '/private/etc/', '/private/var/'];
    private const NEVER_NAMES = ['.bashrc', '.bash_profile', '.bash_login', '.bash_logout', '.profile', '.zshrc', '.zprofile', '.zshenv', '.zlogin', '.gitconfig', '.npmrc', '.pam_environment', '.xprofile', '.xinitrc', 'crontab'];

    /**
     * places the agent takes its instructions from, or that run on their own when the member works: a write there has a
     * grant of its own — this machine and this place — that no wider grant covers
     *
     * spec: brief/skills-mcp.md#запись-скиллов-на-машину
     */
    private const INSTRUCTION_PARTS = [
        '/.mercurius/skills/' => 'skills', '/.git/hooks/' => 'hooks', '/.mcp.json/' => 'mcp',
        '/agents.md/' => 'agents', '/claude.md/' => 'agents', '/claude.local.md/' => 'agents', '/gemini.md/' => 'agents', '/soul.md/' => 'agents',
        '/.cursorrules/' => 'agents', '/.windsurfrules/' => 'agents', '/.clinerules/' => 'agents', '/.github/copilot-instructions.md/' => 'agents',
        '/.cursor/rules/' => 'agents', '/.claude/' => 'agents',
    ];
    /** the same places as the words of a command name them */
    private const AGENT_WORDS = ['agents.md', 'claude.md', 'claude.local.md', 'gemini.md', 'soul.md', '.cursorrules', '.windsurfrules', '.clinerules', 'copilot-instructions', '.claude/', '.cursor/rules'];
    /** endings of a `.env` file that holds no secrets: an example for people */
    private const ENV_EXAMPLES = ['example', 'sample', 'template', 'dist', 'defaults'];

    /**
     * The kind of place of instructions a path lies in. `.mcp.json` is one too: its entries are programs the client of
     * the machine starts with no card.
     *
     * spec: brief/skills-mcp.md#запись-агентом
     *
     * @return 'skills'|'hooks'|'mcp'|'agents'|null
     */
    public static function instructions(string $path): ?string {
        $p = self::spelled($path) . '/';
        foreach (self::INSTRUCTION_PARTS as $part => $kind) {
            if (str_contains($p, $part)) {
                return $kind;
            }
        }
        return null;
    }

    /**
     * The kind of place of instructions the words of a command name. A command can build a name the check does not
     * see whole (`"$D/sk""ills"`), so any mention of `.mercurius`, or of `.git` and `hooks` together, counts.
     *
     * @return 'skills'|'hooks'|'mcp'|'agents'|null
     */
    public static function instructionsIn(string $text): ?string {
        $t = strtolower(str_replace('\\', '/', $text));
        return match (true) {
            str_contains($t, '.mercurius') || str_contains($t, 'mercur~') => 'skills',
            str_contains($t, '.git') && str_contains($t, 'hooks') => 'hooks',
            str_contains($t, '.mcp') || (str_contains($t, 'mcp') && str_contains($t, '.json')) => 'mcp',
            array_filter(self::AGENT_WORDS, static fn(string $word): bool => str_contains($t, $word)) !== [] => 'agents',
            default => null,
        };
    }

    /** The name of the skill whose SKILL.md a path is, read as the file system reads it; null — not such a file. */
    public static function skillFile(string $path): ?string {
        return preg_match('~/\.mercurius/skills/([^/]+)/skill\.md$~', self::spelled($path), $m) === 1 ? $m[1] : null;
    }

    public static function secret(string $path): bool {
        if (self::short($path)) {
            return true;
        }
        $p = self::spelled($path);
        foreach (self::SECRET_PARTS as $part) {
            // a folder holds secrets at any depth; a file is a secret by its whole name
            $folder = str_ends_with($part, '/');
            if (str_contains($p . '/', $folder ? $part : $part . '/') || str_ends_with($p, rtrim($part, '/'))) {
                return true;
            }
        }
        // `.env.local` and `.envrc` are as secret as `.env`
        if (preg_match('~/\.env(?:rc|\.([^/]+))$~', $p, $m) === 1 && !in_array($m[1] ?? '', self::ENV_EXAMPLES, true)) {
            return true;
        }
        foreach (self::SECRET_ENDINGS as $end) {
            if (str_ends_with($p, $end)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a path lies in a folder as the file system reads both names. Only the spelling: a link on the way is seen by
     * the client alone. What git reads and the skills stay apart: their files make a program run.
     *
     * spec: brief/connections.md#разрешение-на-папку-машины
     */
    public static function inside(string $path, string $folder): bool {
        if (self::short($path) || preg_match('~(^|[/\\\\])\.\.([/\\\\]|$)~', $path) === 1) {
            return false;
        }
        $root = rtrim(self::spelled($folder), '/') . '/';
        $p = self::spelled($path);
        return $root !== '/' && str_starts_with($p, $root) && preg_match('~/\.(git|mercurius)(/|$)~', substr($p, strlen($root) - 1)) !== 1;
    }

    /** @return string|null what the place is, when a write there is on the "never" list */
    public static function never(string $path): ?string {
        if (self::short($path)) {
            return '8.3';
        }
        $p = self::spelled($path);
        foreach (self::NEVER_PARTS as $part) {
            if (str_contains($p . '/', $part)) {
                return trim($part, '/');
            }
        }
        $bare = (string) preg_replace('~^[a-z]:~', '', $p);
        if (preg_match('~^[a-z]:/(windows|program files|program files \(x86\)|programdata)(/|$)~', $p, $m) === 1) {
            return $m[1];
        }
        foreach (self::NEVER_PREFIXES as $prefix) {
            if (!preg_match('~^[a-z]:~', $p) && str_starts_with($bare . '/', $prefix)) {
                return trim($prefix, '/');
            }
        }
        $name = basename($p);
        return in_array($name, self::NEVER_NAMES, true) ? $name : null;
    }

    /**
     * The path as the file system reads it: lower case, forward slashes, no "." parts, each part without the trailing
     * dots and spaces Windows drops and without an alternate stream (`name:stream`).
     */
    public static function spelled(string $path): string {
        $p = mb_strtolower(str_replace('\\', '/', trim($path)));
        $drive = preg_match('~^[a-z]:~', $p) === 1 ? substr($p, 0, 2) : '';
        $parts = [];
        foreach (explode('/', substr($p, strlen($drive))) as $part) {
            $colon = strpos($part, ':');
            $part = rtrim($colon === false ? $part : substr($part, 0, $colon), '. ');
            if ($part !== '') {
                $parts[] = $part;
            }
        }
        return $drive . '/' . implode('/', $parts);
    }

    /** A short 8.3 name (`progra~1`) stands for a long one this side cannot know: it is taken as the worst. */
    private static function short(string $path): bool {
        return preg_match('#(^|[/\\\\])[^/\\\\]*~\d#', $path) === 1;
    }
}
