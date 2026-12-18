-- The starting role user chooses the model and the effort of a chat where it writes: the permission models comes with
-- the role from now on. The owner of the agent may take it away again (/role set).
-- spec: brief/models.md#команды-model-и-effort
UPDATE roles SET permissions = array_append(permissions, 'models')
    WHERE name = 'user' AND NOT ('models' = ANY(permissions)) AND NOT ('owner' = ANY(permissions));
