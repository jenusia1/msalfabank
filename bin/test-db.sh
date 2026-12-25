#!/bin/sh
# Проверки с базой (tests/Db/phpunit.xml.dist) в Docker: временная MariaDB или MySQL и PHP 7.4
# с pdo_mysql. Контейнеры и сеть удаляются после прогона. Запуск из корня репозитория:
#   bin/test-db.sh            — MariaDB (как на stage)
#   bin/test-db.sh mysql:8    — MySQL 8
# Другая команда вместо phpunit — переменная MSALFABANK_TEST_CMD, например мутационные тесты:
#   MSALFABANK_TEST_CMD='pecl install pcov >/dev/null && docker-php-ext-enable pcov
#     && vendor/bin/infection --configuration=infection.db.json.dist --threads=4 --no-progress' bin/test-db.sh
set -eu

image="${1:-mariadb:latest}"
name="msalfabank-test-db-$$"
network="$name"

cleanup() {
    docker rm -f "$name" >/dev/null 2>&1 || true
    docker network rm "$network" >/dev/null 2>&1 || true
}
trap cleanup EXIT

docker network create "$network" >/dev/null
docker run -d --name "$name" --network "$network" \
    -e MARIADB_ROOT_PASSWORD=test -e MYSQL_ROOT_PASSWORD=test \
    -e MARIADB_DATABASE=msalfabank -e MYSQL_DATABASE=msalfabank \
    "$image" >/dev/null

docker run --rm --network "$network" -v "$PWD":/app -w /app \
    -e MSALFABANK_DB_DSN="mysql:host=$name;dbname=msalfabank;charset=utf8mb4" \
    -e MSALFABANK_DB_USER=root -e MSALFABANK_DB_PASS=test -e MSALFABANK_TEST_CMD \
    php:7.4-cli sh -c '
        docker-php-ext-install pdo_mysql >/dev/null 2>&1
        ready=0
        for i in $(seq 1 90); do
            if php -r "new PDO(getenv(\"MSALFABANK_DB_DSN\"), \"root\", \"test\");" >/dev/null 2>&1; then
                ready=1
                break
            fi
            sleep 1
        done
        [ "$ready" = 1 ] || { echo "база не поднялась" >&2; exit 1; }
        php -r "echo \"База: \", (new PDO(getenv(\"MSALFABANK_DB_DSN\"), \"root\", \"test\"))
            ->query(\"SELECT VERSION()\")->fetchColumn(), PHP_EOL;"
        eval "${MSALFABANK_TEST_CMD:-vendor/bin/phpunit -c tests/Db/phpunit.xml.dist}"
    '
