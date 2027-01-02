<?php

declare(strict_types=1);

namespace OpenCCK\App\Machine;

use Amp\Cancellation;
use Amp\NullCancellation;
use OpenCCK\Domain\Agent\MemberPolicy;
use OpenCCK\Domain\Entity\Member;
use OpenCCK\Domain\Machine\Machine;
use OpenCCK\Domain\Repository\MachineRepository;

use function Mercurius\I18n\t;

/**
 * The machine a call names, as the run reaches it: by number or name among the machines of the run's context, allowed
 * and on the line. Fixed by its number before the card (Б20): the card, the grant and the call name the same machine.
 *
 * spec: brief/connections.md#команды-на-машине
 * spec: brief/connections.md#рабочий-каталог-машины — the default folder of the run on the machine goes with it
 * spec: brief/connections.md#машина-участника-для-проекта — with the shares, a machine of another member with a folder of
 *       the project is reached too, marked `machine_shared`
 */
final class MachineTarget {
    public function __construct(
        private readonly MachineRepository $machines,
        private readonly MachineHub $hub,
        private readonly ?MachineShares $shares = null,
    ) {}

    /**
     * @param array<string, mixed> $args the call's arguments
     * @return array<string, mixed>|string the arguments with the machine fixed, or why there is none
     */
    public function fix(array $args, string $asked, Member $member, MemberPolicy $policy, Cancellation $cancellation = new NullCancellation()): array|string {
        $place = $policy->mcpContext ?? '';
        $projectId = str_starts_with($place, 'project:') ? (int) substr($place, 8) : null;
        $asked = trim($asked);
        // the lists and the answers of the tools write a machine as "#28", and the model hands it back so
        $number = ltrim($asked, '#');
        $named = static fn(Machine $m): bool => (string) $m->id === $number || strcasecmp($m->name, $asked) === 0;
        $found = array_values(array_filter($this->machines->inContext($member->id, $projectId), $named));
        $shared = $found === [];
        if ($shared) {
            $found = array_values(array_filter($this->shares?->of($member->id, $projectId) ?? [], $named));
        }
        if ($found === []) {
            return sprintf(t('tool.machine_run.not_found'), $asked);
        }
        // a computer joined again keeps its name: of several machines of one name, the only one on the line is meant
        if (count($found) > 1) {
            $online = array_values(array_filter($found, fn(Machine $m): bool => $m->status === Machine::ACTIVE && $this->hub->reachable($m->id)));
            $found = count($online) === 1 ? $online : $found;
        }
        if (count($found) > 1) {
            return sprintf(t('tool.machine_run.ambiguous'), $asked, implode(', ', array_map(static fn(Machine $m): string => '#' . $m->id, $found)));
        }
        $m = $found[0];
        // spec: brief/connections.md#права-и-принадлежность — a machine of a project is for its members with write: a
        //       reader of the project reaches only a machine of their own
        if ($policy->readOnly && $m->memberId !== $member->id) {
            return sprintf(t('tool.machine_run.read_only'), $m->name, $m->id);
        }
        if ($m->status !== Machine::ACTIVE) {
            return sprintf(t('tool.machine_run.pending'), $m->name, $m->id);
        }
        // spec: brief/connections.md#работа-при-обрывах-связи — one lost a moment ago is waited for
        if ($this->hub->await($m->id, MachineConsole::COME_BACK, $cancellation) === null) {
            return sprintf(t('machine.console.not_online'), $m->name, $m->id);
        }
        $fixed = ['machine_id' => $m->id, 'machine_name' => $m->name, 'fingerprint' => $m->fingerprint, 'holder' => $m->memberId, 'caller' => $member->id];
        if ($m->admin()) {
            $fixed['machine_admin'] = true;
        }
        $folder = $m->defaultFolder($projectId);
        if ($folder !== null) {
            $fixed['machine_folder'] = $folder;
        }
        if ($shared) {
            $fixed['machine_shared'] = true;
        }
        // spec: brief/connections.md#запись-содержимого-и-точечная-правка — whether its client compares the file before replacing it
        if (in_array('files.expect', $m->capabilities, true)) {
            $fixed['machine_expects'] = true;
        }
        // spec: brief/connections.md#разрешение-на-папку-машины — the folder of the project itself, not the working one
        $own = $projectId === null || $shared || $m->memberId !== $member->id ? null : ($m->projectFolders[$projectId] ?? null);
        if ($own !== null) {
            // a client before v0.15.0 cannot say where a file lands: the card tells it instead of staying silent
            $fixed += in_array('files.root', $m->capabilities, true) ? ['machine_project_folder' => $own] : ['machine_old_client' => true];
        }
        // marks of this side: what the model wrote under their names does not count
        unset($args['machine_cwd_open'], $args['machine_cwd_kept'], $args['machine_expect'], $args['machine_expects'], $args['machine_spots'], $args['machine_was'], $args['machine_noop'], $args['machine_miss']);
        unset($args['machine_admin'], $args['machine_shared'], $args['machine_folder'], $args['machine_project_folder'], $args['machine_in_folder'], $args['machine_old_client']);
        return $fixed + $args;
    }

    /**
     * The path of a fixed call as the machine reads it: an absolute one as given, a relative one from the default
     * folder of the run. Absent — the default folder itself when the call may go without one (the folder of a command).
     *
     * @param array<string, mixed> $args arguments fix() gave
     * @return array<string, mixed>|string the arguments with the path whole, or why it cannot be
     */
    public static function anchor(array $args, string $key, bool $orFolder): array|string {
        /** @var mixed $folder */
        $folder = $args['machine_folder'] ?? null;
        $folder = is_string($folder) ? $folder : null;
        /** @var mixed $given */
        $given = $args[$key] ?? null;
        if (!is_string($given) || trim($given) === '') {
            if ($orFolder && $folder !== null) {
                $args[$key] = $folder;
            }
            return $args;
        }
        if (str_starts_with(trim($given), '~')) {
            return sprintf(t('tool.machine_run.tilde'), mb_substr(trim($given), 0, 200));
        }
        $path = self::resolve($given, $folder);
        if ($path === null) {
            /** @var mixed $name */
            $name = $args['machine_name'] ?? null;
            $name = is_string($name) ? $name : '';
            return $folder === null ? sprintf(t('tool.machine_run.relative_no_folder'), $given, $name) : sprintf(t('tool.machine_run.relative_up'), $given);
        }
        $args[$key] = $path;
        return $args;
    }

    /**
     * An absolute path (`/…`, `\…`, `C:…`) as given — the client checks it; a relative one joined to the folder
     * with the folder's own separator, without "." parts. A ".." part, a "~" no machine expands or no folder — null: a relative path never
     * leaves the folder it is taken from.
     *
     * ref: references/hermes-agent/tools/file_tools_paths.py@e96221fa:L363-L370 (_resolve_path_for_task) — a relative
     *      path is anchored on the task's base folder; hermes warns when it lands outside, here ".." is refused
     */
    public static function resolve(string $path, ?string $folder): ?string {
        $path = trim($path);
        if (preg_match('#^([/\\\\]|[A-Za-z]:)#', $path) === 1) {
            return $path;
        }
        if ($folder === null || $folder === '' || str_starts_with($path, '~')) {
            return null;
        }
        $parts = [];
        foreach (preg_split('#[/\\\\]+#', $path) ?: [] as $part) {
            if ($part === '..') {
                return null;
            }
            if ($part !== '' && $part !== '.') {
                $parts[] = $part;
            }
        }
        $windows = preg_match('#^[A-Za-z]:#', $folder) === 1 || (str_contains($folder, '\\') && !str_contains($folder, '/'));
        $separator = $windows ? '\\' : '/';
        // a root keeps its separator: "/" and "C:\" are folders, "" and "C:" are not
        $base = rtrim($folder, '/\\');
        $base = $base === '' || preg_match('#^[A-Za-z]:$#', $base) === 1 ? $base . $separator : $base;
        if ($parts === []) {
            return $base;
        }
        return (str_ends_with($base, $separator) ? $base : $base . $separator) . implode($separator, $parts);
    }
}
