-- The steps of a run are read by the run: a run of another messenger has no message of the app to find them by; the last
-- run of a chat that changed files is asked for by /diff.
-- spec: brief/client-app.md#подробности-шага
CREATE INDEX IF NOT EXISTS run_steps_run ON run_steps (run_id, id);
CREATE INDEX IF NOT EXISTS run_steps_chat ON run_steps (chat_id, id) WHERE detail IS NOT NULL;
