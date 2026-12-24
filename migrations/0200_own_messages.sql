-- What the agent may edit and delete by a request is known from the feed: `fixed` — the message was a card or a question
-- with buttons, it is never changed that way; `parts` — the numbers of the further messages of a long text (null — sent
-- before they were kept). Cards sent earlier are marked by the places that remember them.
-- spec: brief/channels.md#правка-и-удаление-своих-сообщений
ALTER TABLE place_feed ADD COLUMN IF NOT EXISTS fixed boolean NOT NULL DEFAULT false;
ALTER TABLE place_feed ADD COLUMN IF NOT EXISTS parts jsonb;
UPDATE place_feed f SET fixed = true FROM approvals a
 WHERE a.card_message_id IS NOT NULL AND f.chat_id = a.card_chat_id AND f.message_id = a.card_message_id;
UPDATE place_feed f SET fixed = true FROM approvals a, jsonb_array_elements(a.reminders) r
 WHERE f.chat_id = r->>0 AND f.message_id = r->>1;
UPDATE place_feed f SET fixed = true FROM grant_requests g
 WHERE g.card_message_id IS NOT NULL AND f.chat_id = g.card_chat_id AND f.message_id = g.card_message_id;
