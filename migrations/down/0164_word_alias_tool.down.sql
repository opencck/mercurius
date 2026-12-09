-- The reverse of 0164_word_alias_tool.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh, before packages/memory/migrations/down/0163. Not applied by the migrator.
BEGIN;
UPDATE settings SET value = regexp_replace(value, '(^|,)word_alias(,|$)', '\1memory_alias\2', 'g')
WHERE key = 'AGENT_SUBAGENT_TOOLS' AND value ~ 'word_alias';
UPDATE grant_requests SET items = replace(items::text, '"word_alias"', '"memory_alias"')::jsonb WHERE items::text ~ '"word_alias"';
UPDATE project_policies SET policy = replace(policy::text, '"word_alias"', '"memory_alias"')::jsonb WHERE policy::text ~ '"word_alias"';
UPDATE roles SET policy = replace(policy::text, '"word_alias"', '"memory_alias"')::jsonb WHERE policy::text ~ '"word_alias"';
UPDATE member_policies SET policy = replace(policy::text, '"word_alias"', '"memory_alias"')::jsonb WHERE policy::text ~ '"word_alias"';
UPDATE approvals SET grant_key = regexp_replace(grant_key, '(^|\|)(tool|tool-grant):word_alias($|\|)', '\1\2:memory_alias\3', 'g'),
    tool = CASE tool WHEN 'word_alias' THEN 'memory_alias' ELSE tool END
WHERE status = 'pending' AND (grant_key ~ 'word_alias' OR tool = 'word_alias');
UPDATE approval_bans SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):word_alias($|\|)', '\1\2:memory_alias\3', 'g')
WHERE key ~ 'word_alias' AND key !~ '\*';
UPDATE approval_grants SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):word_alias($|\|)', '\1\2:memory_alias\3', 'g')
WHERE key ~ 'word_alias';
DELETE FROM schema_migrations WHERE version = 164;
COMMIT;
