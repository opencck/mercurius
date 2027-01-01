-- The message after which the history of a conversation begins for the model: it does not move with each new message,
-- only a compaction moves it. NULL - not pinned, the history is the last LLM_HISTORY_LIMIT messages.
-- spec: brief/agent-loop.md#начало-истории
ALTER TABLE conversations ADD COLUMN history_start bigint;
