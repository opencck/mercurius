-- A line of a group's talk that reached the agent as a turn of its author's conversation: the talk shown with that
-- person's next message leaves it out, the conversation holds it already.
-- spec: brief/channels.md#разговор-группы — the talk is what the group said without asking the agent
ALTER TABLE group_talk ADD COLUMN delivered boolean NOT NULL DEFAULT false;
