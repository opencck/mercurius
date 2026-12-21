-- The log of job runs: each run with its outcome, the tokens it spent and its result, kept for a while, so a job sees
-- what the other jobs of its project did. And the jobs whose last result a job takes into its run.
-- spec: brief/scheduler.md#журнал-запусков-заданий
CREATE TABLE IF NOT EXISTS job_runs (
    id bigserial PRIMARY KEY,
    job_id bigint NOT NULL REFERENCES jobs (id) ON DELETE CASCADE,
    number integer NOT NULL,
    project_id bigint NULL,
    started_at timestamptz NOT NULL,
    finished_at timestamptz NOT NULL DEFAULT now(),
    outcome text NOT NULL,
    tokens integer NOT NULL DEFAULT 0,
    result text NOT NULL DEFAULT '',
    run_id bigint NULL,
    outside boolean NOT NULL DEFAULT false
);
CREATE INDEX IF NOT EXISTS job_runs_job ON job_runs (job_id, started_at DESC);
CREATE INDEX IF NOT EXISTS job_runs_project ON job_runs (project_id, started_at DESC) WHERE project_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS job_runs_started ON job_runs (started_at);

CREATE TABLE IF NOT EXISTS job_sources (
    job_id bigint NOT NULL REFERENCES jobs (id) ON DELETE CASCADE,
    source_id bigint NOT NULL REFERENCES jobs (id) ON DELETE CASCADE,
    PRIMARY KEY (job_id, source_id)
);
