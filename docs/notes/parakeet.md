---
title: "Parakeet и Nemotron на процессоре: модели, движок parakeet-rs, потоковое распознавание — для сервиса parakeet"
type: repository
source: https://github.com/altunenes/parakeet-rs
local: services/parakeet/references/parakeet-rs/
commit: ddf25e4
reviewed: 2026-12-17
---

# Parakeet и Nemotron на процессоре

Формат ссылок: `<файл>:L<от>-L<до> (имя)` — сокращение от
`services/parakeet/references/parakeet-rs/<файл>@ddf25e4:L<от>-L<до>`; статьи — `docs/<файл>.md:L…` (fetched
2026-12-17). Числа помечены источником: «карточка» — карточка модели NVIDIA, «README автора» — `parakeet-rs`.
Диаризация и голоса — в [speaker-recognition](speaker-recognition.md): по решению владельца агента 2026-12-17 это
отдельный сервис `voiceprint`.

## Какие модели годятся

| Модель | Что | Языки | Поток | Лицензия | Статья |
|---|---|---|---|---|---|
| `nvidia/nemotron-labs-unified-asr-0.6b` | одна модель для записи и потока (буферный поток кусками 0,56 с) | 25, **русский и английский**; язык подсказкой или `auto` | да, задержка 1,12 с по умолчанию | **OpenMDW-1.1** (разрешительная) | `docs/nvidia-hf-nemotron-labs-unified-asr-0.6b.md` |
| `nvidia/parakeet-tdt-0.6b-v3` | запись | 25, русский есть; язык сам, по кадрам | нет | CC-BY-4.0 | `docs/nvidia-hf-parakeet-tdt-0.6b-v3.md` |
| `nvidia/multitalker-parakeet-streaming-0.6b-v1` | поток с говорящими | английский | да | NVIDIA Open Model License | `docs/nvidia-hf-multitalker-parakeet-streaming-0.6b-v1.md` |
| `nvidia/canary-1b-v2` | запись, перевод | 25 европейских | нет | CC-BY-4.0 | `docs/nvidia-hf-canary-1b-v2.md` |
| `CohereLabs/cohere-transcribe-2.0-nano` | запись, время слов, язык сам | 14, **китайский есть**, русского нет | нет | Apache-2.0 | `docs/cohere-hf-transcribe-2.0-nano.md` |
| Nemotron 3.5 ASR Streaming 0.6B | поток | 40, китайский есть | да | — | уже у нас: сервис `nemotron` |
| NIM `parakeet-1.1b-rnnt-multilingual`, `parakeet-ctc-0.6b-zh-cn` | поток с голосами | 25 / китайский+английский | да | NVAIE для своего размещения | `docs/nvidia-nim-speech-asr-support-matrix.md` |

**Вывод.** Для русско-английского сервиса по умолчанию — **`nemotron-labs-unified-asr-0.6b`**: одна модель и для записи,
и для потока, русский — 4,42 % ошибок слов без потока (карточка, среднее по FLEURS, MCV, MLS;
`docs/nvidia-hf-nemotron-labs-unified-asr-0.6b.md`, таблица «Multilingual Speech Recognition»), лицензия OpenMDW-1.1
без ограничений на использование и выход. Parakeet TDT v3 уступает ей тем, что потока нет, а язык «плывёт» по кадрам
(coro измерил вставки английских слов в испанскую запись — `services/voiceprint/references/coro/README.md:L474-L479`).
Контейнеры NIM требуют GPU от 16 ГБ и лицензию NVAIE — по решению владельца агента (только процессор) отложены.

**Китайский.** Открытой китайской Parakeet с потоком на процессоре нет: NIM-модель `zh-cn` весов не отдаёт. Кандидаты
замера (этап 2): Nemotron 3.5 через `parakeet-rs` (поток; та же модель, что в сервисе `nemotron`) и Cohere Transcribe
2.0 Nano (запись). Если Nemotron 3.5 выиграет, китайский экземпляр `parakeet` не нужен — его закрывает сервис
`nemotron`; это вывод для этапа 3.

**Подсказка языка.** У Unified при малой задержке первые куски без подсказки могут уйти в чужой язык; при 1,12 с и
дольше `auto` почти не хуже (карточка, «Language-ID prompting» и «Automatic language mode»). Значит: поток —
задержка по умолчанию 1,12 с с `auto`; язык участника, если он известен, — подсказкой.

## Движок: `parakeet-rs`

Библиотека на Rust поверх ONNX Runtime (`ort =2.0.0-rc.15`, `Cargo.toml:L69`), MIT или Apache-2.0 (README.md:L296-L300);
сам весов не раздаёт. Есть и вариант без ONNX Runtime (`burn`), нам не нужен.

| Что | Где |
|---|---|
| Таблица моделей и их ONNX-сборок на Hugging Face (`altunenes/parakeet-rs`) | README.md:L7-L24 |
| Unified: запись и поток, `set_target_lang`, `streaming_config().chunk_samples()`, `flush` | README.md:L95-L116; `src/parakeet_unified.rs:L41-L55` (`UnifiedStreamingConfig`: 5,6 / 0,56 / 0,56 с), `:L298-L314` (`set_target_lang`), `:L381-L388` (`transcribe_chunk`, `flush`) |
| Время слов и предложений | README.md:L42-L48 (`TimestampMode`); `src/parakeet_unified.rs:L350` (`get_timed_transcript`) |
| Общая загрузка модели на несколько сессий | `src/parakeet_unified.rs:L135` (`ParakeetUnifiedHandle`), `:L263` (`from_shared`) |
| Одна среда ONNX Runtime на процесс | README.md:L35-L40, L274 |
| Ограничение длины записи у TDT и CTC (~4–5 мин) | README.md:L293 |
| Экспорт из NeMo своими руками | `scripts/export_parakeet_unified.py`, `scripts/export_diar_sortformer.py` |

**Происхождение сборок (ворота этапа 1, 2026-12-17).** ONNX-файлы — `huggingface.co/altunenes/parakeet-rs`, лицензии
— как у исходных моделей (README репозитория на Hugging Face); на 2026-12-17 его ревизия — `6dc29320`. Скрипты экспорта
лежат в референсе — сборку можно повторить самим. В сервисе ревизия закрепляется, как у `nemotron`.

**Поток.** `transcribe_chunk` возвращает только новый текст, дописанный этим куском, — сервис копит его сам и отдаёт
«весь текст до сих пор», как требует наш протокол потока (`services/nemotron/BRIEF.md`, `GET /v1/stream`).

## Почему сервис на Rust

У Python нет готового кода, который ведёт Unified-поток и Sortformer на ONNX: `coro` берёт Sortformer через NeMo и
PyTorch (`services/voiceprint/references/coro/pyproject.toml`, зависимость `nemo-toolkit[asr]`), а это гигабайты и GPU
в расчёте. Переписать `parakeet-rs` на Python дороже, чем взять его. Отступление от `whisper` и `nemotron`
(Python) — осознанное; протокол и пределы — те же.

## Что берём

1. `ParakeetUnified` с моделью `nemotron-labs-unified-asr-0.6b`: запись — `transcribe_samples` с временем слов,
   поток — `transcribe_chunk` + `flush`.
2. Одну загруженную модель на все сессии (`ParakeetUnifiedHandle`), одну среду ONNX Runtime.
3. Закреплённую ревизию сборок `altunenes/parakeet-rs` и скрипты экспорта как запасной путь.

## Что не берём и почему

- Multitalker (английский) и Multitalker TDT (говорящие внутри модели) — голоса делает сервис `voiceprint` при любой
  модели речи; Multitalker TDT остаётся кандидатом на «перекрывающуюся речь» после замера.
- `burn`, GPU-функции, горячие слова — не нужны сейчас.
- NIM-контейнеры — нет GPU.

## Вопросы замеру (этап 2)

1. Unified на процессоре 8 ядер: скорость записи, задержка первого текста в потоке, память; русский, английский,
   китайский (`auto` и с подсказкой) на тех же записях, что замер `nemotron` 2026-12-15.
2. Китайский: Nemotron 3.5 через `parakeet-rs` и Cohere Nano против сервиса `nemotron`.
3. Сколько потоков речи разом выдерживает процессор.
