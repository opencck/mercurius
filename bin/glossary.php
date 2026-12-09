<?php

declare(strict_types=1);

/**
 * Checks the words of the specification, the texts and the code against the glossary. It reads the files git tracks in
 * the main repository and in its submodules, except the reference repositories. Not part of composer check: run by
 * hand in every wave of renames, before a deployment and when a new entity appears.
 *
 *   php bin/glossary.php                — counts every rule per repository; exit code 1 when any rule finds a word
 *   php bin/glossary.php --report       — the counts per rule and repository
 *   php bin/glossary.php --where <rule> — the places a rule finds, as file:line
 *
 * A line that keeps an old name on purpose (an alias accepted until the old names are removed) carries the mark
 * "glossary: old name" and is not counted.
 *
 * spec: brief/glossary.md#как-пользоваться-словарём
 */

use OpenCCK\Test\Tools\GlossaryCheck;
use OpenCCK\Test\Tools\GlossaryRule;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

const LINKS = 'G-90';

/** @return list<string> paths tracked by git under $dir, relative to $dir */
function trackedFiles(string $dir): array {
    $list = shell_exec('git -C ' . escapeshellarg($dir) . ' ls-files -z 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
    return is_string($list) ? array_values(array_filter(explode("\0", $list), static fn(string $p): bool => $p !== '')) : [];
}

$mode = $argv[1] ?? '';
$argument = $argv[2] ?? '';
$glossary = (string) file_get_contents($root . '/brief/glossary.md');
$rules = GlossaryCheck::rules($glossary);
if ($rules === []) {
    fwrite(STDERR, "brief/glossary.md: no rules found\n");
    exit(2);
}

$repos = [''];
$modules = shell_exec('git -C ' . escapeshellarg($root) . ' config --file .gitmodules --get-regexp path');
foreach (preg_split('~\R~u', is_string($modules) ? $modules : '') ?: [] as $line) {
    $path = trim((string) preg_replace('~^\S+\s+~', '', $line));
    if ($path !== '' && !str_starts_with($path, 'references/') && !str_starts_with($path, '.claude/') && file_exists($root . '/' . $path . '/.git')) {
        $repos[] = $path;
    }
}

/** @var array<string, array<string, int>> $counts rule => repository => matches */
$counts = [];
/** @var list<string> $places */
$places = [];
/** @var array<string, string> $classes class => docblock */
$classes = [];
$inForce = GlossaryCheck::entriesInForce($glossary);
foreach ($repos as $repo) {
    $prefix = $repo === '' ? '' : $repo . '/';
    $files = trackedFiles($repo === '' ? $root : $root . '/' . $repo);
    if ($repo === '') {
        // a submodule is a gitlink in the main repository, not a directory of files
        $files = array_values(array_filter($files, static fn(string $f): bool => !in_array($f, $repos, true)));
    }
    foreach ($files as $file) {
        $path = $prefix . $file;
        $scope = GlossaryCheck::scope($path);
        if ($scope === null || !is_file($root . '/' . $path)) {
            continue;
        }
        $text = (string) file_get_contents($root . '/' . $path);
        foreach ($rules as $rule) {
            if (!in_array($scope, $rule->scopes, true)) {
                continue;
            }
            $found = GlossaryCheck::matches($rule, $text);
            if ($found === []) {
                continue;
            }
            $counts[$rule->id][$repo] = ($counts[$rule->id][$repo] ?? 0) + array_sum($found);
            if ($mode === '--where' && $rule->id === $argument) {
                $lines = preg_split('~\R~u', $text) ?: [];
                foreach (array_keys($found) as $n) {
                    $places[] = sprintf('%s:%d: %s', $path, $n, mb_substr(trim($lines[$n - 1] ?? ''), 0, 160));
                }
            }
        }
        if ($inForce !== [] && str_ends_with($path, '.php') && preg_match_all(
            '~(/\*\*(?:(?!\*/).)*\*/)?\s*(?:#\[[^\]]*\]\s*)*(?:(?:final|abstract|readonly)\s+)*(?:class|interface|enum|trait)\s+(\w+)~s',
            $text,
            $m,
            PREG_SET_ORDER,
        ) > 0) {
            foreach ($m as $declared) {
                $classes[$declared[2]] ??= $declared[1];
            }
        }
    }
}
$wrong = GlossaryCheck::classLinks($inForce, $classes);
if ($wrong !== []) {
    $counts[LINKS][''] = count($wrong);
}
if ($mode === '--where' && $argument === LINKS) {
    $places = $wrong;
}

ksort($counts);
$total = array_sum(array_map('array_sum', $counts));

switch ($mode) {
    case '--where':
        echo $places === [] ? "nothing found for {$argument}\n" : implode("\n", $places) . "\n";
        exit(0);
    case '--report':
        /** @var array<string, GlossaryRule> $about */
        $about = [];
        foreach ($rules as $rule) {
            $about[$rule->id] = $rule;
        }
        foreach ($counts as $id => $byRepo) {
            ksort($byRepo);
            $parts = [];
            foreach ($byRepo as $repo => $n) {
                $parts[] = ($repo === '' ? '(main)' : $repo) . ' ' . $n;
            }
            $scopes = isset($about[$id]) ? implode(',', $about[$id]->scopes) : 'code';
            printf("%s [%s] %d: %s\n", $id, $scopes, array_sum($byRepo), implode(', ', $parts));
        }
        echo "glossary: {$total} matches of " . count($rules) . " rules\n";
        exit($total === 0 ? 0 : 1);
}

if ($total > 0) {
    echo "glossary: {$total} matches of " . count($rules) . " rules (php bin/glossary.php --report, --where <rule>)\n";
    exit(1);
}
echo 'glossary: no matches of ' . count($rules) . " rules\n";
