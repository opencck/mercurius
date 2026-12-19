-- The windows of the client app of a member, the same on every device of the member: what each shows (its view, its
-- project, the tabs of its chats) and where it stands (the screen it was on and its place there in shares of that
-- screen). The console panes of a project are laid out per window: a layout belongs to a member, a project and a
-- window ('main' — the first window, as before).
-- spec: brief/client-app.md#окна-приложения
CREATE TABLE IF NOT EXISTS app_windows (
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    window_key text NOT NULL,
    data text NOT NULL,
    sort int NOT NULL DEFAULT 0,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (member_id, window_key)
);

ALTER TABLE app_layouts ADD COLUMN IF NOT EXISTS window_key text NOT NULL DEFAULT 'main';
ALTER TABLE app_layouts DROP CONSTRAINT IF EXISTS app_layouts_pkey;
ALTER TABLE app_layouts ADD PRIMARY KEY (member_id, project_key, window_key);
