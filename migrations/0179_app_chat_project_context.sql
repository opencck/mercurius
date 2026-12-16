-- A private app chat of a project talks in the context of the project. Conversations opened before this was so stayed
-- personal: the open ones that were never switched are moved to the project of their chat.
-- spec: brief/client-app.md#чаты-клиентского-приложения
UPDATE conversations c SET context = 'project:' || a.project_id
FROM app_chats a
WHERE c.messenger = 'ws' AND c.thread_id = '' AND c.chat_id = 'ws:c' || a.id
  AND a.kind = 'private' AND a.project_id IS NOT NULL
  AND c.closed_at IS NULL AND c.context IS NULL;
