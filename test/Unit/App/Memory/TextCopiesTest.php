<?php

declare(strict_types=1);

namespace OpenCCK\Test\Unit\App\Memory;

use PHPUnit\Framework\TestCase;

/**
 * A new column with the text of a conversation is a new place where a forgotten fact stays: it fails here until it is
 * cleaned or named as one that holds no such text.
 *
 * spec: brief/memory.md#забывание
 */
final class TextCopiesTest extends TestCase {
    /** table.column => what cleans it */
    private const CLEANED = [
        'messages.content' => 'TranscriptRepository::redact',
        'messages.compact_content' => 'TranscriptRepository::redact',
        'messages.tool_calls' => 'TranscriptRepository::redactCalls',
        'messages.words' => 'TranscriptRepository::redact',
        'steering_notes.words' => 'TranscriptRepository::redact',
        'steering_notes.content' => 'TranscriptRepository::redact',
        'steering_notes.own_text' => 'TranscriptRepository::redact',
        'conversations.summary' => 'ConversationRepository::redactSummaries',
        'tool_calls.arguments' => 'TranscriptRepository::redactCalls',
        'tool_calls.result_preview' => 'TranscriptRepository::redactPreviews',
        'memory_core.text' => 'MemoryStore::redactCore',
        'memory_rule_snapshots.rules' => 'MemoryRuleRepository::forgetText',
        'memory_rule_changes.before' => 'MemoryRuleRepository::forgetText',
        'memory_rule_changes.after' => 'MemoryRuleRepository::forgetText',
        'memory_forgetting.wordings' => 'MemoryStore::forgettingDone, forgettingDrop',
        'conversations.summary_message' => 'ConversationRepository::redactSummaries',
    ];
    /** table.column => why nothing cleans it */
    private const LEFT = [
        'messages.view' => 'names of blocks, not their text',
        'change_notices.kind' => 'a name of the code',
        'change_notices.told' => 'names and prints: no text of a conversation',
        'messages.role' => 'a name of the code',
        'messages.external_message_id' => 'a number',
        'messages.tool_call_id' => 'a number',
        'messages.reasoning' => 'the history of the conversation itself: the spec says that forgetting does not reach it',
        'steering_notes.external_message_id' => 'a number',
        'steering_notes.kind' => 'a name of the code',
        'steering_notes.outside_source' => 'a name of a source',
        'tool_calls.call_id' => 'a number',
        'tool_calls.name' => 'a name of a tool',
        'tool_calls.result_path' => 'a path: the file of a long result lies in the folder of the person and goes by its own term',
        'tool_calls.danger' => 'a name of the code',
        'tool_calls.status' => 'a name of the code',
        'memory_core.section' => 'a name of the code',
        'memory_rule_snapshots.file' => 'a path',
        'memory_rule_changes.path' => 'a path',
        'memory_rule_changes.kind' => 'a name of the code',
        'memory_forgetting.scope' => 'a name of a place',
        'memory_forgetting.steps' => 'names of steps',
        'memory_forgetting.why' => 'a name of the code',
        'conversations.channel' => 'a name of the code',
        'conversations.chat_id' => 'a number',
        'conversations.thread_id' => 'a number',
        'conversations.model' => 'a name of a model',
        'conversations.context' => 'a name of a place',
        'conversations.pending_outside' => 'names of sources',
        'conversations.system_prompt' => 'fixed when the conversation opens: the change reaches it with /new',
    ];

    public function testEveryColumnWithTheTextOfAConversationIsCleaned(): void {
        $columns = [];
        $files = [];
        foreach ([dirname(__DIR__, 4) . '/migrations', \Mercurius\Memory\Migrations::directory()] as $folder) {
            $found = glob($folder . '/*.sql');
            $files = [...$files, ...($found === false ? [] : $found)];
        }
        foreach ($files as $file) {
            $sql = preg_replace('~--.*$~m', '', (string) file_get_contents($file)) ?? '';
            preg_match_all('~(?:CREATE TABLE|ALTER TABLE)(?: IF (?:NOT )?EXISTS)?\s+(conversations|messages|steering_notes|run_inbox|change_notices|tool_calls|memory_core|memory_rule_snapshots|memory_rule_changes|memory_forgetting)\b(.*?);~is', $sql, $tables, PREG_SET_ORDER); // glossary: old name
            foreach ($tables as $table) {
                preg_match_all('~(?:^|,|\(|COLUMN(?: IF NOT EXISTS)?)\s*(\w+)\s+(?:text|jsonb|varchar)\b~im', $table[2], $found);
                foreach ($found[1] as $column) {
                    $columns[] = ($table[1] === 'run_inbox' ? 'steering_notes' : $table[1]) . '.' . $column; // glossary: old name
                }
            }
        }

        self::assertContains('conversations.summary_message', $columns, 'the migrations are read');
        self::assertSame([], array_values(array_diff(array_unique($columns), array_keys(self::CLEANED), array_keys(self::LEFT))), 'clean it in FactForgetting or say why not');
    }
}
