-- How long a tool call took by itself: the results of a turn are saved together, so the time between started_at and
-- finished_at is the time of the whole batch. NULL — the call did not run, or it is older than the column.
-- spec: brief/operations.md#шаги-и-хранение
ALTER TABLE tool_calls ADD COLUMN IF NOT EXISTS duration_ms integer;
