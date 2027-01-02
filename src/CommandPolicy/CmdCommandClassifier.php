<?php

declare(strict_types=1);

namespace OpenCCK\CommandPolicy;

use function Mercurius\I18n\t;

/**
 * Classifies a CMD command before it runs on a machine. A read is proven: one command of the list, with options its
 * grammar knows, and none of the characters CMD acts on — separators, pipes, redirection, grouping, escapes, variables
 * expanded before or while the line runs, quotes, `@`, and the argument separators `= ; ,`. Names are compared without
 * case, with `.exe` or `.com` and never with a path. Anything else is a change; the "never" rules and the signs of
 * raised rights come first.
 *
 * spec: brief/connections.md#классификаторы-оболочек
 * ref: docs/notes/windows-shells.md — section 2.1 (what stops a read: the conclusions 1–4) and 3.1 (the readers and
 *      what turns each into a write); no reference repository has a CMD classifier
 */
final class CmdCommandClassifier {
    /** raised whenever the lists or the rules change: grants given under an older policy stop working */
    public const VERSION = 1;

    /**
     * Readers: `flags` — options alone; `prefixed` — options with a suffix (`/o:-d`, `/c:text`); `value` — options that
     * take the next word; `operands` — how many other words at most (null — any); `sub` — the first word must be this
     * subcommand; `operand` — a pattern every operand must match.
     *
     * @var array<string, array{flags?: list<string>, prefixed?: list<string>, value?: list<string>, operands?: ?int, sub?: string, operand?: non-empty-string}>
     */
    private const READERS = [
        'dir' => ['flags' => ['/a', '/o', '/t', '/b', '/c', '/d', '/l', '/n', '/p', '/q', '/r', '/s', '/w', '/x', '/4'], 'prefixed' => ['/a', '/o', '/t'], 'operands' => null],
        'type' => ['operands' => null],
        'findstr' => ['flags' => ['/b', '/e', '/l', '/r', '/s', '/i', '/x', '/v', '/n', '/m', '/o', '/p', '/offline'], 'prefixed' => ['/c:', '/a:'], 'operands' => null],
        'where' => ['flags' => ['/q', '/f', '/t'], 'value' => ['/r'], 'operands' => null],
        'tasklist' => ['flags' => ['/v', '/svc', '/m', '/nh', '/apps'], 'value' => ['/fo'], 'operands' => 0],
        'systeminfo' => ['flags' => ['/nh'], 'value' => ['/fo'], 'operands' => 0],
        'whoami' => ['flags' => ['/upn', '/fqdn', '/logonid', '/user', '/groups', '/claims', '/priv', '/all', '/nh'], 'value' => ['/fo'], 'operands' => 0],
        'hostname' => ['operands' => 0],
        'ver' => ['operands' => 0],
        'vol' => ['operands' => 1, 'operand' => '~^[a-z]:$~i'],
        'ipconfig' => ['flags' => ['/all', '/displaydns'], 'operands' => 0],
        'netstat' => ['operands' => null, 'operand' => '~^(-[aenorstxyfbq]+|-p|tcp|udp|tcpv6|udpv6|ip|ipv6|icmp|icmpv6|\d{1,4})$~i'],
        'tree' => ['flags' => ['/f', '/a'], 'operands' => 1],
        'getmac' => ['flags' => ['/v', '/nh'], 'value' => ['/fo'], 'operands' => 0],
        'driverquery' => ['flags' => ['/v', '/si', '/nh'], 'value' => ['/fo'], 'operands' => 0],
        'set' => ['operands' => 1],
        'reg' => ['sub' => 'query', 'flags' => ['/ve', '/s', '/k', '/d', '/c', '/e', '/z', '/reg:32', '/reg:64'], 'value' => ['/v', '/se', '/f', '/t'], 'operands' => 1, 'operand' => '~^(hk|hkey_)[a-z_]*(\\\\.*)?$~i'],
        'sc' => ['sub' => 'query', 'operands' => 1, 'operand' => '~^[a-z0-9_.-]+$~i'],
    ];

    /** commands of CMD itself, not programs: `dir.exe` would be a file found on PATH */
    private const INTERNAL = ['dir', 'type', 'set', 'ver', 'vol'];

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
        if (strlen($command) > CommandLimit::of('cmd')) {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.command_classifier.komanda_slishkom_dlinnaya_ili_s'));
        }
        if (WindowsRules::remote($command)) {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.windows.remote_path'));
        }
        if (preg_match('~[&|<>()^%!"@=;,`\r\n\x00-\x08\x0b\x0c\x0e-\x1f]~', $command) === 1) {
            return new CommandClass(CommandClass::CHANGE, t('commandpolicy.command_classifier.sintaksis_obolochki_prochitat_komandu_ne'));
        }
        $words = preg_split('~[ \t]+~', $command) ?: [];
        $spelled = strtolower($words[0] ?? '');
        $name = (string) preg_replace('~\.(exe|com)$~', '', $spelled);
        // a command of CMD itself spelled as a file runs whatever file of that name PATH holds
        if (!isset(self::READERS[$name]) || ($spelled !== $name && in_array($name, self::INTERNAL, true))) {
            return new CommandClass(CommandClass::CHANGE, sprintf(t('commandpolicy.command_classifier.ne_v_spiske_chitayuschih_komand'), $words[0] ?? ''));
        }
        $refused = self::refused(array_slice($words, 1), self::READERS[$name]);
        if ($refused !== null) {
            return new CommandClass(CommandClass::CHANGE, sprintf(t('commandpolicy.command_classifier.not_in_grammar'), $refused, $name));
        }
        return new CommandClass(CommandClass::READ, sprintf(t('commandpolicy.command_classifier.tolko_chitaet'), $name));
    }

    /**
     * @param list<string> $args
     * @param array{flags?: list<string>, prefixed?: list<string>, value?: list<string>, operands?: ?int, sub?: string, operand?: non-empty-string} $g
     * @return string|null the first word the grammar does not take
     */
    private static function refused(array $args, array $g): ?string {
        if (isset($g['sub'])) {
            if (strtolower($args[0] ?? '') !== $g['sub']) {
                return $args[0] ?? $g['sub'];
            }
            $args = array_slice($args, 1);
        }
        $operands = 0;
        $count = count($args);
        for ($i = 0; $i < $count; $i++) {
            $word = $args[$i];
            $lower = strtolower($word);
            $isOption = str_starts_with($word, '/') && !isset($g['operand']);
            if (isset($g['operand']) && str_starts_with($word, '/')) {
                $isOption = true;
            }
            if ($isOption) {
                if (in_array($lower, $g['flags'] ?? [], true)) {
                    continue;
                }
                if (in_array($lower, $g['value'] ?? [], true)) {
                    if ($i + 1 >= $count) {
                        return $word;
                    }
                    $i++;
                    continue;
                }
                foreach ($g['prefixed'] ?? [] as $prefix) {
                    if (str_starts_with($lower, $prefix) && strlen($lower) > strlen($prefix)) {
                        continue 2;
                    }
                }
                return $word;
            }
            $operands++;
            if (array_key_exists('operands', $g) && $g['operands'] !== null && $operands > $g['operands']) {
                return $word;
            }
            if (isset($g['operand']) && preg_match($g['operand'], $word) !== 1) {
                return $word;
            }
        }
        return null;
    }
}
