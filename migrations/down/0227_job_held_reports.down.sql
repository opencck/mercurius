-- The reverse of 0227_job_held_reports.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh. Not applied
-- by the migrator.
BEGIN;
UPDATE jobs SET pending_report = held.report FROM (SELECT DISTINCT ON (job_id) job_id, report FROM job_held_reports ORDER BY job_id, id DESC) held WHERE held.job_id = jobs.id;
DROP TABLE job_held_reports;
DELETE FROM schema_migrations WHERE version = 227;
COMMIT;
