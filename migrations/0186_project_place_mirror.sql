-- Whether a place of a project takes part in the mirror of the project: what is said there goes to the other places and
-- what is said in them comes here. NULL — by the kind of the place: a shared chat of the client app keeps to itself (it is
-- a conversation of the project of its own), a place of a messenger takes part.
-- spec: brief/channels.md#зеркало-места
ALTER TABLE project_places ADD COLUMN IF NOT EXISTS mirror boolean;
