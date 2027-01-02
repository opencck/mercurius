-- A line of the group talk whose text is not of who sent it: forwarded, or of a bot. Who is no member is known by the sender.
-- spec: brief/agent-loop.md#чужое-сообщение-в-группе
ALTER TABLE group_talk ADD COLUMN outsider boolean NOT NULL DEFAULT false;
