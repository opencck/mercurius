-- The spend of an open conversation: the runs of it, and the calls it made outside a run.
-- spec: brief/client-app.md#расход-беседы
CREATE INDEX IF NOT EXISTS runs_by_conversation ON runs (conversation_id);
CREATE INDEX IF NOT EXISTS llm_calls_loose_by_conversation ON llm_calls (conversation_id) WHERE run_id IS NULL AND conversation_id IS NOT NULL;
