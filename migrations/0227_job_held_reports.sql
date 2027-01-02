-- Reports of jobs that wait for the morning, for the next day's cap or for the messenger: a queue, where one cell was
-- overwritten by the next run. jobs.pending_report is not used any more.
-- spec: brief/scheduler.md#очередь-итогов
CREATE TABLE job_held_reports (
    id bigserial PRIMARY KEY,
    job_id bigint NOT NULL REFERENCES jobs (id) ON DELETE CASCADE,
    number integer NOT NULL,
    report text NOT NULL,
    -- quiet | cap | delivery
    reason text NOT NULL,
    note text NOT NULL DEFAULT '',
    held_at timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX job_held_reports_job ON job_held_reports (job_id, id);
INSERT INTO job_held_reports (job_id, number, report, reason) SELECT id, runs, pending_report, 'quiet' FROM jobs WHERE pending_report IS NOT NULL;
UPDATE jobs SET pending_report = NULL WHERE pending_report IS NOT NULL;
