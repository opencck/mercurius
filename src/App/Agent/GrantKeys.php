<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent;

use OpenCCK\App\Agent\Tool\GrantKeyed;
use OpenCCK\App\Agent\Tool\Tool;
use OpenCCK\App\Agent\Tool\WideGrant;

use function Mercurius\I18n\t;

/**
 * The keys of the grants that let a call run. Every call has one: its own (the action and its target), else "any
 * call of this tool". Next to it may stand a wider key of the tool and the keys of the grant scopes the run works in
 * (a job, a project): a grant for any of them is enough.
 *
 * spec: brief/agent-loop.md#разрешения-навсегда — everything the owner is asked may be allowed for good
 */
final class GrantKeys {
    /** a grant of a whole grant scope — a job or a project: "scope:job:5" */
    public const SCOPE = 'scope:';
    /** a command of the hardline list on a server */
    public const SSH_HARDLINE = 'ssh-hardline:';
    /** a command with raised rights on a server */
    public const SSH_SUDO = 'ssh-sudo:';
    /** a command of the hardline list on a machine */
    public const MACHINE_HARDLINE = 'machine-hardline:';
    /** a command with raised rights on a machine */
    public const MACHINE_SUDO = 'machine-sudo:';
    /** remembering or forgetting a known voice: granted only exactly (spec: brief/internet.md#известные-голоса) */
    public const VOICE = 'voice-';
    /** a model the owner's list does not have: every such call is asked about (spec: brief/models.md#модель-вне-списка) */
    public const OFF_LIST = 'model-offlist:';
    /** a write into a place of the hardline list */
    public const FILE_WRITE_HARDLINE = 'file-write-hardline:';

    /** writing into the folder of the project on a machine (spec: brief/connections.md#разрешение-на-папку-машины) */
    public const MACHINE_FOLDER = 'machine-folder:';

    public static function machineFolder(int $machineId, string $folder): string {
        return self::MACHINE_FOLDER . $machineId . ':' . $folder;
    }

    /**
     * What the grant of a whole project covers: commands in its folder, its repository, the addresses it calls, its folder on
     * a machine. A list of what is covered, not of what is not: a key nobody thought of stays outside. People, roles,
     * settings, servers, secrets, databases, inner addresses, messages and the rest of a machine are never here.
     *
     * spec: brief/agent-loop.md#все-в-проекте
     */
    private const PROJECT_WORK = ['cmd:', 'exec-outward:', 'git-push:', 'upload:', 'http:', 'http-any:', 'folder:', 'browser-script:', self::MACHINE_FOLDER];

    public static function projectWork(string $key): bool {
        foreach (self::PROJECT_WORK as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Keys of what stays apart: a wider grant or a grant of a scope never covers them. The old prefixes stay here
     * until the old forms of the keys are removed, so a key in an old form never becomes a wide one.
     */
    private const STRICT = [
        self::SSH_HARDLINE, self::SSH_SUDO, self::FILE_WRITE_HARDLINE, self::AGENT_OWNERS_SCOPE, self::MACHINE_HARDLINE,
        self::MACHINE_SUDO, self::HELD_MACHINE, self::MACHINE_SECRET, 'ssh-never:', 'file-write-never:', 'owners-area:', // glossary: old name
        'machine-never:', // glossary: old name
        self::VOICE, self::OFF_LIST,
    ];

    /**
     * The prefixes the keys had before, by the prefix they have now. A ban saved with an old form whose pattern cuts
     * the prefix ("ssh-n*") is not moved by the migration: such a ban is still checked against the old form of a key.
     *
     * spec: brief/glossary.md#имена-хранения
     */
    private const OLD_PREFIXES = [
        self::SCOPE => 'area:', // glossary: old name
        self::AGENT_OWNERS_SCOPE => 'owners-area:', // glossary: old name
        self::SSH_HARDLINE => 'ssh-never:', // glossary: old name
        self::MACHINE_HARDLINE => 'machine-never:', // glossary: old name
        self::FILE_WRITE_HARDLINE => 'file-write-never:', // glossary: old name
    ];
    /**
     * a call on a machine of another member: its holder decides, so no grant of the tool or of a grant scope the owner
     * of the agent gave covers it
     *
     * spec: brief/connections.md#команды-на-машине
     */
    public const HELD_MACHINE = 'machine-held:';
    /**
     * a file taken from a place of secrets on a machine: only the grant of this very file lets it go
     *
     * spec: brief/connections.md#файлы-машины
     */
    public const MACHINE_SECRET = 'machine-secret:';
    /**
     * a file with secrets written whole at this path, and every such file of the folder of a project on a machine
     *
     * spec: brief/connections.md#запись-содержимого-и-точечная-правка
     */
    public const MACHINE_SECRET_WRITE = 'machine-secret:write:';
    public const MACHINE_SECRET_FOLDER = 'machine-secret:folder:';
    /**
     * a call in the scope of the owners of the agent — the root of the sandbox: it reaches every member's folder,
     * only its own grant lets it run
     */
    public const AGENT_OWNERS_SCOPE = 'agent-owners-scope:';

    /**
     * @param string $exact the key of this call
     * @param array{string, string}|null $wide a wider key of the tool and what it allows
     * @param bool $strict only the exact key lets the call run
     */
    private function __construct(
        public readonly string $exact,
        public readonly ?array $wide,
        public readonly bool $strict,
    ) {}

    /** @param array<string, mixed> $args */
    public static function of(?Tool $tool, array $args, string $name): self {
        $own = $tool instanceof GrantKeyed ? $tool->grantKey($args) : null;
        $strict = $own !== null && self::strict($own);
        $wide = $tool instanceof WideGrant ? $tool->wideGrant($args) : null;
        // what stays apart may have a wider key only of its own kind
        $wide = $strict && $wide !== null && !self::strict($wide[0]) ? null : $wide;
        return new self($own ?? self::any($name), $wide !== null && $wide[0] !== $own ? $wide : null, $strict);
    }

    /**
     * The grant for any call of a tool, under its present name: a call by an old name meets the grants and the bans
     * of the same tool.
     *
     * spec: brief/agent-loop.md#запреты
     */
    public static function any(string $tool): string {
        return 'tool:' . \OpenCCK\App\Agent\Tool\ToolRegistry::current($tool);
    }

    /**
     * The keys of a call in the form they had before the prefixes were renamed: a ban saved in that form and not
     * moved still covers the call; a key of another holder's machine carries the prefix after machine-held:. Keys whose
     * prefix did not change give nothing.
     *
     * spec: brief/agent-loop.md#запреты
     * @param list<string> $keys
     * @return list<string>
     */
    public static function oldForms(array $keys): array {
        $old = [];
        foreach ($keys as $key) {
            $renamed = $key;
            foreach (self::OLD_PREFIXES as $now => $before) {
                $renamed = (string) preg_replace('~(^|\||' . preg_quote(self::HELD_MACHINE, '~') . ')' . preg_quote($now, '~') . '~', '${1}' . $before, $renamed);
            }
            if ($renamed !== $key) {
                $old[] = $renamed;
            }
        }
        return $old;
    }

    /**
     * A write into a place of instructions on a machine — its skills or the hooks of git — granted for this machine and
     * this kind of place: one "for good" covers skill_save, machine_file and machine_run there, and nothing wider covers it.
     *
     * spec: brief/skills-mcp.md#запись-скиллов-на-машину
     */
    public static function machinePlace(int $machineId, string $kind): string {
        return self::MACHINE_HARDLINE . 'place:' . $machineId . ':' . $kind;
    }

    /** Every file of the folder of a project on a machine, its files with secrets too: no wider grant covers those. */
    public static function machineSecretFolder(int $machineId, string $folder): string {
        return self::MACHINE_SECRET_FOLDER . $machineId . ':' . $folder;
    }

    public static function strict(string $key): bool {
        foreach (self::STRICT as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Every key a saved grant may have to let the call run.
     *
     * @param list<string> $scopes the grant scopes the run works in: "job:5", "project:8"
     * @return list<string>
     */
    public function candidates(string $tool, array $scopes): array {
        $keys = [$this->exact];
        if ($this->strict) {
            if ($this->wide !== null) {
                $keys[] = $this->wide[0];
            }
            foreach ($scopes as $scope) {
                $keys = [...$keys, ...array_map(static fn(string $key): string => $scope . '|' . $key, $this->wide === null ? [$this->exact] : [$this->exact, $this->wide[0]])];
            }
            return $keys;
        }
        if ($this->wide !== null) {
            $keys[] = $this->wide[0];
        }
        $keys[] = self::any($tool);
        foreach ($scopes as $scope) {
            if (!str_starts_with($scope, 'project:') || self::projectWork($this->exact) || ($this->wide !== null && str_starts_with($this->wide[0], self::MACHINE_FOLDER))) {
                $keys[] = self::SCOPE . $scope;
            }
            $keys[] = $scope . '|' . $this->exact;
            if ($this->wide !== null) {
                $keys[] = $scope . '|' . $this->wide[0];
            }
        }
        return array_values(array_unique($keys));
    }

    /** What a key allows, in words, for a button and the list of grants. */
    public static function label(string $key): string {
        if (str_starts_with($key, self::AGENT_OWNERS_SCOPE)) {
            return sprintf(t('agent.grants.in_owners_area'), self::label(substr($key, strlen(self::AGENT_OWNERS_SCOPE))));
        }
        if (str_starts_with($key, 'tool:')) {
            return sprintf(t('agent.grants.any_call'), substr($key, 5));
        }
        if (preg_match('~^' . self::MACHINE_FOLDER . '(\d+):(.+)$~su', $key, $m) === 1) {
            return sprintf(t('agent.grants.l_machine_folder'), $m[1], $m[2]);
        }
        if (preg_match('~^' . self::MACHINE_SECRET_FOLDER . '(\d+):(.+)$~su', $key, $m) === 1) {
            return sprintf(t('agent.grants.l_machine_secret_folder'), $m[1], $m[2]);
        }
        if (preg_match('~^' . self::MACHINE_SECRET_WRITE . '(\d+):(.+)$~su', $key, $m) === 1) {
            return sprintf(t('agent.grants.l_machine_secret_write'), $m[1], $m[2]);
        }
        if (preg_match('~^scope:project:(\d+)$~', $key, $m) === 1) {
            return sprintf(t('agent.grants.scope_project'), $m[1]);
        }
        if (str_starts_with($key, self::SCOPE)) {
            return sprintf(t('agent.grants.scope'), substr($key, strlen(self::SCOPE)));
        }
        // a grant of one action inside a grant scope: "job:5|<key>"
        if (preg_match('~^((?:job|project):\d+)\|(.+)$~s', $key, $m) === 1) {
            return sprintf(t('agent.grants.l_in_area'), $m[1], self::label($m[2]));
        }
        return match (true) {
            // spec: brief/agent-loop.md#разрешение-на-папку-скриптов
            preg_match('~^folder:(.+)#([^:#]+):([^ ]*)( .+)?$~', $key, $m) === 1 => sprintf(t('agent.grants.folder'), $m[3], $m[1], $m[2]) . (($m[4] ?? '') === '' ? '' : ' (' . trim($m[4]) . ')'),
            preg_match('~^ssh-any:(.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.wide_ssh'), $m[1]),
            preg_match('~^ssh(?:-hardline|-sudo)?:v\d+:([^:]+):~', $key, $m) === 1 => sprintf(t('agent.grants.l_ssh'), $m[1]),
            preg_match('~^model-role-any:(.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.wide_model'), $m[1]),
            preg_match('~^model-role:([^:]+):(.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_model'), $m[1], $m[2]),
            preg_match('~^model-offlist:([^:]+):(.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_off_list'), $m[2], $m[1]),
            $key === 'settings-any' => t('agent.grants.wide_settings'),
            $key === 'settings:restart' => t('agent.grants.l_restart'),
            preg_match('~^settings:set:(.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_setting'), $m[1]),
            preg_match('~^http-any:(.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.wide_http'), $m[1]),
            preg_match('~^http:(\S+) (.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_http'), $m[1], $m[2]),
            preg_match('~^http-secret:(\S+) (.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_http_secret'), $m[1], $m[2]),
            preg_match('~^server-add:(.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_server_add'), $m[1]),
            preg_match('~^tool-grant:(.+)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_tool_grant'), $m[1]),
            preg_match('~^member-role:(.+):([^:]*)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_member_role'), $m[1], $m[2]),
            preg_match('~^member-policy:(\d+)$~', $key, $m) === 1 => sprintf(t('agent.grants.l_member_policy'), $m[1]),
            default => $key,
        };
    }
}
