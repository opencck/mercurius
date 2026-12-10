-- The app chats (ws:c<number>) and the members of shared chats. A private chat has one member, its creator, and may lie
-- in a project; a shared chat lies in a project, so deleting the project deletes its chats. The time of the last
-- message orders the list of chats.
-- spec: brief/client-app.md#чаты-клиентского-приложения
CREATE TABLE IF NOT EXISTS app_chats (
    id bigserial PRIMARY KEY,
    kind text NOT NULL CHECK (kind IN ('private', 'shared')),
    project_id bigint NULL REFERENCES projects (id) ON DELETE CASCADE,
    creator_id bigint NOT NULL REFERENCES members (id),
    title text NOT NULL,
    mention_only boolean NOT NULL DEFAULT false,
    archived_at timestamptz NULL,
    last_message_at timestamptz NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CONSTRAINT app_chats_shared_in_project CHECK (kind = 'private' OR project_id IS NOT NULL)
);

CREATE INDEX IF NOT EXISTS app_chats_creator ON app_chats (creator_id);
CREATE INDEX IF NOT EXISTS app_chats_project ON app_chats (project_id) WHERE project_id IS NOT NULL;

CREATE TABLE IF NOT EXISTS app_chat_members (
    chat_id bigint NOT NULL REFERENCES app_chats (id) ON DELETE CASCADE,
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    joined_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (chat_id, member_id)
);

CREATE INDEX IF NOT EXISTS app_chat_members_member ON app_chat_members (member_id);
