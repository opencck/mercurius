<?php

declare(strict_types=1);

namespace OpenCCK\Sandbox;

use Amp\Future;
use Throwable;

use function Amp\async;

use function Mercurius\I18n\t;

/**
 * Creates the member's Unix user and home on first use. Users do not survive a container rebuild, but the uid is
 * fixed (20000 + id), so files on the workspace volume keep their owner. Parallel first operations of a member
 * wait for one creation instead of racing.
 *
 * spec: brief/agent-loop.md#участники-и-лимиты-в-песочнице — a Unix user per member, home 0700
 */
final class Users {
    /** groupadd/useradd exit code: the group or user already exists. */
    private const EXISTS = 9;

    /** @var array<int, Future<void>> */
    private array $ready = [];

    public function __construct(
        private readonly Workspace $workspace,
        private readonly Proc $proc = new Proc(),
    ) {}

    /** @throws SandboxError */
    public function ensure(int $memberId): void {
        $this->ready[$memberId] ??= async($this->create(...), $memberId);
        try {
            $this->ready[$memberId]->await();
        } catch (Throwable $e) {
            unset($this->ready[$memberId]);
            throw $e;
        }
    }

    /**
     * The user of a project: its home is the project's folder in its owner's. The owner makes the folder and opens it
     * (setpriv): to the project only a pass through the owner's home and projects/, everything inside the folder, and
     * the default ACL for the project, the owner and the owners. A link the owner planted opens nothing the owner could
     * not open, and the project sees none of the owner's other files.
     *
     * spec: brief/agent-loop.md#папка-контекста
     *
     * @throws SandboxError
     */
    private function createProject(int $holder): void {
        $member = Workspace::memberOf($holder);
        $this->ensure($member);
        $user = $this->workspace->user($holder);
        $id = (string) $this->workspace->uid($holder);
        $home = $this->workspace->home($holder);
        $agentOwnerHome = $this->workspace->home($member);
        $ownerId = (string) $this->workspace->uid($member);
        if ($this->proc->run(['getent', 'passwd', $user], '/', 10)->exitCode !== 0) {
            $this->must(['groupadd', '--gid', $id, $user]);
            $this->must(['useradd', '--uid', $id, '--gid', $id, '--no-create-home', '--home-dir', $home, '--shell', '/bin/bash', $user]);
        } else {
            // a project handed to another owner: its folder moved, its home follows
            $this->must(['usermod', '--home', $home, $user]);
        }
        $asAgentOwner = ['setpriv', '--reuid=' . $ownerId, '--regid=' . $ownerId, '--clear-groups', '--'];
        $this->must([...$asAgentOwner, 'mkdir', '-p', '--', $home]);
        $this->must([...$asAgentOwner, 'setfacl', '-m', 'u:' . $id . ':--x', $agentOwnerHome, $agentOwnerHome . '/projects']);
        // files the project or the owners made are not the owner's: their ACL came with them by default, so the result
        // is not checked (as in share())
        $this->proc->run([...$asAgentOwner, 'setfacl', '-R', '-P', '-m', 'u:' . $id . ':rwX,d:u:' . $id . ':rwX,d:u:' . $ownerId . ':rwX,d:u:' . Workspace::AGENT_OWNERS_UID . ':rwX', $home], '/', 600);
    }

    /** @throws SandboxError */
    private function create(int $memberId): void {
        if (Workspace::isProject($memberId)) {
            $this->createProject($memberId);
            return;
        }
        $user = $this->workspace->user($memberId);
        $id = (string) $this->workspace->uid($memberId);
        $home = $this->workspace->home($memberId);
        if ($this->proc->run(['getent', 'passwd', $user], '/', 10)->exitCode !== 0) {
            $this->must(['groupadd', '--gid', $id, $user]);
            $this->must(['useradd', '--uid', $id, '--gid', $id, '--no-create-home', '--home-dir', $home, '--shell', '/bin/bash', $user]);
        }
        if ($memberId === Workspace::AGENT_OWNERS) {
            // spec: brief/agent-loop.md#раскладка-каталогов — the root stays root's; the owners get it by ACL, and every
            //       member's folder too: the kernel checks each file, so a link a member plants opens nothing more
            $this->must(['setfacl', '-m', 'u:' . Workspace::AGENT_OWNERS_UID . ':rwx', $home]);
            $names = scandir($this->workspace->root);
            foreach ($names === false ? [] : $names as $name) {
                if (preg_match('~^p(\\d+)$~', $name, $m) === 1 && (int) $m[1] > 0) {
                    $this->ensure((int) $m[1]);
                }
            }
            return;
        }
        // a folder is made without following a link: the owners write in the root and could plant p<number> there
        if (is_link($home)) {
            unlink($home);
        }
        if (!is_dir($home)) {
            mkdir($home, 0700);
        }
        $this->must(['chown', '-h', $id . ':' . $id, $home]);
        $this->share($memberId);
    }

    /**
     * The member's folder opens to the owners by ACL, the new files in it to both by default ACL. It runs as the member:
     * only the member's own files change, a link to anything else is not followed and changes nothing.
     *
     * spec: brief/agent-loop.md#раскладка-каталогов
     */
    private function share(int $memberId): void {
        $id = (string) $this->workspace->uid($memberId);
        $agentOwners = (string) Workspace::AGENT_OWNERS_UID;
        // a file the member keeps from the owners on purpose (an ACL taken off) stays so: the result is not checked
        $this->proc->run([
            'setpriv', '--reuid=' . $id, '--regid=' . $id, '--clear-groups', '--',
            'setfacl', '-R', '-P', '-m', 'u:' . $agentOwners . ':rwX,d:u:' . $agentOwners . ':rwX,d:u:' . $id . ':rwX', $this->workspace->home($memberId),
        ], '/', 600);
    }

    /**
     * @param list<string> $argv
     * @throws SandboxError
     */
    private function must(array $argv): void {
        $result = $this->proc->run($argv, '/', 30);
        if ($result->exitCode !== 0 && $result->exitCode !== self::EXISTS) {
            throw new SandboxError(sprintf(t('sandbox.users.ne_udalos_podgotovit_polzovatelya_pesoch'), $argv[0]), 500);
        }
    }
}
