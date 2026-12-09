-- The reverse of 0165_trace_steps.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
UPDATE settings SET key = 'SELF_REVIEW_SCHEDULE' WHERE key = 'TRACE_REVIEW_SCHEDULE'
    AND NOT EXISTS (SELECT 1 FROM settings WHERE key = 'SELF_REVIEW_SCHEDULE');
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT con.conname AS name FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             WHERE cl.relname = 'trace_steps' AND con.contype NOT IN ('p', 'u') AND con.conname ~ '^trace_steps_' LOOP
        EXECUTE format('ALTER TABLE trace_steps RENAME CONSTRAINT %I TO %I', r.name, regexp_replace(r.name, '^trace_steps_', 'trace_spans_'));
    END LOOP;
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S') AND c.relname ~ '^trace_steps_' LOOP
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, regexp_replace(r.name, '^trace_steps_', 'trace_spans_'));
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, regexp_replace(r.name, '^trace_steps_', 'trace_spans_'));
        END IF;
    END LOOP;
END $$;
ALTER TABLE trace_payloads RENAME CONSTRAINT trace_payloads_step_id_fkey TO trace_payloads_span_id_fkey;
ALTER TABLE trace_payloads RENAME COLUMN step_id TO span_id;
ALTER TABLE trace_steps RENAME TO trace_spans;
DELETE FROM schema_migrations WHERE version = 165;
COMMIT;
