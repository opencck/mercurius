-- An owner of the agent is any member whose role has the permission `owner`, a paired agent too: the old rule about
-- a role of that very name would refuse it to an agent.
-- spec: brief/members.md#передача-владения
ALTER TABLE members DROP CONSTRAINT IF EXISTS members_check;
