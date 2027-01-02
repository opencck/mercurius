-- The compaction point chosen for a chat, and the share the agent moved it to while the value in force is "auto".
-- No row — the chat goes by its project, its member, the agent. The key is the place of the chat, as in chat_efforts.
-- spec: brief/agent-loop.md#точка-сжатия-чата
CREATE TABLE IF NOT EXISTS chat_compaction_points (
    messenger text NOT NULL,
    chat_id text NOT NULL,
    thread_id text NOT NULL DEFAULT '',
    point text CHECK (point IS NULL OR point ~ '^(auto|[1-9][0-9]?%|[1-9][0-9]{3,7})$'),
    set_by bigint REFERENCES members (id) ON DELETE SET NULL,
    moved_percent integer CHECK (moved_percent IS NULL OR moved_percent BETWEEN 1 AND 99),
    moved_reason text CHECK (moved_reason IS NULL OR char_length(moved_reason) <= 200),
    moved_run bigint,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (messenger, chat_id, thread_id),
    CHECK (point IS NOT NULL OR moved_percent IS NOT NULL)
);
