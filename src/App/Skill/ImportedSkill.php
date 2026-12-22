<?php

declare(strict_types=1);

namespace OpenCCK\App\Skill;

use InvalidArgumentException;
use OpenCCK\Domain\Skill\Skill;

use function Mercurius\I18n\t;

/**
 * An ordinary skill of another agent: SKILL.md (frontmatter with name and description, then the text) and the files
 * next to it — references/, scripts/, templates/, assets/ at any depth. Text and binary files are kept apart: the
 * check reads only text; a program (ELF, PE, Mach-O) is not kept.
 *
 * spec: brief/skills-mcp.md#принятые-скиллы-импорт — ordinary SKILL.md skills of other agents work here
 * ref: references/hermes-agent/tools/skills_hub_github.py@e96221fa:L190-L205 (_skip_bundle_file, _tree_members) —
 *      dotfiles, bytecode and __pycache__ never ship; a path leaving the skill rejects the bundle
 * ref: references/hermes-agent/tools/skills_hub_models.py@e96221fa:L44 (SkillBundle.files) — a bundle keeps bytes, so
 *      the images, fonts and documents a skill works with come with it
 * ref: references/hermes-agent/tools/skills_guard.py@e96221fa:L614-L615 — hermes caps 50 files, 256 KB a file, 5 MB in
 *      all; here no cap by default (a skill of 140 files was refused), the owner may cap the
 *      number of files with SKILL_MAX_FILES
 */
final class ImportedSkill {
    /** how much of a skill file the agent reads at once: a reading limit, not an import one */
    public const READ_BYTES = 256 * 1024;
    /** the description kept in SKILL.md; the index shows a shorter line (ref: docs/agentskills-specification.md — 1024) */
    private const FULL_DESCRIPTION = 1024;
    /** fields of the header this agent writes itself */
    private const OWN_FIELDS = ['name', 'description', 'source', 'revision'];
    /** the first bytes of programs: ELF, PE, Mach-O */
    private const PROGRAMS = ["\x7fELF", 'MZ', "\xcf\xfa\xed\xfe", "\xce\xfa\xed\xfe", "\xfe\xed\xfa\xcf", "\xfe\xed\xfa\xce", "\xca\xfe\xba\xbe"];

    /**
     * @param array<string, string> $files relative path => text, without SKILL.md
     * @param array<string, string> $assets relative path => bytes of the binary files
     * @param list<string> $skipped programs that were not kept
     * @param array<int, string> $header line of SKILL.md => text of the header fields that are not the agent's own
     */
    private function __construct(
        public readonly string $name,
        public readonly string $description,
        public readonly string $body,
        public readonly array $files,
        public readonly array $assets,
        public readonly array $skipped,
        public readonly string $source,
        public readonly string $revision,
        /** the line of SKILL.md where the body begins, header and blank lines counted: findings name file lines */
        public readonly int $bodyLine = 1,
        /** the line of SKILL.md that holds the description */
        public readonly int $descriptionLine = 1,
        public readonly string $fullDescription = '',
        public readonly array $header = [],
    ) {}

    /**
     * Every file of the skill but SKILL.md.
     *
     * @return array<string, string> path => bytes
     */
    public function all(): array {
        return $this->files + $this->assets;
    }

    /**
     * SKILL.md as it is written: the name, the whole description, where it came from, the other fields of its header
     * (what it needs, its license) and the text.
     */
    public function skillMd(string $source = '', string $revision = ''): string {
        $origin = $source === '' || preg_match('~[\r\n]~', $source . $revision) === 1 ? '' : 'source: ' . $source . "\nrevision: " . $revision . "\n";
        return "---\nname: " . $this->name . "\ndescription: " . $this->fullDescription . "\n" . $origin
            . ($this->header === [] ? '' : implode("\n", $this->header) . "\n") . "---\n\n" . $this->body . "\n";
    }

    /** Whether the bytes are not text for the model. */
    public static function binary(string $bytes): bool {
        return str_contains($bytes, "\0") || !mb_check_encoding($bytes, 'UTF-8');
    }

    /**
     * @param array<string, string> $raw path inside the skill directory => bytes
     * @param int $maxFiles the owner's cap on the number of files (SKILL_MAX_FILES); 0 — none
     * @throws InvalidArgumentException when it is not a skill or has more files than the cap
     */
    public static function fromFiles(array $raw, string $source, string $revision, int $maxFiles = 0): self {
        $files = [];
        $assets = [];
        $skipped = [];
        foreach ($raw as $path => $bytes) {
            $path = self::path(self::key($path));
            if ($path === null) {
                continue;
            }
            if (self::binary($bytes)) {
                foreach (self::PROGRAMS as $magic) {
                    if (str_starts_with($bytes, $magic)) {
                        $skipped[] = $path;
                        continue 2;
                    }
                }
                $assets[$path] = $bytes;
                continue;
            }
            $files[$path] = $bytes;
        }
        self::checkCount(count($files) + count($assets) + count($skipped), $maxFiles);
        $skill = $files['SKILL.md'] ?? null;
        if ($skill === null) {
            throw new InvalidArgumentException(t('skill.bundle.no_skill_md'));
        }
        unset($files['SKILL.md']);
        [$meta, $body] = self::frontmatter($skill);
        $name = strtolower(trim($meta['name'] ?? ''));
        if (preg_match(Skill::NAME_PATTERN, $name) !== 1) {
            throw new InvalidArgumentException(sprintf(t('skill.bundle.bad_name'), $name));
        }
        ksort($files);
        ksort($assets);
        sort($skipped);
        // spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — a finding names the line the owner sees
        $text = str_replace("\r\n", "\n", $skill);
        $trimmed = trim($body);
        $at = $trimmed === '' ? false : strpos($text, $trimmed);
        $bodyLine = $at === false ? 1 : substr_count(substr($text, 0, $at), "\n") + 1;
        $described = preg_match('/^description:/m', $text, $d, PREG_OFFSET_CAPTURE) === 1 ? substr_count(substr($text, 0, $d[0][1]), "\n") + 1 : 1;
        return new self($name, self::oneLine($meta['description'] ?? ''), $trimmed, $files, $assets, $skipped, $source, $revision, $bodyLine, $described, self::oneLine($meta['description'] ?? '', self::FULL_DESCRIPTION), self::others($text));
    }

    /**
     * The owner's cap on the number of files of a skill; 0 — none.
     *
     * spec: brief/skills-mcp.md#как-сделано-каталог-замок-и-проверка-скиллов — SKILL_MAX_FILES
     *
     * @throws InvalidArgumentException
     */
    public static function checkCount(int $files, int $maxFiles): void {
        if ($maxFiles > 0 && $files > $maxFiles) {
            throw new InvalidArgumentException(sprintf(t('skill.bundle.too_many'), $maxFiles));
        }
    }

    /**
     * Where an imported skill came from: the address it was imported by and the revision then; empty when not imported.
     *
     * spec: brief/skills-mcp.md#учёт-использования-журнал-правок-и-обновление-скиллов — the source and revision of an import, for /skill update
     *
     * @return array{source: string, revision: string}
     */
    public static function origin(string $skillMd): array {
        [$meta] = self::frontmatter($skillMd);
        return ['source' => $meta['source'] ?? '', 'revision' => $meta['revision'] ?? ''];
    }

    /**
     * The name, the one-line description and the text of a SKILL.md, for the index and for reading; `header` — the
     * fields of the header the name and the index do not carry: what the skill needs, the whole description when the
     * index cuts it.
     *
     * @return array{name: string, description: string, body: string, header: string}
     */
    public static function head(string $skillMd): array {
        [$meta, $body] = self::frontmatter($skillMd);
        $short = self::oneLine($meta['description'] ?? '');
        $full = self::oneLine($meta['description'] ?? '', self::FULL_DESCRIPTION);
        $header = self::others(str_replace("\r\n", "\n", $skillMd));
        return [
            'name' => strtolower(trim($meta['name'] ?? '')),
            'description' => $short,
            'body' => trim($body),
            'header' => implode("\n", $full === $short ? $header : ['description: ' . $full, ...$header]),
        ];
    }

    /**
     * The lines of the header that belong to fields the agent does not write itself, by their number in the file: what
     * a skill needs (compatibility, required_environment_variables, allowed-tools), its license, its metadata.
     *
     * ref: references/hermes-agent/tools/skills_tool.py@e96221fa:L634-L751 (skill_view) — hermes gives the model the
     *      requirements and the metadata with the text; here they are given as they are written
     *
     * @return array<int, string>
     */
    private static function others(string $text): array {
        if (preg_match('/\A---\n(.*?)\n---(?:\n|\z)/s', $text, $m) !== 1) {
            return [];
        }
        $out = [];
        $keep = false;
        foreach (explode("\n", $m[1]) as $i => $line) {
            if (preg_match('/^([A-Za-z_][\w-]*):/', $line, $k) === 1) {
                $keep = !in_array(strtolower($k[1]), self::OWN_FIELDS, true);
            }
            if ($keep && trim($line) !== '') {
                $out[$i + 2] = $line;
            }
        }
        return $out;
    }

    /** A clean relative path; null for what never ships (dotfiles, bytecode); an escape is refused. */
    private static function path(string $path): ?string {
        $path = str_replace('\\', '/', $path);
        if (str_starts_with($path, '/') || preg_match('~^[A-Za-z]:~', $path) === 1) {
            throw new InvalidArgumentException(sprintf(t('skill.bundle.bad_path'), $path));
        }
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                throw new InvalidArgumentException(sprintf(t('skill.bundle.bad_path'), $path));
            }
            if (str_starts_with($part, '.') || $part === '__pycache__') {
                return null;
            }
            $parts[] = $part;
        }
        $clean = implode('/', $parts);
        return $clean === '' || str_ends_with($clean, '.pyc') ? null : $clean;
    }

    /**
     * The YAML frontmatter as plain "key: value" lines (folded and quoted values included); the rest is the text.
     *
     * @return array{array<string, string>, string}
     */
    private static function frontmatter(string $text): array {
        $text = str_replace("\r\n", "\n", $text);
        if (preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', $text, $m) !== 1) {
            return [[], $text];
        }
        $meta = [];
        $key = null;
        foreach (explode("\n", $m[1]) as $line) {
            if (preg_match('/^([A-Za-z_][\w-]*):\s*(.*)$/', $line, $kv) === 1) {
                $key = strtolower($kv[1]);
                $value = trim($kv[2]);
                $meta[$key] = in_array($value, ['>', '|', '>-', '|-'], true) ? '' : trim($value, "\"'");
            } elseif ($key !== null && (str_starts_with($line, ' ') || str_starts_with($line, "\t"))) {
                $meta[$key] = trim($meta[$key] . ' ' . trim($line));
            }
        }
        return [$meta, $m[2]];
    }

    /** The description as one line, cut on a word: for the index, or whole with a longer limit. */
    private static function oneLine(string $text, int $max = Skill::DESCRIPTION_MAX): string {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space === false ? $cut : mb_substr($cut, 0, $space), ' ,.;:') . '…';
    }

    /** An array key as text: PHP turns a file named "1" into an integer key. */
    private static function key(int|string $key): string {
        return (string) $key;
    }
}
