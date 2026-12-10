<?php

declare(strict_types=1);

/**
 * Keeps the specification and the code tied together. It reads the files git tracks in the main repository and in its
 * submodules, except the reference repositories.
 *
 *   php bin/spec-links.php                  — checks every "spec: <file>#<anchor>" and every link between the
 *                                             specification's markdown files; exit code 1 when one leads nowhere
 *   php bin/spec-links.php --where <anchor> — the way back: the places that refer to a section, by its anchor or by
 *                                             <file>#<anchor>; with a file alone — to any section of that file
 *   php bin/spec-links.php --coarse [chars] — the sections that are referred to and are larger than the limit
 *                                             (8000 characters with their subsections): candidates to split or to
 *                                             refer to more precisely
 *   php bin/spec-links.php --graph [file]   — adds the specification to the knowledge graph (graphify-out/graph.json
 *                                             by default): a node per referred section, an edge from it to the code
 *                                             the reference stands at; then `graphify cluster-only .` re-clusters
 *
 * spec: brief/architecture.md#спецификация — a spec reference leads to an existing heading, its path from the main repository
 */

$root = dirname(__DIR__);
const COARSE = 8000;

/** The anchor GitHub gives a heading: lower case, no punctuation, spaces as hyphens; a repeat gets -1, -2… */
function anchors(string $markdown): array {
    return array_fill_keys(array_keys(sections($markdown)), true);
}

/**
 * The sections of a markdown file by their anchors.
 *
 * @return array<string, array{level: int, line: int, title: string, size: int}> size — characters with the subsections
 */
function sections(string $markdown): array {
    $seen = [];
    $found = [];
    $fenced = false;
    $lines = preg_split('~\R~u', $markdown) ?: [];
    foreach ($lines as $number => $line) {
        if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
            $fenced = !$fenced;
            continue;
        }
        if ($fenced || preg_match('~^(#{1,6})\s+(.+?)\s*#*\s*$~u', $line, $m) !== 1) {
            continue;
        }
        $text = preg_replace('~`([^`]*)`~u', '$1', $m[2]) ?? $m[2];
        $text = preg_replace('~\[([^\]]*)\]\([^)]*\)~u', '$1', $text) ?? $text;
        $slug = mb_strtolower(trim($text));
        $slug = preg_replace('~[^\p{L}\p{N}\p{Mn}\- _]~u', '', $slug) ?? '';
        $slug = str_replace(' ', '-', $slug);
        $n = $seen[$slug] ?? 0;
        $seen[$slug] = $n + 1;
        if ($n > 0) {
            $slug .= '-' . $n;
        }
        $found[] = ['slug' => $slug, 'level' => strlen($m[1]), 'line' => $number, 'title' => $m[2]];
    }
    $out = [];
    foreach ($found as $i => $section) {
        $end = count($lines);
        for ($j = $i + 1; $j < count($found); $j++) {
            if ($found[$j]['level'] <= $section['level']) {
                $end = $found[$j]['line'];
                break;
            }
        }
        $size = 0;
        for ($k = $section['line'] + 1; $k < $end; $k++) {
            $size += mb_strlen($lines[$k]) + 1;
        }
        $out[$section['slug']] = ['level' => $section['level'], 'line' => $section['line'] + 1, 'title' => $section['title'], 'size' => $size];
    }
    return $out;
}

/** @return list<string> paths tracked by git under $dir, relative to $dir */
function tracked(string $dir): array {
    $list = shell_exec('git -C ' . escapeshellarg($dir) . ' ls-files -z 2>' . (PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null'));
    return is_string($list) ? array_values(array_filter(explode("\0", $list), static fn(string $p): bool => $p !== '')) : [];
}

/** A path with its "." and ".." parts resolved; null when it leaves the root. */
function normalize(string $path): ?string {
    $parts = [];
    foreach (explode('/', str_replace('\\', '/', $path)) as $part) {
        if ($part === '' || $part === '.') {
            continue;
        }
        if ($part === '..') {
            if ($parts === []) {
                return null;
            }
            array_pop($parts);
            continue;
        }
        $parts[] = $part;
    }
    return implode('/', $parts);
}

/** A markdown file whose links to other files are checked: the specification, the rules and the files of the repositories. */
function linked(string $path): bool {
    return preg_match('~\.md$~', $path) === 1 && preg_match('~^(docs|notes|references|plans|graphify-out|\.claude)/|(^|/)(SKILL\.md$|references/)~', $path) !== 1;
}

/**
 * The knowledge graph with the specification tied to the code. graphify does not read "spec:" comments, so its graph
 * has no edge between brief/ and the code: here every referred section becomes a node (with the sections above it up
 * to the file), and an edge "specifies" leads from it to the code node the comment belongs to — the declaration right
 * after a docblock, else the nearest node above the comment. A repeated run replaces what the previous one added.
 *
 * @param array<string, mixed> $graph graph.json of graphify (node-link form)
 * @param array<string, list<string>> $uses "file#anchor" => "path:line" places
 * @param callable(string): (array<string, array{level: int, line: int, title: string, size: int}>|null) $sectionsOf
 * @param callable(string): ?string $read the text of a file by its path from the root
 * @return array{0: array<string, mixed>, 1: array{int, int, int}} the graph; sections, edges from code, places without a node
 */
function specGraph(array $graph, array $uses, callable $sectionsOf, callable $read): array {
    $origin = 'spec-links';
    $graph['nodes'] = array_values(array_filter($graph['nodes'], static fn(array $n): bool => ($n['_origin'] ?? '') !== $origin));
    $graph['links'] = array_values(array_filter($graph['links'], static fn(array $e): bool => ($e['_origin'] ?? '') !== $origin));

    /** @var array<string, list<array{int, string}>> $byFile */
    $byFile = [];
    $community = [];
    $documentOf = [];
    foreach ($graph['nodes'] as $node) {
        $community[$node['id']] = $node['community'] ?? null;
        $source = $node['source_file'] ?? null;
        if (!is_string($source)) {
            continue;
        }
        $line = preg_match('~^L(\d+)~', (string) ($node['source_location'] ?? ''), $m) === 1 ? (int) $m[1] : 0;
        $byFile[$source][] = [$line, (string) $node['id']];
        if (($node['file_type'] ?? '') === 'document' && (!isset($documentOf[$source]) || $line < $documentOf[$source][0])) {
            $documentOf[$source] = [$line, (string) $node['id']];
        }
    }
    foreach ($byFile as &$list) {
        usort($list, static fn(array $a, array $b): int => $a[0] <=> $b[0]);
    }
    unset($list);

    $texts = [];
    $at = static function (string $path, int $line) use (&$byFile, &$texts, $read): ?string {
        $before = null;
        $after = null;
        foreach ($byFile[$path] ?? [] as [$start, $id]) {
            if ($start <= $line) {
                $before = $id;
            } else {
                $after = [$start, $id];
                break;
            }
        }
        if ($after !== null) {
            $texts[$path] ??= preg_split('~\R~u', $read($path) ?? '') ?: [];
            $gap = array_slice($texts[$path], $line, max(0, $after[0] - $line - 1));
            $docblock = array_filter($gap, static fn(string $l): bool => preg_match('~^\s*(\*|/\*|//|#|$)~', $l) !== 1) === [];
            if ($docblock || $before === null) {
                return $after[1];
            }
        }
        return $before;
    };
    $sectionId = static fn(string $file, string $anchor): string => 'spec_' . trim((string) preg_replace('~[^\p{L}\p{N}]+~u', '_', mb_strtolower($file . '#' . $anchor)), '_');

    $nodes = [];
    $edges = [];
    $specifies = 0;
    $missed = 0;
    ksort($uses);
    foreach ($uses as $key => $places) {
        [$file, $anchor] = explode('#', $key, 2);
        $targets = [];
        foreach ($places as $place) {
            $colon = (int) strrpos($place, ':');
            $id = $at(substr($place, 0, $colon), (int) substr($place, $colon + 1));
            if ($id === null) {
                $missed++;
            } else {
                $targets[$id] ??= $place;
            }
        }
        if ($targets === []) {
            continue;
        }
        $sections = $sectionsOf($file) ?? [];
        $leaf = $sectionId($file, $anchor);
        foreach ($targets as $id => $place) {
            $colon = (int) strrpos($place, ':');
            $edges[] = [
                'relation' => 'specifies', 'confidence' => 'EXTRACTED', 'confidence_score' => 1.0,
                'source_file' => substr($place, 0, $colon), 'source_location' => 'L' . substr($place, $colon + 1),
                'weight' => 1.0, '_origin' => $origin, 'source' => $leaf, 'target' => $id,
            ];
            $specifies++;
        }
        // The section and the sections above it, each tied to its parent; the top one to the file's document node.
        $slug = $anchor;
        $child = null;
        $seed = $community[array_key_first($targets)] ?? null;
        while ($slug !== null && isset($sections[$slug])) {
            $id = $sectionId($file, $slug);
            $title = trim((string) preg_replace('~`([^`]*)`~u', '$1', $sections[$slug]['title']));
            // graphify merges nodes with the same label: "Решения" is a heading of many files, so the label names the file,
            // and a heading repeated within one file is told by its anchor
            $repeated = count(array_filter($sections, static fn(array $s): bool => $s['title'] === $sections[$slug]['title'])) > 1;
            $label = $repeated ? $file . '#' . $slug : $file . ' › ' . $title;
            $nodes[$id] ??= [
                'id' => $id, 'label' => $label, 'norm_label' => mb_strtolower($label), 'file_type' => 'document',
                'source_file' => $file, 'source_location' => 'L' . $sections[$slug]['line'], '_origin' => $origin,
                'community' => $seed,
            ];
            if ($child !== null) {
                $edges[$id . '>' . $child] = [
                    'relation' => 'contains', 'confidence' => 'EXTRACTED', 'confidence_score' => 1.0, 'source_file' => $file,
                    'source_location' => 'L' . $sections[$slug]['line'], 'weight' => 1.0, '_origin' => $origin,
                    'source' => $id, 'target' => $child,
                ];
            }
            $parent = null;
            foreach ($sections as $other => $section) {
                if ($section['line'] < $sections[$slug]['line'] && $section['level'] < $sections[$slug]['level']) {
                    $parent = $other;
                }
            }
            if ($parent === null && isset($documentOf[$file]) && $documentOf[$file][1] !== $id) {
                $edges[$documentOf[$file][1] . '>' . $id] = [
                    'relation' => 'contains', 'confidence' => 'EXTRACTED', 'confidence_score' => 1.0, 'source_file' => $file,
                    'source_location' => 'L' . $sections[$slug]['line'], 'weight' => 1.0, '_origin' => $origin,
                    'source' => $documentOf[$file][1], 'target' => $id,
                ];
            }
            $child = $id;
            $slug = $parent;
        }
    }
    array_push($graph['nodes'], ...array_values($nodes));
    array_push($graph['links'], ...array_values($edges));
    return [$graph, [count($nodes), $specifies, $missed]];
}

$mode = $argv[1] ?? '';
$argument = $argv[2] ?? '';

$repos = [''];
/** @var list<string> $absent submodules not checked out here: a link into one is not judged */
$absent = ['references/'];
$modules = shell_exec('git -C ' . escapeshellarg($root) . ' config --file .gitmodules --get-regexp path');
foreach (preg_split('~\R~u', is_string($modules) ? $modules : '') ?: [] as $line) {
    $path = trim((string) preg_replace('~^\S+\s+~', '', $line));
    if ($path === '' || str_starts_with($path, 'references/')) {
        continue;
    }
    if (file_exists($root . '/' . $path . '/.git')) {
        $repos[] = $path;
    } else {
        $absent[] = $path . '/';
    }
}
$unjudged = static function (string $target) use ($absent): bool {
    foreach ($absent as $module) {
        if (str_starts_with($target, $module)) {
            return true;
        }
    }
    return false;
};

/** @var array<string, array<string, array{level: int, line: int, title: string, size: int}>|null> $cache */
$cache = [];
$sectionsOf = static function (string $target) use (&$cache, $root): ?array {
    if (!array_key_exists($target, $cache)) {
        $markdown = is_file($root . '/' . $target) ? @file_get_contents($root . '/' . $target) : false;
        $cache[$target] = is_string($markdown) ? sections($markdown) : null;
    }
    return $cache[$target];
};

$broken = [];
$count = 0;
$links = 0;
/** @var array<string, list<string>> $uses "file#anchor" => places */
$uses = [];
foreach ($repos as $repo) {
    $base = $repo === '' ? $root : $root . '/' . $repo;
    foreach (tracked($base) as $file) {
        $path = $repo === '' ? $file : $repo . '/' . $file;
        if (str_starts_with($path, 'references/') || preg_match('~\.(php|sql|js|mjs|ts|py|md|yml|yaml|sh|json|neon|xml)$|Dockerfile$~', $path) !== 1) {
            continue;
        }
        if (is_dir($root . '/' . $path) || preg_match('~\.(md)$~', $path) === 1 && str_starts_with($path, 'docs/')) {
            continue;
        }
        $text = @file_get_contents($root . '/' . $path);
        if (!is_string($text)) {
            continue;
        }
        $markdown = linked($path);
        if (!$markdown && !str_contains($text, 'spec:')) {
            continue;
        }
        $fenced = false;
        foreach (preg_split('~\R~u', $text) ?: [] as $number => $line) {
            if (preg_match_all('~spec:\s+([\w./<>-]+\.md)#([^\s`\'")\],;]+)~u', $line, $all, PREG_SET_ORDER) !== 0) {
                foreach ($all as [, $target, $anchor]) {
                    if (str_contains($target, '<') || $anchor === '…' || $unjudged($target)) {
                        continue; // a pattern in the rules, not a link
                    }
                    $count++;
                    $anchor = mb_strtolower(rtrim($anchor, '.:'));
                    $known = $sectionsOf($target);
                    if ($known === null) {
                        $broken[] = sprintf('%s:%d: no file %s', $path, $number + 1, $target);
                    } elseif (!isset($known[$anchor])) {
                        $broken[] = sprintf('%s:%d: no heading %s#%s', $path, $number + 1, $target, $anchor);
                    } else {
                        $uses[$target . '#' . $anchor][] = $path . ':' . ($number + 1);
                    }
                }
            }
            if (!$markdown) {
                continue;
            }
            if (preg_match('/^\s*(```|~~~)/', $line) === 1) {
                $fenced = !$fenced;
                continue;
            }
            if ($fenced) {
                continue;
            }
            $plain = preg_replace('~`[^`]*`~u', '', $line) ?? $line;
            if (preg_match_all('~\]\(([^)\s]+)\)~u', $plain, $all, PREG_SET_ORDER) === 0) {
                continue;
            }
            foreach ($all as [, $url]) {
                if (preg_match('~^([a-z][a-z0-9+.-]*:|//|<)~i', $url) === 1) {
                    continue;
                }
                [$to, $anchor] = array_pad(explode('#', $url, 2), 2, '');
                $target = $to === '' ? $path : normalize(dirname($path) . '/' . rawurldecode($to));
                if ($target === null || $unjudged($target . '/') || $unjudged($target)) {
                    continue;
                }
                $links++;
                if (!file_exists($root . '/' . $target)) {
                    $broken[] = sprintf('%s:%d: no file %s (link %s)', $path, $number + 1, $target, $url);
                    continue;
                }
                if ($anchor === '' || preg_match('~\.md$~', $target) !== 1) {
                    continue;
                }
                $known = $sectionsOf($target) ?? [];
                if (!isset($known[mb_strtolower(rawurldecode($anchor))])) {
                    $broken[] = sprintf('%s:%d: no heading %s#%s', $path, $number + 1, $target, $anchor);
                }
            }
        }
    }
}

if ($mode === '--where') {
    if ($argument === '') {
        fwrite(STDERR, "usage: php bin/spec-links.php --where <anchor | file#anchor | file>\n");
        exit(2);
    }
    $needle = mb_strtolower($argument);
    $found = 0;
    ksort($uses);
    foreach ($uses as $key => $places) {
        [$file, $anchor] = explode('#', $key, 2);
        if ($key !== $needle && $anchor !== ltrim($needle, '#') && $file !== $needle) {
            continue;
        }
        printf("%s (%d)\n", $key, count($places));
        foreach ($places as $place) {
            echo '  ', $place, "\n";
        }
        $found += count($places);
    }
    printf("%d places\n", $found);
    exit(0);
}

if ($mode === '--graph') {
    ini_set('memory_limit', '2G'); // the graph of the whole project is some 30 MB of JSON
    $file = $argument !== '' ? $argument : $root . '/graphify-out/graph.json';
    $graph = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
    if (!is_array($graph) || !is_array($graph['nodes'] ?? null) || !is_array($graph['links'] ?? null)) {
        fwrite(STDERR, "no graph at $file: build it with /graphify first\n");
        exit(2);
    }
    [$graph, $added] = specGraph($graph, $uses, $sectionsOf, static fn(string $path): ?string => is_file($root . '/' . $path) ? (string) file_get_contents($root . '/' . $path) : null);
    file_put_contents($file, json_encode($graph, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    printf("graph: %d spec sections, %d edges from code to them, %d spec links without a node in the graph\n", ...$added);
    exit(0);
}

/** @var list<array{string, int, int}> $coarse */
$coarse = [];
$limit = $mode === '--coarse' && ctype_digit($argument) ? (int) $argument : COARSE;
foreach ($uses as $key => $places) {
    [$file, $anchor] = explode('#', $key, 2);
    $size = ($sectionsOf($file) ?? [])[$anchor]['size'] ?? 0;
    if ($size > $limit) {
        $coarse[] = [$key, $size, count($places)];
    }
}
if ($mode === '--coarse') {
    usort($coarse, static fn(array $a, array $b): int => $b[2] <=> $a[2]);
    foreach ($coarse as [$key, $size, $n]) {
        printf("%4d links  %6d chars  %s\n", $n, $size, $key);
    }
    printf("%d links lead to %d sections over %d characters\n", array_sum(array_column($coarse, 2)), count($coarse), $limit);
    exit(0);
}

foreach ($broken as $line) {
    echo $line, "\n";
}
printf("spec links: %d checked, markdown links: %d checked, %d broken\n", $count, $links, count($broken));
printf("coarse: %d spec links lead to %d sections over %d characters (--coarse lists them)\n", array_sum(array_column($coarse, 2)), count($coarse), COARSE);
exit($broken === [] ? 0 : 1);
