-- A question a daemon asked a person in the place of its context: answered by a reply to its message, read by the
-- daemon when it asks again.
-- spec: brief/agent-loop.md#точка-входа-служб
CREATE TABLE IF NOT EXISTS daemon_questions (
    id bigserial PRIMARY KEY,
    daemon_id bigint NOT NULL REFERENCES daemons (id) ON DELETE CASCADE,
    messenger text NOT NULL,
    chat_id text NOT NULL,
    thread_id text NOT NULL DEFAULT '',
    message_id text NOT NULL DEFAULT '',
    text text NOT NULL,
    status text NOT NULL DEFAULT 'open',
    answer text NOT NULL DEFAULT '',
    answered_by bigint NULL REFERENCES members (id) ON DELETE SET NULL,
    deadline timestamptz NULL,
    created_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS daemon_questions_message ON daemon_questions (message_id) WHERE status = 'open';
