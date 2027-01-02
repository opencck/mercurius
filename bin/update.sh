#!/bin/sh
# Обновление экземпляра Меркуриуса одной командой: git pull → сабмодули модулей → сборка и запуск → уборка
# старых образов проекта. Копия сама не снимается (решение владельца агента 2027-01-02): на большом экземпляре это гигабайты.
#
#   bin/update.sh            — из каталога экземпляра на хосте (клон opencck/mercurius, ветка master)
#   bin/update.sh --backup   — сначала bin/backup.sh; неудачная копия останавливает обновление
#   bin/update.sh --now      — не ждать, даже если в песочнице идут фоновые команды
#
# Откат: git checkout <прошлый коммит> && docker compose up -d --build; база — bin/restore.sh backups/<время>, если копия есть.
#
# spec: brief/operations.md#поставка-и-обслуживание
set -eu

cd "$(dirname "$0")/.."
[ -f .env ] || { echo "update: нет .env — это каталог экземпляра?" >&2; exit 1; }

# Сабмодули, нужные для работы; референсы (references/) на сервере не нужны.
MODULES="packages/llm packages/connectors packages/messenger packages/messenger-slack packages/messenger-telegram packages/search packages/i18n packages/mcp-client packages/memory packages/peer packages/device packages/todo mcp/mail mcp/ssh mcp/gemini-api services/browser \
services/telegram-bot-api services/web services/media-video services/media-docs services/claude-code services/antigravity services/whisper services/nemotron services/parakeet services/voiceprint services/llama skills/skill-creator skills/memory-file skills/context-compact"
PROJECT="$(grep -E '^COMPOSE_PROJECT_NAME=' .env | cut -d= -f2-)"
PROJECT="${PROJECT:-mercurius}"

before="$(git rev-parse --short HEAD)"
if [ "${1:-}" = "--backup" ]; then
    bin/backup.sh || { echo "update: копия не снята — обновление остановлено" >&2; exit 1; }
fi
git pull --ff-only
# The list of submodules may have changed with the pull: the shell read this script before it, so the list is read again
# from the new file — otherwise a module added by this update is fetched only by the next one.
eval "$(sed -n '/^MODULES="/,/"$/p' bin/update.sh)"
git submodule sync -q
# shellcheck disable=SC2086
git submodule update --init --depth 1 $MODULES
after="$(git rev-parse --short HEAD)"
echo "update: $before → $after"

# Модели модулей whisper, nemotron, parakeet, voiceprint и llama пишут пользователи их контейнеров, как профили браузера — каталоги
# с правами 1777
chmod 1777 storage/whisper storage/nemotron storage/parakeet storage/voiceprint storage/llama 2>/dev/null || true
# Пересборка образа песочницы обрывает её фоновые команды: сказать и дать время отменить. Команды на машинах это переживают.
# spec: brief/agent-loop.md#фоновые-команды
if [ "${1:-}" != "--now" ]; then
    going="$(docker compose exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Atc "SELECT count(*) FROM background_commands WHERE state = '"'running'"' AND machine_id IS NULL"' 2>/dev/null </dev/null || true)"
    case "$going" in
        ''|0|*[!0-9]*) ;;
        *) echo "update: идут фоновые команды песочницы: $going. Новый образ песочницы их оборвёт. Продолжу через 15 с (Ctrl+C — отменить)"; sleep 15 ;;
    esac
fi
# --wait: до здоровья сервисов с проверкой здоровья; ошибка запуска — ненулевой выход
# the commit goes into the image: the archive of the agent names it (spec: brief/operations.md#экспорт-и-импорт-агента)
APP_COMMIT="$(git rev-parse --short HEAD)" docker compose up -d --build --remove-orphans --wait
docker compose ps
docker compose logs --tail=200 app 2>/dev/null | grep 'Migrations checked' | tail -1 || true
docker image prune -f --filter "label=com.docker.compose.project=$PROJECT" >/dev/null
echo "update: готово ($after)"
