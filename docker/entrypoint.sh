#!/bin/bash
# Один контейнер, два процесса: демон сбора (главный) и веб на :80 (перезапускается сам).
# Упал демон — выходит контейнер, и restart: unless-stopped его поднимает. Упал веб — сбор не страдает.
cd /app || exit 1

php bin/cli.php migrate || echo "миграция не удалась — демон повторит при следующем круге"
# Правила-метки не заливаются сами: пример — `rules-import rules.example.tsv`, см. README.

(
    while true; do
        php -d memory_limit=512M -S 0.0.0.0:80 -t public public/index.php
        echo "веб-сервер остановился, перезапуск через 3 с"
        sleep 3
    done
) &
WEB=$!

# Подтягивание описаний — отдельный процесс: его сбой не может остановить сбор лент. Перезапускается сам.
(
    while true; do
        php bin/cli.php desc-daemon
        echo "desc-daemon остановился, перезапуск через 10 с"
        sleep 10
    done
) &
DESC=$!

php bin/cli.php daemon &
DAEMON=$!
trap 'kill "$DAEMON" "$WEB" "$DESC" 2>/dev/null; wait; exit 143' TERM INT

wait "$DAEMON"
code=$?
echo "демон остановился с кодом $code — выходим, чтобы контейнер перезапустился"
kill "$WEB" "$DESC" 2>/dev/null
exit "$code"
