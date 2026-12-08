-- The reverse of 0153_member_names.sql: run by hand (psql -f) before migrations/down/0151, after bin/backup.sh.
BEGIN;
UPDATE grant_requests SET items = replace(replace(items::text, '"members"', '"participants"'), '"set_member_policy"', '"set_participant_policy"')::jsonb
WHERE items::text ~ '"(members|set_member_policy)"';
UPDATE project_policies SET policy = replace(replace(policy::text, '"members"', '"participants"'), '"set_member_policy"', '"set_participant_policy"')::jsonb
WHERE policy::text ~ '"(members|set_member_policy)"';
UPDATE roles SET policy = replace(replace(policy::text, '"members"', '"participants"'), '"set_member_policy"', '"set_participant_policy"')::jsonb
WHERE policy::text ~ '"(members|set_member_policy)"';
UPDATE member_policies SET policy = replace(replace(policy::text, '"members"', '"participants"'), '"set_member_policy"', '"set_participant_policy"')::jsonb
WHERE policy::text ~ '"(members|set_member_policy)"';
UPDATE approval_bans SET key = regexp_replace(regexp_replace(regexp_replace(key,
    '(^|\|)member-(role|policy):', '\1participant-\2:', 'g'),
    '(^|\|)(tool|tool-grant):members($|\|)', '\1\2:participants\3', 'g'),
    '(^|\|)(tool|tool-grant):set_member_policy($|\|)', '\1\2:set_participant_policy\3', 'g')
WHERE key ~ 'member' AND key !~ '\*';
UPDATE approval_grants SET key = regexp_replace(regexp_replace(regexp_replace(key,
    '(^|\|)member-(role|policy):', '\1participant-\2:', 'g'),
    '(^|\|)(tool|tool-grant):members($|\|)', '\1\2:participants\3', 'g'),
    '(^|\|)(tool|tool-grant):set_member_policy($|\|)', '\1\2:set_participant_policy\3', 'g')
WHERE key ~ 'member';
UPDATE roles SET permissions = array_replace(permissions, 'members', 'participants') WHERE 'members' = ANY(permissions);
ALTER INDEX IF EXISTS roles_pkey RENAME TO participant_roles_pkey;
ALTER INDEX IF EXISTS member_prefs_pkey RENAME TO participant_prefs_pkey;
ALTER TABLE roles RENAME TO participant_roles;
ALTER TABLE member_prefs RENAME TO participant_prefs;
DELETE FROM schema_migrations WHERE version = 153;
COMMIT;
