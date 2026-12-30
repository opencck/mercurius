#!/bin/sh
# Резервная копия экземпляра Меркуриуса: дамп базы, данные приложения и рабочие каталоги, .env.
# Профили браузера (storage/browser) не копируются: там входы в сайты, их проще войти заново, чем хранить в копиях.
# Каталог базы (storage/postgres) не копируется: вместо него — согласованный дамп pg_dump.
#
#   bin/backup.sh [каталог копий, по умолчанию backups/]   — запускать из каталога экземпляра на хосте
#
# Хранятся последние BACKUP_KEEP копий (по умолчанию 7). Каталог копий — только для владельца (700).
#
# spec: brief/operations.md#как-сделано-поставка — копия перед обновлением, восстановление проверено
# ref: references/hermes-agent/hermes_cli/backup.py@e96221fa:L100-L110 — профили браузера не копируются;
#      L475 (_zip_sqlite_snapshot) — согласованный снимок базы, а не её файлы
set -eu

cd "$(dirname "$0")/.."
DEST="${1:-backups}"
KEEP="${BACKUP_KEEP:-7}"
STAMP="$(date -u +%Y%m%d-%H%M%S)"
DIR="$DEST/$STAMP"

umask 077
mkdir -p "$DIR"
# Посторонним вход закрыт; биты группы не трогаем: у папки, открытой другому пользователю через ACL, это её маска,
# и chmod 700 отнял бы у него доступ. Права меняет только хозяин папки, остальные пишут в неё как есть.
if [ -O "$DEST" ]; then
    chmod o-rwx "$DEST"
fi

# Имя и пользователь базы — из .env, без вывода значений.
DB="$(grep -E '^POSTGRES_DB=' .env | cut -d= -f2-)"
USER="$(grep -E '^POSTGRES_USER=' .env | cut -d= -f2-)"

docker compose exec -T postgres pg_dump -U "$USER" -d "$DB" -Fc > "$DIR/db.dump"
# Данные приложения пишет пользователь контейнера (часть файлов — 600): читаются из образа приложения от root.
# Архивы агента (exports/, import/) в копию не входят — они сами копии; большие файлы чатов (files/) — тоже: это гигабайты.
# Данные и рабочие каталоги живые: приложение и песочница пишут в них во время копии. Код 1 у GNU tar — «файл менялся
# при чтении»: архив цел, такой файл взят как был; ошибка — только код 2 и выше.
docker compose run --rm --no-deps -T --user 0 --entrypoint tar -v "$PWD/storage/app:/a:ro" app \
    -czf - --warning=no-file-changed --exclude=./exports --exclude=./import --exclude=./files --transform 's,^\.,app,' -C /a . \
    > "$DIR/app.tar.gz" || [ $? -eq 1 ]
# Рабочие каталоги участников принадлежат пользователям песочницы: читаются из образа приложения от root, только на чтение.
# Зависимости и кеши (и библиотеки установленных MCP) не копируются: после восстановления они собираются заново —
# как в архиве агента (spec: brief/operations.md#экспорт-и-импорт-агента).
docker compose run --rm --no-deps -T --user 0 --entrypoint tar -v "$PWD/storage/workspace:/w:ro" app -czf - \
    --exclude=node_modules --exclude=__pycache__ --exclude=.venv --exclude=venv --exclude=site-packages --exclude=.cache \
    --exclude=.npm --exclude='./p8?????/releases/*/vendor' --no-wildcards-match-slash --exclude=./.node --exclude='./p*/.node' \
    --exclude='./p*/projects/*/.node' --warning=no-file-changed -C /w . \
    > "$DIR/workspace.tar.gz" || [ $? -eq 1 ]
cp .env "$DIR/env"
git rev-parse HEAD > "$DIR/commit" 2>/dev/null || true

# Проверка: дамп читается и в нём есть таблица миграций.
docker compose exec -T postgres pg_restore -l < "$DIR/db.dump" | grep -q 'TABLE public schema_migrations' \
    || { echo "backup: дамп не читается" >&2; exit 1; }

# Старые копии — прочь, кроме последних KEEP.
ls -1d "$DEST"/*/ 2>/dev/null | sort | head -n "-$KEEP" | while read -r old; do rm -rf "$old"; done

echo "backup: $DIR ($(du -sh "$DIR" | cut -f1))"
