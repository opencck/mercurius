-- The project brief, as the glossary names it: the text about a project that goes into the context was its card.
-- One migration in a transaction; the reverse one lies in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#проекты-контексты-и-прочее-в3
ALTER TABLE projects RENAME COLUMN card TO brief;
