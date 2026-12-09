-- The index of the runs of subagents by time is named as the glossary names them: subagents, not workers.
-- One migration in a transaction; the reverse one lies in migrations/down/ and is not run by itself.
-- spec: brief/glossary.md#работа-запуски-задания-делегирование-в4
ALTER INDEX runs_workers_by_time RENAME TO runs_subagents_by_time;
