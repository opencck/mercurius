-- The effort of thinking the owner set for a role in a context — the common one of the owners, a project, or the
-- personal one of a member — over the settings of the roles.
-- spec: brief/models.md#усилие-мышления
CREATE TABLE reasoning_efforts (
    kind text NOT NULL CHECK (kind IN ('owners', 'project', 'principal')),
    ref_id bigint NOT NULL,
    role text NOT NULL CHECK (role IN ('cheap', 'main', 'strong')),
    effort text NOT NULL CHECK (effort IN ('none', 'minimal', 'low', 'medium', 'high', 'xhigh', 'max')),
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (kind, ref_id, role)
);

-- What a run decides its effort by at every request: the role it runs in, the effort the orchestrator gave its part,
-- and the context whose overrides apply ("owners", "project:12", "principal:7"; null — none).
ALTER TABLE runs ADD COLUMN role text;
ALTER TABLE runs ADD COLUMN reasoning_effort text;
ALTER TABLE runs ADD COLUMN effort_scope text;
