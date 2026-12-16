-- The finished steps of runs in the chats of the client app: what the line of a step says, and what is kept behind it
-- (the changed lines of files, the beginning of what a command printed), with whose folder or machine it is about.
-- The message is the answer the steps led to; null until the answer is in the chat. The details go after 30 days.
-- spec: brief/client-app.md#подробности-шага
CREATE TABLE IF NOT EXISTS run_steps (
    id bigserial PRIMARY KEY,
    run_id bigint NOT NULL,
    call_id text NOT NULL,
    chat_id text NOT NULL,
    stream_id text NOT NULL,
    message_id text NULL,
    failed boolean NOT NULL,
    info jsonb NOT NULL,
    scope text NULL,
    detail jsonb NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);

CREATE INDEX IF NOT EXISTS run_steps_message ON run_steps (chat_id, message_id);
CREATE INDEX IF NOT EXISTS run_steps_waiting ON run_steps (run_id) WHERE message_id IS NULL;
CREATE INDEX IF NOT EXISTS run_steps_detail_age ON run_steps (created_at) WHERE detail IS NOT NULL;
