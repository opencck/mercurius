-- The compaction point of a project or of a member's private chats as one value: 'auto', a share of the window of the model
-- ('40%') or tokens of the whole request ('400000'). A row with the former pair only is counted the former way.
-- spec: brief/agent-loop.md#уровни-точки-сжатия
ALTER TABLE context_limits ADD COLUMN IF NOT EXISTS point text
    CHECK (point IS NULL OR point ~ '^(auto|[1-9][0-9]?%|[1-9][0-9]{3,7})$');
