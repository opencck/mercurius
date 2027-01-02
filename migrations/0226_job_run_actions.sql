-- What a run of a job did outside, written by code: the run may keep silent about it.
-- spec: brief/scheduler.md#молчание-задания
ALTER TABLE job_runs ADD COLUMN actions text NOT NULL DEFAULT '';
