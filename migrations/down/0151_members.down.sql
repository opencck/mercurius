-- The reverse of 0151_members.sql: run by hand (psql -f) together with the code before it, after bin/backup.sh.
-- Not applied by the migrator: it reads only the .sql files of migrations/ itself.
-- spec: brief/glossary.md#люди-и-роли-в1
BEGIN;
UPDATE runs SET effort_scope = 'principal:' || substr(effort_scope, length('member:') + 1) WHERE effort_scope LIKE 'member:%';
ALTER TABLE reasoning_efforts DROP CONSTRAINT IF EXISTS reasoning_efforts_kind_check;
UPDATE reasoning_efforts SET kind = 'principal' WHERE kind = 'member';
ALTER TABLE reasoning_efforts ADD CONSTRAINT reasoning_efforts_kind_check CHECK (kind IN ('owners', 'project', 'principal'));
ALTER TABLE context_limits DROP CONSTRAINT IF EXISTS context_limits_kind_check;
UPDATE context_limits SET kind = 'principal' WHERE kind = 'member';
ALTER TABLE context_limits ADD CONSTRAINT context_limits_kind_check CHECK (kind IN ('project', 'principal'));
ALTER TABLE secrets RENAME COLUMN member_id TO principal_id;
ALTER TABLE runs RENAME COLUMN member_id TO principal_id;
ALTER TABLE run_feedback RENAME COLUMN member_id TO principal_id;
ALTER TABLE project_subscriptions RENAME COLUMN member_id TO principal_id;
ALTER TABLE project_relations RENAME COLUMN member_id TO principal_id;
ALTER TABLE project_members RENAME COLUMN member_id TO principal_id;
ALTER TABLE member_policies RENAME COLUMN member_id TO principal_id;
ALTER TABLE place_streams RENAME COLUMN member_id TO principal_id;
ALTER TABLE peer_model_usage RENAME COLUMN member_id TO principal_id;
ALTER TABLE peer_model_limits RENAME COLUMN member_id TO principal_id;
ALTER TABLE peer_model_grants RENAME COLUMN member_id TO principal_id;
ALTER TABLE peer_model_calls RENAME COLUMN member_id TO principal_id;
ALTER TABLE participant_prefs RENAME COLUMN member_id TO principal_id;
ALTER TABLE ownership_transfers RENAME COLUMN to_member TO to_principal;
ALTER TABLE ownership_transfers RENAME COLUMN from_member TO from_principal;
ALTER TABLE model_roles RENAME COLUMN set_by_member TO set_by_principal;
ALTER TABLE model_role_history RENAME COLUMN member_id TO principal_id;
ALTER TABLE message_relays RENAME COLUMN origin_member_id TO origin_principal_id;
ALTER TABLE message_relays RENAME COLUMN recipient_member_id TO recipient_principal_id;
ALTER TABLE media_prefs RENAME COLUMN member_id TO principal_id;
ALTER TABLE mcp_tokens RENAME COLUMN member_id TO principal_id;
ALTER TABLE mcp_codes RENAME COLUMN member_id TO principal_id;
ALTER TABLE machines RENAME COLUMN member_id TO principal_id;
ALTER TABLE machine_doors RENAME COLUMN member_id TO principal_id;
ALTER TABLE machine_codes RENAME COLUMN member_id TO principal_id;
ALTER TABLE link_pending RENAME COLUMN member_id TO principal_id;
ALTER TABLE link_codes RENAME COLUMN member_id TO principal_id;
ALTER TABLE jobs RENAME COLUMN member_id TO principal_id;
ALTER TABLE grant_requests RENAME COLUMN member_id TO principal_id;
ALTER TABLE experiences RENAME COLUMN member_id TO principal_id;
ALTER TABLE delegations RENAME COLUMN member_id TO principal_id;
ALTER TABLE conversations RENAME COLUMN member_id TO principal_id;
ALTER TABLE command_audit RENAME COLUMN member_id TO principal_id;
ALTER TABLE channel_identities RENAME COLUMN member_id TO principal_id;
ALTER TABLE approvals RENAME COLUMN member_id TO principal_id;
ALTER TABLE approval_grants RENAME COLUMN member_id TO principal_id;
ALTER TABLE approval_bans RENAME COLUMN member_id TO principal_id;
ALTER TABLE api_keys RENAME COLUMN member_id TO principal_id;
ALTER TABLE agent_posts RENAME COLUMN member_id TO principal_id;
ALTER TABLE agent_keys RENAME COLUMN member_id TO principal_id;
ALTER TABLE account_links RENAME COLUMN member_id TO principal_id;
ALTER TABLE a2a_tasks RENAME COLUMN member_id TO principal_id;
ALTER TABLE a2a_outgoing RENAME COLUMN member_id TO principal_id;
ALTER TABLE members RENAME COLUMN type TO kind;
ALTER TABLE member_policies RENAME TO principal_policies;
ALTER TABLE members RENAME TO principals;
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relname ~ '(?<!project_)member' AND c.relkind IN ('i', 'S') LOOP
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, regexp_replace(r.name, '(?<!project_)member', 'principal', 'g'));
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, regexp_replace(r.name, '(?<!project_)member', 'principal', 'g'));
        END IF;
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.conname ~ '(?<!project_)member' AND con.contype <> 'p' AND con.contype <> 'u' LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, regexp_replace(r.name, '(?<!project_)member', 'principal', 'g'));
    END LOOP;
END $$;
DELETE FROM schema_migrations WHERE version = 151;
COMMIT;
