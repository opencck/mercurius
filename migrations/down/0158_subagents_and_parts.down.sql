-- The reverse of 0158_subagents_and_parts.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh. Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
UPDATE approval_bans SET key = regexp_replace(regexp_replace(key, 'settings:set:AGENT_SUBAGENT_', 'settings:set:AGENT_WORKER_', 'g'),
    'settings:set:AGENT_MAX_SUBAGENTS_PER_RUN', 'settings:set:AGENT_MAX_WORKERS_PER_RUN', 'g')
WHERE key ~ 'settings:set:AGENT_(SUBAGENT_|MAX_SUBAGENTS_PER_RUN)';
UPDATE approval_grants SET key = regexp_replace(regexp_replace(key, 'settings:set:AGENT_SUBAGENT_', 'settings:set:AGENT_WORKER_', 'g'),
    'settings:set:AGENT_MAX_SUBAGENTS_PER_RUN', 'settings:set:AGENT_MAX_WORKERS_PER_RUN', 'g')
WHERE key ~ 'settings:set:AGENT_(SUBAGENT_|MAX_SUBAGENTS_PER_RUN)';
UPDATE settings SET value = regexp_replace(value, '(^|,)subagent_report(,|$)', '\1worker_report\2', 'g')
WHERE key = 'AGENT_SUBAGENT_TOOLS' AND value ~ 'subagent_report';
UPDATE settings SET key = CASE key
        WHEN 'AGENT_SUBAGENT_MAX_TURNS' THEN 'AGENT_WORKER_MAX_TURNS'
        WHEN 'AGENT_SUBAGENT_TOKEN_BUDGET' THEN 'AGENT_WORKER_TOKEN_BUDGET'
        WHEN 'AGENT_SUBAGENT_TOOLS' THEN 'AGENT_WORKER_TOOLS'
        ELSE 'AGENT_MAX_WORKERS_PER_RUN' END
WHERE key IN ('AGENT_SUBAGENT_MAX_TURNS', 'AGENT_SUBAGENT_TOKEN_BUDGET', 'AGENT_SUBAGENT_TOOLS', 'AGENT_MAX_SUBAGENTS_PER_RUN');
UPDATE grant_requests SET items = replace(items::text, '"subagent_report"', '"worker_report"')::jsonb WHERE items::text ~ '"subagent_report"';
UPDATE project_policies SET policy = replace(policy::text, '"subagent_report"', '"worker_report"')::jsonb WHERE policy::text ~ '"subagent_report"';
UPDATE roles SET policy = replace(policy::text, '"subagent_report"', '"worker_report"')::jsonb WHERE policy::text ~ '"subagent_report"';
UPDATE member_policies SET policy = replace(policy::text, '"subagent_report"', '"worker_report"')::jsonb WHERE policy::text ~ '"subagent_report"';
UPDATE approvals SET grant_key = regexp_replace(grant_key, '(^|\|)(tool|tool-grant):subagent_report($|\|)', '\1\2:worker_report\3', 'g'),
    tool = CASE tool WHEN 'subagent_report' THEN 'worker_report' ELSE tool END
WHERE status = 'pending' AND (grant_key ~ 'subagent_report' OR tool = 'subagent_report');
UPDATE approval_bans SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):subagent_report($|\|)', '\1\2:worker_report\3', 'g')
WHERE key ~ 'subagent_report' AND key !~ '\*';
UPDATE approval_grants SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):subagent_report($|\|)', '\1\2:worker_report\3', 'g')
WHERE key ~ 'subagent_report';

ALTER TABLE trace_spans DROP CONSTRAINT IF EXISTS trace_spans_kind_check;
UPDATE trace_spans SET kind = 'worker' WHERE kind = 'subagent';
ALTER TABLE trace_spans ADD CONSTRAINT trace_spans_kind_check
    CHECK (kind IN ('run', 'model', 'tool', 'approval', 'compaction', 'classification', 'worker'));
UPDATE conversations SET messenger = 'worker' WHERE messenger = 'subagent';
UPDATE conversations SET chat_id = regexp_replace(chat_id, '-review$', '-verify') WHERE messenger = 'worker' AND chat_id ~ '-review$';

DO $$
DECLARE r record;
DECLARE renamed text;
BEGIN
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND con.conname ~ '^(delegation_parts|a2a_outgoing_tasks|steering_notes)' LOOP
        renamed := regexp_replace(regexp_replace(regexp_replace(r.name,
            '^delegation_parts', 'delegation_tasks'), '^a2a_outgoing_tasks', 'a2a_outgoing'), '^steering_notes', 'run_inbox');
        renamed := regexp_replace(renamed, 'review_run', 'verify_run', 'g');
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, renamed);
    END LOOP;
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S')
               AND c.relname ~ '^(delegation_parts|a2a_outgoing_tasks|steering_notes)' LOOP
        renamed := regexp_replace(regexp_replace(regexp_replace(r.name,
            '^delegation_parts', 'delegation_tasks'), '^a2a_outgoing_tasks', 'a2a_outgoing'), '^steering_notes', 'run_inbox');
        renamed := regexp_replace(renamed, 'review_run', 'verify_run', 'g');
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, renamed);
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, renamed);
        END IF;
    END LOOP;
END $$;

ALTER TABLE steering_notes RENAME TO run_inbox;
ALTER TABLE a2a_outgoing_tasks RENAME TO a2a_outgoing;
ALTER TABLE delegation_parts RENAME COLUMN review_run_id TO verify_run_id;
ALTER TABLE delegation_parts RENAME COLUMN part TO task;
ALTER TABLE delegation_parts RENAME TO delegation_tasks;
DELETE FROM schema_migrations WHERE version = 158;
COMMIT;
