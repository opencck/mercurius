-- When each daily cleanup ran last: a work goes when a day has passed since its mark, not since the start of the agent.
-- spec: brief/operations.md#суточные-чистки
CREATE TABLE IF NOT EXISTS cleanup_marks (
    name text PRIMARY KEY,
    done_at timestamptz,
    tried_at timestamptz NOT NULL DEFAULT now(),
    error text
);
