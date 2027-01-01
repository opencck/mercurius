---
title: "kimi-code — официальный клиент Kimi Code: как он ходит в API подписки и платформы"
type: repository
source: https://github.com/MoonshotAI/kimi-code
local: references/kimi-code/
commit: a6ac07d
reviewed: 2027-01-01
---

# kimi-code — официальный клиент Kimi Code

Формат ссылок: `<файл>:L<от>-L<до> (имя)` — сокращение от `references/kimi-code/<файл>@a6ac07d:L<от>-L<до>`; в коде
Меркурия ссылка пишется полностью, с префиксом `ref:`. Репозиторий — монорепозиторий на TypeScript (MIT): CLI
`kimi`, настольное приложение, расширение VS Code, сервер ACP. Он большой (~7 тыс. файлов); **для API Kimi
Меркурию нужны два каталога** — `packages/core/src/llm/builtin/` (протоколы и провайдер `kimi`) и
`packages/oauth/src/` (вход, список моделей, квота) — разделы 2–8. Для «Подключений» и настольного клиента
отдельно прочитаны `packages/remote-control/`, `packages/agent-core-v2/src/remote/` и `apps/desktop/` — разделы
9–11. Остальное не читалось. Под правки по наблюдению отдельно прочитаны три файла
`packages/agent-core-v2/src/` — «Дополнение 2027-01-01».

**Под какие вопросы открывать:** адреса, модели, запрос, ошибки, квота API Kimi — разделы 2–7; как машина отдаёт
себя наружу через relay, регистрация и список устройств — раздел 9; протокол «файлы и процессы на другой машине»
(методы, кадры, пределы, поток вывода) — раздел 10; устройство настольного приложения на Electron — раздел 11.

## 1. Зачем Меркурию

Источник фактов об API подписки Kimi Code, которых нет в документации или которые в ней расходятся: запрос квоты,
разбор списка моделей, коды исчерпания, адреса регионов, форма запроса мышления. Провайдеры Меркурия `moonshot:`
(платформа) и `kimi:` (подписка) — [Kimi: ключ API и подписка](../../brief/models.md#kimi-ключ-api-и-подписка).

## 2. Адреса и регионы

| Что | Где | Суть |
|---|---|---|
| Платформа по умолчанию | `packages/core/src/llm/builtin/provider/kimi/protocol.ts:L30` | `https://api.moonshot.ai/v1` |
| Подписка, два региона | `packages/oauth/src/region.ts:L29-L46` (`KIMI_REGION_PROFILES`) | `mainland-cn` — `https://api.kimi.com/coding/v1`, вход `auth.kimi.com`; `global` — `https://api.kimi.ai/coding/v1`, вход `auth.kimi.ai` |
| Предустановки | `packages/app-core/src/lib/providerPresets.ts:L101-L104` | те же два адреса подписки под разными именами |
| Переопределение | `packages/oauth/src/managed-usage.ts:L17-L19` (`kimiCodeBaseUrl`) | `KIMI_CODE_BASE_URL` |

Ключи и адреса не взаимозаменяемы: ключ подписки на адресе платформы и наоборот — 401 (справочник ошибок,
[kimi-api.md](kimi-api.md), раздел 5).

## 3. Список моделей: `GET {адрес}/models`

Оба адреса отдают модели **с признаками** — каталог Меркурия строится из ответа, без таблиц в коде.

- **Подписка** — `packages/oauth/src/managed-kimi-code.ts:L394-L431 (toModelInfo)`, `L433-L472 (parseModelReasoning)`,
  `L503-L538 (fetchManagedKimiCodeModels)`. Запись: `id`, `display_name`, `limit.context` (окно; без него запись —
  ошибка), `modalities.input` (`image`, `video`), `reasoning.type` (`only` — думает всегда, `both`, `none`),
  `reasoning.effort.valid` и `reasoning.effort.default`, `supports_tool_use` (по умолчанию да), `tools.dynamic_load`,
  `protocol`. Ответ 401/402/403 на список — ошибка доступа (`L521-L529`).
- **Платформа** — `packages/oauth/src/open-platform.ts:L47-L74 (toModelInfo)`, `L107-L134 (fetchOpenPlatformModels)`.
  Запись: `id`, `context_length`, `supports_reasoning`, `supports_image_in`, `supports_video_in`, `supports_tool_use`,
  `supports_thinking_type` (`only`/`both`/`no`), `think_efforts` (`support`, `valid_efforts`, `default_effort`),
  `display_name`. Цен в списке нет.

## 4. Запрос модели (Chat Completions)

`packages/core/src/llm/builtin/provider/kimi/protocol.ts:L141-L175 (kimiOpenAIProtocol)`:

- **Мышление** — `L77-L88 (kimiOpenAIThinkingParams)`: клиент шлёт `thinking: {type: "enabled", effort, keep}` либо
  `{type: "disabled"}`. **Расходится с документацией:** справка Kimi Code (модели) и документация платформы для K3 и
  K3.1 описывают верхнее поле `reasoning_effort` и запрещают `thinking` у K3. Меркурий идёт по документации
  (`reasoning_effort`); форма клиента — запасная, если проверка вживую покажет отказ.
- **Потолок ответа** — `L150`: `max_completion_tokens`; `L68-L75 (fillKimiMaxOutputTokens)` — остаток окна.
- **Инструменты** — `L51-L66 (convertKimiTool)`: имя на `$` — встроенный инструмент (`builtin_function`), иначе
  `function` со схемой через `normalizeKimiToolSchema`.
- **Ход ассистента с вызовами** — `L90-L121 (applyKimiMessageExtras)`: пустой текст (без учёта рассуждения)
  убирается из сообщения целиком.
- **Идентификатор запроса** — заголовок ответа `x-trace-id` (`L142`).
- **Возврат рассуждения** — `packages/core/src/llm/builtin/protocol/openai/lower.ts:L112-L212 (lowerMessage)`:
  рассуждение хода уходит обратно полем `reasoning_content`; при `keep: "all"` (`preserveThinking`) поле ставится
  у каждого хода ассистента, даже пустое (`L204-L210`).
- **Разбор ответа** — `packages/core/src/llm/builtin/protocol/openai/decode.ts:L77-L83` (`reasoning_content`,
  `reasoning_details`, `reasoning`), `L188-L200 (parseUsage)`: чтение из кеша — `usage.cached_tokens` либо
  `usage.prompt_tokens_details.cached_tokens`, `prompt_tokens` включает кеш. В потоке usage ищется и в
  `choices[0].usage` (`L318`).

## 5. Схемы инструментов

`packages/core/src/llm/builtin/provider/kimi/schema.ts:L97-L99 (normalizeKimiToolSchema)`: раскрыть локальные `$ref`
(`L3-L14 derefJsonSchema`, `L129-L170`), затем каждому узлу без `type` (кроме `$ref`, `anyOf`, `oneOf`, `allOf`,
`if`/`then`/`else`, `not`) вывести тип по `enum`/`const` или по ключам структуры (`L263-L331`); у узла с `type`,
противоречащим `enum`, тип исправляется (`L277-L296`). Смешанные типы в `enum` — ошибка. Сверено с hermes
`agent/moonshot_schema.py`: hermes добавляет `required` у объектов, убирает ветви `null` в `anyOf`, `nullable` и
`null`/`""` из перечислений — в Меркурии взято объединение обоих.

## 6. Ошибки

`packages/core/src/llm/builtin/provider/kimi/errors.ts:L29-L56 (classifyKimiQuotaError)`: 429 с кодом или типом
`exceeded_current_quota_error` (ищется на трёх уровнях вложенности) — **исчерпанная квота, не повторять**; время —
из `Retry-After`. Прочие 429 — обычная частота. Полный список текстов подписки — справочник ошибок Kimi Code
([kimi-api.md](kimi-api.md), раздел 5).

## 7. Квота подписки: `GET {адрес}/usages`

`packages/oauth/src/managed-usage.ts`: адрес — `L21-L23 (kimiCodeUsageUrl)`; запрос — `L218-L256 (fetchManagedUsage)`,
`Authorization: Bearer <токен>`, тайм-аут 8 с, 401 — ключ, 404 — адрес без квоты. Ответ (`L108-L153`):
`usages.limit_5h`, `limit_7d`, `limit_month_total`, `limit_month_code` — каждое `{used_ratio, reset_time}`;
`boosterWallet` — кошелёк «Extra Usage» (`L155-L185`: `balance.type = BOOSTER`, `amount`, `amountLeft` в миллионных
долях цента, `monthlyChargeLimit`, `monthlyUsed`). **Клиент шлёт сюда OAuth-токен;** примет ли адрес ключ консоли —
не проверено (ждёт ключа владельца).

## 8. Чего Меркурий не берёт

- **Заголовки устройства** — `packages/oauth/src/identity.ts:L56-L69 (createKimiDeviceHeaders)`: `X-Msh-Platform`
  (`kimi_code_cli`, `L8`), `X-Msh-Version`, `X-Msh-Device-Name` (имя хоста), `X-Msh-Device-Model`,
  `X-Msh-Os-Version`, `X-Msh-Device-Id` (UUID в файле `device_id`); `User-Agent` клиента — `L71-L75`. Повторить их —
  назваться официальным клиентом, что правила Kimi Code запрещают; Меркурий шлёт свой `User-Agent`.
- Вход OAuth (`packages/oauth/src/oauth*.ts`), телеметрия, инструменты клиента, Messages и Responses API.

## 9. Remote Control: локальный сервер наружу через relay (`packages/remote-control`)

Прочитано 2026-12-05 для «Подключений» Меркурия (клиент на машине человека сам звонит на сервер). Здесь тот же
приём: машина звонит наружу и отдаёт через соединение свой локальный веб-сервер; команды и файлы остаются на ней.

- **Что это** — `docs/en/guides/web.md:L46-L67`: `kimi rc` печатает ссылку `https://code-rc.kimi.com/devices/<id>/`
  и QR-код; с телефона человек входит **тем же аккаунтом Kimi** и выбирает устройство. Один экземпляр на машину,
  около трёх устройств на аккаунт.
- **Запуск** — `packages/remote-control/src/remote-control.ts:L350-L423 (startRemoteControl)`: нужен токен
  локального сервера (`L357-L359`) и вход в Kimi (`L367-L371`); идентификатор устройства — UUID из файла
  `device_id` (`L374`; `packages/oauth/src/identity.ts:L36-L47 (createKimiDeviceId)`, права `0600`); блокировка
  «один на машину» — файл `server/rc.json` с pid (`packages/remote-control/src/lock.ts:L49-L50`), после взятия
  блокировки токен перечитывается (`L382-L386`). Возвращается `RemoteControlHandle` (`L169-L176`): `deviceId`,
  `deviceName` (имя хоста), `url`, `closed`, `close()`.
- **Регистрация** — `L544-L613 (serveCycle)`: WebSocket на `/v1/remote/create`, кадр
  `{type: "register", payload: {device_id, alias, platform, client_version, local_base_url}}` (`L548-L559`), ответ
  `register_ack` или `register_nak` с `error_code` в течение 10 с (`L75`, `L560-L568`). Затем второй сокет
  `/v1/remote/http?device_id=…&capabilities=request_chunk,response_chunk,abort` (`L44`, `L572-L575`). Отказ в
  регистрации до первого успеха — окончательная ошибка, после — запись в журнал и новая попытка (`L514-L520`).
- **Как устройство доказывает себя** — `L1021-L1056 (connectWebSocket)`: refresh-токен OAuth уходит
  подпротоколом WebSocket `kimi-code.bearer.<токен>`, при неудаче — заголовком `Authorization: Bearer`. Отдельного
  ключа устройства нет: устройство — это аккаунт плюс UUID.
- **Управляющие кадры** — `L659-L685 (handleManagementMessage)`: `open_ws` (`stream_id`, `path`, `headers`),
  `close_ws`, `disconnect` с причиной (`user_requested` — остановиться совсем, `server_shutting_down` —
  переподключиться сразу). На `open_ws` клиент открывает локальный WebSocket и третий сокет
  `/v1/remote/stream/<stream_id>`, сшивает их и отвечает `open_ws_result` (`L687-L757`); путь обязан начинаться с
  одной `/` (`L690`).
- **Что пересылается.** Только HTTP и WebSocket к локальному серверу — не произвольный TCP.
  `L803-L965 (HttpTunnel)`: запрос приходит кадрами `{type: "request", request_id, body_base64, is_last}`
  (`L818-L871`), есть `abort`; сырой запрос разбирается (`L203-L238 (parseRawHttpRequest)`) и уходит на локальный
  адрес с тайм-аутом 30 с (`L74`, `L1151-L1177 (requestLocalHttp)`). У запроса вырезаются `authorization`,
  `cookie`, `host`, `origin` и заголовки соединения (`L79-L94`), подставляется токен локального сервера
  (`L253-L271 (filterForwardRequestHeaders)`): учётные данные удалённого браузера до локального сервера не доходят.
- **Пределы** — `L53-L58`: запрос до 104 МиБ, удерживаемое в памяти — до 208 МиБ, ответ одним кадром — до 10 МиБ,
  иначе кусками по 5 МиБ; заголовки — до 64 КиБ (`L42`).
- **Живость и повторы** — `L627-L651 (watchSocket)`: ping каждые 30 с, разрыв после 300 с тишины (`L77-L78`);
  `L509-L542 (run)`: задержка `1000 · 2^min(n−1, 5)` мс с потолком 30 с (`L76`), без случайной добавки; счётчик
  сбрасывается после успешной регистрации (`L600`).
- **Список устройств и отзыв** — `packages/remote-control/src/device-client.ts:L78-L116`: `GET /v1/remote/devices`
  (поля `L13-L23`: `device_id`, `alias`, `status` `online|offline`, `platform`, `client_version`,
  `local_base_url`, даты, `last_remote_access_at`; необязательный `max_devices`), `PATCH …/<id>` — имя,
  `POST …/<id>/deactivate`, `DELETE …/<id>`. Вход — обмен токенов на cookie сессии (`POST /auth/exchange`,
  `L207-L239`), при 401 — один повторный обмен (`L152-L156`); тайм-аут 15 с (`L56`).
- **Видимость для человека у машины** — состояния `relay_connected`, `relay_disconnected`, `relay_terminated`,
  `device_connected`, `device_disconnected` (`remote-control.ts:L143-L148`), переключатель с состояниями
  `off | starting | on | stopping` (`packages/remote-control/src/manager.ts:L13-L30`, автомат `L99-L143`). Запроса
  согласия на каждое удалённое подключение в пакете нет: согласие — сам запуск `kimi rc`, выключение — `Ctrl+C`
  или `kill` по pid из `rc.json`.
- **Что берём / от чего отступаем** (моё наблюдение). Берём: регистрацию с версией клиента и именем машины,
  отдельные кадры открытия и закрытия потока с результатом, пределы по байтам и кускам, список устройств с
  «последним доступом» и отключением, события подключения для интерфейса, блокировку одного экземпляра. Отступаем:
  не три сокета, а один с потоками внутри; не refresh-токен аккаунта, а свой ключ подключения; случайная добавка
  к задержке; явное согласие и журнал на стороне машины — у Kimi удалённая сторона получает всё, что умеет
  локальный сервер, без подтверждения у машины.
- Не прочитано: `L273-L348` (переписывание ответов и gzip), `L877-L1020`, `L1058-L1430`, `lock.ts` дальше пути,
  `manager.ts` дальше автомата, маршрут `packages/kap-server/src/routes/remoteControl.ts`. Сервер relay в
  репозиторий не входит.

## 10. Исполнитель на удалённой машине: exec-server (`packages/agent-core-v2/src/remote/`)

Образец протокола «команды и файлы на другой машине». У Kimi исполнитель запускается по SSH или `docker exec` и
говорит через stdin/stdout; у нас тот же набор методов пойдёт по WSS.

- **Устройство** — `packages/agent-core-v2/src/remote/README.md:L1-L29`: `protocol/` (типы, коды ошибок, кодек),
  `client/` (мост к процессу, запуск, соединение, провайдер окружений), `server/` (хост, файлы, процессы).
  Исполнитель — тот же бинарник: `kimi exec-server --listen stdio`
  (`packages/agent-core-v2/src/remote/client/launchers.ts:L4-L6`); журнал — в stderr, в stdout только кадры
  (`README.md:L44-L46`). **Сам на машину не ставится:** нет или старее `2.5.0`
  (`packages/agent-core-v2/src/remote/protocol/methods.ts:L181`) — ошибка с указанием, куда положить
  (`README.md:L148-L178`).
- **Кадры** — `README.md:L180-L187`, `packages/agent-core-v2/src/remote/protocol/codec.ts:L5-L80`: JSON по одному
  на строку, `\r\n` допускается, пустые строки пропускаются, строгий UTF-8, кадр до 64 МиБ (иначе разрыв),
  двоичное — base64. Поля `jsonrpc` нет; вид сообщения определяется по наличию `method` / `id` / `result`
  (`packages/agent-core-v2/src/remote/protocol/messages.ts:L58-L86 (classifyMessage)`). Ошибка —
  `{code, message, data?}`, код предметной области — в `data.domainCode`; коды `-32004`, `-32600`…`-32603`
  (`packages/agent-core-v2/src/remote/protocol/errors.ts:L3-L9`).
- **Методы** — `methods.ts:L1-L26`:

  | Метод | Параметры → результат | Строки |
  |---|---|---|
  | `initialize` | `{clientName, clientVersion}` → `{executorVersion, environment}`; окружение: ОС, архитектура, версия, оболочка и её путь, `pathClass`, домашний каталог, `cwd`, `tempDir` | `L28-L49` |
  | `ping` | → `{}` | `L2` |
  | `fs/readFile` | `{path, offset?, maxBytes?, includeMetadata?}` → `{dataBase64, eof, metadata?}` | `L51-L62` |
  | `fs/writeFile` | `{path, dataBase64, mode: truncate \| append \| exclusive}` | `L64-L70` |
  | `fs/createDirectory` | `{path, recursive?}` | `L72-L75` |
  | `fs/getMetadata` | `{path, followSymlinks?}` → каталог / файл / ссылка, размер, время, права | `L77-L89` |
  | `fs/canonicalize` | `{path}` → `{path}` | `L91-L97` |
  | `fs/readDirectory` | `{path}` → `{entries, truncated}` | `L99-L113` |
  | `fs/walk` | `{path, ignore?, timeoutMs?}` → `{entries: [{path, kind}], truncated}` | `L115-L129` |
  | `fs/remove` | `{path}` — рекурсивно, отсутствие пути не ошибка | `L131-L133` |
  | `fs/rename` | `{from, to}` | `L135-L138` |
  | `process/start` | `{processId, argv, cwd, env?}` → `{pid}`; идентификатор процесса задаёт клиент | `L140-L149` |
  | `process/write` | `{processId, chunkBase64, eof?}` | `L168-L172` |
  | `process/signal` | `{processId, signal: interrupt \| terminate \| kill}` | `L174-L179` |
  | `process/flow` (уведомление клиента) | `{processId, paused}` | `L20`; обработка — `packages/agent-core-v2/src/remote/server/stdioHost.ts:L267-L273` |
  | `process/output` (уведомление сервера) | `{processId, stream: stdout \| stderr, chunkBase64}` | `L151-L157` |
  | `process/exited` (уведомление) | `{processId, exitCode}` | `L159-L162` |
  | `process/closed` (уведомление) | `{processId}` — процесс вышел и оба потока закрыты | `L164-L166` |

  Запуск — `argv` массивом, без оболочки; терминала (PTY) и метода чтения вывода нет. Таблица обработчиков —
  `stdioHost.ts:L162-L176`.
- **Пределы** — `methods.ts:L193-L202`: чтение куском до 1 МиБ, целый файл без `maxBytes` — до 32 МиБ, запись
  кусками по 1 МиБ, каталог до 50 000 записей, ответ `fs/walk` до 8 МиБ и 55 с (потолок 60 с), 256 вызовов в
  работе на соединение (сверх — очередь на сервере, `stdioHost.ts:L295-L302`), 64 МиБ неотправленного — «плавкий
  предохранитель» с завершением (`stdioHost.ts:L77-L80`). `processId` — до 128 знаков, `cwd` обязан существовать
  (`packages/agent-core-v2/src/remote/server/processManager.ts:L67-L90`).
- **Строгость до рукопожатия** — `stdioHost.ts:L227-L234`: первое сообщение — только `initialize`, иначе
  завершение; неизвестное уведомление или ответ от клиента — тоже (`L236-L248`). Нарушение протокола и конец
  stdin гасят все процессы (`L364-L374`).
- **Вывод и обратное давление.** Вывод идёт уведомлениями `process/output` по мере появления и на сервере не
  копится (`processManager.ts:L195-L202`; `README.md:L104-L108`). Две очереди отправки: управляющая обгоняет
  очередь данных (`stdioHost.ts:L49-L57`, `L95-L115`); когда в очереди данных больше 8 МиБ, чтение вывода всех
  процессов приостанавливается и возобновляется на половине (`L87-L90`, `L106-L109`, `L149-L158`). Клиент может
  приостановить один процесс (`process/flow`). Ответ на `process/write` задерживается, пока stdin процесса не
  примет данные (`README.md:L94-L98`).
- **Отмена и завершение** — `README.md:L83-L90`: сигнал действует на всю группу процессов; `terminate` — SIGTERM,
  затем SIGKILL (`processManager.ts:L354-L361`; на Windows эскалации нет); остатки группы убираются и после
  выхода ведущего процесса, опрос раз в 5 с (`L44-L45`, `L243-L258`). Отмены отдельного вызова в протоколе нет:
  у клиента тайм-аут вызова 60 с, опоздавший ответ отбрасывается, соединение живёт; `process/write` без тайм-аута
  и не повторяется (`README.md:L119-L124`;
  `packages/agent-core-v2/src/remote/client/connection.ts:L25-L28`). Вызовы в работе на новом процессе не
  повторяются (`README.md:L144`).
- **Живость.** `connection.ts:L307-L349`: если 30 с не было входящих — `ping` с ожиданием 10 с, иначе соединение
  считается потерянным; исполнитель без метода `ping` проверку отключает. `README.md:L140-L141` при этом говорит
  «протокольного пульса нет» — расхождение документации и кода (моё наблюдение).
- **Провайдер окружений** — `README.md:L110-L146`;
  `packages/agent-core-v2/src/remote/client/remoteEnvironmentProvider.ts:L249-L255 (RemoteEnvironmentProviderFactory.attach)`,
  `L140 (connect)`, `L190 (applyLauncher)`: одно объявленное окружение — одна запись в реестре и не больше одного
  соединения (одного процесса исполнителя); соединение открывается только по `connect()`; параллельные `connect()`
  делят одну попытку; изменённое объявление рвёт живое соединение и увеличивает «поколение». Файлы и процессы над
  каналом — `os/backends/remote` (тот же интерфейс, что у локальной машины).
- **Что берём / от чего отступаем** (моё наблюдение). Берём почти целиком: список методов, идентификатор процесса
  от клиента, три уведомления о процессе, три сигнала на группу, запись с режимом `exclusive`, чтение диапазоном,
  пределы, две очереди отправки и приостановку вывода, строгость до рукопожатия, версию исполнителя в рукопожатии
  и отказ старой версии. Отступаем: транспорт — WSS, а не stdio; исполнитель у нас — отдельный клиент на Go с
  собственным согласием и журналом на машине, а у Kimi он доверяет каналу целиком (доверие обеспечивает SSH);
  нужны методы, которых здесь нет, — TCP-соединение через машину, снимок экрана и ввод; пути проверяются только на
  абсолютность (`packages/agent-core-v2/src/remote/server/fsHandler.ts:L41-L51`), границ каталога нет — нам они
  нужны.
- Не прочитано: `client/connection.ts` кроме констант и живости, `remoteSession.ts`, `execBridge.ts`,
  `connectGuidance.ts`, `sshAskpass.ts`, `declaration/`, `fsHandler.ts` (только имена методов и проверка пути),
  `processManager.ts` `L260-L446`, `os/backends/remote`, `docs/en/guides/remote-environment.md`.

## 11. Настольное приложение (`apps/desktop`)

- **Стек** — `apps/desktop/package.json`: пакет `kimi-code-app` 1.5.1; Electron 45.1.0 (`L67`); интерфейс — Vue 3.5
  (`L82`), Pinia (`L73`), Vite (`L80`); главный процесс собирается `tsdown` в `out/main.cjs` (`L9`); терминал —
  `node-pty` и xterm (`L36`); обновления — `electron-updater` (`L35`), сборка — `electron-builder`. Экраны общие
  с веб-версией: пакеты `packages/app-*` (`app-core`, `app-client`, `app-components`, `app-ui` и другие).
- **Связь с агентом — встроенный HTTP-сервер, а не IPC.** Главный процесс поднимает тот же `kap-server`, что и
  `kimi web`, на `127.0.0.1` со случайным портом (`apps/desktop/src/main/server/embedded-server.ts:L62-L77`), окно
  загружает интерфейс с этого адреса и ходит в `/api/v1/…` и WebSocket `/api/v1/ws`
  (`packages/kap-server/src/transport/ws/v1/registerWsV1.ts:L10`); токен в WebSocket — подпротоколом
  `kimi-code.bearer.<токен>` (`packages/kap-server/src/transport/ws/bearerProtocol.ts:L1`). Список сессий —
  маршруты `kap-server` (`routes/sessionList.ts`, `sessions.ts` — не читались).
- **Вход окна на сервер** — `apps/desktop/src/main/server/server-auth.ts`: секрет запуска — 32 случайных байта в
  памяти (`L9-L12`); главный процесс сам подставляет `Authorization: Bearer <секрет>` в запросы собственных окон к
  адресу встроенного сервера (`L99-L121`), так что секрет не попадает в код страницы; сервер принимает и этот
  секрет, и файл токена на диске, если у файла нет прав для группы и остальных (`L37-L40`, `L56-L60`). Приложение
  умеет подключаться и к чужому серверу — `KIMI_SERVER_URL` плюс токен из файла
  (`apps/desktop/src/main/server/connect.ts:L164-L167`, `connect-target.ts`). Remote Control включается запросом
  `POST /api/v1/remote-control` (`apps/desktop/src/main/server/remote-control-restore.ts`).
- **Для нашего настольного клиента** (моё наблюдение): образец — тонкая оболочка Electron над тем же
  веб-интерфейсом и одним API с токеном; свой протокол между окном и главным процессом не нужен. Отличие:
  Kimi запускает агента на машине пользователя, у нас агент на сервере, а на машине — только клиент и
  исполнитель.
- Не прочитано: `src/renderer/`, `src/main/browser/` (встроенный браузер и его MCP), `screenshot/`, `terminal/`,
  `native/`, пакеты `app-*` и `klient`.

## 12. Дерево файлов и git в приложении (`packages/app-components`, `agent-core-v2`)

Прочитано 2026-12-29 для [обозревателя файлов](../../brief/client-app.md#обозреватель-файлов).

- **Дерево на Vue** — `packages/app-components/src/FileTree.vue` (385 строк): шевроны, линии отступа, ошибка папки
  со строкой «повторить», метка ссылки; обычный `v-for`, без виртуального списка. Поиск по именам —
  `FileTreeSidebar.vue`.
- **Изменённые файлы и diff** — `packages/app-components/src/chat/DiffView.vue` (690 строк): списком или деревом,
  рядом diff файла; сравнения «бок о бок» нет. Истории коммитов нет.
- **Значок по имени** — `packages/app-core/src/lib/fileTypeIcon.ts:L148-L159 (fileTypeIcon)`: сначала имя целиком,
  затем начало имени, затем расширение.
- **Границы корня** — `packages/agent-core-v2/src/project/projectFs/fsService.ts:L182-L190 (isWithinWorkspace)`,
  `L928`, `L942`: часть пути `.`, `..` и каталоги систем версий отклоняются по написанию, затем реальный путь
  существующего начала сверяется с корнем. Это строже, чем у Hermes.
- **Договор списка** — `packages/agent-core-v2/src/project/projectFs/fs.ts:L99-L116`: глубина 1–10, предел 1–1000 (по
  умолчанию 200), ответ несёт `truncated`.
- **Git** — `packages/agent-core-v2/src/app/git/gitService.ts`: `L34 (status)`, `L88-L136 (diff)` — diff режется на
  1 МБ (`L14 (DIFF_MAX_BYTES)`) с признаком обрезки; у каждой команды предел времени (L199-L200).
- **Берём:** порядок проверки пути, предел и признак обрезки у списка и у diff, порядок поиска значка.

## Дополнение 2027-01-01: наблюдение запроса, счёт размера контекста, напоминание о списке дел

Файлы — в `packages/agent-core-v2/src/`.

- **Наблюдение запроса** — `agent/loop/requestObservation.ts` (716 строк). `L70-L76 (RecordedRequestSnapshot)` —
  снимок запроса: хеши инструментов, системного промпта и истории, число сообщений; `L342-L362` — замер после
  ответа; `L535-L578 (trackCacheBreak)` — сравнение с прошлым замером той же ревизии контекста: промах — чтение
  кеша ниже 95% прежнего и падение больше 2000 токенов (`L67-L68`); в событие идут признаки `tools_match`,
  `system_prompt_match`, `history_prefix_match` (`L678 (historyPrefixMatches)`), модели, усилие и пауза между
  вызовами.
- **Счёт размера контекста** — `session/tokenCounting/tokenCountingAgentModel.ts` (368 строк). Опорные замеры
  `{length, tokens, measured}` (`L25`, `L33`, `L57`, `L81`): точный — по счёту провайдера, оценочный — после
  изменения истории; размер — точный замер плюс оценка добавленного после него (`L96-L101`); `L148-L157 (rebase)`
  — новый замер после сжатия с пометкой, точный он или оценочный.
- **Напоминание о списке дел** — `features/todo/todoListReminder.ts` (152 строки). `L31-L49
  (todoListStaleReminder)`: список включён, в нём есть открытые пункты, с последней записи списка прошло 10 шагов
  и с прошлого напоминания — 10 (`L7-L8`); `L78-L110 (getTodoListReminderStepCounts)` — счёт шагов по истории;
  `L112-L125 (hasTodoListWrite)` — запись — вызов инструмента списка с массивом `todos`; `L134-L148
  (renderTodoListReminder)` — текст. Общего предела на число напоминаний нет.

## 13. Не прочитано

`files.ts` (загрузка файлов `ms://`), путь Anthropic (`kimiAnthropicProtocol`, `L177-L192`) и Responses, обновление
OAuth-токена, `refreshProviderModels.ts` сверх разбора записей, сервер ACP. Чего не хватает в разделах 9–11 —
записано в конце каждого.
