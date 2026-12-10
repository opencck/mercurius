-- The layout of the console panes of a member in a project of the client app: one per member and project (project_key
-- 0 — chats without a project), the same on every device of the member. The server keeps it as an opaque text within
-- a bound and drops panes of chats the member no longer reads when it gives it back.
-- spec: brief/client-app.md#раскладка-панелей
CREATE TABLE IF NOT EXISTS app_layouts (
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    project_key bigint NOT NULL DEFAULT 0,
    schema int NOT NULL,
    layout text NOT NULL,
    version bigint NOT NULL DEFAULT 1,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (member_id, project_key)
);
