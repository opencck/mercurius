-- The member, as the glossary names it: the table principals and every column that points to it get the name
-- member; the type of a member (human or agent) is a type, not a kind. One migration in a transaction, the reverse one
-- lies in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#люди-и-роли-в1
ALTER TABLE principals RENAME TO members;
ALTER TABLE members RENAME COLUMN kind TO type;
ALTER TABLE principal_policies RENAME TO member_policies;

ALTER TABLE a2a_outgoing RENAME COLUMN principal_id TO member_id;
ALTER TABLE a2a_tasks RENAME COLUMN principal_id TO member_id;
ALTER TABLE account_links RENAME COLUMN principal_id TO member_id;
ALTER TABLE agent_keys RENAME COLUMN principal_id TO member_id;
ALTER TABLE agent_posts RENAME COLUMN principal_id TO member_id;
ALTER TABLE api_keys RENAME COLUMN principal_id TO member_id;
ALTER TABLE approval_bans RENAME COLUMN principal_id TO member_id;
ALTER TABLE approval_grants RENAME COLUMN principal_id TO member_id;
ALTER TABLE approvals RENAME COLUMN principal_id TO member_id;
ALTER TABLE channel_identities RENAME COLUMN principal_id TO member_id;
ALTER TABLE command_audit RENAME COLUMN principal_id TO member_id;
ALTER TABLE conversations RENAME COLUMN principal_id TO member_id;
ALTER TABLE delegations RENAME COLUMN principal_id TO member_id;
ALTER TABLE experiences RENAME COLUMN principal_id TO member_id;
ALTER TABLE grant_requests RENAME COLUMN principal_id TO member_id;
ALTER TABLE jobs RENAME COLUMN principal_id TO member_id;
ALTER TABLE link_codes RENAME COLUMN principal_id TO member_id;
ALTER TABLE link_pending RENAME COLUMN principal_id TO member_id;
ALTER TABLE machine_codes RENAME COLUMN principal_id TO member_id;
ALTER TABLE machine_doors RENAME COLUMN principal_id TO member_id;
ALTER TABLE machines RENAME COLUMN principal_id TO member_id;
ALTER TABLE mcp_codes RENAME COLUMN principal_id TO member_id;
ALTER TABLE mcp_tokens RENAME COLUMN principal_id TO member_id;
ALTER TABLE media_prefs RENAME COLUMN principal_id TO member_id;
ALTER TABLE message_relays RENAME COLUMN recipient_principal_id TO recipient_member_id;
ALTER TABLE message_relays RENAME COLUMN origin_principal_id TO origin_member_id;
ALTER TABLE model_role_history RENAME COLUMN principal_id TO member_id;
ALTER TABLE model_roles RENAME COLUMN set_by_principal TO set_by_member;
ALTER TABLE ownership_transfers RENAME COLUMN from_principal TO from_member;
ALTER TABLE ownership_transfers RENAME COLUMN to_principal TO to_member;
ALTER TABLE participant_prefs RENAME COLUMN principal_id TO member_id;
ALTER TABLE peer_model_calls RENAME COLUMN principal_id TO member_id;
ALTER TABLE peer_model_grants RENAME COLUMN principal_id TO member_id;
ALTER TABLE peer_model_limits RENAME COLUMN principal_id TO member_id;
ALTER TABLE peer_model_usage RENAME COLUMN principal_id TO member_id;
ALTER TABLE place_streams RENAME COLUMN principal_id TO member_id;
ALTER TABLE member_policies RENAME COLUMN principal_id TO member_id;
ALTER TABLE project_members RENAME COLUMN principal_id TO member_id;
ALTER TABLE project_relations RENAME COLUMN principal_id TO member_id;
ALTER TABLE project_subscriptions RENAME COLUMN principal_id TO member_id;
ALTER TABLE run_feedback RENAME COLUMN principal_id TO member_id;
ALTER TABLE runs RENAME COLUMN principal_id TO member_id;
ALTER TABLE secrets RENAME COLUMN principal_id TO member_id;

-- the scope of a context limit and of a reasoning effort: the personal one is a member's
ALTER TABLE context_limits DROP CONSTRAINT IF EXISTS context_limits_kind_check;
UPDATE context_limits SET kind = 'member' WHERE kind = 'principal';
ALTER TABLE context_limits ADD CONSTRAINT context_limits_kind_check CHECK (kind IN ('project', 'member'));
ALTER TABLE reasoning_efforts DROP CONSTRAINT IF EXISTS reasoning_efforts_kind_check;
UPDATE reasoning_efforts SET kind = 'member' WHERE kind = 'principal';
ALTER TABLE reasoning_efforts ADD CONSTRAINT reasoning_efforts_kind_check CHECK (kind IN ('owners', 'project', 'member'));
UPDATE runs SET effort_scope = 'member:' || substr(effort_scope, length('principal:') + 1) WHERE effort_scope LIKE 'principal:%';

-- the names of indexes, constraints and sequences follow the tables
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relname LIKE '%principal%' AND c.relkind IN ('i', 'S') LOOP
        IF r.kind = 'S' THEN
            EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, replace(r.name, 'principal', 'member'));
        ELSE
            EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, replace(r.name, 'principal', 'member'));
        END IF;
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.conname LIKE '%principal%' AND con.contype <> 'p' AND con.contype <> 'u' LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, replace(r.name, 'principal', 'member'));
    END LOOP;
END $$;
