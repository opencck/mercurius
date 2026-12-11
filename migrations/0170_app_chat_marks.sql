-- The marks of a member on the chats of the client app: read up to a time and pinned. One row per member and chat (an
-- app chat, the personal chat or a place of another messenger); a member keeps at most 1000 of them, 50 pinned. The
-- row goes with the chat and when the member leaves a shared chat. The index on the history counts the unread messages
-- of a chat after the mark without walking its whole history.
-- spec: brief/client-app.md#отметки-чатов
CREATE TABLE IF NOT EXISTS app_chat_marks (
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    chat varchar(80) NOT NULL,
    read_at timestamptz NULL,
    pinned boolean NOT NULL DEFAULT false,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (member_id, chat)
);

CREATE INDEX IF NOT EXISTS app_chat_marks_chat ON app_chat_marks (chat);
CREATE INDEX IF NOT EXISTS app_messages_unread ON app_messages (chat_id, at);
