---
title: "Telegram Mini Apps — запуск и проверка initData (конспект документации)"
type: article
source: https://core.telegram.org/bots/webapps
also: https://docs.telegram-mini-apps.com/platform/init-data
fetched: 2026-12-10
reviewed: 2026-12-10
---

# Telegram Mini Apps — конспект

> Составлен по двум страницам, прочитанным 2026-12-06: официальной документации Telegram и документации tma.js. Копии
> страниц в `docs/` нет — конспект по чтению. Нужен для входа веб-приложения Меркурия как Mini App
> (этап 9а подключённых машин): сервер узнаёт пользователя Telegram по подписанной строке `initData`.

## Проверка `initData` токеном бота

1. Страница получает `Telegram.WebApp.initData` — строку запроса (`query_id=…&user=…&auth_date=…&hash=…`) — и
   отдаёт её серверу как есть. `initDataUnsafe` — разобранный объект без проверки: ему не доверять.
2. Сервер разбирает строку в пары, убирает `hash`, сортирует остальные по ключу, собирает `ключ=значение` через
   перевод строки (`\n`, без последнего) — это **data-check-string**. Сложные значения (`user`) остаются текстом JSON.
3. **Секрет:** HMAC-SHA256, где **ключ — строка `WebAppData`, сообщение — токен бота**. Результат — сырые байты, не hex.
4. **Проверка:** `hex(HMAC-SHA256(ключ = секрет, сообщение = data-check-string)) == hash`.

**Расхождение источников:** псевдокод на странице Telegram пишет `HMAC_SHA256(<bot_token>, "WebAppData")`, что при
чтении «ключ первым» дало бы обратный порядок; текст той же страницы («подпись токена бота с константой `WebAppData`
в роли ключа») и документация tma.js (шаг 3: «ключ `WebAppData`, применить к токену бота», с примером результата)
говорят одно: ключ — `WebAppData`. Берём это; тест с образцом сверяет порядок.

## Проверка без токена (Ed25519)

Поле `signature` — подпись Ed25519 (base64url) строки `<id бота>:WebAppData`, перевод строки и пары без `hash` и
`signature`, отсортированные, через `\n`. Открытые ключи Telegram (hex): рабочий
`e7bf03a2fa4602af4580703d88dda5bb59f32ed8b02a56c187fe7d34caed242d`, тестовый
`40055058a4ee38156a06562e52eece92a771bcd8346a8c4615cb7376eddf72ec`. Нужна стороннему серверу без токена бота; у
Меркурия токен есть — достаточно HMAC.

## Свежесть

`auth_date` — время открытия Mini App (Unix). Документация советует отвергать устаревшее, но срока не называет —
срок выбирает сервер (и записывает решение).

## Поля `WebAppInitData`

`query_id`, `user` (WebAppUser), `receiver`, `chat`, `chat_type`, `chat_instance`, `start_param`, `can_send_after`,
`auth_date`, `hash`, `signature`. `WebAppUser`: `id` (64-битное целое), `first_name`, необязательные `last_name`,
`username`, `language_code`, `is_premium`, `allows_write_to_pm`, `photo_url`; `is_bot` — только у `receiver`.

## Как открыть Mini App

- Кнопка меню — через BotFather (`/setmenubutton`) или метод `setChatMenuButton` (можно для отдельного пользователя).
- Кнопка `web_app` во встроенной клавиатуре (даёт `query_id` для `answerWebAppQuery`) или в обычной клавиатуре
  (`Telegram.WebApp.sendData`).
- Главное Mini App — в BotFather: кнопка «Launch app» в профиле бота и ссылка `https://t.me/<бот>?startapp`; значение
  `startapp` приходит как `start_param`.
- Адрес — https: простой http разрешён только в тестовой среде Telegram.

## Страница

Скрипт `https://telegram.org/js/telegram-web-app.js` подключается в `<head>` до остальных; после загрузки есть
`window.Telegram.WebApp`. О самостоятельной раздаче скрипта и о CSP документация не говорит — для Меркурия это значит
разрешить в CSP ровно `https://telegram.org` для скрипта, когда страница открыта внутри Telegram, или раздавать копию
(решение — в плане этапа).

## Методы и события без скрипта Telegram

Дополнение 2026-12-10 (страницы `docs.telegram-mini-apps.com/platform/methods`, `…/events`, `…/launch-parameters`,
`…/theming`, `…/start-parameter`, прочитаны 2026-12-10). Веб-приложение Меркурия скрипт Telegram не грузит, поэтому
говорит с клиентом Telegram напрямую.

- **Вызов метода.** В Telegram Web (страница во фрейме) — `window.parent.postMessage(JSON.stringify({eventType,
  eventData}), 'https://web.telegram.org')`; адрес получателя `*` документация не советует. В клиентах для рабочего
  стола и телефона — `window.TelegramWebviewProxy.postEvent(eventType, JSON.stringify(eventData))`.
- **События от Telegram.** Во фрейме — событие `message` окна, `event.data` — строка JSON `{eventType, eventData}`;
  отправителя нужно проверять. В остальных клиентах Telegram вызывает `receiveEvent(eventType, eventData)` по путям
  `window.Telegram.WebView.receiveEvent` (iOS, Android), `window.TelegramGameProxy.receiveEvent` (Desktop) — одну
  функцию ставят на все пути. Во фрейме приложение само сообщает `iframe_ready`.
- **Методы** (имя — это `eventType`; в скобках — версия Bot API, где она названа): `web_app_ready`,
  `web_app_expand`, `web_app_close`; `web_app_setup_back_button {is_visible}` (6.1);
  `web_app_setup_closing_behavior {need_confirmation}` (6.2 по официальной странице);
  `web_app_set_header_color {color_key | color}` (6.1, цвет `#RRGGBB` — 6.9), `web_app_set_background_color {color}`
  (6.1), `web_app_set_bottom_bar_color {color}` (7.10); `web_app_request_theme`, `web_app_request_viewport`;
  `web_app_request_safe_area`, `web_app_request_content_safe_area`, `web_app_request_fullscreen`,
  `web_app_exit_fullscreen` (все 8.0); `web_app_trigger_haptic_feedback {type, …}` (6.1);
  `web_app_open_link {url}` — приложение остаётся открытым; `web_app_open_tg_link {path_full}` — приложение
  закрывается; `web_app_setup_main_button {is_visible, is_active, text, color, …}`.
- **События:** `theme_changed {theme_params}`, `viewport_changed {height, width?, is_expanded, is_state_stable}`,
  `back_button_pressed` (6.1), `main_button_pressed`, `safe_area_changed` и `content_safe_area_changed`
  `{top, bottom, left, right}`, `fullscreen_changed {is_fullscreen}`, `fullscreen_failed {error}`,
  `visibility_changed {is_visible}` (все пять — 8.0). Имена официальной страницы (`backButtonClicked` и т. п.) — это
  имена скрипта Telegram, а не кадров.
- **Параметры запуска** — во фрагменте адреса: `tgWebAppData`, `tgWebAppVersion`, `tgWebAppPlatform`,
  `tgWebAppThemeParams` (JSON), `tgWebAppStartParam`, `tgWebAppFullscreen`. О `tgWebAppStartParam` страницы
  расходятся: одна называет его среди параметров фрагмента, другая — в строке запроса; читать нужно из обоих мест, а
  доверять — полю `start_param` подписанного `initData`.
- **Цвета темы** (`#RRGGBB`): `bg_color`, `text_color`, `hint_color`, `link_color`, `button_color`,
  `button_text_color`, `secondary_bg_color` (6.1), `header_bg_color`, `accent_text_color`, `section_bg_color`,
  `section_header_text_color`, `subtitle_text_color`, `destructive_text_color` (7.0), `section_separator_color` (7.6),
  `bottom_bar_bg_color` (7.10).
- **Параметр запуска Mini App** (`startapp`): буквы, цифры, `_`, `-`, до 512 знаков; ссылки
  `https://t.me/<бот>?startapp=<значение>` и `https://t.me/<бот>/<приложение>?startapp=<значение>`. Передаётся ли он
  при открытии из кнопки меню — не сказано.

## Вход на сайте через Telegram

Прочитано 2026-12-10: `core.telegram.org/bots/features` (раздел о ссылках), `core.telegram.org/widgets/login`,
`core.telegram.org/widgets/login-legacy`.

- **Ссылка на бота.** `https://t.me/<бот>?start=<значение>`: буквы, цифры, `_`, `-`, до 64 знаков; бот получает
  сообщение `/start <значение>`. Для двоичных данных советуют base64url. Это вход без чужих скриптов на странице.
- **Прежний виджет входа переведён в архив** (`/widgets/login-legacy`). Он отдаёт `id`, `first_name`, `last_name`,
  `username`, `photo_url`, `auth_date`, `hash` — в функцию страницы (`data-onauth`) или переходом на адрес
  (`data-auth-url`). Проверка: ключ — SHA-256 от токена бота; строка — все поля, кроме `hash`, по алфавиту, вида
  `ключ=значение` через перевод строки; `hash` — HMAC-SHA-256 в шестнадцатеричном виде; дополнительно — свежесть
  `auth_date`. Это другой ключ, чем у `initData` Mini App (там ключ — HMAC от токена с константой `WebAppData`).
  Домен привязывается командой `/setdomain` у BotFather.
- **Действующий способ** (`/widgets/login`) — библиотека `telegram-login.js` (`Telegram.Login.init`, `.open`, `.auth`;
  параметры `client_id`, `scope`, `nonce`) и вход по OpenID Connect: описание —
  `https://oauth.telegram.org/.well-known/openid-configuration`, адреса `https://oauth.telegram.org/auth` и
  `/token`, ключи — `/.well-known/jwks.json`, подпись токена RS256; в токене — `id`, `name`, `preferred_username`,
  `picture`, по запросу — телефон. Разрешённые адреса сайта задаются у BotFather. Заголовок
  `Cross-Origin-Opener-Policy: same-origin` ломает всплывающее окно входа — нужен `same-origin-allow-popups`.
- **Для Меркурия** (моё наблюдение): вход по OpenID Connect можно сделать переходом на `oauth.telegram.org` и
  обратно, с проверкой токена на сервере, — тогда на странице нет скрипта Telegram и CSP не ослабляется. Какие
  источники нужны в CSP прежнему виджету и библиотеке, страницы не говорят.

## Что не прочитано

Раздел о транспорте официальной страницы Mini Apps (взят со страниц tma.js), страницы BotFather о настройке входа,
ограничение «один домен на бота» (в прочитанном не названо), работа входа на `localhost` и без HTTPS.

Справочник Bot API по `setChatMenuButton` и `answerWebAppQuery`, страницы BotFather.
