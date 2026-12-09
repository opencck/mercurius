-- What is allowed, as the glossary names it: the grant scope of a ban and of a grant request is scope; the prefixes of
-- the keys of grants and bans say scope:, agent-owners-scope: and *-hardline:; the right of a role that decides on
-- visitors is pair. The keys move in the same transaction as the code that makes them: a ban that kept an old prefix
-- would cover nothing. A ban whose pattern cuts the old prefix ("ssh-n*") is not moved; the code checks it against the
-- old form of a key. One migration in a transaction; the reverse one lies in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#что-разрешено-в6
ALTER TABLE approval_bans RENAME COLUMN area TO scope;
ALTER TABLE grant_requests RENAME COLUMN area TO scope;

DO $$
DECLARE r record;
BEGIN
    FOR r IN SELECT c.relname AS name FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
             WHERE n.nspname = current_schema() AND c.relkind = 'i' AND c.relname ~ '^(approval_bans|grant_requests)_.*area' LOOP
        EXECUTE format('ALTER INDEX %I RENAME TO %I', r.name, replace(r.name, 'area', 'scope'));
    END LOOP;
    FOR r IN SELECT con.conname AS name, cl.relname AS tab FROM pg_constraint con JOIN pg_class cl ON cl.oid = con.conrelid
             JOIN pg_namespace n ON n.oid = cl.relnamespace
             WHERE n.nspname = current_schema() AND con.contype NOT IN ('p', 'u')
               AND con.conname ~ '^(approval_bans|grant_requests)_.*area' LOOP
        EXECUTE format('ALTER TABLE %I RENAME CONSTRAINT %I TO %I', r.tab, r.name, replace(r.name, 'area', 'scope'));
    END LOOP;
END $$;

-- the prefixes, at the start of a key and after "|" (a grant of one action in a scope: "job:5|ssh-never:…")
UPDATE approval_grants SET key = regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(key,
        '(^|\|)area:', '\1scope:', 'g'), '(^|\|)owners-area:', '\1agent-owners-scope:', 'g'),
        '(^|\|)ssh-never:', '\1ssh-hardline:', 'g'), '(^|\||machine-held:)machine-never:', '\1machine-hardline:', 'g'),
        '(^|\|)file-write-never:', '\1file-write-hardline:', 'g')
WHERE key ~ '(^|\||machine-held:)(area:|owners-area:|ssh-never:|machine-never:|file-write-never:)';
UPDATE approval_bans SET key = regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(key,
        '(^|\|)area:', '\1scope:', 'g'), '(^|\|)owners-area:', '\1agent-owners-scope:', 'g'),
        '(^|\|)ssh-never:', '\1ssh-hardline:', 'g'), '(^|\||machine-held:)machine-never:', '\1machine-hardline:', 'g'),
        '(^|\|)file-write-never:', '\1file-write-hardline:', 'g')
WHERE key ~ '(^|\||machine-held:)(area:|owners-area:|ssh-never:|machine-never:|file-write-never:)';
UPDATE approvals SET grant_key = regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(grant_key,
        '(^|\|)area:', '\1scope:', 'g'), '(^|\|)owners-area:', '\1agent-owners-scope:', 'g'),
        '(^|\|)ssh-never:', '\1ssh-hardline:', 'g'), '(^|\||machine-held:)machine-never:', '\1machine-hardline:', 'g'),
        '(^|\|)file-write-never:', '\1file-write-hardline:', 'g')
WHERE status = 'pending' AND grant_key ~ '(^|\||machine-held:)(area:|owners-area:|ssh-never:|machine-never:|file-write-never:)';
UPDATE grant_requests SET items = regexp_replace(regexp_replace(regexp_replace(regexp_replace(regexp_replace(items::text,
        '("|\|)area:', '\1scope:', 'g'), '("|\|)owners-area:', '\1agent-owners-scope:', 'g'),
        '("|\|)ssh-never:', '\1ssh-hardline:', 'g'), '("|\|)machine-never:', '\1machine-hardline:', 'g'),
        '("|\|)file-write-never:', '\1file-write-hardline:', 'g')::jsonb
WHERE items::text ~ '("|\|)(area:|owners-area:|ssh-never:|machine-never:|file-write-never:)';

-- the right of a role that decides on visitors
UPDATE roles SET permissions = array_replace(permissions, 'admit', 'pair') WHERE 'admit' = ANY(permissions);
