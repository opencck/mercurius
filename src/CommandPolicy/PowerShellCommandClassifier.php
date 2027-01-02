<?php

declare(strict_types=1);

namespace OpenCCK\CommandPolicy;

use function Mercurius\I18n\t;

/**
 * Classifies a PowerShell command before it runs on a machine. A read is proven: one cmdlet of the list, by its full
 * `Verb-Noun` name (never an alias or a short name), with parameters of its list by their full names (an abbreviation,
 * a common parameter like -OutVariable, a parameter not listed — a change), values that are plain words or strings in
 * single quotes, paths on file system drives only. Anything PowerShell evaluates or chains is a change: separators,
 * pipelines, redirection, variables and subexpressions, script blocks, `&` and dot sourcing, .NET members (`::`, `[`),
 * splatting, comments, arrays, the stop-parsing token, the home `~`, double quotes, typographic quotes and dashes (read
 * as plain ones by PowerShell), anything outside printable ASCII outside single quotes. The "never" rules and the signs
 * of raised rights come first.
 *
 * spec: brief/connections.md#классификаторы-оболочек
 * ref: docs/notes/windows-shells.md — section 2.2 (the conclusions 1–6), 2.3 (nested shells) and 3.2 (the cmdlets and
 *      their parameters); no reference repository has a PowerShell classifier
 */
final class PowerShellCommandClassifier {
    /** raised whenever the lists or the rules change: grants given under an older policy stop working */
    public const VERSION = 1;

    /**
     * Readers by their lower-case name: `switch` — parameters alone, `value` — parameters taking a value, `positional` —
     * how many values without a name.
     *
     * @var array<string, array{switch?: list<string>, value?: list<string>, positional?: int}>
     */
    private const READERS = [
        'get-childitem' => ['switch' => ['recurse', 'file', 'directory', 'force', 'name', 'hidden'], 'value' => ['path', 'literalpath', 'filter', 'depth', 'include', 'exclude'], 'positional' => 2],
        'get-content' => ['switch' => ['raw'], 'value' => ['path', 'literalpath', 'totalcount', 'tail', 'head', 'first', 'last', 'encoding', 'readcount'], 'positional' => 1],
        'get-item' => ['switch' => ['force'], 'value' => ['path', 'literalpath'], 'positional' => 1],
        'get-itemproperty' => ['value' => ['path', 'literalpath', 'name'], 'positional' => 2],
        'get-itempropertyvalue' => ['value' => ['path', 'literalpath', 'name'], 'positional' => 2],
        'test-path' => ['switch' => ['isvalid'], 'value' => ['path', 'literalpath', 'pathtype', 'filter'], 'positional' => 1],
        'resolve-path' => ['switch' => ['relative'], 'value' => ['path', 'literalpath', 'relativebasepath'], 'positional' => 1],
        'split-path' => ['switch' => ['parent', 'leaf', 'leafbase', 'extension', 'qualifier', 'noqualifier', 'isabsolute'], 'value' => ['path', 'literalpath'], 'positional' => 1],
        'join-path' => ['value' => ['path', 'childpath'], 'positional' => 2],
        'convert-path' => ['value' => ['path', 'literalpath'], 'positional' => 1],
        'get-location' => [],
        'select-string' => ['switch' => ['simplematch', 'casesensitive', 'list', 'notmatch', 'allmatches', 'quiet'], 'value' => ['pattern', 'path', 'literalpath', 'context', 'encoding'], 'positional' => 2],
        'get-process' => ['value' => ['name', 'id'], 'positional' => 1],
        'get-service' => ['value' => ['name', 'displayname'], 'positional' => 1],
        'get-command' => ['switch' => ['syntax', 'all'], 'value' => ['name', 'module', 'commandtype', 'verb', 'noun'], 'positional' => 1],
        'get-alias' => ['value' => ['name', 'definition'], 'positional' => 1],
        'get-help' => ['switch' => ['full', 'detailed', 'examples'], 'value' => ['name', 'parameter'], 'positional' => 1],
        'get-module' => ['switch' => ['listavailable', 'all'], 'value' => ['name'], 'positional' => 1],
        'get-psdrive' => ['value' => ['name', 'psprovider'], 'positional' => 1],
        'get-psprovider' => ['value' => ['psprovider'], 'positional' => 1],
        'get-verb' => ['value' => ['verb', 'group'], 'positional' => 1],
        'get-date' => ['value' => ['format', 'uformat', 'date'], 'positional' => 1],
        'get-culture' => [],
        'get-host' => [],
        'get-timezone' => [],
        'get-uptime' => [],
        'get-computerinfo' => [],
        'get-hotfix' => ['value' => ['id'], 'positional' => 1],
        'get-volume' => ['value' => ['driveletter'], 'positional' => 1],
        'get-disk' => ['value' => ['number'], 'positional' => 1],
        'get-partition' => ['value' => ['disknumber', 'driveletter']],
        'get-netipaddress' => ['value' => ['addressfamily', 'interfacealias']],
        'get-netadapter' => ['value' => ['name'], 'positional' => 1],
        'get-netroute' => ['value' => ['addressfamily', 'interfacealias']],
        'get-nettcpconnection' => ['value' => ['state', 'localport', 'remoteport']],
        'get-dnsclientserveraddress' => ['value' => ['interfacealias', 'addressfamily']],
        'get-localuser' => ['value' => ['name'], 'positional' => 1],
        'get-localgroupmember' => ['value' => ['group', 'name'], 'positional' => 1],
        'get-scheduledtask' => ['value' => ['taskname', 'taskpath'], 'positional' => 1],
        'get-netfirewallrule' => ['value' => ['displayname', 'name', 'direction', 'enabled']],
        'get-netfirewallprofile' => ['value' => ['name'], 'positional' => 1],
        'get-mpcomputerstatus' => [],
        'get-executionpolicy' => ['switch' => ['list'], 'value' => ['scope']],
        'get-filehash' => ['value' => ['path', 'literalpath', 'algorithm'], 'positional' => 1],
        'get-acl' => ['value' => ['path', 'literalpath'], 'positional' => 1],
        'get-authenticodesignature' => ['value' => ['filepath', 'literalpath'], 'positional' => 1],
        'get-winevent' => ['switch' => ['oldest'], 'value' => ['logname', 'maxevents', 'providername'], 'positional' => 1],
        'get-ciminstance' => ['value' => ['classname', 'filter', 'property', 'namespace'], 'positional' => 1],
        'resolve-dnsname' => ['value' => ['name', 'type', 'server'], 'positional' => 2],
        'test-connection' => ['switch' => ['quiet'], 'value' => ['computername', 'targetname', 'count'], 'positional' => 1],
        'test-netconnection' => ['value' => ['computername', 'port', 'informationlevel'], 'positional' => 1],
    ];

    /** parameters whose value is a path: only file system drives (one letter) pass, not Env:, HKLM:, Cert: and others */
    private const PATHS = ['path', 'literalpath', 'filepath', 'childpath', 'relativebasepath'];

    private readonly WindowsRules $rules;

    /** @param list<string> $off rules the holder took off */
    public function __construct(array $off = []) {
        $this->rules = new WindowsRules($off);
    }

    public function classify(string $command): CommandClass {
        $command = trim($command);
        if ($command === '') {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.command_classifier.pustaya_komanda'));
        }
        if (strlen($command) > CommandLimit::SCAN_MAX || str_contains($command, "\0")) {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.command_classifier.komanda_slishkom_dlinnaya_ili_s'));
        }
        $never = $this->rules->never($command);
        if ($never !== null) {
            return new CommandClass(CommandClass::HARDLINE, $never);
        }
        $raised = $this->rules->raises($command);
        if ($raised !== null) {
            return new CommandClass(CommandClass::PRIVILEGED, $raised);
        }
        // after the "never" list and raised rights: a padded command does not slip into a wider grant
        if (strlen($command) > CommandLimit::of('powershell')) {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.command_classifier.komanda_slishkom_dlinnaya_ili_s'));
        }
        if (WindowsRules::remote($command)) {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.windows.remote_path'));
        }
        $words = self::words($command);
        if ($words === null) {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.command_classifier.sintaksis_obolochki_prochitat_komandu_ne'));
        }
        [$first, $quoted] = $words[0] ?? ['', true];
        $name = strtolower($first);
        if ($quoted || !isset(self::READERS[$name])) {
            return new CommandClass(CommandClass::CHANGE, sprintf(t('commandpolicy.command_classifier.ne_v_spiske_chitayuschih_komand'), $first));
        }
        $refused = self::refused(array_slice($words, 1), self::READERS[$name]);
        if ($refused !== null) {
            return new CommandClass(CommandClass::CHANGE, sprintf(t('commandpolicy.command_classifier.not_in_grammar'), $refused, $first));
        }
        return new CommandClass(CommandClass::READ, sprintf(t('commandpolicy.command_classifier.tolko_chitaet'), $first));
    }

    /**
     * The words of the command, each with whether it was in single quotes; null — PowerShell would act on something
     * in it. Inside single quotes only a doubled quote is special; outside, every character PowerShell gives meaning
     * to stops the read.
     *
     * @return list<array{string, bool}>|null
     */
    private static function words(string $command): ?array {
        if (!mb_check_encoding($command, 'UTF-8')) {
            return null;
        }
        $words = [];
        $word = '';
        $quoted = false;
        $in = false;
        $chars = mb_str_split($command);
        $count = count($chars);
        for ($i = 0; $i < $count; $i++) {
            $c = $chars[$i];
            if ($in) {
                if ($c === "'") {
                    if (($chars[$i + 1] ?? '') === "'") {
                        $word .= "'";
                        $i++;
                        continue;
                    }
                    $in = false;
                    continue;
                }
                if ($c === "\n" || $c === "\r") {
                    return null;
                }
                $word .= $c;
                continue;
            }
            if ($c === ' ' || $c === "\t") {
                if ($word !== '' || $quoted) {
                    $words[] = [$word, $quoted];
                }
                $word = '';
                $quoted = false;
                continue;
            }
            if ($c === "'") {
                if ($word !== '') {
                    return null;
                }
                $in = true;
                $quoted = true;
                continue;
            }
            // printable ASCII only, and none of what PowerShell acts on
            if (strlen($c) !== 1 || ord($c) < 0x21 || ord($c) > 0x7e || strpbrk($c, ';|&<>(){}$`@#,"[]~%') !== false) {
                return null;
            }
            if ($quoted) {
                return null;
            }
            $word .= $c;
        }
        if ($in) {
            return null;
        }
        if ($word !== '' || $quoted) {
            $words[] = [$word, $quoted];
        }
        foreach ($words as [$w, $q]) {
            if (!$q && (str_contains($w, '::') || $w === '--' || str_starts_with($w, '.'))) {
                return null;
            }
        }
        return $words;
    }

    /**
     * @param list<array{string, bool}> $args
     * @param array{switch?: list<string>, value?: list<string>, positional?: int} $g
     * @return string|null the first word the grammar does not take
     */
    private static function refused(array $args, array $g): ?string {
        $positional = 0;
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            [$word, $quoted] = $args[$i];
            if (!$quoted && str_starts_with($word, '-')) {
                [$param, $inline] = self::parameter($word);
                $takesValue = in_array($param, $g['value'] ?? [], true);
                if ($inline === null) {
                    if (in_array($param, $g['switch'] ?? [], true)) {
                        continue;
                    }
                    if (!$takesValue || $i + 1 >= $count) {
                        return $word;
                    }
                    [$next, $nextQuoted] = $args[++$i];
                    // a value in single quotes is data, whatever it starts with
                    if (!$nextQuoted && str_starts_with($next, '-')) {
                        return $next;
                    }
                    $inline = $next;
                } elseif (!$takesValue) {
                    return $word;
                }
                $value = $inline;
                if (in_array($param, self::PATHS, true) && self::otherDrive($value)) {
                    return $value;
                }
                continue;
            }
            $positional++;
            if ($positional > ($g['positional'] ?? 0)) {
                return $word;
            }
            // the first positional value of these cmdlets is a path
            if (self::otherDrive($word)) {
                return $word;
            }
        }
        return null;
    }

    /**
     * The name of a parameter in lower case, and its value when it is written in the same word (`-Path:C:\x`).
     *
     * @return array{string, ?string}
     */
    private static function parameter(string $word): array {
        $colon = strpos($word, ':');
        if ($colon === false) {
            return [strtolower(substr($word, 1)), null];
        }
        return [strtolower(substr($word, 1, $colon - 1)), substr($word, $colon + 1)];
    }

    /** A drive of another provider: Env:, HKLM:, Cert:, Function:… — not a file. */
    private static function otherDrive(string $value): bool {
        return preg_match('~^[A-Za-z]{2,}:~', $value) === 1;
    }
}
