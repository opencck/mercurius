-- The tool memory_alias is word_alias: the keys of grants, bans, pending approvals and grant requests, the tool lists
-- of the policies and the setting of the tools of subagents follow it in the same transaction as the code. A ban whose
-- pattern cuts the old name (`tool:memory_a*`) is not touched: the old name stays an alias, and a ban is also checked
-- against it. The reverse one lies in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#память-в11
UPDATE approval_grants SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):memory_alias($|\|)', '\1\2:word_alias\3', 'g')
WHERE key ~ 'memory_alias';
UPDATE approval_bans SET key = regexp_replace(key, '(^|\|)(tool|tool-grant):memory_alias($|\|)', '\1\2:word_alias\3', 'g')
WHERE key ~ 'memory_alias' AND key !~ '\*';
UPDATE approvals SET grant_key = regexp_replace(grant_key, '(^|\|)(tool|tool-grant):memory_alias($|\|)', '\1\2:word_alias\3', 'g'),
    tool = CASE tool WHEN 'memory_alias' THEN 'word_alias' ELSE tool END
WHERE status = 'pending' AND (grant_key ~ 'memory_alias' OR tool = 'memory_alias');
UPDATE member_policies SET policy = replace(policy::text, '"memory_alias"', '"word_alias"')::jsonb WHERE policy::text ~ '"memory_alias"';
UPDATE roles SET policy = replace(policy::text, '"memory_alias"', '"word_alias"')::jsonb WHERE policy::text ~ '"memory_alias"';
UPDATE project_policies SET policy = replace(policy::text, '"memory_alias"', '"word_alias"')::jsonb WHERE policy::text ~ '"memory_alias"';
UPDATE grant_requests SET items = replace(items::text, '"memory_alias"', '"word_alias"')::jsonb WHERE items::text ~ '"memory_alias"';
UPDATE settings SET value = regexp_replace(value, '(^|,)memory_alias(,|$)', '\1word_alias\2', 'g')
WHERE key = 'AGENT_SUBAGENT_TOOLS' AND value ~ 'memory_alias';
