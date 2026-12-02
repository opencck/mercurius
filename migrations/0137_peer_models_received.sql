-- The models neighbours give this agent, as each said at its last list: after a restart the provider of a neighbour
-- is known at once, unavailable until its connection is back. A call to a neighbour's model costs this agent nothing:
-- what it cost the neighbour is kept apart, with the status of the cost `peer`.
-- spec: brief/network.md#принимающая-сторона

CREATE TABLE peer_models (
    fingerprint text NOT NULL,
    provider text NOT NULL,
    id text NOT NULL,
    kind text NOT NULL,
    about jsonb NOT NULL,
    seen_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (fingerprint, id, kind)
);

ALTER TABLE llm_calls ADD COLUMN remote_usd numeric(14,8), ADD COLUMN remote_tokens bigint;

ALTER TABLE llm_calls DROP CONSTRAINT IF EXISTS llm_calls_cost_status_check;
ALTER TABLE llm_calls ADD CONSTRAINT llm_calls_cost_status_check CHECK (cost_status IN ('actual', 'estimated', 'unknown', 'peer'));
ALTER TABLE trace_spans DROP CONSTRAINT IF EXISTS trace_spans_cost_status_check;
ALTER TABLE trace_spans ADD CONSTRAINT trace_spans_cost_status_check CHECK (cost_status IN ('actual', 'estimated', 'unknown', 'peer'));
