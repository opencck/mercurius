-- The ways of signing in the client app write their own source of a code: the bot's link, Telegram OpenID Connect, a
-- signed-in device (`/app`, a code for another device). The check of the table knew only the server command, the chat of
-- a machine and the Mini App, so these codes were refused. The list is `EnrollCode::SOURCES`.
-- spec: brief/client-app.md#вход-в-клиентское-приложение
ALTER TABLE enroll_codes DROP CONSTRAINT IF EXISTS enroll_codes_source_check;
ALTER TABLE enroll_codes ADD CONSTRAINT enroll_codes_source_check CHECK (source IN ('server', 'chat', 'miniapp', 'bot', 'oidc', 'device'));
