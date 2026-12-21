-- A question a job asked a person: where it went (the place of the job's report), what to do with the answer, until
-- when it waits and how it ended. A job has at most one open question; while it is open the job does not run.
-- spec: brief/scheduler.md#вопрос-задания
CREATE TABLE IF NOT EXISTS job_questions (
    id bigserial PRIMARY KEY,
    job_id bigint NOT NULL REFERENCES jobs (id) ON DELETE CASCADE,
    run_number integer NOT NULL,
    messenger text NOT NULL,
    chat_id text NOT NULL,
    thread_id text NOT NULL DEFAULT '',
    message_id text NOT NULL DEFAULT '',
    text text NOT NULL,
    then_text text NOT NULL DEFAULT '',
    run_after boolean NOT NULL DEFAULT false,
    deadline timestamptz NULL,
    status text NOT NULL DEFAULT 'open',
    answered_by bigint NULL REFERENCES members (id) ON DELETE SET NULL,
    answer text NOT NULL DEFAULT '',
    created_at timestamptz NOT NULL DEFAULT now(),
    closed_at timestamptz NULL
);
CREATE UNIQUE INDEX IF NOT EXISTS job_questions_one_open ON job_questions (job_id) WHERE status = 'open';
CREATE INDEX IF NOT EXISTS job_questions_place ON job_questions (chat_id, thread_id) WHERE status = 'open';
