-- The models this agent gives to the participants of A2A: grants to a participant or a role (a provider whole or one
-- model), aliases, limits for a period, the counters of a period with the reserve of calls going on, a row per call.
-- The text of the requests and answers of others is not kept.
-- spec: brief/network.md#предоставление-и-пределы

CREATE TABLE peer_model_grants (
    id bigserial PRIMARY KEY,
    principal_id bigint REFERENCES principals (id) ON DELETE CASCADE,
    role text,
    provider text NOT NULL,
    -- null: the provider whole, its catalog at the moment of the question
    model text,
    created_by bigint REFERENCES principals (id) ON DELETE SET NULL,
    created_at timestamptz NOT NULL DEFAULT now(),
    CHECK ((principal_id IS NULL) <> (role IS NULL))
);
CREATE UNIQUE INDEX peer_model_grants_one ON peer_model_grants (coalesce(principal_id, 0), coalesce(role, ''), provider, coalesce(model, ''));

CREATE TABLE peer_model_aliases (
    -- the model here: provider:model
    ref text PRIMARY KEY,
    alias text NOT NULL UNIQUE
);

CREATE TABLE peer_model_limits (
    id bigserial PRIMARY KEY,
    principal_id bigint REFERENCES principals (id) ON DELETE CASCADE,
    role text,
    usd numeric(14, 8) CHECK (usd >= 0),
    tokens bigint CHECK (tokens >= 0),
    period text NOT NULL DEFAULT 'day' CHECK (period IN ('day', 'week', 'month')),
    CHECK ((principal_id IS NULL) <> (role IS NULL))
);
CREATE UNIQUE INDEX peer_model_limits_one ON peer_model_limits (coalesce(principal_id, 0), coalesce(role, ''));

CREATE TABLE peer_model_usage (
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    period_start timestamptz NOT NULL,
    tokens bigint NOT NULL DEFAULT 0,
    usd numeric(14, 8) NOT NULL DEFAULT 0,
    reserved_tokens bigint NOT NULL DEFAULT 0,
    reserved_usd numeric(14, 8) NOT NULL DEFAULT 0,
    -- the owner was told once in the period that the limit is used up
    limit_told boolean NOT NULL DEFAULT false,
    PRIMARY KEY (principal_id, period_start)
);

CREATE TABLE peer_model_calls (
    id bigserial PRIMARY KEY,
    principal_id bigint NOT NULL REFERENCES principals (id) ON DELETE CASCADE,
    -- the key of a repeat, in the area of the participant
    call_key text NOT NULL,
    -- the model here: provider:model
    ref text NOT NULL,
    -- the name the receiver called it by
    served_as text NOT NULL,
    kind text NOT NULL,
    state text NOT NULL,
    input_tokens bigint NOT NULL DEFAULT 0,
    output_tokens bigint NOT NULL DEFAULT 0,
    usd numeric(14, 8) NOT NULL DEFAULT 0,
    paid text NOT NULL DEFAULT 'key' CHECK (paid IN ('key', 'none')),
    error_kind text,
    -- the period the reserve was made in: the fact goes there, even after midnight
    period_start timestamptz,
    reserved_tokens bigint NOT NULL DEFAULT 0,
    reserved_usd numeric(14, 8) NOT NULL DEFAULT 0,
    started_at timestamptz NOT NULL DEFAULT now(),
    finished_at timestamptz,
    UNIQUE (principal_id, call_key)
);
CREATE INDEX peer_model_calls_open ON peer_model_calls (started_at) WHERE finished_at IS NULL;
CREATE INDEX peer_model_calls_principal ON peer_model_calls (principal_id, started_at);
