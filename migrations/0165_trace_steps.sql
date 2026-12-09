-- Observability as the glossary names it: a step of a trace lies in trace_steps, its payload points to it by step_id,
-- the schedule of the review of traces is TRACE_REVIEW_SCHEDULE. One migration in a transaction; the reverse one lies
-- in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#наблюдаемость-настройки-самоулучшение-в12
ALTER TABLE trace_spans RENAME TO trace_steps;
ALTER TABLE trace_payloads RENAME COLUMN span_id TO step_id;
ALTER TABLE trace_payloads RENAME CONSTRAINT trace_payloads_span_id_fkey TO trace_payloads_step_id_fkey;

-- the names of indexes, the sequence and the constraints follow the table
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S') AND c.relname ~ '^trace_spans_' LOOP
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, regexp_replace(r.name, '^trace_spans_', 'trace_steps_'));
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, regexp_replace(r.name, '^trace_spans_', 'trace_steps_'));
        END IF;
    END LOOP;
    FOR r IN SELECT con.conname AS name FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             WHERE cl.relname = 'trace_steps' AND con.contype NOT IN ('p', 'u') AND con.conname ~ '^trace_spans_' LOOP
        EXECUTE format('ALTER TABLE trace_steps RENAME CONSTRAINT %I TO %I', r.name, regexp_replace(r.name, '^trace_spans_', 'trace_steps_'));
    END LOOP;
END $$;

UPDATE settings SET key = 'TRACE_REVIEW_SCHEDULE' WHERE key = 'SELF_REVIEW_SCHEDULE'
    AND NOT EXISTS (SELECT 1 FROM settings WHERE key = 'TRACE_REVIEW_SCHEDULE');
