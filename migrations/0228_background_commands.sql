-- Commands of the sandbox that go on after their call. The text of a command is not copied here: it is in the arguments of
-- its call.
-- spec: brief/agent-loop.md#фоновые-команды
CREATE TABLE background_commands (
    id bigserial PRIMARY KEY,
    -- whose work it is, as of daemons: member:N | project:N | global
    context text NOT NULL,
    holder bigint NOT NULL,
    member_id bigint NOT NULL REFERENCES members (id) ON DELETE CASCADE,
    conversation_id bigint NOT NULL REFERENCES conversations (id) ON DELETE CASCADE,
    run_id bigint REFERENCES runs (id) ON DELETE SET NULL,
    call_id text NOT NULL,
    key text NOT NULL UNIQUE,
    command_hash text NOT NULL,
    -- its end gives the agent a turn; false — the run has no conversation, the command ends with it
    wakes boolean NOT NULL,
    -- turns in a row begun by the end of a command, without a word of a person
    depth integer NOT NULL DEFAULT 0,
    -- running | ended | stopped | lost
    state text NOT NULL DEFAULT 'running',
    reason text NOT NULL DEFAULT '',
    exit_code integer,
    life_seconds integer NOT NULL,
    started_at timestamptz NOT NULL DEFAULT now(),
    ended_at timestamptz,
    result_path text,
    -- null — its end has not reached the agent
    delivered_at timestamptz,
    -- the run its end began
    delivered_run_id bigint
);
CREATE INDEX background_commands_running ON background_commands (context) WHERE state = 'running';
CREATE INDEX background_commands_waiting ON background_commands (id) WHERE delivered_at IS NULL;
CREATE INDEX background_commands_run ON background_commands (delivered_run_id);
