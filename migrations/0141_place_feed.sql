-- Лента мест: каждое сообщение чата или темы (людей, бота, агентов сети) для чтения агентами сети за выбранный ими
-- период. Текст — со скрытыми секретами; файл человека назван мессенджером, файл бота хранится копией.
-- spec: brief/network.md#чтение-мест-агентами

CREATE TABLE IF NOT EXISTS place_feed (
    id bigserial PRIMARY KEY,
    channel text NOT NULL,
    chat_id text NOT NULL,
    thread_id text NOT NULL DEFAULT '',
    message_id text NOT NULL,
    author text NOT NULL,
    name text NOT NULL DEFAULT '',
    text text NOT NULL DEFAULT '',
    reply_to text,
    files jsonb NOT NULL DEFAULT '[]',
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (channel, chat_id, message_id)
);

CREATE INDEX IF NOT EXISTS place_feed_place ON place_feed (channel, chat_id, thread_id, created_at, id);
CREATE INDEX IF NOT EXISTS place_feed_age ON place_feed (created_at);

CREATE TABLE IF NOT EXISTS place_feed_files (
    entry_id bigint NOT NULL REFERENCES place_feed (id) ON DELETE CASCADE,
    file_no integer NOT NULL,
    bytes bytea NOT NULL,
    PRIMARY KEY (entry_id, file_no)
);
