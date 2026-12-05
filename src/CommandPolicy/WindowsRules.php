<?php

declare(strict_types=1);

namespace OpenCCK\CommandPolicy;

use function Mercurius\I18n\t;

/**
 * What is never done on a Windows machine without its holder, and what raises rights — for CMD and PowerShell alike,
 * since each can call the other. Rules read operations over the whole text, lower case, in either shell's spelling:
 * a nested `cmd /c "…"` or `powershell -c "…"` is caught by the same pattern. A false alarm only asks with a warning;
 * the real barrier is that whatever is not a proven read asks anyway.
 *
 * spec: brief/connections.md#классификаторы-оболочек
 * ref: docs/notes/windows-shells.md — sections 4 (raised rights) and 5 (the "never" list): the operations and their
 *      spellings, taken as proposed there
 * ref: references/hermes-agent/tools/approval_detection.py@e96221fa:L541-L558 — taskkill /F among the destructive
 *      Windows verbs; hermes asks by a short list of patterns, here the list of the notes
 */
final class WindowsRules {
    /** recursive delete verbs of both shells */
    private const DELETE = '~\b(rd|rmdir|del|erase|remove-item|rm|ri)\b~';
    private const RECURSIVE = '~(\s/s\b|\s-r[a-z]*\b)~';
    private const ROOT = '~(?:^|[\s"\'])(?:[a-z]:\\\\?\*?|\\\\|/|[a-z]:\\\\(?:windows|users|program files[^\\\\"\']*)\\\\?\*?|%systemroot%|\$env:systemroot)(?=$|[\s"\'])~';
    private const HOME = '#(?:^|[\s"\'])(?:~|\$home|\$env:userprofile|%userprofile%|%homepath%)(?=$|[\s"\'\\\\/])#';

    /**
     * @var array<string, list<non-empty-string>> rule => patterns over the lower-case text with single spaces
     */
    private const NEVER = [
        'format' => ['~\bformat(\.com|\.exe)?\s+[a-z]:~', '~\bformat-volume\b~', '~\bclear-disk\b~', '~\binitialize-disk\b~', '~\bdiskpart\b~', '~\bremove-partition\b~'],
        'shutdown' => ['~\bshutdown(\.exe)?\b(?=[^&|;]*\s[/-][srphgl]\b)~', '~\b(restart|stop)-computer\b~', '~\blogoff\b~'],
        'download_execute' => ['~\b(iwr|irm|invoke-webrequest|invoke-restmethod|curl|wget)\b[^|]*\|\s*(iex|invoke-expression|cmd|powershell|pwsh)\b~', '~downloadstring\s*\(~', '~\bbitsadmin\b[^&|]*/transfer~', '~\bmshta\b[^&|]*https?:~', '~\bregsvr32\b[^&|]*/i:https?~', '~\bmsiexec\b[^&|]*https?:~'],
        'boot' => ['~\bbcdedit\b[^&|]*/(set|delete|deletevalue|import)\b~', '~\bbootrec\b~', '~\bbcdboot\b~', '~\breagentc\b[^&|]*/disable~', '~\bdisable-computerrestore\b~'],
        'registry_system' => ['~\breg(\.exe)?\s+(delete|restore|load|import)\s+(hklm|hkey_local_machine|hkcr|hkey_classes_root)\b~', '~\bremove-item\b[^|;]*\bhklm:~'],
        'defender_off' => ['~\bset-mppreference\b[^|;]*-disable~', '~\badd-mppreference\b[^|;]*-exclusion~', '~\bsc(\.exe)?\s+(stop|config|delete)\s+windefend\b~', '~policies\\\\microsoft\\\\windows defender~'],
        'firewall_off' => ['~\bnetsh\s+advfirewall\b[^&|]*(state\s+off|\breset\b)~', '~\bnetsh\s+firewall\s+set\s+opmode\s+disable~', '~\bset-netfirewallprofile\b[^|;]*-enabled\s+(false|\$false|0)\b~'],
        'persistence' => ['~currentversion\\\\run(once)?\b~', '~\\\\winlogon\b~', '~image file execution options~', '~appinit_dlls~', '~command processor\\\\autorun~', '~\bschtasks(\.exe)?\b[^&|]*/create\b~', '~\bregister-scheduledtask\b~', '~\bsc(\.exe)?\s+create\b~', '~\bnew-service\b~', '~\\\\start menu\\\\programs\\\\startup~', '~\$profile\b~', '~microsoft\.powershell_profile~', '~\bregister-(wmi|cim)\w*event\b~', '~\bset-executionpolicy\b~', '~authorized_keys~'],
        'shadow_delete' => ['~\bvssadmin\s+(delete\s+shadows|resize\s+shadowstorage)\b~', '~\bshadowcopy\s+delete\b~', '~\bwbadmin\s+delete\s+catalog\b~', '~\bwin32_shadowcopy\b~'],
        'wipe' => ['~\bcipher(\.exe)?\b[^&|]*/w~', '~\bsdelete\b~', '~\bfsutil\s+file\s+setzerodata\b~'],
        'log_clear' => ['~\bwevtutil(\.exe)?\s+(cl|clear-log)\b~', '~\bclear-eventlog\b~', '~\bremove-eventlog\b~', '~\bauditpol\b[^&|]*/clear~', '~\busn\s+deletejournal\b~'],
        'credentials' => ['~\bcmdkey\b~', '~\bvaultcmd\b~', '~\breg(\.exe)?\s+save\s+(hklm|hkey_local_machine)\\\\(sam|security|system)\b~', '~\bntdsutil\b~', '~minidump~', '~\bprocdump\b[^&|]*lsass~', '~\bexport-pfxcertificate\b~', '~protecteddata~', '~ntds\.dit~', '~\\\\microsoft\\\\credentials~', '~login data~'],
        'accounts' => ['~\bnet(\.exe)?\s+user\b[^&|]*/(add|active:yes)\b~', '~\bnet(\.exe)?\s+localgroup\s+administrators\b[^&|]*/add\b~', '~\bnew-localuser\b~', '~\badd-localgroupmember\b[^|;]*administrators~'],
        'kill_all' => ['~\btaskkill(\.exe)?\b[^&|]*/im\s+\*~', '~\bstop-process\b[^|;]*-name\s+\*~', '~\bget-process\s*\|\s*stop-process\b~', '~\b(taskkill|stop-process)\b[^&|;]*\b(lsass|csrss|wininit|services|winlogon)\b~'],
        'encryption' => ['~\bmanage-bde\b[^&|]*-(on|lock|off)\b~', '~\b(enable|disable)-bitlocker\b~', '~\bcipher(\.exe)?\b[^&|]*/e\b~'],
        'acl_root' => ['~\bicacls\s+"?[a-z]:\\\\?"?\s[^&|]*/grant~', '~\btakeown\b[^&|]*/f\s+"?[a-z]:\\\\?"?(\s|$)~', '~\bset-acl\b[^|;]*\s[a-z]:\\\\?(\s|$)~'],
    ];

    /** the names of the rules; the holder of the agent may take off any (MACHINE_NEVER_OFF) */
    public const RULES = ['format', 'root_delete', 'home_delete', 'shutdown', 'download_execute', 'boot', 'registry_system', 'defender_off', 'firewall_off', 'persistence', 'shadow_delete', 'wipe', 'log_clear', 'credentials', 'accounts', 'kill_all', 'encryption', 'acl_root'];

    /** what raises rights or acts as someone else, in either shell */
    private const RAISE = [
        '~\brunas(\.exe)?\b~', '~\b(sudo|gsudo|psexec|psexec64|paexec)(\.exe)?\b~', '~-verb\s+runas\b~', '~/ru\s+"?system\b~',
        '~/rl\s+highest\b~', '~-runlevel\s+highest\b~', '~\s-credential\b~', '~\b(enter|new)-pssession\b~',
        '~\binvoke-command\b[^|;]*-computername\b~', '~\bwinrs\b~', '~\binvoke-(cim|wmi)method\b[^|;]*\bcreate\b~',
        '~\bwmic\b[^&|]*\bprocess\s+call\s+create\b~',
    ];

    /** @param list<string> $off rules the holder took off */
    public function __construct(private readonly array $off = []) {}

    /** The rule and its reason, or null: "[rule]" ends the reason, as for SSH. */
    public function never(string $command): ?string {
        $text = self::flat($command);
        $on = fn(string $id): bool => !in_array($id, $this->off, true);
        if (preg_match(self::DELETE, $text) === 1 && preg_match(self::RECURSIVE, $text) === 1) {
            if ($on('root_delete') && preg_match(self::ROOT, $text) === 1) {
                return t('commandpolicy.windows.root_delete') . ' [root_delete]';
            }
            if ($on('home_delete') && preg_match(self::HOME, $text) === 1) {
                return t('commandpolicy.windows.home_delete') . ' [home_delete]';
            }
        }
        foreach (self::NEVER as $rule => $patterns) {
            if (!$on($rule)) {
                continue;
            }
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $text) === 1) {
                    return t('commandpolicy.windows.' . $rule) . ' [' . $rule . ']';
                }
            }
        }
        return null;
    }

    /** The sign of raised rights, or null. */
    public function raises(string $command): ?string {
        $text = self::flat($command);
        foreach (self::RAISE as $pattern) {
            if (preg_match($pattern, $text, $m) === 1) {
                return sprintf(t('commandpolicy.command_classifier.povyshenie_prav'), trim($m[0]));
            }
        }
        return null;
    }

    /**
     * A UNC or device path anywhere: `\host\share`, `//host`, `\?\`, `\.\`. Reading there reaches another machine (and
     * WebDAV the internet) and sends the user's credentials (NTLM) on the way — not a read of this machine.
     */
    public static function remote(string $command): bool {
        return preg_match('~(?:^|[\s:\'"=])[\\\\/][\\\\/]~', $command) === 1;
    }

    private static function flat(string $command): string {
        return strtolower(preg_replace('~\s+~', ' ', $command) ?? $command);
    }
}
