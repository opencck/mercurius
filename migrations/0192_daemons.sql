-- The daemons of the sandbox: long-lived processes of a context the application starts, watches and restarts.
-- spec: brief/agent-loop.md#службы-песочницы
CREATE TABLE IF NOT EXISTS daemons (
    id bigserial PRIMARY KEY,
    context text NOT NULL,
    name text NOT NULL,
    command text NOT NULL,
    cwd text NOT NULL DEFAULT '.',
    secrets text NOT NULL DEFAULT '{}',
    autostart boolean NOT NULL DEFAULT true,
    restart text NOT NULL DEFAULT 'always',
    wanted text NOT NULL DEFAULT 'running',
    state text NOT NULL DEFAULT 'stopped',
    failures integer NOT NULL DEFAULT 0,
    last_exit integer NULL,
    started_at timestamptz NULL,
    note text NOT NULL DEFAULT '',
    ports text NOT NULL DEFAULT '',
    created_by bigint NULL REFERENCES members (id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    UNIQUE (context, name)
);
