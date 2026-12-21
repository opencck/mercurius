-- A job's own run options: the command that decides without the model whether a run starts (an empty output skips
-- it), the job's own ceiling of tokens a run (0 — the ceiling of every job), and the filter of a job run by a message
-- in its place (who writes and which words).
-- spec: brief/scheduler.md#проверка-перед-запуском-и-лимит-задания
-- spec: brief/scheduler.md#задание-по-сообщению
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS check_command text NOT NULL DEFAULT '';
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS token_budget integer NOT NULL DEFAULT 0;
ALTER TABLE jobs ADD COLUMN IF NOT EXISTS message_filter text NOT NULL DEFAULT '';
CREATE INDEX IF NOT EXISTS jobs_message_place ON jobs (messenger, chat_id, thread_id) WHERE schedule = 'message' AND status = 'active';
