-- Whom the holder of a machine lets see its screen or hear its sound live for good, or never.
-- spec: brief/connections.md#живой-экран-и-звук
CREATE TABLE IF NOT EXISTS machine_watchers (
    machine_id bigint NOT NULL REFERENCES machines (id) ON DELETE CASCADE,
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    kind text NOT NULL CHECK (kind IN ('screen', 'audio')),
    decision text NOT NULL CHECK (decision IN ('always', 'never')),
    decided_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (machine_id, member_id, kind)
);
