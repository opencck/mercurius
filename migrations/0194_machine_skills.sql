-- The list of skills of a machine: one row per skill of a folder of the machine (the working folder or the folder of
-- a project on it), as the server read its SKILL.md. The folder is named by its kind, never by its path.
-- spec: brief/skills-mcp.md#раскрытие-по-проводу
CREATE TABLE IF NOT EXISTS machine_skills (
    machine_id bigint NOT NULL REFERENCES machines (id) ON DELETE CASCADE,
    folder text NOT NULL,
    name text NOT NULL,
    description text NOT NULL DEFAULT '',
    hint text NOT NULL DEFAULT '',
    sha256 text NOT NULL DEFAULT '',
    size integer NOT NULL DEFAULT 0,
    files integer NOT NULL DEFAULT 0,
    state text NOT NULL DEFAULT 'ok',
    reason text NOT NULL DEFAULT '',
    seen_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (machine_id, folder, name)
);
