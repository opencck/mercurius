-- How many messages of the run the last prompt counted by the provider (prompt_anchor) covers: a run that goes on after
-- a card or a restart adds only what came after them. NULL - no count, or a run older than the column: its next request
-- is estimated by characters once.
-- spec: brief/agent-loop.md#опорный-замер
ALTER TABLE runs ADD COLUMN IF NOT EXISTS anchor_messages integer;
