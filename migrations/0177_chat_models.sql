-- The model an owner of the agent chose for a chat: its conversations are led by this model instead of the model of a
-- role. No row — the chat goes by the roles ("auto"). The key is the place of the chat, so the choice outlives /new.
-- spec: brief/models.md#модель-чата
CREATE TABLE IF NOT EXISTS chat_models (
    messenger text NOT NULL,
    chat_id text NOT NULL,
    thread_id text NOT NULL DEFAULT '',
    model text NOT NULL,
    set_by bigint REFERENCES members (id) ON DELETE SET NULL,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (messenger, chat_id, thread_id)
);
