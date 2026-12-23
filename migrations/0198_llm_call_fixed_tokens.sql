-- The part of the prompt a compaction cannot shorten: the system prompt and the tools offered; null — not measured.
-- spec: brief/agent-loop.md#объём-беседы-и-порог-сжатия
ALTER TABLE llm_calls ADD COLUMN IF NOT EXISTS fixed_tokens integer;
