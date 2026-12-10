-- The history of the chats of the messenger ws (personal chats ws:p<number> and app chats ws:c<number>) for the
-- client app: messages of members and of the bot, the text whole, buttons and the names, types and sizes of files,
-- never their content. One row per chat and message id; pages go from the newest row.
-- spec: brief/client-app.md#протокол-клиентского-приложения
CREATE TABLE IF NOT EXISTS app_messages (
    id bigserial PRIMARY KEY,
    chat_id text NOT NULL,
    message_id text NOT NULL,
    author text NOT NULL CHECK (author IN ('person', 'bot')),
    member_id bigint NULL,
    name text NOT NULL,
    text text NOT NULL,
    reply_to text NULL,
    buttons jsonb NOT NULL DEFAULT '[]',
    files jsonb NOT NULL DEFAULT '[]',
    at timestamptz NOT NULL,
    edited_at timestamptz NULL,
    UNIQUE (chat_id, message_id)
);

CREATE INDEX IF NOT EXISTS app_messages_page ON app_messages (chat_id, id DESC);
