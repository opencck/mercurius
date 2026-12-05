---
title: "chisel — конспект репозитория (туннели TCP/UDP поверх WebSocket: клиент на Go, переподключение, keepalive, отпечаток сервера, список разрешённых адресов)"
type: repository
source: https://github.com/jpillora/chisel
local: references/chisel/
commit: 5ee6c74
version: 1.13.0
reviewed: 2026-12-05
---

# chisel — конспект

> Конспект составлен по локальному сабмодулю `references/chisel/` на коммите `5ee6c74` (тег `v1.13.0`, дата коммита 2026-10-12, лицензия MIT). Глубина чтения разная; что прочитано целиком, что частично, а что не читалось — в разделе [«Ограничения и оговорки»](#15-ограничения-и-оговорки). Ссылки на код даны в формате проекта: `references/chisel/<путь>@5ee6c74:L<от>-L<до> (имя)`; номера строк проверены по файлам. Пометка «моё наблюдение» означает вывод из чтения кода, а не утверждение авторов. Код не запускался, тесты не прогонялись.

## 1. Кратко

chisel — один исполняемый файл на Go, который работает и сервером, и клиентом. Клиент сам выходит наружу по HTTP(S), поднимает соединение до WebSocket, внутри него проводит рукопожатие SSH (`golang.org/x/crypto/ssh`) и дальше пользуется каналами SSH как потоками: один канал — одно проброшенное TCP-соединение. Свой формат кадров chisel не определяет: мультиплексирование, окна и шифрование целиком взяты у SSH. Для «Соединений» Меркурия это ближайший образец **клиентской части**: цикл переподключения с нарастающей паузой, keepalive с таймаутом ответа, закрепление отпечатка сервера, вход по логину и паролю со списком разрешённых адресов, который перечитывается без перезапуска, выход через HTTP CONNECT или SOCKS5, проброс half-close. Выполнения команд, передачи файлов, снимков экрана и собственного протокола в chisel нет — это мы делаем сами, и каналы SSH не используем.

## 2. Карта репозитория

| Путь | Что внутри |
|---|---|
| [README.md](../../references/chisel/README.md) | Установка, справка по флагам сервера и клиента, разделы Security, Authentication, TLS Guide, SOCKS5, CDN, таблица переменных окружения (L502–L523), журнал изменений |
| [main.go](../../references/chisel/main.go) | Разбор командной строки, значения по умолчанию (`--keepalive 25s`, `--max-retry-count -1`), текст справки по формату remote |
| [client/client.go](../../references/chisel/client/client.go) | `Config`, `NewClient` (схема адреса, TLS, разбор remotes, настройки SSH), проверка отпечатка, выбор прокси |
| [client/client_connect.go](../../references/chisel/client/client_connect.go) | Цикл соединения с backoff и одна попытка: WebSocket → SSH → запрос `config` → работа до разрыва |
| [server/server.go](../../references/chisel/server/server.go) | `Config` сервера, загрузка ключа хоста, проверка пароля, управление пользователями из кода |
| [server/server_handler.go](../../references/chisel/server/server_handler.go) | Обработчик HTTP: отбор по подпротоколу WebSocket, рукопожатие, проверка запрошенных remotes, сборка туннеля на сессию |
| [server/server_listen.go](../../references/chisel/server/server_listen.go) | Слушатель: TLS из файлов, Let's Encrypt (`autocert`), mTLS |
| [share/cnet/](../../references/chisel/share/cnet/) | `conn_ws.go` — WebSocket как `net.Conn`; `conn_rwc.go` — `io.ReadWriteCloser` как `net.Conn` с `CloseWrite`; `http_server.go` — HTTP-сервер с плавной остановкой; `meter.go`, `connstats.go` — счётчики |
| [share/tunnel/](../../references/chisel/share/tunnel/) | Ядро: `tunnel.go` (привязка SSH-соединения, keepalive), `tunnel_in_proxy.go` (слушающая сторона), `tunnel_out_ssh.go` (выходная сторона: ACL, дозвон), UDP (`*_udp.go`, `udp.go`), SOCKS (`socks*.go`), `wg.go` |
| [share/settings/](../../references/chisel/share/settings/) | `remote.go` (разбор remote), `users.go` (файл пользователей и слежение за ним), `user.go` (проверка доступа), `config.go` (JSON рукопожатия), `env.go` (переменные `CHISEL_*`) |
| [share/cio/](../../references/chisel/share/cio/) | `pipe.go` — двунаправленная копия с half-close; `logger.go`; `stdio.go` |
| [share/ccrypto/](../../references/chisel/share/ccrypto/) | Генерация ключа ECDSA (в том числе из seed), формат ключа `ck-…`, отпечаток SHA-256 |
| [share/cos/](../../references/chisel/share/cos/) | Сигналы: контекст, отменяемый по SIGINT/SIGTERM; ожидание с досрочным выходом по SIGHUP (на Windows — просто таймер) |
| [share/version.go](../../references/chisel/share/version.go) | `ProtocolVersion = "chisel-v3"` — подпротокол WebSocket и версия в строке идентификации SSH |
| [test/e2e/](../../references/chisel/test/e2e/) | Сквозные тесты клиент+сервер в одном процессе: ACL, перечитывание файла, half-close, keepalive с «замораживаемым» прокси, TLS/mTLS, SOCKS, UDP, лимит сообщения WebSocket |
| [test/bench/](../../references/chisel/test/bench/) | Нагрузочный замер и заметки `perf.md` |
| [example/](../../references/chisel/example/) | `users.json` (образец файла пользователей), руководства по обратным туннелям с авторизацией и UDP-SOCKS |
| [TASKS.md](../../references/chisel/TASKS.md) | Журнал задач выпуска 1.12: описание дефектов (keepalive без таймаута, слежение за файлом и др.) со ссылками на issues |
| [.github/](../../references/chisel/.github/) | CI (сборка и `go test ./...` на Linux, macOS, Windows), выпуск через GoReleaser, заметки к выпускам |

## 3. Слои

```
TCP → (TLS) → HTTP Upgrade → WebSocket (бинарные сообщения)
    → net.Conn-обёртка → SSH-транспорт → запросы SSH («config», «ping») и каналы «chisel»
```

### 3.1. WebSocket как `net.Conn`

`references/chisel/share/cnet/conn_ws.go@5ee6c74:L11-L90 (wsConn)`:

- `Write` — каждый вызов уходит одним бинарным сообщением WebSocket (`L77-L83`). Границы сообщений смысла не несут: это поток байтов.
- `Read` — берёт очередное сообщение; если оно длиннее буфера вызывающего, остаток сохраняется в `buff` и отдаётся следующим вызовом (`L47-L75`). Читатель один, блокировок нет.
- Предел входящего сообщения — `SetReadLimit`: по умолчанию 512 КиБ, то есть удвоенный максимальный пакет SSH (256 КиБ) (`L16-L24`, `L27-L43`). Предел действует ещё до аутентификации; `CHISEL_WS_READ_LIMIT=0` его снимает, отрицательное значение возвращает умолчание.
- `SetDeadline` ставит оба срока на соединение WebSocket (`L85-L90`).

Обратная обёртка — `references/chisel/share/cnet/conn_rwc.go@5ee6c74:L9-L67 (rwcConn)`: канал SSH превращается в `net.Conn` для встроенного SOCKS-сервера; сроки — пустые операции (`L42-L52`).

### 3.2. Рукопожатие

Клиент — `references/chisel/client/client_connect.go@5ee6c74:L78-L144 (connectionOnce)`; сервер — `references/chisel/server/server_handler.go@5ee6c74:L52-L199 (handleWebsocket)`.

1. Клиент делает WebSocket-запрос с подпротоколом `chisel-v3` и своими заголовками (`client_connect.go:L89-L106`). Таймаут рукопожатия WebSocket — 45 с (`CHISEL_WS_TIMEOUT`, `L90`).
2. Сервер принимает upgrade только при совпадении `Sec-WebSocket-Protocol`; всё остальное уходит в обычный HTTP: на заданный бэкенд (`--backend`), на `/health` и `/version` или в 404 (`server_handler.go:L19-L49`). Так сервер можно спрятать за обычным сайтом.
3. Поверх обёртки идёт рукопожатие SSH: клиент проверяет ключ хоста (раздел 6) и входит по паролю; таймаут — 30 с (`CHISEL_SSH_TIMEOUT`, `references/chisel/client/client.go@5ee6c74:L188-L194`).
4. Клиент шлёт глобальный запрос SSH `config` с JSON `{Version, Remotes}` и ждёт ответа (`client_connect.go:L122-L137`; формат — `references/chisel/share/settings/config.go@5ee6c74:L8-L26`).
5. Сервер ждёт этот запрос не дольше 10 с (`CHISEL_CONFIG_TIMEOUT`, `server_handler.go:L85-L93`), проверяет каждый remote (раздел 7) и отвечает согласием или текстом ошибки. Разница версий клиента и сервера только пишется в журнал (`L114-L123`).
6. Дальше обе стороны отдают соединение в `Tunnel.BindSSH` и блокируются до разрыва (`references/chisel/share/tunnel/tunnel.go@5ee6c74:L75-L108`).

### 3.3. Что ходит по SSH

- Глобальные запросы: `config` (один раз) и `ping` → ответ `pong` (`references/chisel/share/tunnel/tunnel_out_ssh.go@5ee6c74:L18-L27 (handleSSHRequests)`).
- Каналы одного типа `chisel`; в дополнительных данных канала — строка назначения: `host:port`, `host:port/udp`, `socks` или `socks-udp-v1` (`references/chisel/share/tunnel/tunnel_in_proxy.go@5ee6c74:L158-L183 (pipeRemote)`, открытие — `L174`).
- Окна, размер пакета и порядок кадров — внутри `x/crypto/ssh`; в коде chisel их нет.

## 4. Клиент: цикл соединения и backoff

`references/chisel/client/client_connect.go@5ee6c74:L20-L75 (connectionLoop)`.

- Пауза между попытками — библиотека `jpillora/backoff` с границами `MinRetryInterval` и `MaxRetryInterval` (`L22-L25`). Умолчания — 1 с и 5 мин (`references/chisel/client/client.go@5ee6c74:L107-L118`); максимум меньше минимума поднимается до минимума.
- Число попыток: `--max-retry-count`, по умолчанию `-1` — без ограничения (`references/chisel/main.go@5ee6c74:L321-L327 (newClientOptions)`). При исчерпании клиент выходит с ошибкой, то есть с ненулевым кодом (`client_connect.go:L57-L64`).
- **Счётчик пауз сбрасывается только после «настоящего» соединения**: попытка считается удачной, если от отправки `config` до разрыва прошло больше 5 с (`L142`, сброс — `L34-L37`). Сервер, который принимает и сразу рвёт, не превращает клиента в быстрый цикл.
- Отмена контекста — штатное завершение, даже если последняя попытка заодно исчерпала лимит (`L28-L33`).
- Ошибка «use of closed network connection» приравнивается к обычному разрыву и не печатается (`L41-L44`).
- Ожидание прерывается сигналом SIGHUP — «попробуй сейчас» (`L65-L73`; `references/chisel/share/cos/signal.go@5ee6c74:L35-L48 (AfterSignal)`); на Windows сигнала нет, только таймер (`references/chisel/share/cos/signal_windows.go@5ee6c74:L13-L20`).
- Слушающие сокеты клиента живут отдельно от цикла соединения (`references/chisel/client/client.go@5ee6c74:L255-L278 (Start)`): пока связи нет, входящее соединение ждёт её до 35 с (`CHISEL_SSH_WAIT`, чуть больше таймаута SSH) и затем закрывается (`references/chisel/share/tunnel/tunnel.go@5ee6c74:L111-L135 (getSSH)`).

Моё наблюдение: множитель и джиттер не заданы, то есть берутся умолчания библиотеки `jpillora/backoff` (её в сабмодуле нет; по памяти — множитель 2, джиттер выключен, не проверено). Без джиттера все клиенты после перезапуска сервера возвращаются одновременно.

Моё наблюдение: цикл не различает ошибки. Отказ аутентификации, неверный отпечаток и отказ сервера на `config` повторяются с той же паузой, что и обрыв сети (`client_connect.go:L110-L137` возвращают обычную ошибку).

## 5. Keepalive

`references/chisel/share/tunnel/tunnel.go@5ee6c74:L189-L234 (keepAliveLoop, keepAlivePing)`.

- Интервал — `--keepalive`, по умолчанию 25 с на обеих сторонах (`references/chisel/main.go@5ee6c74:L169`, `L323`); `0` выключает. Обоснование в справке: транспорт — HTTP, промежуточные прокси закрывают простаивающие соединения; README советует держать 25 с под таймауты CDN (`references/chisel/README.md@5ee6c74:L498-L500`).
- Пинг — запрос SSH `ping` с ожиданием ответа; ответ ждут не дольше `CHISEL_PING_TIMEOUT`, по умолчанию — тот же интервал (`L191`). Нет ответа или ответ не `pong` — соединение закрывается, и срабатывает цикл переподключения (`L206-L212`).
- Зачем таймаут: на мёртвом TCP (сон и пробуждение ноутбука, истёкший NAT, жёсткая перезагрузка сервера) RST не приходит, и запрос без таймаута висит до повторных передач ядра — 15 минут и больше. Это самая частая жалоба в трекере (`references/chisel/TASKS.md@5ee6c74:L8-L33`); исправлено в 1.12.
- Пингуют обе стороны независимо. Худшее время обнаружения мёртвой связи при умолчаниях — интервал плюс таймаут, около 50 с (моё наблюдение).
- Тесты: `references/chisel/share/tunnel/tunnel_keepalive_test.go` и сквозной `references/chisel/test/e2e/keepalive_test.go@5ee6c74:L93-L98 (TestKeepAliveReconnect)` — прокси, который перестаёт передавать пакеты, не закрывая соединение.

## 6. Проверка сервера: отпечаток и TLS

**Отпечаток** — `references/chisel/client/client.go@5ee6c74:L216-L252 (verifyServer, verifyLegacyFingerprint)`:

- отпечаток — SHA-256 от открытого ключа хоста SSH в base64, 44 символа (`references/chisel/share/ccrypto/keys.go@5ee6c74:L31-L35 (FingerprintKey)`);
- задан `--fingerprint` и не совпал — рукопожатие SSH отклоняется;
- **не задан — принимается любой ключ** (`L217-L220`); справка называет флаг «настоятельно рекомендуемым», но не обязательным;
- старые отпечатки MD5 принимаются только полные: совпадение по префиксу давало бы ложное «проверено» (`L237-L252`);
- ключ сервера — ECDSA из файла `--keyfile`, из seed `--key` (устарело) или случайный на каждый запуск (`references/chisel/server/server.go@5ee6c74:L79-L120`). Со случайным ключом закрепление отпечатка ломается при каждом рестарте сервера.

Проверка идёт **внутри** WebSocket, поэтому переживает посредника, который завершает TLS (CDN, обратный прокси): README прямо опирается на это (`references/chisel/README.md@5ee6c74:L436`, `L498-L500`).

**TLS клиента** — `references/chisel/client/client.go@5ee6c74:L119-L151`: включается схемой `https`/`wss`; `--tls-ca` заменяет системные корни, `--tls-skip-verify` отключает проверку цепочки и имени, `--tls-cert` + `--tls-key` дают клиентский сертификат (оба или ни одного); `--sni` и `--hostname` меняют `ServerName` (`references/chisel/main.go@5ee6c74:L341-L348`).

**TLS сервера** — `references/chisel/server/server_listen.go@5ee6c74:L24-L137`: сертификат из файлов либо Let's Encrypt через `autocert` (кеш в `~/.cache/chisel`); `--tls-ca` включает обязательный клиентский сертификат (`RequireAndVerifyClientCert`, `L133-L135`).

## 7. Аутентификация и список разрешённых адресов

**Вход.** Метод SSH «пароль». Сервер сверяет пароль за постоянное время (`references/chisel/server/server.go@5ee6c74:L198-L217 (authUser)`). Если пользователей нет вовсе — пускают всех (`L200-L203`). Строка `--auth` без двоеточия — ошибка запуска на обеих сторонах, а не молча выключенная аутентификация (`L64-L72`; `references/chisel/client/client.go@5ee6c74:L183-L187`). Неудачные входы пишутся в журнал с именем и адресом.

**Файл пользователей** (`--authfile`) — JSON-объект `"<user>:<pass>": ["<regex>", …]` (образец — `references/chisel/example/users.json`). Разбор — `references/chisel/share/settings/users.go@5ee6c74:L201-L241 (loadUserIndex)`:

- пустая строка или `*` — доступ ко всему (`L222-L223`);
- остальное — регулярные выражения Go, **без неявных якорей**: `10.0.0.1:80` совпадёт и с `210.0.0.1:8080`. При загрузке сервер предупреждает о шаблонах без `^` и `$` (`L229-L232`), но принимает их;
- с чем сравнивают — `references/chisel/share/settings/remote.go@5ee6c74:L241-L251 (UserAddr)`: `host:port` для обычного remote, `R:<интерфейс>:<порт>` для обратного, слово `socks` для SOCKS;
- доступ — совпадение с любым шаблоном (`references/chisel/share/settings/user.go@5ee6c74:L24-L33 (HasAccess)`).

**Перечитывание без перезапуска** — `references/chisel/share/settings/users.go@5ee6c74:L111-L192 (addWatchEvents, watchHit)`:

- наблюдают за **каталогом**, а не за файлом: редакторы и оркестраторы заменяют файл (tmp+rename, подмена символической ссылки configmap), и слежение за файлом теряется (`L122-L129`);
- всплеск событий сводится в одну перезагрузку паузой 100 мс, чтобы не прочитать недописанный файл (`L133-L138`);
- раз в секунду сверяется реальный путь — запасной вариант там, где события о подмене ссылки не приходят (`L139-L144`, `L160-L165`);
- неразобранный файл не применяется: остаётся прежний набор (`L154-L159`);
- пользователь из `--auth` «закреплён»: переживает перезагрузки и побеждает при совпадении имён (`L83-L88`, `L238-L239`).

**Где проверяется доступ — дважды:**

1. при рукопожатии — каждый remote из запроса `config` (`references/chisel/server/server_handler.go@5ee6c74:L124-L146`);
2. на каждом новом канале — на выходной стороне, по фактическому адресу из данных канала (`references/chisel/share/tunnel/tunnel_out_ssh.go@5ee6c74:L55-L64`). Пользователь при этом заново ищется по имени в живом индексе, поэтому правка файла действует на новые туннели уже подключённых клиентов, а удалённый пользователь теряет доступ сразу (`server_handler.go:L166-L175`). Уже открытые туннели не рвутся.

До 1.12 проверка была только в пункте 1, а SOCKS обходил список целиком — в README это помечено как ломающее исправление (`references/chisel/README.md@5ee6c74:L406-L418`).

## 8. Remotes, обратные туннели, SOCKS

**Формат** `<local-host>:<local-port>:<remote-host>:<remote-port>/<protocol>`, с сокращениями. Разбор — `references/chisel/share/settings/remote.go@5ee6c74:L46-L151 (DecodeRemote)`: строка режется регулярным выражением, понимающим IPv6 в скобках (`L52`), и читается с конца, чтобы удалённая часть давала умолчания локальной (`L57-L110`). Умолчания: локальный хост `0.0.0.0` (для SOCKS — `127.0.0.1:1080`), удалённый хост `127.0.0.1`, протокол `tcp` (`L111-L134`). Примеры — в комментарии `L12-L36` и в `remote_test.go`.

**Прямой туннель:** клиент слушает локальный порт, сервер дозванивается до цели. **Обратный** (префикс `R:`): сервер слушает, клиент дозванивается до цели в своей сети — это наш случай.

Ворота обратного режима:

- сервер принимает remote с `R:` только при флаге `--reverse` (`references/chisel/server/server_handler.go@5ee6c74:L135-L140`) и сам проверяет, что может слушать запрошенный порт (`L141-L145`); слушающая часть туннеля на сервере включается тем же флагом (`Inbound: s.config.Reverse`, `L159-L165`);
- клиент принимает каналы от сервера, только если сам указал хотя бы один обратный remote (`Outbound: hasReverse`, `references/chisel/client/client.go@5ee6c74:L195-L202`); иначе канал отклоняется (`references/chisel/share/tunnel/tunnel_out_ssh.go@5ee6c74:L35-L40`).

Моё наблюдение: у клиента списка разрешённых адресов нет — поле `ACL` заполняет только сервер (`server_handler.go:L169-L175`). Клиент, включивший обратный режим, дозвонится до любого `host:port`, который назовёт сервер в данных канала, а не только до целей из своей командной строки. Доверие к серверу полное.

**SOCKS.** Встроенный SOCKS5 работает на выходной стороне: на сервере при `--socks5`, на клиенте — при remote `R:socks` (`Socks: hasReverse && hasSocks`, `client.go:L200`). Канал с назначением `socks` обслуживает библиотека `armon/go-socks5` (`references/chisel/share/tunnel/tunnel_out_ssh.go@5ee6c74:L113-L115`); список разрешённых адресов видит только слово `socks`, а не конечные цели. Вариант `udpsocks` добавляет UDP ASSOCIATE со своим разбором SOCKS на слушающей стороне (`references/chisel/share/tunnel/socks_proxy.go@5ee6c74:L185-L290 (handle)`) и лимитами: пакет 9012 байт, 100 ассоциаций, простой 15 с (`references/chisel/share/tunnel/socks.go@5ee6c74:L172-L189 (socksUDPLimits)`).

## 9. Выход через прокси

`references/chisel/client/client.go@5ee6c74:L280-L310 (setProxy)`; адрес — флаг `--proxy`, учётные данные — в URL (`L176-L182`).

- Схема не `socks*` — HTTP CONNECT: адрес отдаётся в `Dialer.Proxy` библиотеки `gorilla/websocket` (`L281-L287`).
- `socks://`, `socks5://`, `socks5h://` — SOCKS5 через `golang.org/x/net/proxy`; имена всегда разрешает прокси (`L288-L309`). Другие схемы `socks*` — ошибка.
- Свой способ дозвона подставляется полем `Config.DialContext` (`L45`; `references/chisel/client/client_connect.go@5ee6c74:L95`).

Моё наблюдение: переменные `HTTP_PROXY`/`HTTPS_PROXY` не читаются — `Dialer.Proxy` задаётся только при `--proxy`. Сквозных тестов прокси нет: `references/chisel/test/e2e/proxy_test.go` состоит из комментария `TODO`; есть только проверка схем (`client/client_proxy_test.go`).

## 10. Туннель: half-close, ошибки, таймауты

**Копирование** — `references/chisel/share/cio/pipe.go@5ee6c74:L14-L60 (Pipe)`:

- два направления копируются независимо;
- чистый EOF в одном направлении → `CloseWrite` на получателе, второе направление продолжает работать (`L27-L46`);
- ошибка копирования → закрываются оба конца сразу (`L22-L25`);
- к возврату оба конца закрыты всегда (`L47-L49`);
- если получатель не умеет half-close — полное закрытие: лучше потерять обратный трафик, чем зависнуть на half-close, которого не было (`L52-L60`; то же в `references/chisel/share/cnet/conn_rwc.go@5ee6c74:L54-L67`).

До 1.12 `CloseWrite` превращался в полный разрыв, и ответ сервера, который отвечает после EOF, терялся — см. `references/chisel/test/e2e/halfclose_test.go@5ee6c74:L16-L20`.

**Дозвон до принятия канала** — `references/chisel/share/tunnel/tunnel_out_ssh.go@5ee6c74:L65-L86`: выходная сторона сначала соединяется с целью (таймаут 30 с, `CHISEL_DIAL_TIMEOUT`, `L70`) и только потом принимает канал. Неудача — отказ канала с причиной `ConnectionFailed` и текстом ошибки, запрет политики — `Prohibited`. Слушающая сторона при отказе закрывает локальное соединение без данных (`references/chisel/share/tunnel/tunnel_in_proxy.go@5ee6c74:L173-L178`).

**Прочее:**

- частичная неудача привязки портов откатывает уже привязанные (`references/chisel/share/tunnel/tunnel.go@5ee6c74:L162-L174`);
- разрыв соединения закрывает все каналы — возобновления сессии нет, каждое проброшенное соединение обрывается;
- остановка сервера: SIGINT/SIGTERM отменяют контекст, второй сигнал завершает процесс немедленно (`references/chisel/share/cos/common.go@5ee6c74:L12-L30`); HTTP-запросы дорабатывают до 5 с (`CHISEL_SHUTDOWN_GRACE`, `references/chisel/share/cnet/http_server.go@5ee6c74:L57-L72`), туннели закрывают их владельцы;
- сессии и отказы пишутся в журнал уровня info: пользователь, адрес, remotes, длительность (`references/chisel/server/server_handler.go@5ee6c74:L149-L157`, `L193-L198`).

## 11. Тесты

- Модульные лежат рядом с кодом: повторы и выход по исчерпании (`client/client_retry_test.go`), отпечаток (`client/client_test.go`, `client_fingerprint_test.go`), предел сообщения WebSocket (`share/cnet/conn_ws_test.go`), half-close обёртки (`share/cnet/conn_rwc_test.go`), слежение за файлом пользователей — запись на месте, переименование, подмена ссылки, битый JSON (`share/settings/users_watch_test.go`), разбор remote (`share/settings/remote_test.go`), keepalive (`share/tunnel/tunnel_keepalive_test.go`).
- Сквозные — `test/e2e/`: сервер и клиент поднимаются в одном процессе на свободных портах (`references/chisel/test/e2e/setup_test.go@5ee6c74:L29-L181`); сертификаты для TLS генерируются на лету (`cert_utils_test.go`). Сеть наружу и секреты не нужны.
- Приёмы, полезные нам: «замораживаемый» прокси между клиентом и сервером для проверки keepalive (`test/e2e/keepalive_test.go`), цель «читает до EOF, потом отвечает» для half-close (`test/e2e/halfclose_test.go`), слишком большое сообщение до аутентификации (`test/e2e/ws_limit_test.go`), разрыв между рукопожатием и `config` (`test/e2e/preconfig_test.go`), удаление пользователя при живом соединении (`test/e2e/acl_reload_test.go`).
- CI: `go build` и `go test -v ./...` на Linux, macOS и Windows (`references/chisel/.github/workflows/ci.yml@5ee6c74:L24-L44`).

## 12. Практика: что берём для «Соединений» и от чего отступаем

### 12.1. Числа и умолчания

| Что | Значение в chisel | Где | Для «Соединений» |
|---|---|---|---|
| Интервал keepalive | 25 с, обе стороны | `main.go:L169`, `L323` | Берём 25 с: под типичный минутный таймаут простоя у прокси и CDN |
| Таймаут ответа на пинг | равен интервалу | `share/tunnel/tunnel.go:L191` | Берём сам приём (пинг обязан иметь таймаут), но короче — около 10 с, как в yamux |
| Пауза переподключения | от 1 с до 5 мин | `client/client.go:L107-L113` | Берём границы; добавляем джиттер |
| Сброс паузы | сессия прожила > 5 с | `client/client_connect.go:L142` | Берём как есть |
| Число попыток | без ограничения | `main.go:L324` | Берём: клиент — служба, сдаваться не должен |
| Рукопожатие WebSocket | 45 с | `client/client_connect.go:L90` | Берём порядок величины |
| Рукопожатие протокола | 30 с (SSH) | `client/client.go:L193` | Наше рукопожатие — один JSON-RPC-обмен; 10–30 с |
| Ожидание первого сообщения клиента на сервере | 10 с | `server/server_handler.go:L89` | Берём: молчащее соединение закрывается |
| Дозвон до цели туннеля | 30 с | `share/tunnel/tunnel_out_ssh.go:L70` | Берём; дозвон — до подтверждения открытия потока |
| Предел сообщения WebSocket | 512 КиБ | `share/cnet/conn_ws.go:L22-L23` | Берём приём: жёсткий предел на обеих сторонах, действующий до аутентификации; число — под наш размер кадра (см. конспект yamux) |
| Плавная остановка сервера | 5 с | `share/cnet/http_server.go:L66` | У нас остановку ведёт приложение на AMPHP; берём идею «сообщить и дать доработать» |
| Перечитывание списка адресов | пауза 100 мс, сверка раз в 1 с | `share/settings/users.go:L136`, `L143` | Не нужно: правила лежат в базе, а не в файле |

### 12.2. Берём

1. **Клиент выходит наружу сам, версия протокола — в подпротоколе WebSocket.** Сервер отбирает «своих» по `Sec-WebSocket-Protocol` до любого разбора (`references/chisel/server/server_handler.go@5ee6c74:L19-L31`); несовместимая версия — понятная запись в журнале.
2. **Цикл «одна попытка — блокировка до разрыва — пауза»** с критерием удачного соединения по времени жизни (`references/chisel/client/client_connect.go@5ee6c74:L20-L75`, `L142`).
3. **Keepalive с таймаутом и закрытием соединения при молчании** — единственный способ заметить мёртвый TCP после сна ноутбука (`references/chisel/share/tunnel/tunnel.go@5ee6c74:L189-L234`).
4. **Двойная проверка доступа:** при объявлении и на каждом открытии потока, с повторным поиском правил в живом источнике — отзыв действует на новые потоки сразу (`references/chisel/server/server_handler.go@5ee6c74:L166-L175`; `references/chisel/share/tunnel/tunnel_out_ssh.go@5ee6c74:L55-L64`).
5. **Дозвон до подтверждения потока** и разные причины отказа — «запрещено» и «не дозвонились» (`references/chisel/share/tunnel/tunnel_out_ssh.go@5ee6c74:L65-L86`).
6. **Half-close по правилам `cio.Pipe`:** EOF → закрыть запись получателю, ошибка → закрыть оба конца, нет half-close → полное закрытие (`references/chisel/share/cio/pipe.go@5ee6c74:L14-L60`). В нашем кадре это флаги FIN и RST.
7. **Выход через HTTP CONNECT и SOCKS5 одной настройкой** с учётными данными в URL (`references/chisel/client/client.go@5ee6c74:L280-L310`); `gorilla/websocket` и `x/net/proxy` дают это без своего кода.
8. **Свои корни и клиентский сертификат TLS** как необязательные настройки (`references/chisel/client/client.go@5ee6c74:L119-L151`).
9. **Строка без двоеточия, пустой набор правил, неразобранная конфигурация — ошибка запуска, а не «без защиты»** (`references/chisel/server/server.go@5ee6c74:L64-L72`).
10. **Приёмы сквозных тестов** из раздела 11: всё в одном процессе, без сети и секретов — подходит под правила CI проекта.

### 12.3. Отступаем

| Что в chisel | Что делаем мы и почему |
|---|---|
| SSH поверх WebSocket, каналы SSH как потоки | Свой протокол: JSON-RPC в текстовых кадрах, данные в бинарных, своё окно на поток. Второй слой шифрования и рукопожатия поверх WSS не нужен, а в PHP на сервере потребовалась бы серверная реализация SSH |
| Поток байтов поверх сообщений WebSocket (`wsConn.Read` с остатком) | Один кадр протокола — одно сообщение WebSocket; границы сообщений несут смысл, склейка не нужна |
| Отпечаток необязателен: без `--fingerprint` принимается любой ключ | Проверка сервера обязательна. Моё наблюдение: SSH-ключа у нас нет, а TLS завершает обратный прокси с меняющимся сертификатом, поэтому закреплять надо либо открытый ключ сервера приложения (подпись вызова в рукопожатии), либо полагаться на обычную проверку цепочки TLS — это решение для спецификации «Соединений» |
| Пароль в командной строке и файл `user:pass` | Токен устройства, выданный агентом и отзываемый; на сервере — только хеш. В заголовке запроса upgrade (у chisel есть произвольные заголовки, `Config.Headers`) |
| Правила — регулярные выражения без якорей | Точные `host:port` и, при необходимости, CIDR с диапазоном портов; сравнение целиком. Неявное совпадение по подстроке — источник ошибок, который авторы сами отмечают предупреждением |
| У клиента нет своего списка: в обратном режиме он дозванивается куда скажет сервер | Список разрешённых назначений хранит и проверяет сам клиент на машине пользователя; сервер может только сузить |
| Одинаковая пауза для любой ошибки | Отказ авторизации и несовместимая версия — отдельные исходы: редкие попытки и сообщение пользователю, а не бесконечный цикл с секундной паузой |
| Backoff без джиттера | Случайная добавка к паузе: после рестарта сервера клиенты не приходят разом |
| Разрыв соединения рвёт все туннели без следа | Потоки тоже рвутся, но сервер и клиент сообщают о каждом оборванном потоке его владельцу (команде, передаче файла) с причиной |
| Клиент объявляет remotes при подключении | Потоки открывает сервер по запросу агента; клиент ничего не слушает |
| Разница версий только пишется в журнал | Версия протокола согласуется в рукопожатии; несовместимая — отказ с кодом |
| SOCKS5, UDP, stdio, Let's Encrypt в сервере, «сайт-прикрытие» | Не нужны: TLS и домен — у обратного прокси, туннели — только TCP к названным адресам |

## 13. Чего chisel не даёт

- **Выполнения команд, передачи файлов, снимков экрана.** Только проброс TCP/UDP и SOCKS.
- **Своего формата кадров и управления потоком.** Окна, размер пакета, порядок отправки — внутри `x/crypto/ssh`; в репозитории нет ни одного числа про окно канала. Образец окна и кредитов — в конспекте [yamux](yamux.md).
- **Приоритета управляющих сообщений над данными.** Пинг — запрос SSH в общем потоке пакетов; как он ведёт себя под большой передачей, определяется библиотекой SSH, в коде chisel мер нет (моё наблюдение).
- **Возобновления после разрыва.** Новое соединение — новое рукопожатие и новые каналы.
- **Согласия пользователя машины.** Нет подтверждений, журнала на стороне клиента, ограничения по времени или объёму.
- **Отзыва уже открытого туннеля.** Удаление пользователя из файла закрывает доступ к новым туннелям, открытые продолжают работать (`references/chisel/README.md@5ee6c74:L412`).
- **Ограничений нагрузки.** Нет лимита числа каналов на сессию и числа сессий на пользователя (в прочитанном коде не найдено; лимиты есть только у UDP).

## 14. Под какие вопросы открывать

| Вопрос | Куда смотреть |
|---|---|
| Как устроен цикл переподключения и когда сбрасывается пауза | `client/client_connect.go` L20–L75, L142; `client/client_retry_test.go` |
| Умолчания пауз и числа попыток | `client/client.go` L107–L118; `main.go` L321–L327 |
| Как обнаруживается мёртвое соединение | `share/tunnel/tunnel.go` L189–L234; `TASKS.md` L8–L33; `test/e2e/keepalive_test.go` |
| Как WebSocket становится `net.Conn` и какой предел сообщения | `share/cnet/conn_ws.go` L11–L90; `share/cnet/conn_ws_test.go` |
| Порядок рукопожатия клиента и сервера | `client/client_connect.go` L78–L144; `server/server_handler.go` L52–L148 |
| Как сервер отличает клиента от обычного HTTP-запроса | `server/server_handler.go` L19–L49; `share/version.go` L8–L12 |
| Проверка отпечатка сервера | `client/client.go` L216–L252; `share/ccrypto/keys.go` L31–L35; README L400–L404 |
| Настройки TLS клиента и сервера, mTLS | `client/client.go` L49–L56, L119–L151; `server/server_listen.go` L16–L137; README L420–L436; `test/e2e/tls_test.go` |
| Формат файла пользователей и перечитывание | `share/settings/users.go` L98–L241; `example/users.json`; README L406–L418; `share/settings/users_watch_test.go` |
| Где и как проверяется доступ к адресу | `server/server_handler.go` L124–L146, L166–L175; `share/tunnel/tunnel_out_ssh.go` L55–L64; `share/settings/remote.go` L241–L251; `test/e2e/acl_channel_test.go`, `acl_reload_test.go` |
| Формат remote и его разбор | `share/settings/remote.go` L12–L151; `main.go` L238–L310; `share/settings/remote_test.go` |
| Обратные туннели и флаг `--reverse` | `server/server_handler.go` L135–L145, L159–L191; `client/client.go` L195–L202; `example/reverse-tunneling-authenticated.md` |
| Выход клиента через прокси | `client/client.go` L176–L182, L280–L310; `client/client_proxy_test.go` |
| Half-close и обработка ошибок копирования | `share/cio/pipe.go`; `share/cnet/conn_rwc.go` L54–L67; `test/e2e/halfclose_test.go` |
| Отказ при недоступной цели | `share/tunnel/tunnel_out_ssh.go` L65–L86; `share/tunnel/tunnel_in_proxy.go` L158–L183 |
| SOCKS5 и UDP | `share/tunnel/socks.go`, `socks_proxy.go`, `socks_udp.go`, `*_udp.go`; `example/udpsocks.md` |
| Все настраиваемые таймауты одним списком | README L502–L523; `share/settings/env.go` |
| Плавная остановка | `share/cos/common.go` L12–L30; `share/cnet/http_server.go` L46–L74 |
| Работа за CDN | README L498–L500 |

## 15. Ограничения и оговорки

**Что прочитано.**

- Целиком: `client/client.go`, `client/client_connect.go`, `server/server.go`, `server/server_handler.go`, `server/server_listen.go`, `share/cnet/conn_ws.go`, `conn_rwc.go`, `http_server.go`, `connstats.go`, `share/cio/pipe.go`, `share/tunnel/tunnel.go`, `tunnel_in_proxy.go`, `tunnel_out_ssh.go`, `wg.go`, `socks.go`, `udp.go`, весь `share/settings/` кроме тестов, `share/version.go`, `share/compat.go`, `share/ccrypto/keys.go`, весь `share/cos/` кроме `pprof.go`, `go.mod`, `example/users.json`.
- Частично: `main.go` (L150–L367), `README.md` (L398–L436, L498–L582 и заголовки остального), `share/tunnel/socks_proxy.go` (L170–L294), `TASKS.md` (первые 60 строк из 684), `test/e2e/halfclose_test.go` и `keepalive_test.go` (начало и комментарии), `test/e2e/setup_test.go` (сигнатуры), `.github/workflows/ci.yml` (первые 60 строк). По остальным тестам — только имена функций.
- Не читал: `share/tunnel/socks_udp.go`, `tunnel_in_proxy_udp.go`, `tunnel_out_ssh_udp.go`, `share/cnet/meter.go`, `share/cio/logger.go`, `stdio.go`, `share/ccrypto/determ_rand.go`, `generate_key_go119.go`, `keys_helpers.go`, тела тестов, `test/bench/`, `example/*.md`, `.github/releases/`, `goreleaser.yml`, `promote.yml`, `Makefile`.
- Ничего не запускалось.

**Что не проверено.**

- Зависимости в сабмодуль не входят. Поведение `jpillora/backoff` (множитель, джиттер), окна и размер пакета каналов `x/crypto/ssh`, разбор прокси в `gorilla/websocket` и `x/net/proxy` описаны по памяти или не описаны вовсе; число 256 КиБ для пакета SSH взято из комментария chisel (`share/cnet/conn_ws.go:L16-L22`).
- Утверждение «самая частая жалоба в трекере» и описание дефектов до 1.12 — слова авторов из `TASKS.md` и README.
- UDP и UDP-SOCKS разобраны только по сигнатурам и лимитам; для «Соединений» они не нужны.

**Мои наблюдения по коду.**

- Без `--fingerprint` клиент принимает любой ключ сервера (`client/client.go:L217-L220`); защита от подмены тогда держится только на TLS, а при `http://` её нет.
- Клиент в обратном режиме не ограничивает адреса, к которым дозванивается по просьбе сервера (раздел 8).
- Цикл переподключения не различает постоянные и временные ошибки, джиттера нет (раздел 4).
- Сервер без пользователей пускает всех (`server/server.go:L200-L203`) — режим по умолчанию открытый.
- `CheckOrigin` у сервера всегда возвращает `true` (`server/server.go:L49-L53`): для не-браузерного клиента это нормально, но проверка источника не выполняется.
- Версии клиента и сервера сравниваются только для записи в журнал; совместимость решает строка подпротокола.
