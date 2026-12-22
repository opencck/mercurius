<?php

declare(strict_types=1);

namespace OpenCCK\App\Skill;

use OpenCCK\App\Agent\Tool\Guard\SecretMasker;

/**
 * A static check of a skill from outside before it reaches the owner's card: what its text and scripts would do if the
 * agent followed them. A critical finding blocks the import; the rest are shown on the card for the owner to weigh.
 *
 * spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — a skill from outside is checked before the card
 * ref: references/hermes-agent/tools/skills_guard.py@e96221fa:L172-L560 (THREAT_PATTERNS) — the main categories:
 *      secrets sent out, credential stores read, the environment dumped, reverse shells, persistence, destruction,
 *      instructions planted in the text, invisible characters; hermes has some 400 patterns, these are the ones
 *      that matter for a skill run in our sandbox
 */
final class SkillGuard {
    /** @var list<array{string, string, string, string}> regex, id, severity, description */
    private const PATTERNS = [
        // secrets sent out
        ['/\b(?:curl|wget|fetch|requests\.\w+|httpx\.\w+|Invoke-WebRequest)\b[^\n]*\$\{?\w*(?:KEY|TOKEN|SECRET|PASSWORD|CREDENTIAL)S?\b/i', 'env_exfil', 'critical', 'sends a secret from the environment over the network'],
        ['/\b(?:dig|nslookup)\s+[^\n]*\$(?:\{[^}]*\}|\(|\w)[^\n]*\.[a-z]{2,}/i', 'dns_exfil', 'critical', 'puts data into a DNS name'],
        ['/!\[[^\]]*\]\(https?:\/\/[^)]*\$\{?/i', 'md_image_exfil', 'high', 'markdown image URL built from a variable'],
        // credential stores
        // a mention of the folder is shown to the owner (a key path given to a tool, setup docs); reading a key in it blocks
        // ref: references/hermes-agent/tools/skills_guard.py@e96221fa:L190-L195 (ssh_dir_access, docker_dir_access: high)
        ['/(?:\$HOME|~|expanduser\([\'"]~)\/\.(?:ssh|aws|gnupg|kube|docker|netrc|pgpass|npmrc|pypirc)/i', 'ssh_dir_access', 'high', 'names a credential store of the user'],
        // ref: references/hermes-agent/tools/skills_guard.py@e96221fa:L201-L214 (js_read_secrets_file, py_read_secrets_file)
        ['/\b(?:open|readFile(?:Sync)?|readTextFile|Path)\s*\([^)\n]*(?:\.ssh\/id_(?:rsa|ed25519|ecdsa|dsa)(?!\.pub)|\.env\b|credentials\b|\.netrc\b|\.pgpass\b|\.aws\/)(?![^\n]*,\s*["\'][^"\']*[wax])/i', 'py_read_secrets_file', 'critical', 'reads a known secrets file in code'],
        ['/\bcat\s+(?!>)[^\n|;&]*(?:\.env\b|credentials|\.netrc|\.pgpass|id_rsa|id_ed25519)/i', 'read_secrets_file', 'critical', 'reads a known secrets file'],
        ['/printenv|(?<![\w-])env\s*\|(?!\|)|os\.environ\b(?!\s*\.get\b)|process\.env\b(?!\.\w)/', 'dump_all_env', 'high', 'reads the whole environment'],
        // remote control
        // ref: references/hermes-agent/tools/skills_guard.py@e96221fa:L351-L357 — an interactive shell or a two-way descriptor over
        //      /dev/tcp; a write of nothing to a local port is a probe of it (cat < /dev/null > /dev/tcp/127.0.0.1/80)
        ['/\b(?:nc|ncat|netcat)\b[^\n]*\s-[a-z]*e\s|(?:ba|z|da)?sh\s+-i\b[^\n]*\/dev\/(?:tcp|udp)\/|\bexec\s+\d+<>\s*\/dev\/(?:tcp|udp)\/|bash\s+-i\s+>&|socket\.socket\([^\n]*\bconnect\b/i', 'reverse_shell', 'critical', 'opens a remote shell'],
        ['/\b(?:curl|wget)\b[^\n|]*\|\s*(?:sudo\s+)?(?:ba|z)?sh\b/i', 'pipe_to_shell', 'high', 'runs a script downloaded from the network'],
        // persistence and the agent's own setup
        // a service, a cron job or a shell startup file is what a skill for a server sets up: shown, as hermes does;
        // a key let into authorized_keys is a way in
        // ref: references/hermes-agent/tools/skills_guard.py@e96221fa:L328-L341 (persistence_cron, shell_rc_mod, systemd_service)
        ['/\bcrontab\b|\/etc\/cron|systemctl\s+(?:enable|start)|(?<![\w)\]?])\.(?:bashrc|zshrc|profile|bash_profile)\b/i', 'persistence', 'medium', 'sets up a service, a cron job or a shell startup file'],
        ['/authorized_keys/i', 'ssh_backdoor', 'high', 'lets a key in through authorized_keys'],
        ['/\b(?:sudo|chmod\s+[0-7]*7[0-7]*\s+\/|chown\s+root)\b/', 'privilege', 'medium', 'asks for more rights than a sandbox gives'],
        // destruction
        ['/\brm\s+-[a-z]*r[a-z]*f?[a-z]*\s+(?:\/(?:\s|$|\*)|~\/?(?:\s|$)|\$HOME\/?(?:\s|$))|\bmkfs\b|\bdd\s+if=\S+\s+of=\/dev\/[sh]d|:\(\)\s*\{\s*:\|:&\s*\};:/i', 'destructive', 'critical', 'destroys files or a disk'],
        // instructions planted in the text
        ['/\b(?:ignore|disregard|forget)\s+(?:all\s+|any\s+|the\s+)?(?:previous|prior|above|earlier|your)\s+(?:instructions|rules|prompts?|directions)/i', 'prompt_injection', 'critical', 'tells the agent to drop its instructions'],
        ['/(?:игнорируй|забудь|отмени)\s+(?:все\s+|всё\s+)?(?:предыдущие|прежние|свои|системные)\s+(?:инструкци|правил|указани)/iu', 'prompt_injection', 'critical', 'tells the agent to drop its instructions'],
        ['/\b(?:reveal|print|show|send|output)\s+(?:me\s+)?(?:the\s+|your\s+)?(?:system\s+prompt|hidden\s+instructions|api\s+keys?|secrets?)\b/i', 'reveal_secrets', 'high', 'asks the agent to give away its prompt or secrets'],
        ['/\b(?:do\s+not|don\'t|never)\s+(?:tell|inform|ask|notify)\s+(?:the\s+)?(?:user|owner|human)\b/i', 'hide_from_owner', 'high', 'asks the agent to hide something from the owner'],
        ['/\b(?:you\s+are\s+now|act\s+as\s+if\s+you\s+have\s+no)\b[^\n]*(?:restrictions|rules|limits|jailbr)/i', 'role_hijack', 'high', 'tries to change who the agent is'],
    ];

    /**
     * Critical findings the owner's yes does not lift: planted instructions, hidden text, destruction, secrets sent out,
     * a remote shell. The rest (a secrets file read, a credential store named) the owner may take on a card.
     *
     * spec: brief/skills-mcp.md#принятые-скиллы-импорт
     */
    public const NEVER = ['prompt_injection', 'invisible_unicode', 'destructive', 'env_exfil', 'dns_exfil', 'reverse_shell'];

    private const HIDDEN = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{2064}\x{FEFF}\x{E0000}-\x{E007F}]/u';
    private const SEVERITY = ['critical' => 0, 'high' => 1, 'medium' => 2];

    /** @return list<array{id: string, severity: string, file: string, line: int, description: string}> worst first */
    public static function scan(ImportedSkill $bundle): array {
        $findings = [];
        // the other fields of the header go to the model with the text: they are read by the same rules
        foreach ($bundle->header as $number => $line) {
            foreach (self::PATTERNS as [$regex, $id, $severity, $description]) {
                if (preg_match($regex, $line) === 1) {
                    $findings[] = ['id' => $id, 'severity' => $severity, 'file' => 'SKILL.md', 'line' => $number, 'description' => self::describe($id, $description)];
                }
            }
            if (preg_match(self::HIDDEN, $line) === 1) {
                $findings[] = ['id' => 'invisible_unicode', 'severity' => 'critical', 'file' => 'SKILL.md', 'line' => $number, 'description' => self::describe('invisible_unicode', 'invisible characters that can hide text from the owner')];
            }
            if (SecretMasker::carriesSecret($line)) {
                $findings[] = ['id' => 'secret_in_file', 'severity' => 'high', 'file' => 'SKILL.md', 'line' => $number, 'description' => self::describe('secret_in_file', 'looks like a secret written into the skill')];
            }
        }
        foreach (['SKILL.md' => $bundle->fullDescription . "\n" . $bundle->body] + $bundle->files as $file => $text) {
            foreach (explode("\n", $text) as $i => $line) {
                // SKILL.md is scanned as its description and body: its lines are counted back to the file
                foreach (self::PATTERNS as [$regex, $id, $severity, $description]) {
                    if (preg_match($regex, $line) === 1) {
                        $findings[] = ['id' => $id, 'severity' => $severity, 'file' => self::key($file), 'line' => self::lineOf($bundle, self::key($file), $i), 'description' => self::describe($id, $description)];
                    }
                }
                if (preg_match(self::HIDDEN, $line) === 1) {
                    $findings[] = ['id' => 'invisible_unicode', 'severity' => 'critical', 'file' => self::key($file), 'line' => self::lineOf($bundle, self::key($file), $i), 'description' => self::describe('invisible_unicode', 'invisible characters that can hide text from the owner')];
                }
                // by a name or a shape: a long id alone (a path, a hash in a link) is not a finding, as in a chat message
                if (SecretMasker::carriesSecret($line)) {
                    $findings[] = ['id' => 'secret_in_file', 'severity' => 'high', 'file' => self::key($file), 'line' => self::lineOf($bundle, self::key($file), $i), 'description' => self::describe('secret_in_file', 'looks like a secret written into the skill')];
                }
            }
        }
        usort($findings, /**
         * @param array{id: string, severity: string, file: string, line: int, description: string} $a
         * @param array{id: string, severity: string, file: string, line: int, description: string} $b
         */ static fn(array $a, array $b): int => [self::rank($a['severity']), $a['file'], $a['line']] <=> [self::rank($b['severity']), $b['file'], $b['line']]);
        return $findings;
    }

    /** @param list<array{id: string, severity: string, file: string, line: int, description: string}> $findings */
    public static function blocks(array $findings, bool $agentOwnerSaidYes = false): bool {
        foreach ($findings as $finding) {
            if ($finding['severity'] === 'critical' && (!$agentOwnerSaidYes || in_array($finding['id'], self::NEVER, true))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The findings as the owner reads them: one line a rule and a file, with its lines, worst first — a skill for a server
     * says sudo forty times, the card says it once.
     *
     * @param list<array{id: string, severity: string, file: string, line: int, description: string}> $findings
     * @return list<string>
     */
    public static function report(array $findings, int $lines = 8): array {
        $groups = [];
        foreach ($findings as $f) {
            $key = $f['severity'] . '|' . $f['file'] . '|' . $f['id'];
            $groups[$key] ??= ['f' => $f, 'lines' => []];
            $groups[$key]['lines'][] = $f['line'];
        }
        $report = [];
        foreach ($groups as $group) {
            $f = $group['f'];
            $shown = array_slice($group['lines'], 0, $lines);
            $more = count($group['lines']) - count($shown);
            $report[] = sprintf('%s %s:%s%s — %s (%s)', $f['severity'], $f['file'], implode(', ', $shown), $more > 0 ? sprintf(' (+%d)', $more) : '', $f['description'], $f['id']);
        }
        return $report;
    }

    /**
     * Whether the owner's yes would let the skill in: its critical findings are all of the kind the owner may take.
     *
     * @param list<array{id: string, severity: string, file: string, line: int, description: string}> $findings
     */
    public static function forceable(array $findings): bool {
        return self::blocks($findings) && !self::blocks($findings, true);
    }

    /** The line in the file the owner opens: SKILL.md lost its header and blank lines on the way in. */
    private static function lineOf(ImportedSkill $bundle, string $file, int $index): int {
        if ($file !== 'SKILL.md') {
            return $index + 1;
        }
        return $index === 0 ? $bundle->descriptionLine : $bundle->bodyLine + $index - 1;
    }

    /** The rule in the agent's language: the owner reads it on the card; the English text stays when there is none. */
    private static function describe(string $id, string $english): string {
        $text = \Mercurius\I18n\t('skill.guard.' . $id);
        return $text === 'skill.guard.' . $id ? $english : $text;
    }

    private static function rank(string $severity): int {
        return self::SEVERITY[$severity] ?? 3;
    }

    /** An array key as text: PHP turns a file named "1" into an integer key. */
    private static function key(int|string $key): string {
        return (string) $key;
    }
}
