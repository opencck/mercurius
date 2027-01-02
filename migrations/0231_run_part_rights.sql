-- The rights a subagent's run had — names of tools, the mode, the memory — so a part stopped by a limit goes on with no more
-- than that. No text of the task here.
-- spec: brief/orchestration.md#продолжение-части
ALTER TABLE runs ADD COLUMN part_rights jsonb;
