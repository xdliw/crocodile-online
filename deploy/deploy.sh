#!/usr/bin/env bash
# Обновление сервера из GitHub одной командой:
#   sudo bash deploy/deploy.sh            — подтянуть изменения и сделать только то, что нужно
#   sudo bash deploy/deploy.sh --restart  — перезапустить службу в любом случае
# Что делает:
#   1) git pull (только «быстрая перемотка», без неожиданных слияний);
#   2) если менялись PHP-файлы сервера — перезапускает службу (идущие игры прервутся);
#   3) если менялись таблицы или наборы слов — запускает bin/install.php (он только добавляет новое);
#   4) если менялась только папка public/ — больше ничего не нужно, сайт отдаётся с диска.
set -euo pipefail

SERVICE="${SERVICE:-crocodile}"
FORCE=0
[ "${1:-}" = "--restart" ] && FORCE=1

DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$DIR"

[ -d .git ] || { echo "Здесь нет git-репозитория: $DIR"; exit 1; }

# команды git и php выполняем от владельца папки (croc), а не от root
OWNER="$(stat -c %U "$DIR")"
as_owner() {
  if [ "$(id -un)" = "$OWNER" ]; then "$@"; else sudo -u "$OWNER" "$@"; fi
}
git_() { as_owner git -c safe.directory="$DIR" "$@"; }

# правки прямо на сервере сломали бы обновление — предупреждаем
if [ -n "$(git_ status --porcelain --untracked-files=no)" ]; then
  echo "На сервере есть локальные правки отслеживаемых файлов:"
  git_ status --short --untracked-files=no
  echo "Сохраните их или отмените (git checkout -- файл) и запустите скрипт снова."
  exit 1
fi

BRANCH="$(git_ rev-parse --abbrev-ref HEAD)"
OLD="$(git_ rev-parse HEAD)"

echo "→ git pull ($BRANCH)"
git_ fetch origin "$BRANCH"
git_ merge --ff-only "origin/$BRANCH"

NEW="$(git_ rev-parse HEAD)"
if [ "$OLD" = "$NEW" ] && [ "$FORCE" = 0 ]; then
  echo "Уже актуально, обновлять нечего."
  exit 0
fi

CHANGED="$(git_ diff --name-only "$OLD" "$NEW" || true)"
echo "Изменённые файлы:"; echo "${CHANGED:-  (нет)}" | sed 's/^/  /'

NEED_INSTALL=0
NEED_RESTART=$FORCE
echo "$CHANGED" | grep -qE '^(sql/|data/|bin/install\.php)' && NEED_INSTALL=1
echo "$CHANGED" | grep -qE '^(src/|vendor/|server\.php|config\.php|autoload\.php|\.env\.example)' && NEED_RESTART=1

if [ "$NEED_INSTALL" = 1 ]; then
  echo "→ php bin/install.php (новые таблицы и наборы слов)"
  as_owner php bin/install.php
fi

if [ "$NEED_RESTART" = 1 ]; then
  echo "→ перезапуск службы $SERVICE"
  systemctl restart "$SERVICE"
  sleep 1
  if systemctl is-active --quiet "$SERVICE"; then
    echo "Служба работает."
  else
    echo "Служба не запустилась! Смотрите: journalctl -u $SERVICE -n 50"
    exit 1
  fi
else
  echo "Перезапуск не нужен (изменилась только статика)."
fi

echo "Готово: $(git_ log -1 --format='%h %s')"
