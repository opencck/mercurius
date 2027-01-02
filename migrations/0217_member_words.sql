-- What people said themselves in a message, apart from the text the model gets: without the header of a group, the
-- observed talk, facts, skills, the todo list, questions, machines and what files say. NULL - not told (an old row, read
-- by its text); '' - nobody's words (an answer passed on, an agent of the network).
-- spec: brief/agent-loop.md#слова-человека
ALTER TABLE messages ADD COLUMN IF NOT EXISTS words text;
ALTER TABLE steering_notes ADD COLUMN IF NOT EXISTS words text;
