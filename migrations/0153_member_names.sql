-- The member in the names that the agent and its owner see: the preferences and the roles of members, the permission
-- over members, the tools members and set_member_policy in saved grants, bans, approvals and policies. The reverse one
-- lies in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#люди-и-роли-в1
ALTER TABLE participant_prefs RENAME TO member_prefs;
ALTER TABLE participant_roles RENAME TO roles;
ALTER INDEX IF EXISTS participant_prefs_pkey RENAME TO member_prefs_pkey;
ALTER INDEX IF EXISTS participant_roles_pkey RENAME TO roles_pkey;
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u') AND cl.relname IN ('member_prefs', 'roles')
               AND con.conname ~ '^participant_(prefs|roles)_' LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name,
            regexp_replace(r.name, '^participant_(prefs|roles)_', CASE r.tab WHEN 'roles' THEN 'roles_' ELSE 'member_prefs_' END));
    END LOOP;
END $$;

UPDATE roles SET permissions = array_replace(permissions, 'participants', 'members') WHERE 'participants' = ANY(permissions);

-- a key may stand alone or after the area it is limited to: "job:5|participant-policy:7"
UPDATE approval_grants SET key = regexp_replace(regexp_replace(regexp_replace(key,
    '(^|\|)participant-(role|policy):', '\1member-\2:', 'g'),
    '(^|\|)(tool|tool-grant):participants($|\|)', '\1\2:members\3', 'g'),
    '(^|\|)(tool|tool-grant):set_participant_policy($|\|)', '\1\2:set_member_policy\3', 'g')
WHERE key ~ 'participant';
UPDATE approval_bans SET key = regexp_replace(regexp_replace(regexp_replace(key,
    '(^|\|)participant-(role|policy):', '\1member-\2:', 'g'),
    '(^|\|)(tool|tool-grant):participants($|\|)', '\1\2:members\3', 'g'),
    '(^|\|)(tool|tool-grant):set_participant_policy($|\|)', '\1\2:set_member_policy\3', 'g')
WHERE key ~ 'participant' AND key !~ '\*';
UPDATE approvals SET
    grant_key = regexp_replace(regexp_replace(regexp_replace(grant_key,
        '(^|\|)participant-(role|policy):', '\1member-\2:', 'g'),
        '(^|\|)(tool|tool-grant):participants($|\|)', '\1\2:members\3', 'g'),
        '(^|\|)(tool|tool-grant):set_participant_policy($|\|)', '\1\2:set_member_policy\3', 'g'),
    tool = CASE tool WHEN 'participants' THEN 'members' WHEN 'set_participant_policy' THEN 'set_member_policy' ELSE tool END
WHERE status = 'pending' AND (grant_key ~ 'participant' OR tool IN ('participants', 'set_participant_policy'));

-- the lists of tools in the policies of members, roles and projects
UPDATE member_policies SET policy = replace(replace(policy::text, '"participants"', '"members"'), '"set_participant_policy"', '"set_member_policy"')::jsonb
WHERE policy::text ~ '"(participants|set_participant_policy)"';
UPDATE roles SET policy = replace(replace(policy::text, '"participants"', '"members"'), '"set_participant_policy"', '"set_member_policy"')::jsonb
WHERE policy::text ~ '"(participants|set_participant_policy)"';
UPDATE project_policies SET policy = replace(replace(policy::text, '"participants"', '"members"'), '"set_participant_policy"', '"set_member_policy"')::jsonb
WHERE policy::text ~ '"(participants|set_participant_policy)"';
UPDATE grant_requests SET items = replace(replace(items::text, '"participants"', '"members"'), '"set_participant_policy"', '"set_member_policy"')::jsonb
WHERE items::text ~ '"(participants|set_participant_policy)"';
