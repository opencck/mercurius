---
title: "Telegram Mini Apps — запуск и проверка initData (конспект документации)"
type: article
source: https://core.telegram.org/bots/webapps
also: https://docs.telegram-mini-apps.com/platform/init-data
fetched: 2026-12-06
reviewed: 2026-12-06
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

## Что не прочитано

Справочник Bot API по `setChatMenuButton` и `answerWebAppQuery`, страницы BotFather.
