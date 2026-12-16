-- The thinking effort chosen for a chat: the runs of its conversations go with this effort instead of the effort of
-- their role. No row — the chat goes by the roles ("auto"). The key is the place of the chat, so the choice outlives /new.
-- spec: brief/models.md#усилие-чата
CREATE TABLE IF NOT EXISTS chat_efforts (
    messenger text NOT NULL,
    chat_id text NOT NULL,
    thread_id text NOT NULL DEFAULT '',
    effort text NOT NULL,
    set_by bigint REFERENCES members (id) ON DELETE SET NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (messenger, chat_id, thread_id)
);
