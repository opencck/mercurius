-- The quote of a reply in the history of the client app: the piece of the replied message the member selected, as the
-- quote of Telegram. Kept only when it is a piece of that message; shown above the reply in place of its start.
-- spec: brief/client-app.md#вид-чат
ALTER TABLE app_messages ADD COLUMN IF NOT EXISTS quote text;
