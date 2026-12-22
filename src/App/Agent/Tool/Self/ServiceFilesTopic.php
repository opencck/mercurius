<?php

declare(strict_types=1);

namespace OpenCCK\App\Agent\Tool\Self;

use OpenCCK\App\Mcp\McpEntry;
use OpenCCK\App\Mcp\McpFile;
use OpenCCK\App\Service\SettingsFile;
use OpenCCK\App\Skill\ImportedSkill;

use function Mercurius\I18n\t;

/**
 * The topic files of self_info: the files the application itself reads in the folders of people and projects, and an
 * example of each. The examples go through the code that reads the files, so they cannot tell another format.
 *
 * spec: brief/agent-loop.md#служебные-файлы
 */
final class ServiceFilesTopic {
    public static function text(): string {
        return sprintf(t('self.files'), self::mcp(), self::settings(), self::skill());
    }

    /** A server at an address with a key, a local one with a secret in its environment, and one switched off. */
    public static function mcp(): string {
        $entries = [];
        foreach ([
            'tracker' => ['url' => 'https://tracker.example/mcp', 'headers' => ['Authorization' => 'Bearer {TRACKER_TOKEN}']],
            'files' => ['command' => 'npx', 'args' => ['-y', '@example/files-mcp'], 'env' => ['FILES_API_KEY' => '{FILES_KEY}']],
            'old_server' => ['url' => 'https://old.example/mcp', 'disabled' => true],
        ] as $name => $entry) {
            $entries[$name] = McpEntry::fromArray($name, $entry);
        }
        return rtrim(McpFile::render($entries));
    }

    public static function settings(): string {
        $known = SettingsFile::known([
            'spinnerVerbs' => ['mode' => 'append', 'verbs' => ['Brewing tea']],
            'prefersReducedMotion' => false,
            'promptSuggestionEnabled' => true,
        ]);
        return json_encode($known, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
    }

    public static function skill(): string {
        return rtrim(ImportedSkill::fromFiles(['SKILL.md' => "---\nname: weekly-report\ndescription: Builds the weekly report. Use when a report for a week is asked for.\n---\n\n# Weekly report\n\n1. Read references/template.md.\n2. Run scripts/collect.sh and fill the template in.\n"], '', '')->skillMd());
    }
}
