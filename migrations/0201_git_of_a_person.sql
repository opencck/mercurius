-- Whose name stands in a commit a person makes in the client app or asks the agent for, and by what a person gets into a
-- remote repository: the name of a secret of the vault or of an SSH key, never its value. Each member chooses for
-- themselves, by the context and the address.
-- spec: brief/client-app.md#действия-git-и-удалённые-репозитории
CREATE TABLE IF NOT EXISTS commit_authors (
    member_id integer PRIMARY KEY REFERENCES members (id) ON DELETE CASCADE,
    name text NOT NULL,
    mail text NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS git_accesses (
    member_id integer NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    context text NOT NULL,
    origin text NOT NULL,
    kind text NOT NULL CHECK (kind IN ('secret', 'key')),
    name text NOT NULL,
    username text NOT NULL DEFAULT '',
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (member_id, context, origin)
);
