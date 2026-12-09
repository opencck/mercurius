-- The work of the agent, as the glossary names it: a delegated run is a subagent (the pseudo-messenger, the kind of a
-- trace step, the settings and the tool of its report), the run that checks a part is the reviewer (the suffix of its
-- chat), a piece of a delegate_task call is a part (delegation_parts), an outgoing A2A task is a2a_outgoing_tasks, a
-- steering note is steering_notes. One migration in a transaction; the reverse one lies in migrations/down/ and is not
-- run by itself.
-- spec: brief/glossary.md#работа-запуски-задания-делегирование-в4
ALTER TABLE delegation_tasks RENAME TO delegation_parts;
ALTER TABLE delegation_parts RENAME COLUMN task TO part;
ALTER TABLE delegation_parts RENAME COLUMN verify_run_id TO review_run_id;
ALTER TABLE a2a_outgoing RENAME TO a2a_outgoing_tasks;
ALTER TABLE run_inbox RENAME TO steering_notes;

-- the names of indexes, sequences and constraints follow the tables
DO $$
DECLARE r record;
DECLARE renamed text;
BEGIN
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S')
               AND c.relname ~ '^(delegation_tasks|a2a_outgoing|run_inbox)' AND c.relname !~ '^a2a_outgoing_tasks' LOOP
        renamed := regexp_replace(regexp_replace(regexp_replace(r.name,
            '^delegation_tasks', 'delegation_parts'), '^a2a_outgoing', 'a2a_outgoing_tasks'), '^run_inbox', 'steering_notes');
        renamed := regexp_replace(renamed, 'verify_run', 'review_run', 'g');
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, renamed);
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, renamed);
        END IF;
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND con.conname ~ '^(delegation_tasks|a2a_outgoing|run_inbox)' AND con.conname !~ '^a2a_outgoing_tasks' LOOP
        renamed := regexp_replace(regexp_replace(regexp_replace(r.name,
            '^delegation_tasks', 'delegation_parts'), '^a2a_outgoing', 'a2a_outgoing_tasks'), '^run_inbox', 'steering_notes');
        renamed := regexp_replace(renamed, 'verify_run', 'review_run', 'g');
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, renamed);
    END LOOP;
END $$;

-- the subagent and the reviewer in stored values
UPDATE conversations SET chat_id = regexp_replace(chat_id, '-verify$', '-review') WHERE messenger = 'worker' AND chat_id ~ '-verify$';
UPDATE conversations SET messenger = 'subagent' WHERE messenger = 'worker';
ALTER TABLE trace_spans DROP CONSTRAINT IF EXISTS trace_spans_kind_check;
UPDATE trace_spans SET kind = 'subagent' WHERE kind = 'worker';
ALTER TABLE trace_spans ADD CONSTRAINT trace_spans_kind_check
    CHECK (kind IN ('run', 'model', 'tool', 'approval', 'compaction', 'classification', 'subagent'));

-- the tool of a subagent's report and the settings of subagents, in saved grants, bans, approvals and policies
UPDATE approval_grants SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):worker_report($|\|)', '\1\2:subagent_report\3', 'g')
WHERE key ~ 'worker_report';
UPDATE approval_bans SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):worker_report($|\|)', '\1\2:subagent_report\3', 'g')
WHERE key ~ 'worker_report' AND key !~ '\*';
UPDATE approvals SET grant_key = regexp_replace(grant_key, '(^|\|)(tool|tool-grant):worker_report($|\|)', '\1\2:subagent_report\3', 'g'),
    tool = CASE tool WHEN 'worker_report' THEN 'subagent_report' ELSE tool END
WHERE status = 'pending' AND (grant_key ~ 'worker_report' OR tool = 'worker_report');
UPDATE member_policies SET policy = replace(policy::text, '"worker_report"', '"subagent_report"')::jsonb WHERE policy::text ~ '"worker_report"';
UPDATE roles SET policy = replace(policy::text, '"worker_report"', '"subagent_report"')::jsonb WHERE policy::text ~ '"worker_report"';
UPDATE project_policies SET policy = replace(policy::text, '"worker_report"', '"subagent_report"')::jsonb WHERE policy::text ~ '"worker_report"';
UPDATE grant_requests SET items = replace(items::text, '"worker_report"', '"subagent_report"')::jsonb WHERE items::text ~ '"worker_report"';
UPDATE settings SET key = CASE key
        WHEN 'AGENT_WORKER_MAX_TURNS' THEN 'AGENT_SUBAGENT_MAX_TURNS'
        WHEN 'AGENT_WORKER_TOKEN_BUDGET' THEN 'AGENT_SUBAGENT_TOKEN_BUDGET'
        WHEN 'AGENT_WORKER_TOOLS' THEN 'AGENT_SUBAGENT_TOOLS'
        ELSE 'AGENT_MAX_SUBAGENTS_PER_RUN' END
WHERE key IN ('AGENT_WORKER_MAX_TURNS', 'AGENT_WORKER_TOKEN_BUDGET', 'AGENT_WORKER_TOOLS', 'AGENT_MAX_WORKERS_PER_RUN');
UPDATE settings SET value = regexp_replace(value, '(^|,)worker_report(,|$)', '\1subagent_report\2', 'g')
WHERE key = 'AGENT_SUBAGENT_TOOLS' AND value ~ 'worker_report';
UPDATE approval_grants SET key = regexp_replace(regexp_replace(key, 'settings:set:AGENT_WORKER_', 'settings:set:AGENT_SUBAGENT_', 'g'),
    'settings:set:AGENT_MAX_WORKERS_PER_RUN', 'settings:set:AGENT_MAX_SUBAGENTS_PER_RUN', 'g')
WHERE key ~ 'settings:set:AGENT_(WORKER_|MAX_WORKERS_PER_RUN)';
UPDATE approval_bans SET key = regexp_replace(regexp_replace(key, 'settings:set:AGENT_WORKER_', 'settings:set:AGENT_SUBAGENT_', 'g'),
    'settings:set:AGENT_MAX_WORKERS_PER_RUN', 'settings:set:AGENT_MAX_SUBAGENTS_PER_RUN', 'g')
WHERE key ~ 'settings:set:AGENT_(WORKER_|MAX_WORKERS_PER_RUN)';
