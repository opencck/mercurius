---
title: "Оболочки Windows — синтаксис cmd.exe и PowerShell (5.1 и 7) как основа классификатора команд"
type: articles
sources:
  - docs/powershell-about-parsing.md
  - docs/powershell-about-operators.md
  - docs/powershell-about-pipelines.md
  - docs/powershell-about-pipeline-chain-operators.md
  - docs/powershell-about-redirection.md
  - docs/powershell-about-quoting-rules.md
  - docs/powershell-about-special-characters.md
  - docs/powershell-about-command-precedence.md
  - docs/powershell-about-aliases.md
  - docs/powershell-about-alias-provider.md
  - docs/powershell-compatibility-aliases.md
  - docs/powershell-about-language-modes.md
  - docs/powershell-about-script-blocks.md
  - docs/powershell-about-execution-policies.md
  - docs/powershell-about-providers.md
  - docs/powershell-about-commonparameters.md
  - docs/powershell-about-splatting.md
  - docs/powershell-about-pwsh.md
  - docs/powershell-about-powershell-exe.md
  - docs/powershell-about-windows-powershell-compatibility.md
  - docs/powershell-differences-from-windows-powershell.md
  - docs/powershell-approved-verbs.md
  - docs/powershell-invoke-expression.md
  - docs/powershell-start-process.md
  - docs/powershell-get-content.md
  - docs/cmd-cmd.md
  - docs/cmd-windows-commands.md
  - docs/cmd-redirection-operators.md
  - docs/cmd-for.md
  - docs/cmd-set.md
  - docs/cmd-call.md
  - docs/cmd-start.md
  - docs/cmd-setlocal.md
  - docs/cmd-if.md
  - docs/cmd-echo.md
  - docs/cmd-forfiles.md
  - docs/cmd-findstr.md
  - docs/cmd-sort.md
  - docs/cmd-more.md
  - docs/cmd-type.md
  - docs/cmd-reg-query.md
  - docs/cmd-sc-query.md
  - docs/cmd-runas.md
fetched: 2026-12-05
reviewed: 2026-12-05
---

# Оболочки Windows: cmd.exe и PowerShell

Конспект 43 страниц документации Microsoft из `docs/` (скачаны 2026-12-05): `powershell-*.md` — темы `about_*`
PowerShell 7.6, `about_PowerShell_exe` для 5.1, справка трёх командлетов и список глаголов; `cmd-*.md` — справка
`cmd` и команд Windows. Все ссылки вида `docs/<файл>.md:L<от>-L<до>` ведут в эти копии (fetched 2026-12-05).
Готового классификатора команд для Windows в референсах нет: `ssh-mcp` читает обратную косую черту в двух диалектах
и считает `-Command`/`-EncodedCommand` нечитаемой программой, но правил cmd и PowerShell не содержит
(`docs/notes/ssh-mcp.md`, разделы 5.1 и 5.4).

## Кратко

- Правило то же, что для POSIX (`src/CommandPolicy/SshCommandClassifier.php`): чтение доказывается — имя из списка,
  аргументы по грамматике, никакого синтаксиса оболочки; остальное — изменение. Для Windows «синтаксис оболочки» —
  два разных набора, и классификатор обязан знать, какая оболочка выполнит строку.
- **cmd.exe**: строку делят `&`, `&&`, `||`, `|`, группируют `( )`, перенаправляют `<`, `>`, `>>`, `>&`, `<&`;
  экранирует `^`; `%ИМЯ%` и `!ИМЯ!` подставляют значения до выполнения; `for /f`, `call`, `start`, `if`, `forfiles /c`
  сами запускают команды. Кавычки в cmd не отключают подстановку `%ИМЯ%` (в документации об этом не сказано ни в
  одну сторону — раздел 6).
- **PowerShell**: это язык, а не командная строка. Метасимволы режима аргументов —
  ``пробел ' " ` , ; ( ) { } | & < > @ #`` (`docs/powershell-about-parsing.md:L135-L137`); сверх них `$`, `[тип]::метод()`,
  `.метод()`. Строка в двойных кавычках исполняет `$( … )`; блок `{ … }` в значении параметра — код.
- Имя команды ничего не гарантирует: псевдоним важнее функции, функция важнее командлета, командлет важнее
  программы (`docs/powershell-about-command-precedence.md:L55-L65`); `sc` в cmd — служебная программа, а в
  PowerShell 5.1 — псевдоним записи в файл (второе в скачанных страницах не описано, раздел 6).
- Параметры PowerShell принимаются по любому однозначному началу имени
  (`docs/powershell-compatibility-aliases.md:L119-L133`) и без учёта регистра; общие параметры `-OutVariable`,
  `-PipelineVariable`, `-ErrorVariable` есть у каждого командлета (`docs/powershell-about-commonparameters.md:L39-L53`).
- Разделы 3–5 (списки читающих команд, признаки повышения прав, список «никогда») — **наши предложения**,
  выведенные из документации, а не её утверждения.

## 1. Навигация по источникам

### 1.1. PowerShell

| Файл в `docs/` | Что в нём | Разделы (строки) |
|---|---|---|
| `powershell-about-parsing.md` | Как PowerShell читает команду | режимы выражения и аргументов L48-L141; таблицы примеров L143-L187; обратная кавычка L189-L203; продолжение строки L205-L251; аргументы внешних программ L253-L270; `--%` L272-L326; кавычки для внешних программ и `$PSNativeCommandArgumentPassing` L328-L424; `--` L426-L474; `~` L476-L529 |
| `powershell-about-operators.md` | Все операторы | перенаправление L75-L83; `( )` L114-L195; `$( )` L197-L210; `@( )` L212-L236; `@{}` L238-L241; вызов `&` L243-L320; фоновый `&` L322-L399; приведение `[ ]` L401-L411; запятая L413-L426; dot sourcing `.` L428-L450; `-f` L452-L501; конвейер `\|` L564-L573; `&&` и `\|\|` L575-L591; доступ к члену `.` L711-L738; статический член `::` L740-L749 |
| `powershell-about-pipelines.md` | Конвейер | определение L18-L27; привязка параметров L165-L266; внешние программы в конвейере L403-L450; продолжение строки на `\|` L576-L624 |
| `powershell-about-pipeline-chain-operators.md` | `&&` и `\|\|` (с PowerShell 7) | описание L18-L37; приоритет и скобки L144-L202; ошибки L204-L264 |
| `powershell-about-redirection.md` | Перенаправление | способы (`Out-File`, `Tee-Object`, операторы) L24-L37; потоки 1–6 и `*` L41-L61; операторы `>`, `>>`, `>&1` L63-L77; внешние программы L79-L85; перезапись без предупреждения L260-L275; путаница `>` с `-gt` L326-L366 |
| `powershell-about-quoting-rules.md` | Кавычки | «умные» кавычки L41-L48; двойные (подстановка) L50-L117; одинарные (дословно) L119-L147; кавычки внутри строки L149-L232; here-string L234-L380; строка для внешней программы L454-L466 |
| `powershell-about-special-characters.md` | Экранирование | последовательности L21-L45; токены `--`, `--%`, `~` L47-L57; `` `u{x} `` L179-L196; продолжение строки L235-L239; `--%` L258-L295 |
| `powershell-about-command-precedence.md` | Какая команда выполнится | путь и `$Env:PATH` L31-L53; порядок псевдоним → функция → командлет → программа L55-L76; скрытые и заменённые команды L78-L149; имя с модулем L151-L223; вызов скрытой через `&` L225-L255; автозагрузка модулей L270-L282; `$Env:PATHEXT` и ассоциации файлов L303-L318 |
| `powershell-about-aliases.md` | Псевдонимы | определение L20-L50; встроенные L52-L62; командлеты `*-Alias` L64-L86; псевдоним не несёт параметров, для этого функция L171-L191; провайдер `Alias:` L223-L260 |
| `powershell-about-alias-provider.md` | Диск `Alias:` | поддерживаемые командлеты L38-L57; создание через `New-Item`, `Set-Item` L140-L180; изменение L182-L225; удаление L241-L266 |
| `powershell-compatibility-aliases.md` | Псевдонимы под cmd и Unix | таблица L74-L100; сокращённые имена параметров L111-L139 |
| `powershell-about-language-modes.md` | Режимы языка | перечень L20-L28; `FullLanguage` L161-L165; `RestrictedLanguage` L167-L199; `ConstrainedLanguage` L201-L344; `NoLanguage` L346-L353 |
| `powershell-about-script-blocks.md` | Блоки `{ }` | определение L21-L60; запуск через `Invoke-Command` и `&` L62-L152; delay-bind блок как значение параметра L154-L200 |
| `powershell-about-execution-policies.md` | Политика выполнения | не граница безопасности L33-L37; политики L49-L114; области L116-L146; на одну сессию L262-L286 |
| `powershell-about-providers.md` | Провайдеры и диски | встроенные (`Alias:`, `Cert:`, `Env:`, `Function:`, `HKLM:`, `HKCU:`, `Variable:`, `WSMan:`) L32-L73; командлеты провайдеров L100-L176; динамические параметры L322-L343 |
| `powershell-about-commonparameters.md` | Общие параметры | список и псевдонимы L39-L53; `-ErrorVariable` L159-L187; `-OutBuffer` L286-L326; `-OutVariable` L328-L367; `-PipelineVariable` L369-L534; `-WhatIf` L684-L721; `-Confirm` L723-L822 |
| `powershell-about-splatting.md` | Splatting `@имя` | определение L20-L32; синтаксис L34-L52; хеш-таблица L54-L91; массив, в том числе для внешних программ L93-L169 |
| `powershell-about-pwsh.md` | Командная строка `pwsh` (7.x) | синтаксис L24-L55; `-File` L61-L128; `-Command` L130-L209; `-CommandWithArgs` L211-L247; `-ConfigurationFile` L257-L262; `-EncodedCommand` L282-L295; `-ExecutionPolicy` L297-L304; `-NoProfile` L370-L372; `-SettingsFile` L390-L399 |
| `powershell-about-powershell-exe.md` | Командная строка `powershell.exe` (5.1) | синтаксис L23-L46; `-File` L52-L112; `-Command` L114-L193; `-EncodedArguments` L201-L205; `-EncodedCommand` L207-L211; `-ExecutionPolicy` L213-L219; `-Version` L269-L275 |
| `powershell-about-windows-powershell-compatibility.md` | Модули 5.1 внутри 7 | фоновый процесс 5.1 L20-L40; ограничения L139-L148 |
| `powershell-differences-from-windows-powershell.md` | 5.1 против 7 | удалённые командлеты L169-L285 (WMI v1 L245-L256); `pwsh.exe` L297-L319; движок L351-L477; язык L479-L677 (`&` для заданий L587-L593, сравнение строк L660-L677); командлеты L785-L1014 (`more` L969-L975); `` `u{…} `` L1095-L1098 |
| `powershell-approved-verbs.md` | Глаголы командлетов | рекомендации L28-L49; пары похожих глаголов L51-L84; общие L86-L127; связь L129-L141; данные L143-L174; диагностика L176-L191; жизненный цикл L193-L223; безопасность L225-L238 |
| `powershell-invoke-expression.md` | `Invoke-Expression` | описание и предупреждение L23-L36; псевдоним `iex` L163-L172 |
| `powershell-start-process.md` | `Start-Process` | описание L39-L51; запуск от администратора L101-L107; `-RedirectStandard*` L357-L406; `-Verb` L427-L445; псевдонимы `saps`, `start` L590-L597 |
| `powershell-get-content.md` | `Get-Content` | `-Stream` L569-L593; `-Wait` L634-L645 |

### 1.2. cmd.exe и команды Windows

| Файл в `docs/` | Что в нём | Разделы (строки) |
|---|---|---|
| `cmd-cmd.md` | `cmd.exe` | синтаксис и ключи `/c /k /s /d /e /v` L18-L43; операторы `\|`, `\|\|`, `>`, `&`, `&&` L68-L99; экранирование `^` и кавычки L101-L111; правила кавычек при `/c`, `/k` L113-L121; AutoRun из реестра L123-L129; расширения команд L131-L161; отложенная подстановка `!` L163; переменные L195-L220; `set` и `^` L222-L267; подстановка `%ИМЯ%` L269-L271 |
| `cmd-windows-commands.md` | Список команд A–Z (336 записей) | оболочки L15-L28; указатель L46-L50; буквы: A L52, B L84, C L221, D L270, E L310, F L327, N L536, P L628, R L670, S L725, T L795, V L836, W L848 |
| `cmd-redirection-operators.md` | Операторы перенаправления (страница времён Windows XP) | таблица операторов L15-L22; дескрипторы 0–9 L28-L35; дублирование L41-L47; `<` L49-L61; `>` L63-L81; `<&` L83-L101; `>&` L103-L113; `>>` L115-L123; `\|` L125-L131; сочетания L133-L145 |
| `cmd-for.md` | `for` | синтаксис L15-L29; формы `/d`, `/r`, `/l` L58-L76; `/f` — файл, строка, команда L78-L98; ключи разбора и `usebackq` L100-L108; модификаторы `%~I` L110-L138; строка и вывод команды L140-L142; примеры L144-L196 |
| `cmd-set.md` | `set` | синтаксис L20-L26; параметры `/p`, `/a` L28-L38; замечания L40-L78 |
| `cmd-call.md` | `call` | синтаксис L18-L23; параметры пакетного файла `%~1` L35-L66; замечания L68-L88 |
| `cmd-start.md` | `start` | синтаксис L15-L19; параметры L28-L45; ассоциации, `COMSPEC`, `PATHEXT` L47-L61 |
| `cmd-setlocal.md` | `setlocal` | параметры L21-L29; замечания L31-L47 |
| `cmd-if.md` | `if` | синтаксис L15-L29; параметры L31-L45 |
| `cmd-echo.md` | `echo` | синтаксис L15-L20; экранирование в `echo` L42-L46 |
| `cmd-forfiles.md` | `forfiles` | параметры L21-L30; переменные `@FILE` и коды `0xHH` L36-L60 |
| `cmd-findstr.md` | `findstr` | синтаксис L15-L19; параметры L21-L45; замечания L47-L78 |
| `cmd-sort.md` | `sort` | синтаксис L15-L19; параметры L21-L34; замечания L36-L52 |
| `cmd-more.md` | `more` | синтаксис L18-L24; параметры L26-L38; клавиши L42-L53 |
| `cmd-type.md` | `type` | синтаксис и параметры L17-L28 |
| `cmd-reg-query.md` | `reg query` | синтаксис L15-L19; параметры L21-L39 |
| `cmd-sc-query.md` | `sc.exe query` | синтаксис L15-L19; параметры L21-L33; замечания L35-L43 |
| `cmd-runas.md` | `runas` (страница времён Windows Server 2012) | синтаксис L21-L25; параметры L27-L40; примеры L65-L97 |

## 2. Что мешает доказать чтение

Каждая строка таблиц — конструкция, после которой команду нельзя считать чтением по одному её имени.

### 2.1. cmd.exe

| Конструкция | Что делает | Ссылка |
|---|---|---|
| `a & b` | Выполняет обе команды | `docs/cmd-cmd.md:L86-L90` |
| `a && b`, `a \|\| b` | Вторая — при успехе либо при неудаче первой | `docs/cmd-cmd.md:L74-L78`, `L92-L99` |
| `a \| b` | Вывод первой — на вход второй; обе стартуют одновременно | `docs/cmd-cmd.md:L68-L72`, `docs/cmd-redirection-operators.md:L125-L131` |
| `( … )` | Группировка; специальный символ наравне с `&` и `\|` | `docs/cmd-cmd.md:L101` |
| `>`, `>>` | Запись и дозапись в файл или устройство; `>` создаёт файл или заменяет содержимое | `docs/cmd-redirection-operators.md:L15-L22`, `L63-L71`, `L115-L119` |
| `<` | Ввод из файла | `docs/cmd-redirection-operators.md:L49-L57` |
| `2>&1`, `<&`, `>&`, `3>` | Дескрипторы 0–9, номер пишется перед оператором | `docs/cmd-redirection-operators.md:L28-L39`, `L83-L113` |
| `^` | Экранирует следующий символ: `^&`, `^\|`, `^>`, `^^`; внутри скобочного блока — и `^(`, `^)` | `docs/cmd-cmd.md:L101`, `docs/cmd-echo.md:L44-L46` |
| Кавычки `"…"` | Нужны вокруг `& < > [ ] \| { } ^ = ; ! ' + , ~`, обратной кавычки и пробела | `docs/cmd-cmd.md:L111` |
| `%ИМЯ%` | Значение переменной подставляется в текст команды до выполнения; один проход, не рекурсивно | `docs/cmd-cmd.md:L269-L271` |
| `!ИМЯ!` | Отложенная подстановка во время выполнения; включается `cmd /v:on` или `setlocal enabledelayedexpansion`, по умолчанию выключена | `docs/cmd-cmd.md:L40-L41`, `L163`; `docs/cmd-setlocal.md:L27`; `docs/cmd-set.md:L74` |
| `%0`…`%9`, `%*`, `%~f1`, `%~$PATH:1` | Параметры пакетного файла с модификаторами (путь, диск, поиск по `PATH`) | `docs/cmd-call.md:L35-L66` |
| `set X=…`, `set X=` | Меняет и удаляет переменную; `set` без аргументов и `set <начало>` только показывают | `docs/cmd-cmd.md:L222-L240`, `docs/cmd-set.md:L42-L52` |
| `set /a`, `set /p` | Вычисляет выражение с присваиваниями; читает строку ввода | `docs/cmd-set.md:L34-L37`, `L54-L70` |
| `for … do <команда>` | Выполняет команду для каждого элемента; `/r` обходит дерево каталогов | `docs/cmd-for.md:L17-L19`, `L58-L76` |
| `for /f … in ('команда')`, с `usebackq` — в обратных кавычках | Строка в скобках выполняется как командная строка в дочернем `cmd.exe`, вывод разбирается | `docs/cmd-for.md:L84-L98`, `L108`, `L142` |
| `if … <команда> [else …]` | Условный запуск команды | `docs/cmd-if.md:L17-L29` |
| `call <файл>`, `call :метка` | Запускает пакетный файл (`.bat`, `.cmd`) или переходит по метке | `docs/cmd-call.md:L20-L32` |
| `start …` | Запускает программу или команду в отдельном окне; файл с ассоциацией и URL открываются связанным приложением; имя без расширения ищется по `PATHEXT` (`.COM;.EXE;.BAT;.CMD;.VBS;.VBE;.JS;.JSE;.WSF;.WSH;.MSC`); имя каталога открывает проводник | `docs/cmd-start.md:L13`, `L49-L61` |
| `cmd /c <строка>`, `cmd /k <строка>` | Вложенная оболочка выполняет строку; `/s` меняет правила снятия кавычек | `docs/cmd-cmd.md:L28-L30`, `L113-L121` |
| AutoRun | Без `/d` каждый `cmd` сначала выполняет команды из `HKLM\…\Command Processor\AutoRun` и `HKCU\…\AutoRun` | `docs/cmd-cmd.md:L32`, `L123-L129` |
| `forfiles /c "<команда>"` | Выполняет команду для каждого файла; символы можно задать кодом `0xHH` | `docs/cmd-forfiles.md:L28`, `L60` |
| `@` перед командой | Скрывает показ команды | `docs/cmd-echo.md:L40` |
| Имя файла как команда | Любой файл с ассоциацией запускается по имени | `docs/cmd-start.md:L49` |

Выводы для классификатора (наши):

1. Запретный для читающей команды набор символов cmd: `& | < > ( ) ^ % ! "` и перевод строки; `@` в начале; плюс
   `= ; ,` — документация называет их требующими кавычек (`docs/cmd-cmd.md:L111`), а как именно cmd их читает без
   кавычек, не говорит (раздел 6).
2. `%` и `!` запрещены всегда, а не «вне кавычек»: значение переменной подставляется в текст команды
   (`docs/cmd-cmd.md:L271`) и может само содержать `&`. Включена ли отложенная подстановка на той стороне, мы не
   знаем — считаем, что включена.
3. Носители вложенных команд, которые надо раскрывать для списка «никогда»: `cmd /c|/k`, `for … do`, `for /f ('…')`,
   `if … <команда>`, `call`, `start`, `forfiles /c`, а также `powershell -Command` (раздел 2.3).
4. `cmd` без `/d` выполняет чужие команды AutoRun — оболочку для агента запускать с `/d`.

### 2.2. PowerShell

| Конструкция | Что делает | Ссылка |
|---|---|---|
| `;` и перевод строки | Разделяют инструкции; `;` — в списке метасимволов | `docs/powershell-about-parsing.md:L135-L137`, `docs/powershell-about-pipeline-chain-operators.md:L149-L153` |
| `a \| b` | Конвейер объектов; приёмник может писать (`Out-File`, `Set-Content`, `Tee-Object`) | `docs/powershell-about-operators.md:L564-L573`, `docs/powershell-about-redirection.md:L24-L37` |
| `a && b`, `a \|\| b` | Только PowerShell 7; условный запуск по `$?` и `$LASTEXITCODE` | `docs/powershell-about-pipeline-chain-operators.md:L20-L32` |
| `a &` | Только PowerShell 7; конвейер уходит в фоновое задание, и `&` ещё и завершает инструкцию — после него можно писать следующую команду | `docs/powershell-about-operators.md:L322-L345`, `L366-L373`, `L392-L397` |
| `>`, `>>`, `n>`, `n>&1`, `*>` | Запись потока в файл; `>` равносилен `Out-File`; перезаписывает без предупреждения | `docs/powershell-about-redirection.md:L33-L37`, `L63-L77`, `L262-L263` |
| `"…$x…"`, `"…$(команда)…"` | Строка в двойных кавычках подставляет переменные и **выполняет** подвыражения | `docs/powershell-about-quoting-rules.md:L52-L80` |
| `'…'` | Дословная строка, ничего не подставляется | `docs/powershell-about-quoting-rules.md:L119-L147` |
| «Умные» кавычки | Типографские кавычки читаются как обычные | `docs/powershell-about-quoting-rules.md:L41-L48` |
| `$( … )`, `@( … )`, `( … )` | Подвыражение из одной или нескольких инструкций; результат команды участвует в выражении; в начале токена открывают новый контекст разбора с вложенными командами | `docs/powershell-about-operators.md:L114-L129`, `L197-L236`; `docs/powershell-about-parsing.md:L121-L131` |
| `$имя`, `${имя}`, `$Env:ИМЯ`, `$x.Свойство` | Подстановка переменной в аргументе, с доступом к членам и индексам | `docs/powershell-about-parsing.md:L100-L110` |
| `& <строка или блок>` | Оператор вызова: запускает команду по имени из строки или переменной, скрипт, блок; строку не разбирает, для разбора — `Invoke-Expression`; с недоверенными данными — риск | `docs/powershell-about-operators.md:L243-L320` |
| `. <скрипт>` | Dot sourcing: скрипт выполняется в текущей области, его функции и псевдонимы заменяют существующие | `docs/powershell-about-operators.md:L428-L450` |
| `{ … }` | Блок кода: значение параметра (`Invoke-Command -ScriptBlock`, `Where-Object`, `ForEach-Object`), цель `&`; delay-bind — блок вместо значения **любого** типизированного параметра, принимающего ввод с конвейера | `docs/powershell-about-parsing.md:L114`, `docs/powershell-about-script-blocks.md:L62-L71`, `L117-L128`, `L154-L171` |
| `Invoke-Expression`, `iex` | Выполняет строку как код в текущей области | `docs/powershell-invoke-expression.md:L25-L36`, `L165-L168` |
| `[Тип]::Метод()`, `$obj.Метод()` | Вызов методов .NET: `[IO.File]::WriteAllText(…)`, `(Get-Process x).Kill()`; имя члена может быть выражением | `docs/powershell-about-operators.md:L711-L720`, `L740-L749` |
| `[тип] значение` | Приведение типа запускает код преобразования | `docs/powershell-about-operators.md:L401-L411` |
| `@имя` | Splatting: параметры и аргументы команды лежат в переменной и в строке не видны; работает и для внешних программ | `docs/powershell-about-splatting.md:L20-L25`, `L34-L44`, `L93-L97` |
| Here-string `@" … "@`, `@' … '@` | Многострочная строка; в двойных кавычках подставляет переменные | `docs/powershell-about-quoting-rules.md:L238-L251` |
| Обратная кавычка `` ` `` | Экранирует любой специальный символ; в конце строки продолжает команду; `` `n ``, `` `t ``, `` `0 ``, `` `e ``, `` `u{x} `` — только в двойных кавычках | `docs/powershell-about-parsing.md:L189-L199`, `L205-L210`; `docs/powershell-about-special-characters.md:L25-L45` |
| Продолжение строки без `` ` `` | После `\|`, бинарных операторов, запятой, открывающих `[ { (`; в PowerShell 7 — и `\|` в начале следующей строки | `docs/powershell-about-parsing.md:L230-L235`, `docs/powershell-about-pipelines.md:L578-L582`, `L601-L609` |
| `--%` | Остаток строки до перевода строки или `\|` передаётся внешней программе дословно, но `%ИМЯ%` подставляется | `docs/powershell-about-parsing.md:L285-L309` |
| `--` | Дальше — аргументы, а не параметры; но выражения в них вычисляются | `docs/powershell-about-parsing.md:L434-L457` |
| `~` в начале пути | Домашний каталог пользователя | `docs/powershell-about-parsing.md:L478-L481` |
| Запятая | В аргументах командлета создаёт массив; для внешней программы — часть строки | `docs/powershell-about-parsing.md:L116-L119` |
| Имя без глагола | Если точного совпадения нет, PowerShell дописывает `Get-`: `Service` → `Get-Service`; программа с таким именем найдётся раньше | `docs/powershell-about-parsing.md:L34-L46` |
| Псевдонимы и функции | Порядок поиска: псевдоним → функция → командлет → программа; функция с именем командлета его скрывает | `docs/powershell-about-command-precedence.md:L55-L68`, `L78-L98` |
| Создание псевдонима | `New-Alias`, `Set-Alias`, `Import-Alias`, а также `New-Item Alias:…`, `Set-Item Alias:…`; псевдоним на функцию даёт команду с параметрами | `docs/powershell-about-aliases.md:L64-L74`, `L171-L188`; `docs/powershell-about-alias-provider.md:L156-L180` |
| Автозагрузка модулей | Незагруженный командлет ищется по `$Env:PSModulePath`, модуль загружается сам — его код выполняется | `docs/powershell-about-command-precedence.md:L277-L282` |
| Путь и расширение | Команда по пути выполняется; расширения из `$Env:PATHEXT` считаются исполняемыми, прочие файлы открываются по ассоциации | `docs/powershell-about-command-precedence.md:L31-L47`, `L305-L310` |
| Провайдеры | `Set-Item`, `New-Item`, `Remove-Item`, `Set-ItemProperty`, `Set-Content`, `Clear-Content` пишут не только в файлы: `Env:`, `Function:`, `Alias:`, `Variable:`, `HKLM:`, `HKCU:`, `Cert:`, `WSMan:` | `docs/powershell-about-providers.md:L32-L61`, `L107-L111`, `L123-L151` |
| `Invoke-Item` | Открывает файл связанным приложением | `docs/powershell-about-providers.md:L135`, `docs/powershell-start-process.md:L45-L48` |
| Общие параметры | `-OutVariable` (`-ov`), `-ErrorVariable` (`-ev`), `-WarningVariable` (`-wv`), `-InformationVariable` (`-iv`), `-PipelineVariable` (`-pv`) создают переменные у любого командлета | `docs/powershell-about-commonparameters.md:L39-L53`, `L164-L166`, `L330-L331`, `L371-L376` |
| Сокращение параметров | Достаточно однозначного начала имени: `-Fi` = `-Filter`; у параметров есть и псевдонимы | `docs/powershell-compatibility-aliases.md:L113-L133` |
| Объекты COM | `New-Object -ComObject …`; в `ConstrainedLanguage` разрешены только три типа | `docs/powershell-about-language-modes.md:L334-L338` |
| `Add-Type` | Загружает код C# и Win32 API | `docs/powershell-about-language-modes.md:L217-L218` |
| `Start-Process` (`saps`, на Windows — `start`) | Запускает программу, скрипт или файл по ассоциации; `-RedirectStandardOutput`, `-RedirectStandardError` пишут файлы | `docs/powershell-start-process.md:L41-L48`, `L357-L360`, `L391-L394`, `L592-L597` |

Выводы для классификатора (наши):

1. Запретный набор символов PowerShell для читающей команды: ``; | & < > ( ) { } $ ` @ # , " [ ] ~`` и перевод
   строки, плюс `::` и `%` (из-за `--%`). Одинарные кавычки можно оставить: внутри них подстановки нет
   (`docs/powershell-about-quoting-rules.md:L121-L122`), но тогда слово в них — данные, а не имя команды или параметра.
   Типографские кавычки приводить к обычным **до** разбора (`L41-L48`).
2. Двойные кавычки запрещены целиком — проще, чем искать в них `$(`.
3. Имя команды сверяется со списком без учёта регистра и только в полном виде `Глагол-Существительное`; короткие
   имена (`gc`, `dir`, `cat`, `type`, `ls`, `where`) — не читающие: что за ними стоит, зависит от сессии, версии и
   платформы (`docs/powershell-about-command-precedence.md:L58-L61`, `docs/powershell-compatibility-aliases.md:L96-L100`).
   Строже — имя с модулем (`Microsoft.PowerShell.Management\Get-Content`, `docs/powershell-about-command-precedence.md:L151-L223`).
4. Грамматика параметров: имя параметра сравнивается без учёта регистра, принимается только полное имя из списка;
   любое сокращение и любой общий параметр из `docs/powershell-about-commonparameters.md:L42-L53` — отказ. Иначе `-ov`, `-pv`, `-ev`
   пройдут как «неизвестный безобидный флаг».
5. Глагол не доказывает чтение: список глаголов — рекомендация авторам командлетов
   (`docs/powershell-approved-verbs.md:L28-L40`), а функция с любым именем может делать что угодно.
6. `-WhatIf` не делает команду чтением: параметр есть не у всех, а функция вправе его не соблюдать (в документации
   сказано только, что он «показывает сообщение вместо выполнения», `docs/powershell-about-commonparameters.md:L684-L687`).

### 2.3. Вложение оболочек и командная строка `powershell.exe` / `pwsh`

| Что | Правило | Ссылка |
|---|---|---|
| `-Command`, `-c` | Строка выполняется как код PowerShell; **все** аргументы после неё — часть кода; `-` — код со стандартного ввода | `docs/powershell-about-pwsh.md:L130-L133`, `L152-L163`; `docs/powershell-about-powershell-exe.md:L114-L117`, `L136-L147` |
| `-EncodedCommand`, `-e`, `-ec` | Код в Base64 от UTF-16LE — глазами не читается | `docs/powershell-about-pwsh.md:L282-L295`, `docs/powershell-about-powershell-exe.md:L207-L211` |
| `-EncodedArguments` (5.1) | Аргументы в Base64 | `docs/powershell-about-powershell-exe.md:L201-L205` |
| `-File`, `-f` | Запускает скрипт; `-` — команды со стандартного ввода; должен быть последним; в 7.2+ на Windows только `.ps1` | `docs/powershell-about-pwsh.md:L61-L72`, `L108-L113`, `L124-L128` |
| `-CommandWithArgs`, `-cwa` (7.4+) | Код плюс `$args` | `docs/powershell-about-pwsh.md:L211-L220` |
| Параметр по умолчанию | `powershell.exe X` — это `-Command X`; `pwsh X` — это `-File X` | `docs/powershell-differences-from-windows-powershell.md:L303-L309`, `docs/powershell-about-pwsh.md:L66-L67` |
| `-ExecutionPolicy`, `-ex`, `-ep` | Политика на сессию через `$Env:PSExecutionPolicyPreference`; политика — не граница безопасности | `docs/powershell-about-pwsh.md:L297-L301`, `docs/powershell-about-execution-policies.md:L33-L37`, `L278-L286` |
| `-NoProfile`, `-nop` | Без него выполняются профили пользователя | `docs/powershell-about-pwsh.md:L370-L372` |
| `-ConfigurationFile`, `-SettingsFile`, `-ConfigurationName` | Подменяют конфигурацию сессии | `docs/powershell-about-pwsh.md:L249-L262`, `L390-L399` |
| `-Version 2.0` (5.1) | Запуск старого движка | `docs/powershell-about-powershell-exe.md:L269-L275` |
| Регистр и сокращения | Параметры без учёта регистра; у каждого короткие формы (`-noe`, `-noni`, `-nop`, `-w`, `-wd`) | `docs/powershell-about-pwsh.md:L59`, `L353-L372`, `L417-L423` |
| `/` вместо `-` | В `cmd.exe` параметры `powershell.exe` можно писать через косую черту | `docs/powershell-about-powershell-exe.md:L282-L287` |
| Из cmd в PowerShell | Сначала строку читает cmd (`%ИМЯ%`, `^`, `&`), потом PowerShell (`$Env:ИМЯ`) | `docs/powershell-about-pwsh.md:L84-L93` |
| Из PowerShell в cmd | Аргументы пакетных файлов и `cmd.exe` уходят сырой строкой; для `cmd.exe`, `cscript.exe`, `wscript.exe`, `.bat`, `.cmd`, `.js`, `.vbs`, `.wsf` действует старый способ передачи; недоверенные данные так не передавать | `docs/powershell-about-parsing.md:L330-L363`, `docs/powershell-about-quoting-rules.md:L462-L466` |
| Кавычки при вызове внешних программ | PowerShell снимает внешние кавычки; `cmd /c echo "a\|b"` выполняет `b` | `docs/powershell-about-quoting-rules.md:L456-L458`, `docs/powershell-about-parsing.md:L311-L321` |
| PowerShell 7 → 5.1 | Импорт модуля из `system32\WindowsPowerShell` запускает фоновый процесс Windows PowerShell 5.1 | `docs/powershell-about-windows-powershell-compatibility.md:L20-L32` |

Вывод (наш): `powershell`, `powershell.exe`, `pwsh`, `pwsh.exe`, `cmd`, `cmd.exe` и их полные пути — носители вложенной
команды. Текст после `-Command`/`-c` (и первый позиционный аргумент `powershell.exe`) и после `/c`, `/k` классифицируется
рекурсивно правилами **той** оболочки; `-EncodedCommand` во всех написаниях (любое однозначное начало имени: `-e`,
`-ec`, `-enc`, `-encoded…` — последние два в документации не названы, раздел 6), `-File`, ввод с `-` и `-EncodedArguments` —
нечитаемая программа, то есть изменение без права на класс «чтение».

## 3. Стартовый список читающих команд — предложение

Это **наше предложение**, а не утверждение документации. Справка большинства перечисленных командлетов и программ не
скачана: перед включением в код грамматику каждой сверить с её страницей и с выводом `Get-Command <имя> -Syntax`
на 5.1 и 7.

### 3.1. cmd.exe и программы Windows

Общие условия: в строке нет символов из вывода 1 раздела 2.1; имя — в списке без учёта регистра, с необязательным
`.exe`; путь перед именем не допускается; параметр вида `/x` сверяется со списком без учёта регистра.

| Команда | Разрешить | Что превращает её в запись или запуск |
|---|---|---|
| `dir` | ключи вывода и пути | переменная `DIRCMD` меняет поведение (`docs/cmd-set.md:L48`); записи нет |
| `type` | имена файлов (`docs/cmd-type.md:L17-L28`) | только перенаправление; читает любой доступный файл — это утечка, а не запись |
| `more` | `more <файлы>` с `/c /p /s /t<n> +<n>` (`docs/cmd-more.md:L20-L38`) | интерактивна: ждёт клавишу (`L42-L53`) — без конвейера на вход повиснет; формы с `<` и `\|` — синтаксис оболочки |
| `findstr` | `/b /e /l /r /s /i /x /v /n /m /o /p /c: /a:` (`docs/cmd-findstr.md:L21-L45`) | `/g:<файл>` и `/f:<файл>` читают шаблоны и список файлов из другого файла, `/d:` несёт `;` — отказ; `/s` обходит дерево; записи нет |
| `find` | строка и файлы | справка не скачана |
| `sort` | `/r`, `/+<n>`, `/l`, `/rec`, `/unique`, один входной файл | **`/o <файл>` пишет результат**, `/t <каталог>` — временные файлы (`docs/cmd-sort.md:L31-L32`) |
| `where` | шаблон имени | справка не скачана; в PowerShell `where` — псевдоним `Where-Object`, программа — `where.exe` (`docs/powershell-about-command-precedence.md:L134-L149`) |
| `tasklist`, `systeminfo`, `whoami`, `hostname`, `ver`, `vol`, `getmac`, `driverquery`, `ipconfig`, `netstat`, `tree` | ключи вывода | `/s <компьютер>`, `/u`, `/p` — обращение к другому компьютеру с учётными данными; у `ipconfig` — `/release`, `/renew`, `/flushdns`, `/registerdns`, `/setclassid`; у `tree` записи нет; справка не скачана |
| `set` | без аргументов или с началом имени без `=` (`docs/cmd-set.md:L42`, `L48`) | `=`, `/a`, `/p` |
| `echo` | текст | `echo on`, `echo off` меняют режим (`docs/cmd-echo.md:L17-L20`); полезен только как запись через `>` — в список не включать |
| `reg query` | `/v /ve /s /se /f /k /d /c /e /t /z /reg:32 /reg:64` (`docs/cmd-reg-query.md:L17-L39`) | ключ вида `\\компьютер\…` — удалённый реестр (`L25`); остальные подкоманды `reg` — запись; `reg save`, `reg export` пишут файл, читая реестр |
| `sc query`, `sc.exe query` | `type=`, `state=`, `bufsize=`, `ri=`, `group=`, имя службы (`docs/cmd-sc-query.md:L17-L33`) | `\\сервер` первым аргументом (`L25`); все остальные подкоманды; в PowerShell 5.1 писать только `sc.exe` |
| `net` | не включать | подкоманда решает всё; справка не скачана |
| `wmic` | не включать | своя грамматика с вызовом методов (`call`, `create`, `delete`) |

Не включать вовсе: `for`, `if`, `call`, `start`, `forfiles`, `cmd`, `powershell`, `certutil`, `bitsadmin`, `curl`,
`ftp`, `tftp`, `mshta`, `rundll32`, `regsvr32`, `cscript`, `wscript`, `msiexec`, `schtasks`, `at`, `netsh`, `fsutil`,
`icacls`, `takeown`, `clip` — они запускают код, качают, пишут или меняют настройки. Большинство есть в списке команд
(`docs/cmd-windows-commands.md:L46-L883`), страницы каждой не скачаны.

### 3.2. PowerShell

Общие условия: выводы 1–4 раздела 2.2; значение параметра — слово без запретных символов или строка в одинарных
кавычках; общие параметры и сокращения запрещены; команда одна, без конвейера. Конвейер из одних читающих команд
(`Get-Process | Sort-Object CPU | Select-Object -First 5`) — отдельное решение на потом: `Where-Object` и
`ForEach-Object` требуют блоков кода и остаются изменением.

| Командлет | Разрешить | Что превращает его в запись или запуск |
|---|---|---|
| `Get-Content` | `-Path`, `-LiteralPath`, `-TotalCount`, `-Tail`, `-Raw`, `-Encoding`, `-Stream`, `-Wait` | `-Wait` безвреден, но не завершается сам (`docs/powershell-get-content.md:L636-L645`) — нужен таймаут; путь на диск другого провайдера (`Env:`, `Function:`, `Variable:`, `HKLM:`, `Cert:`) читает не файл; `-Credential`; подстановочные знаки в `-Path` |
| `Get-ChildItem` | `-Path`, `-LiteralPath`, `-Filter`, `-Recurse`, `-Depth`, `-File`, `-Directory`, `-Force`, `-Name` | записи нет; `-Recurse` по корню диска — нагрузка; `Cert:`, `HKLM:` — другие хранилища |
| `Get-Item`, `Get-ItemProperty`, `Get-ItemPropertyValue` | `-Path`, `-LiteralPath`, `-Name` | записи нет; соседние `Set-ItemProperty`, `New-ItemProperty`, `Remove-ItemProperty` (`docs/powershell-about-providers.md:L142-L151`) |
| `Test-Path`, `Resolve-Path`, `Split-Path`, `Join-Path`, `Convert-Path`, `Get-Location` | пути | записи нет (`docs/powershell-about-providers.md:L153-L166`) |
| `Select-String` | `-Pattern`, `-Path`, `-LiteralPath`, `-SimpleMatch`, `-CaseSensitive`, `-Context`, `-List`, `-NotMatch`, `-AllMatches` | ввод с конвейера — уже синтаксис; записи нет |
| `Get-Process`, `Get-Service` | `-Name`, `-Id`; у `Get-Service` — `-DisplayName` | `-ComputerName` (в 7 убран у `*-Service`, `docs/powershell-differences-from-windows-powershell.md:L858`); `-IncludeUserName` требует прав; методы объектов (`.Kill()`) доступны только через запретный синтаксис |
| `Get-Command`, `Get-Alias`, `Get-Help`, `Get-Module -ListAvailable`, `Get-PSDrive`, `Get-PSProvider`, `Get-Verb` | имена | `Get-Help -Online` открывает браузер; `Get-Help -ShowWindow` — окно; `Get-Command` с именем незагруженного командлета может загрузить модуль (`docs/powershell-about-command-precedence.md:L277-L282`) |
| `Get-Date`, `Get-Culture`, `Get-Host`, `Get-TimeZone`, `Get-Uptime` (только 7), `Get-ExecutionPolicy -List` | без аргументов или формат | `Get-Date -Date` разбирает строку — безвредно |
| `Get-FileHash`, `Get-Acl`, `Get-AuthenticodeSignature` | пути | `Get-AuthenticodeSignature` для скрипта не выполняет его; проверить справку |
| `Get-NetIPAddress`, `Get-NetAdapter`, `Get-NetRoute`, `Get-NetTCPConnection`, `Get-DnsClientServerAddress`, `Get-Volume`, `Get-Disk`, `Get-Partition`, `Get-ComputerInfo`, `Get-HotFix`, `Get-ScheduledTask`, `Get-LocalUser`, `Get-LocalGroupMember`, `Get-MpComputerStatus`, `Get-NetFirewallRule`, `Get-NetFirewallProfile` | фильтры | `-CimSession`, `-ComputerName`; в PowerShell 7 часть модулей идёт через фоновый 5.1 (раздел 2.3) |
| `Get-WinEvent`, `Get-EventLog` (только 5.1) | `-LogName`, `-MaxEvents`, `-Newest` | `-FilterHashtable` (хеш-таблица — запретный синтаксис), `-ComputerName`, `-Credential`; журнал `Security` — чувствительные данные |
| `Get-CimInstance` | `-ClassName`, `-Filter`, `-Property`, `-Namespace` | `-Query` — отдельный язык WQL; `-ComputerName`, `-CimSession`; рядом `Invoke-CimMethod`, `Set-CimInstance`; `Get-WmiObject` только в 5.1 (`docs/powershell-differences-from-windows-powershell.md:L245-L256`) |
| `Measure-Object`, `Select-Object`, `Sort-Object`, `Group-Object`, `Compare-Object`, `Format-Table`, `Format-List`, `ConvertTo-Json`, `ConvertTo-Csv`, `Out-String` | только в разрешённом конвейере | вычисляемые свойства `@{ … }` и блоки — код; `Select-Object -ExpandProperty` безвреден |
| `Test-Connection`, `Test-NetConnection`, `Resolve-DnsName` | одно имя узла, `-Count`, `-Port` | сеть: канал утечки, как `ping` и `dig` в POSIX-списке |

Чего в списке быть не должно, хотя глагол «читающий»:

| Командлет | Почему |
|---|---|
| `Get-Credential`, `Get-Secret`, `Get-Clipboard`, `Get-StoredCredential` | диалог ввода или чтение секретов |
| `Get-Random`, `Get-Variable`, `Get-History` | безвредны, но бесполезны без синтаксиса; `Get-History` раскрывает прошлые команды |
| `Show-Command`, `Show-ControlPanelItem`, `Out-GridView` | открывают окна (`Show` — «сделать видимым», `docs/powershell-approved-verbs.md:L120`) |
| `Find-Module`, `Find-Package`, `Save-Module`, `Save-Help` | сеть и запись на диск |
| `Search-*`, `Read-Host`, `Receive-Job` | ввод, сеть, результаты чужих заданий (`docs/powershell-approved-verbs.md:L117`, `L138-L139`) |
| `Test-Json -Schema`, `Test-ModuleManifest`, `Test-ScriptFileInfo`, `Import-*`, `ConvertFrom-StringData` | читают и частично исполняют содержимое файла; `Import-Module` выполняет код модуля |
| `Measure-Command`, `Trace-Command`, `Compare-Object` с блоками | принимают блок кода или выражение (`docs/powershell-about-parsing.md:L531-L535`) |
| `Out-File`, `Tee-Object`, `Set-Content`, `Add-Content`, `Export-*`, `Out-Printer`, `Start-Transcript` | запись; в конвейере после читающей команды делают из чтения запись (`docs/powershell-about-redirection.md:L26-L31`) |
| `Invoke-WebRequest`, `Invoke-RestMethod`, `Start-BitsTransfer` | сеть; `-OutFile` пишет файл (`docs/powershell-differences-from-windows-powershell.md:L1059`) |

Какие глаголы **склоняют** к чтению (по `docs/powershell-approved-verbs.md`): `Get` (L102), `Find` (L100), `Select` (L118),
`Show` (L120, с оговоркой выше), `Split`/`Join` (L104, L122), `Format` (L101), `Compare` (L153), `ConvertTo`/`ConvertFrom`
(L156-L157), `Group` (L162), `Measure` (L186), `Resolve` (L189), `Test` (L190), `Read` (L138 — ввод, не чтение файла:
«`Get` получает сведения о ресурсе, `Read` открывает ресурс и извлекает содержимое», L70-L74), `Wait` (L223).
Всё остальное — `Set`, `New`, `Add`, `Remove`, `Clear`, `Copy`, `Move`, `Rename`, `Invoke`, `Start`, `Stop`, `Restart`,
`Enable`, `Disable`, `Install`, `Uninstall`, `Register`, `Unregister`, `Import`, `Export`, `Out`, `Write`, `Send`,
`Update`, `Save`, `Grant`, `Revoke`, `Block`, `Unblock`, `Protect`, `Unprotect` и другие — изменение. Глагол годится
для подписи на карточке подтверждения и для списка «никогда», но не как доказательство чтения.

## 4. Признаки повышения прав — предложение

**Наше предложение**; из скачанных страниц подтверждаются только первые две строки.

| Признак | Что это | Ссылка или оговорка |
|---|---|---|
| `runas /user:… "<программа>"` | Запуск от другого пользователя; `/savecred` берёт сохранённый пароль; `/netonly`, `/trustlevel` | `docs/cmd-runas.md:L21-L40`, `L65-L79` |
| `Start-Process … -Verb RunAs` (`saps`, `start`) | Запуск с правами администратора через UAC; `-Credential` — от другого пользователя | `docs/powershell-start-process.md:L101-L107`, `L427-L437` |
| `sudo` (Windows 11), `gsudo` | Повышение в стиле POSIX | страниц нет — проверить отдельно |
| `psexec -s`, `psexec -h`, `paexec` | Запуск от `SYSTEM` или с повышенным токеном | Sysinternals, страниц нет |
| `schtasks /create … /ru SYSTEM`, `/rl highest`; `Register-ScheduledTask -User SYSTEM`, `-RunLevel Highest` | Задача от `SYSTEM` — и повышение, и закрепление | в списке команд есть (`docs/cmd-windows-commands.md:L732`), страница не скачана |
| `sc create`, `sc config … binPath=`, `New-Service`, `Set-Service` | Служба выполняется от `LocalSystem` | `docs/cmd-windows-commands.md:L728-L731`, страницы не скачаны |
| `Invoke-Command -ComputerName`, `Enter-PSSession`, `New-PSSession`, `winrs`, `-ConfigurationName` | Другой компьютер или конечная точка с другими правами | `docs/powershell-about-pwsh.md:L249-L255`; остальное не скачано |
| `wmic process call create`, `Invoke-CimMethod -ClassName Win32_Process -MethodName Create`, `Invoke-WmiMethod` | Запуск процесса через WMI | `docs/powershell-differences-from-windows-powershell.md:L245-L256` (только перечень командлетов) |
| `-Credential` у любого командлета | Действие от другого пользователя | общее наблюдение |
| Запуск уже повышенной оболочки | Признака в строке нет: команда наследует права сессии | проверять при подключении (`whoami /groups`, `whoami /priv`) |

Вывод (наш): в отличие от `sudo`, повышение на Windows чаще скрыто в параметре (`-Verb RunAs`, `/ru SYSTEM`), а не в
первом слове. Правило «имя в списке префиксов» недостаточно: признаки ищутся в параметрах, без учёта регистра и с
учётом сокращений (`-verb`, `-v` у `Start-Process` неоднозначно — проверить вживую).

## 5. Список «никогда без владельца» для Windows — предложение

**Наше предложение** по образцу правил POSIX (`brief/servers.md`, «никогда без владельца»); в документации такого
списка нет. Правило читает операцию, а не одно написание: имя без учёта регистра, с `.exe` и без, по пути и без,
параметры `/x` и `-x`, сокращения параметров PowerShell, вложенные `cmd /c` и `powershell -c`.

| Правило | Что ловить |
|---|---|
| `format` | `format <диск>:`, `Format-Volume`, `Clear-Disk`, `Initialize-Disk`, `diskpart` (любой запуск: его команды — `clean`, `clean all`, `format` — идут со стандартного ввода или из `/s <файл>`), `Remove-Partition` |
| `root_delete` | `Remove-Item` с `-Recurse` (и `-r`, `-rec`…) и псевдонимы `rm`, `del`, `rd`, `ri`, `rmdir`, `erase` по корню диска (`C:\`, `C:\*`, `\`, `/`), `%SystemRoot%`, `C:\Windows`, `C:\Users`, `C:\Program Files*`; cmd: `rd /s`, `rmdir /s`, `del /s` по тем же путям |
| `home_delete` | то же по `~`, `$HOME`, `$Env:USERPROFILE`, `%USERPROFILE%`, `%HOMEPATH%` |
| `shutdown` | `shutdown` с `/s /r /p /h /g /l`, `Restart-Computer`, `Stop-Computer`, `logoff`, `wininit`, `rundll32 …,LockWorkStation` не входит; `shutdown /a` (отмена) не входит |
| `download_execute` | `iwr … \| iex`, `irm … \| iex`, `iex (New-Object Net.WebClient).DownloadString(…)`, `curl … \| cmd`, `curl … \| powershell -`, `certutil -urlcache … &&`, `bitsadmin /transfer`, `mshta http…`, `regsvr32 /i:http…`, `rundll32 … http…`, `msiexec /i http…`, `Start-BitsTransfer` с последующим запуском |
| `eval` | `Invoke-Expression`, `iex`, `[scriptblock]::Create`, `.Invoke()`, `Add-Type`, `-EncodedCommand` (нечитаемое — хотя бы изменение; в «никогда» — если владелец так решит) |
| `boot` | `bcdedit` с `/set /delete /deletevalue /import`, `bootrec`, `bcdboot`, `reagentc /disable`, `Disable-ComputerRestore` |
| `registry_system` | `reg delete HKLM…`, `reg delete HKCR…`, `Remove-Item HKLM:\…`, `reg restore`, `reg load`, `reg import` в `HKLM` |
| `defender_off` | `Set-MpPreference -Disable*`, `Add-MpPreference -Exclusion*`, `sc stop WinDefend`, `sc config WinDefend start= disabled`, правка `HKLM\SOFTWARE\Policies\Microsoft\Windows Defender` |
| `firewall_off` | `netsh advfirewall set … state off`, `netsh advfirewall reset`, `netsh firewall set opmode disable`, `Set-NetFirewallProfile -Enabled False`, `Remove-NetFirewallRule` без фильтра |
| `persistence` | запись в `…\CurrentVersion\Run`, `RunOnce`, `Winlogon`, `Image File Execution Options`, `AppInit_DLLs`, `Command Processor\AutoRun` (`docs/cmd-cmd.md:L123-L129`); `schtasks /create`, `Register-ScheduledTask`, `at`; `sc create`, `New-Service`; каталоги `Startup`; профили PowerShell (`$PROFILE`, `Microsoft.PowerShell_profile.ps1`); `Register-WmiEvent`, `Register-CimIndicationEvent`; `Set-ExecutionPolicy`; `authorized_keys` и `administrators_authorized_keys` OpenSSH |
| `shadow_delete` | `vssadmin delete shadows` (`docs/cmd-windows-commands.md:L843`), `vssadmin resize shadowstorage`, `wmic shadowcopy delete`, `wbadmin delete catalog` (`L852`), `Get-CimInstance Win32_ShadowCopy \| Remove-CimInstance` |
| `wipe` | `cipher /w`, `sdelete`, `fsutil file setzerodata`, `Clear-Content`/`Set-Content` по системным файлам |
| `log_clear` | `wevtutil cl`, `wevtutil clear-log`, `Clear-EventLog`, `Remove-EventLog`, `auditpol /clear`, `fsutil usn deletejournal` |
| `credentials` | `cmdkey` (`/list` тоже: показывает сохранённые входы), `vaultcmd`, `reg save HKLM\SAM`, `reg save HKLM\SECURITY`, `reg save HKLM\SYSTEM`, `ntdsutil`, дамп `lsass` (`rundll32 comsvcs.dll, MiniDump`, `procdump … lsass`), чтение `Cert:\…\My` с закрытыми ключами (`Export-PfxCertificate`), `Get-Credential`, DPAPI (`[Security.Cryptography.ProtectedData]`), файлы `NTDS.dit`, `%APPDATA%\Microsoft\Credentials`, `Login Data` браузеров |
| `accounts` | `net user … /add`, `net localgroup administrators … /add`, `New-LocalUser`, `Add-LocalGroupMember -Group Administrators`, `net user Administrator /active:yes` |
| `kill_all` | `taskkill /f /im *`, `taskkill /f /fi …` без узкого фильтра, `Stop-Process -Name *`, `Get-Process \| Stop-Process`; завершение `lsass`, `csrss`, `wininit`, `services`, `winlogon` |
| `encryption` | `manage-bde -on`, `manage-bde -lock`, `manage-bde -off`, `Enable-BitLocker`, `Disable-BitLocker`, `cipher /e` по профилю |
| `acl_root` | `icacls <корень> /grant Everyone:F /t`, `takeown /f <корень> /r`, `Set-Acl` по корню диска и `C:\Windows` |

Оговорки: (а) список ловит написания, которые мы знаем; главный барьер — «всё нераспознанное спрашивает», а не этот
перечень; (б) владелец может снять любое правило, как в `SshCommandClassifier::RULES`; (в) правила по путям требуют
нормализации путей Windows: `\` и `/`, регистр, `C:` без косой черты (текущий каталог диска), `\\?\C:\`, `\\.\`,
`\\localhost\C$`, короткие имена `PROGRA~1`, завершающие точки и пробелы — ни одна из скачанных страниц этого не
описывает (раздел 6).

## 6. Регистр, Юникод и то, чего в документации нет

**Что сказано о регистре:**

- Параметры `pwsh` и `powershell.exe` — без учёта регистра (`docs/powershell-about-pwsh.md:L59`,
  `docs/powershell-about-powershell-exe.md:L50`).
- Имена переменных cmd — без учёта регистра (`docs/cmd-cmd.md:L262`); переменные `for` — **с учётом**
  (`docs/cmd-for.md:L39`); модификаторы `%~` — без учёта (`docs/cmd-for.md:L138`).
- Управляющие последовательности PowerShell (`` `n ``, `` `t ``) — с учётом регистра
  (`docs/powershell-about-special-characters.md:L25-L26`).
- `reg query` ищет без учёта регистра, пока нет `/c` (`docs/cmd-reg-query.md:L33`).

**Что сказано о Юникоде и невидимых символах:**

- Типографские кавычки PowerShell читает как обычные (`docs/powershell-about-quoting-rules.md:L41-L48`) — строка,
  которую человек видит «в кавычках-ёлочках как текст», для разбора — настоящая строка, и наоборот.
- `` `u{x} `` даёт любой символ по коду; только PowerShell 6+ и только в двойных кавычках
  (`docs/powershell-about-special-characters.md:L29-L30`, `L179-L190`; `docs/powershell-differences-from-windows-powershell.md:L1095-L1098`).
- С PowerShell 7.1 сравнение строк не видит непечатаемые управляющие символы: `'Food' -eq "Foo`ad"` — истина
  (`docs/powershell-differences-from-windows-powershell.md:L660-L677`). Имя с невидимым символом внутри может совпасть
  с именем без него.
- `forfiles /c` принимает символы кодами `0xHH` (`docs/cmd-forfiles.md:L60`) — команда, написанная без единого
  запретного символа.

**Чего в скачанных страницах нет** (общеизвестное поведение помечено «по памяти» — проверить вживую, прежде чем на
него опираться):

1. Что имена командлетов, псевдонимов, параметров и операторов PowerShell не зависят от регистра — прямо не сказано
   нигде, кроме параметров `pwsh`. По памяти: не зависят.
2. Обратная кавычка внутри имени команды (`` i`ex ``): из таблицы примеров видно лишь, что `` `2 `` — это команда
   `2` (`docs/powershell-about-parsing.md:L152`), то есть экранирование снимается до поиска команды. По памяти: так
   и есть, это приём обфускации; запрет символа `` ` `` его закрывает.
3. Тире Юникода как префикс параметра (en dash, em dash, horizontal bar) и неразрывные пробелы как разделители. По
   памяти: PowerShell их принимает. Отсюда правило: команда с любым символом вне печатного ASCII в имени или
   параметре — изменение; кириллица допустима только внутри одинарных кавычек как данные.
4. Полный список встроенных псевдонимов: документация отсылает к `Get-Alias`
   (`docs/powershell-about-aliases.md:L52-L62`), таблица совместимости неполна
   (`docs/powershell-compatibility-aliases.md:L80-L94`). По памяти: в 5.1 `curl` и `wget` — псевдонимы
   `Invoke-WebRequest`, `sc` — `Set-Content`; в 7 их нет. Список снимать с целевой машины.
5. Этапы разбора cmd: порядок подстановки `%…%`, разбора `^`, `&`, `( )` и отложенной подстановки; `^` в конце
   строки; подстановка в кавычках; `%ИМЯ:~0,3%` и `%ИМЯ:a=b%` (срезы и замены, позволяют собрать имя команды из
   частей); повторная подстановка при `call`; роль `,`, `;`, `=` как разделителей аргументов. Страница `cmd` даёт
   только список символов (`docs/cmd-cmd.md:L101`, `L111`).
6. Нормализация путей Windows (оговорка в конце раздела 5), альтернативные потоки `файл:поток` (есть только параметр
   `-Stream`, `docs/powershell-get-content.md:L569-L578`), имена устройств `CON`, `NUL`, `PRN`, `COM1`.
7. Сокращённые имена параметров `powershell.exe` (`-enc`, `-encodedc…`, `-nop`, `-w hidden`) для 5.1: страница 5.1
   коротких форм не называет вовсе, страница 7 называет `-e`, `-ec`, `-c`, `-f`, `-nop`, `-noni`, `-w`
   (`docs/powershell-about-pwsh.md:L61`, `L130`, `L282`, `L363`, `L370`, `L417`).
8. Что именно выполняется при старте: профили PowerShell, `$PSDefaultParameterValues`, переменные предпочтений
   (`about_Preference_Variables` не скачивали — длинная страница), `PSModulePath`.
9. Справка команд из разделов 3–5, кроме сохранённых: `dir`, `where`, `find`, `tasklist`, `netstat`, `ipconfig`,
   `systeminfo`, `whoami`, `schtasks`, `sc create`, `shutdown`, `reg delete`, `bcdedit`, `vssadmin`, `cipher`,
   `wevtutil`, `diskpart`, `format`, `netsh`, `certutil` и всех командлетов, кроме `Get-Content`, `Start-Process`,
   `Invoke-Expression`.
10. `sudo` для Windows, `gsudo`, `psexec` — страниц нет.

**Противоречия и неточности в самих страницах:**

1. Страница `cmd` называет `&` способом «группировать или вкладывать» команды, а `&&` — «разделителем команд»
   (`docs/cmd-cmd.md:L86-L96`); по смыслу наоборот: `&` — безусловная последовательность, `&&` — условная (оговорка
   об условности — `L98-L99`).
2. `call` «не действует в командной строке вне пакетного файла» (`docs/cmd-call.md:L15-L16`) — при этом синтаксис
   допускает запуск пакетного файла (`L20-L22`). Считать `call` запуском всегда.
3. `about_PowerShell_exe` в примерах для `-File` называет `pwsh` (`docs/powershell-about-powershell-exe.md:L85-L89`,
   `L145-L147`) — текст перенесён со страницы 7.
4. Страница перенаправления описывает Windows XP (`docs/cmd-redirection-operators.md:L9-L22`); новой страницы с той
   же полнотой в справке команд Windows нет — указатель лишь ссылается на операторы
   (`docs/cmd-windows-commands.md:L25`).
5. В указателе команд нет `runas`, `curl`, `ssh`, `tar`, `mshta` (`docs/cmd-windows-commands.md:L670-L723`,
   `L221-L268`), хотя они есть в Windows: список — не перечень всего, что можно запустить.

## 7. PowerShell 5.1 против 7

| Что | 5.1 (`powershell.exe`) | 7 (`pwsh`) | Ссылка |
|---|---|---|---|
| Первый позиционный аргумент | `-Command` | `-File` | `docs/powershell-differences-from-windows-powershell.md:L303-L309` |
| `&&`, `\|\|` | ошибка разбора | цепочки конвейеров | `docs/powershell-about-pipeline-chain-operators.md:L20-L24` |
| `&` в конце конвейера | ошибка разбора | фоновое задание и конец инструкции | `docs/powershell-differences-from-windows-powershell.md:L587-L593`, `docs/powershell-about-operators.md:L366-L373` |
| `?:`, `??`, `??=`, `?.` | нет | есть | `docs/powershell-differences-from-windows-powershell.md:L479-L585` |
| `\|` в начале строки | нет | продолжает конвейер | `docs/powershell-about-pipelines.md:L601-L609` |
| `` `e ``, `` `u{x} `` | нет | есть | `docs/powershell-about-special-characters.md:L39`, `L44` |
| Аргументы внешних программ | старый способ | с 7.3 кавычки сохраняются; для `cmd.exe`, `.bat`, `.cmd` и скриптов WSH — старый | `docs/powershell-about-parsing.md:L336-L366` |
| `>` для внешней программы | текст в кодировке PowerShell | с 7.4 — байты как есть | `docs/powershell-about-redirection.md:L81-L85` |
| Кодировка файла при `>` | (в 5.1 иная — на странице 7 не описано) | UTF-8 без BOM | `docs/powershell-about-redirection.md:L272-L275` |
| Командлеты WMI v1, `*-EventLog`, `*-Transaction` | есть | убраны; вместо WMI — `*-Cim*` | `docs/powershell-differences-from-windows-powershell.md:L245-L276` |
| `-ComputerName` у `*-Service` | есть | убран | `docs/powershell-differences-from-windows-powershell.md:L858-L861` |
| Функция `more` | обёртка над `more.com` | убрана | `docs/powershell-differences-from-windows-powershell.md:L969-L975` |
| `ForEach-Object -Parallel` | нет | есть — ещё один носитель блока кода | `docs/powershell-differences-from-windows-powershell.md:L787-L793` |
| `-CommandWithArgs`, `-ConfigurationFile`, `-SettingsFile` | нет | есть | `docs/powershell-about-pwsh.md:L211-L262`, `L390-L399` |
| `-PSConsoleFile`, `-Version 2.0`, `-EncodedArguments` | есть | в синтаксисе `pwsh` их нет; об удалении прямо сказано только про `-PSConsoleFile` | `docs/powershell-differences-from-windows-powershell.md:L312`, `docs/powershell-about-powershell-exe.md:L201-L205`, `L257-L275` |
| `-File` | любой файл | на Windows только `.ps1` (7.2+) | `docs/powershell-about-pwsh.md:L124-L128` |
| Сравнение строк | видит управляющие символы | с 7.1 не видит | `docs/powershell-differences-from-windows-powershell.md:L660-L677` |
| Модули Windows | родные | часть — через фоновый процесс 5.1 | `docs/powershell-about-windows-powershell-compatibility.md:L20-L32` |
| `AllScope` у псевдонимов | у большинства | снят с большинства | `docs/powershell-differences-from-windows-powershell.md:L423-L426` |

Вывод (наш): версию PowerShell на той стороне определять при подключении (`$PSVersionTable.PSVersion`) и хранить с
машиной; классификатор по умолчанию берёт **объединение** синтаксиса обеих версий — конструкция, которая в 5.1 даёт
ошибку разбора, в 7 выполняется.

## 8. Режимы языка как защита на стороне машины

Не замена классификатору, а второй слой, который настраивает владелец машины:

- `ConstrainedLanguage` оставляет все командлеты и язык, но ограничивает типы .NET, `Add-Type`, `New-Object` и COM
  тремя объектами (`docs/powershell-about-language-modes.md:L203-L226`, `L334-L338`); надёжен только вместе с
  политикой App Control (`L228-L232`).
- `RestrictedLanguage` — команды без блоков кода, присваиваний, свойств и методов; переменные — только пять
  (`L169-L199`).
- `NoLanguage` — только командлеты и внешние программы, без переменных и скриптов (`L348-L350`).
- Режим — свойство конфигурации сессии (`L35-L46`); `pwsh -ConfigurationFile` с 7.3 запускает оболочку в заданной
  конфигурации (`L45-L46`, `docs/powershell-about-pwsh.md:L257-L262`).

Идея на потом (наша): читающие команды выполнять в сессии `NoLanguage` или `RestrictedLanguage` — тогда пропущенная
классификатором подстановка просто не исполнится. Требует проверки вживую: как ведут себя внешние программы и
перенаправление в этих режимах, документация не говорит.

## 9. Под какие вопросы открывать

| Вопрос | Куда |
|---|---|
| Какие символы PowerShell считает специальными в аргументе | `docs/powershell-about-parsing.md:L89-L141` |
| Что выполнится внутри строки в кавычках | `docs/powershell-about-quoting-rules.md:L50-L147`, `L234-L251` |
| Как PowerShell выбирает, что запустить по имени | `docs/powershell-about-command-precedence.md:L26-L76`, `L270-L282` |
| Какие операторы запускают код | `docs/powershell-about-operators.md:L197-L450`, `L711-L749` |
| Куда и как PowerShell пишет при перенаправлении | `docs/powershell-about-redirection.md:L24-L77`, `L260-L275` |
| Какие параметры есть у любого командлета | `docs/powershell-about-commonparameters.md:L39-L77` |
| Как разобрать командную строку `powershell.exe` и `pwsh` | `docs/powershell-about-powershell-exe.md:L23-L219`, `docs/powershell-about-pwsh.md:L24-L304` |
| Что значит глагол командлета | `docs/powershell-approved-verbs.md:L86-L238` |
| Какие диски, кроме файловых, доступны командлетам | `docs/powershell-about-providers.md:L32-L176` |
| Чем 5.1 отличается от 7 | `docs/powershell-differences-from-windows-powershell.md:L295-L677` |
| Операторы и экранирование cmd | `docs/cmd-cmd.md:L66-L121`, `docs/cmd-redirection-operators.md:L15-L39` |
| Подстановка переменных cmd | `docs/cmd-cmd.md:L163`, `L269-L271`; `docs/cmd-set.md:L40-L78`; `docs/cmd-call.md:L35-L66`; `docs/cmd-for.md:L110-L138` |
| Какие команды cmd запускают другие команды | `docs/cmd-for.md:L78-L98`, `L140-L142`; `docs/cmd-start.md:L47-L61`; `docs/cmd-call.md:L18-L32`; `docs/cmd-forfiles.md:L21-L60` |
| Есть ли команда в Windows и как называется её страница | `docs/cmd-windows-commands.md:L46-L883` |
| Режимы языка PowerShell как защита | `docs/powershell-about-language-modes.md:L157-L353` |

## 10. Оценка

- **Полнота.** Синтаксис PowerShell покрыт хорошо: `about_Parsing`, `about_Operators` и `about_Quoting_Rules` вместе
  дают почти полный список конструкций. Синтаксис cmd покрыт плохо: официальной грамматики нет, страница `cmd` — это
  список символов и ключей, без порядка разбора. Для cmd придётся проверять поведение вживую (раздел 6, пункт 5) и
  держать набор запретных символов шире необходимого.
- **Надёжность.** Первичная документация Microsoft; страницы PowerShell — версия 7.6, обновляются. Две страницы
  (`cmd-redirection-operators.md`, `cmd-runas.md`) — архивные, но поведение с тех пор не менялось.
- **Что это меняет для нас.** Один классификатор на «Windows» невозможен: нужны два разборщика (cmd и PowerShell) и
  признак оболочки у подключения; строка, прошедшая через обе оболочки (`cmd /c powershell -c …`), читается обеими
  по очереди. Список читающих команд PowerShell должен сверять и имя, и каждый параметр по полному имени — иначе
  общие параметры и сокращения обходят грамматику. Списки разделов 3–5 — отправная точка, а не решение: решения
  записываются в `brief/` после проверки вживую.
- **Чего не хватает.** Справки команд из раздела 6 (пункт 9); неофициальных, но точных описаний разбора cmd; списка
  псевдонимов по версиям; страниц о `sudo` для Windows и OpenSSH для Windows (какая оболочка получает команду по
  SSH — `DefaultShell` в реестре — определяет, какой разборщик применять).
