-- The messenger, the public channel, the places of a project and the global context, as the glossary names them: the
-- column channel holds the name of a messenger and becomes messenger; the tables of public channels, of the places and
-- the watches of projects, of the posts of peers and of the deliveries of answers get their names; the shared context
-- of the agent owners is global in every place that keeps a context. One migration in a transaction, the reverse one
-- lies in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#места-мессенджеры-сообщения-в2
ALTER TABLE a2a_outgoing RENAME COLUMN channel TO messenger;
ALTER TABLE account_links RENAME COLUMN channel TO messenger;
ALTER TABLE channel_posts RENAME COLUMN channel TO messenger;
ALTER TABLE chat_channels RENAME COLUMN channel TO messenger;
ALTER TABLE chat_groups RENAME COLUMN channel TO messenger;
ALTER TABLE chat_projects RENAME COLUMN channel TO messenger;
ALTER TABLE conversations RENAME COLUMN channel TO messenger;
ALTER TABLE delivery_obligations RENAME COLUMN channel TO messenger;
ALTER TABLE group_ignores RENAME COLUMN channel TO messenger;
ALTER TABLE group_talk RENAME COLUMN channel TO messenger;
ALTER TABLE jobs RENAME COLUMN channel TO messenger;
ALTER TABLE link_attempts RENAME COLUMN channel TO messenger;
ALTER TABLE link_pending RENAME COLUMN channel TO messenger;
ALTER TABLE message_relays RENAME COLUMN channel TO messenger;
ALTER TABLE messenger_accounts RENAME COLUMN channel TO messenger;
ALTER TABLE place_feed RENAME COLUMN channel TO messenger;
ALTER TABLE place_streams RENAME COLUMN channel TO messenger;
ALTER TABLE run_messages RENAME COLUMN channel TO messenger;

ALTER TABLE chat_channels RENAME TO public_channels;
ALTER TABLE channel_posts RENAME TO public_channel_posts;
ALTER TABLE chat_projects RENAME TO project_places;
ALTER TABLE project_subscriptions RENAME TO project_watches;
ALTER TABLE agent_posts RENAME TO peer_posts;
ALTER TABLE delivery_obligations RENAME TO answer_deliveries;

-- the names of indexes, sequences and constraints follow the tables, and say messenger where they said channel
DO $$
DECLARE r record;
DECLARE renamed text;
BEGIN
    FOR r IN SELECT c.relname AS name, c.relkind AS kind FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind IN ('i', 'S')
               AND c.relname ~ '^(chat_channels|channel_posts|chat_projects|project_subscriptions|agent_posts|delivery_obligations)|channel' LOOP
        renamed := regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(r.name,
            '^chat_channels', 'public_channels'), '^channel_posts', 'public_channel_posts'), '^chat_projects', 'project_places'),
            '^project_subscriptions', 'project_watches'), '^agent_posts', 'peer_posts'), '^delivery_obligations', 'answer_deliveries');
        renamed := regexp_replace(renamed, '(?<!public_)channel', 'messenger', 'g');
        IF renamed <> r.name THEN
            IF r.kind = 'S' THEN
                EXECUTE format('ALTER SEQUENCE %I RENAME TO %I', r.name, renamed);
            ELSE
                EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, renamed);
            END IF;
        END IF;
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND con.conname ~ '^(chat_channels|channel_posts|chat_projects|project_subscriptions|agent_posts|delivery_obligations)|channel' LOOP
        renamed := regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(r.name,
            '^chat_channels', 'public_channels'), '^channel_posts', 'public_channel_posts'), '^chat_projects', 'project_places'),
            '^project_subscriptions', 'project_watches'), '^agent_posts', 'peer_posts'), '^delivery_obligations', 'answer_deliveries');
        renamed := regexp_replace(renamed, '(?<!public_)channel', 'messenger', 'g');
        IF renamed <> r.name THEN
            EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, renamed);
        END IF;
    END LOOP;
END $$;

-- the global context: one word in every place that keeps a context, with the checks of its values
UPDATE conversations SET context = 'global' WHERE context = 'owners';
UPDATE machine_directions SET context = 'global' WHERE context = 'owners';
UPDATE machine_doors SET context = 'global' WHERE context = 'owners';
UPDATE secret_inheritance SET context = 'global' WHERE context = 'owners';
UPDATE http_cookies SET scope = 'global' WHERE scope = 'owners';
UPDATE runs SET effort_scope = 'global' WHERE effort_scope = 'owners';
ALTER TABLE mcp_connections DROP CONSTRAINT IF EXISTS mcp_connections_context_check;
UPDATE mcp_connections SET context = 'global' WHERE context = 'owners';
ALTER TABLE mcp_connections ADD CONSTRAINT mcp_connections_context_check CHECK (context ~ '^(global|member:[0-9]+|project:[0-9]+)$');
ALTER TABLE mcp_install_contexts DROP CONSTRAINT IF EXISTS mcp_install_contexts_context_check;
UPDATE mcp_install_contexts SET context = 'global' WHERE context = 'owners';
ALTER TABLE mcp_install_contexts ADD CONSTRAINT mcp_install_contexts_context_check CHECK (context ~ '^(global|member:[0-9]+|project:[0-9]+)$');
ALTER TABLE reasoning_efforts DROP CONSTRAINT IF EXISTS reasoning_efforts_kind_check;
UPDATE reasoning_efforts SET kind = 'global' WHERE kind = 'owners';
ALTER TABLE reasoning_efforts ADD CONSTRAINT reasoning_efforts_kind_check CHECK (kind IN ('global', 'project', 'member'));

-- the tool of public channels and the setting of the home messenger, in saved grants, bans, approvals and policies
UPDATE approval_grants SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):channel_post($|\|)', '\1\2:public_channel_post\3', 'g')
WHERE key ~ 'channel_post';
UPDATE approval_bans SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):channel_post($|\|)', '\1\2:public_channel_post\3', 'g')
WHERE key ~ 'channel_post' AND key !~ '\*';
UPDATE approvals SET grant_key = regexp_replace(grant_key, '(^|\|)(tool|tool-grant):channel_post($|\|)', '\1\2:public_channel_post\3', 'g'),
    tool = CASE tool WHEN 'channel_post' THEN 'public_channel_post' ELSE tool END
WHERE status = 'pending' AND (grant_key ~ 'channel_post' OR tool = 'channel_post');
UPDATE member_policies SET policy = replace(policy::text, '"channel_post"', '"public_channel_post"')::jsonb WHERE policy::text ~ '"channel_post"';
UPDATE roles SET policy = replace(policy::text, '"channel_post"', '"public_channel_post"')::jsonb WHERE policy::text ~ '"channel_post"';
UPDATE project_policies SET policy = replace(policy::text, '"channel_post"', '"public_channel_post"')::jsonb WHERE policy::text ~ '"channel_post"';
UPDATE grant_requests SET items = replace(items::text, '"channel_post"', '"public_channel_post"')::jsonb WHERE items::text ~ '"channel_post"';
UPDATE settings SET key = 'HOME_MESSENGER' WHERE key = 'HOME_CHANNEL';
UPDATE approval_grants SET key = replace(key, 'settings:set:HOME_CHANNEL', 'settings:set:HOME_MESSENGER') WHERE key ~ 'settings:set:HOME_CHANNEL';
UPDATE approval_bans SET key = replace(key, 'settings:set:HOME_CHANNEL', 'settings:set:HOME_MESSENGER') WHERE key ~ 'settings:set:HOME_CHANNEL';
