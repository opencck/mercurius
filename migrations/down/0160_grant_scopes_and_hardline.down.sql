-- The reverse of 0160_grant_scopes_and_hardline.sql: run by hand (psql -f) together with the code before it, after
-- bin/backup.sh. Not applied by the migrator: it reads only the .sql files of migrations/ itself.
BEGIN;
UPDATE roles SET permissions = array_replace(permissions, 'pair', 'admit') WHERE 'pair' = ANY(permissions);
UPDATE grant_requests SET items = regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(items::text,
        '("|\|)scope:', '\1area:', 'g'), '("|\|)agent-owners-scope:', '\1owners-area:', 'g'),
        '("|\|)ssh-hardline:', '\1ssh-never:', 'g'), '("|\|)machine-hardline:', '\1machine-never:', 'g'),
        '("|\|)file-write-hardline:', '\1file-write-never:', 'g')::jsonb
WHERE items::text ~ '("|\|)(scope:|agent-owners-scope:|ssh-hardline:|machine-hardline:|file-write-hardline:)';
UPDATE approvals SET grant_key = regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(grant_key,
        '(^|\|)scope:', '\1area:', 'g'), '(^|\|)agent-owners-scope:', '\1owners-area:', 'g'),
        '(^|\|)ssh-hardline:', '\1ssh-never:', 'g'), '(^|\||machine-held:)machine-hardline:', '\1machine-never:', 'g'),
        '(^|\|)file-write-hardline:', '\1file-write-never:', 'g')
WHERE status = 'pending' AND grant_key ~ '(^|\||machine-held:)(scope:|agent-owners-scope:|ssh-hardline:|machine-hardline:|file-write-hardline:)';
UPDATE approval_bans SET key = regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(key,
        '(^|\|)scope:', '\1area:', 'g'), '(^|\|)agent-owners-scope:', '\1owners-area:', 'g'),
        '(^|\|)ssh-hardline:', '\1ssh-never:', 'g'), '(^|\||machine-held:)machine-hardline:', '\1machine-never:', 'g'),
        '(^|\|)file-write-hardline:', '\1file-write-never:', 'g')
WHERE key ~ '(^|\||machine-held:)(scope:|agent-owners-scope:|ssh-hardline:|machine-hardline:|file-write-hardline:)';
UPDATE approval_grants SET key = regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(key,
        '(^|\|)scope:', '\1area:', 'g'), '(^|\|)agent-owners-scope:', '\1owners-area:', 'g'),
        '(^|\|)ssh-hardline:', '\1ssh-never:', 'g'), '(^|\||machine-held:)machine-hardline:', '\1machine-never:', 'g'),
        '(^|\|)file-write-hardline:', '\1file-write-never:', 'g')
WHERE key ~ '(^|\||machine-held:)(scope:|agent-owners-scope:|ssh-hardline:|machine-hardline:|file-write-hardline:)';
DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND con.conname ~ '^(approval_bans|grant_requests)_.*scope' LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, replace(r.name, 'scope', 'area'));
    END LOOP;
    FOR r IN SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind = 'i' AND c.relname ~ '^(approval_bans|grant_requests)_.*scope' LOOP
        EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, replace(r.name, 'scope', 'area'));
    END LOOP;
END $$;
ALTER TABLE grant_requests RENAME COLUMN scope TO area;
ALTER TABLE approval_bans RENAME COLUMN scope TO area;
DELETE FROM schema_migrations WHERE version = 160;
COMMIT;
