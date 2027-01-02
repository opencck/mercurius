-- Columns no code reads or writes any more: what a conversation has seen of its group is group_talk.turn_thread and
-- conversations.talk_seen (0218), held reports of jobs are job_held_reports (0227).
-- spec: brief/channels.md#разговор-группы
ALTER TABLE group_talk DROP COLUMN IF EXISTS delivered;
ALTER TABLE jobs DROP COLUMN IF EXISTS pending_report;
