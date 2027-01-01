-- What the bot sent, by its message: a reply to a message whose text the messenger does not give back (a thread of
-- Slack, a reply Telegram sends without the text) is shown to the agent with the text it answers.
-- spec: brief/channels.md#ответ-на-сообщение-агента
CREATE TABLE IF NOT EXISTS sent_texts (
    messenger text NOT NULL,
    chat_id text NOT NULL,
    message_id text NOT NULL,
    text text NOT NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (messenger, chat_id, message_id)
);
CREATE INDEX IF NOT EXISTS sent_texts_created_at ON sent_texts (created_at);
