# msAlfaBank

Интернет-эквайринг Альфа-Банка для MODX 2 + miniShop2: платёжная страница банка
(карта, СБП, «Подели»), callback-уведомления с подписью, возврат и отмена.
Описание для администратора сайта — [core/components/msalfabank/docs/readme.txt](core/components/msalfabank/docs/readme.txt),
история версий — [changelog.txt](core/components/msalfabank/docs/changelog.txt).

## Структура

Корень репозитория повторяет корень сайта MODX: в пакет едут `core/components/msalfabank/`
и `assets/components/msalfabank/`, всё остальное — инструменты разработки.

- `core/components/msalfabank/src/` — классы PSR-4 `MsAlfaBank\…`: `Service` (сервис),
  `Client` (REST-клиент шлюза), `Signature` (подпись уведомлений). Автозагрузчик —
  `core/components/msalfabank/vendor/` (composer, коммитится: едет в пакет).
- `core/components/msalfabank/model/` — модель xPDO таблицы `msalfabank_payments`.
- `core/components/msalfabank/handlers/` — обработчик оплаты miniShop2 `msAlfaBankPaymentHandler`
  (в стиле MODX: miniShop2 ищет его по имени класса и пути).
- `assets/components/msalfabank/notification.php` — приёмник уведомлений банка.
- `modxbuilder/` — сборщик пакета: `tools/` — общий modxbuilder, `msalfabank/build/` —
  конфиг, настройки, резолверы.
- `tests/`, `phpunit.xml`, `phpstan.neon.dist`, `infection.json.dist`, `composer.json` в корне —
  проверки без MODX; `tests/Db/`, `phpstan.db.neon.dist`, `infection.db.json.dist`, `bin/test-db.sh` —
  проверки с настоящей базой.

## Сборка

Нужен любой сайт MODX 2 с miniShop2. Путь к нему — переменная `MODX_ROOT`, архив ляжет
в его `core/packages/msalfabank-<версия>-<релиз>.transport.zip`.

```bash
MODX_ROOT=/path/to/site/ php modxbuilder/msalfabank/build/build.package.php
# только для локальной проверки — поставить собранный архив на этот же сайт:
MODX_ROOT=/path/to/site/ php modxbuilder/msalfabank/build/install.package.php
```

Через Docker сайта (из каталога его `docker-compose.yml`, сайт в контейнере — `/var/www/public_html`):

```bash
docker compose run --rm -e MODX_ROOT=/var/www/public_html/ \
  -v ~/Projects/components/msalfabank:/src:ro php \
  php /src/modxbuilder/msalfabank/build/build.package.php
```

Новая версия:
1. `package_version` / `package_release` в `modxbuilder/msalfabank/build/config/config.inc.php`.
2. Блок версии в `core/components/msalfabank/docs/changelog.txt` (`FEATURE:` / `FIX:` / `CHANGE:`).
3. При изменении `core/components/msalfabank/composer.json` — `composer install --no-dev` в этом каталоге.
4. Тесты, сборка, проверка на тестовом сайте; коммит с версией в начале: `1.0.1: …`.

## Выкладка на сайт

Пакет ставится как любой пакет из файла, по правилам выкладки сайта. На сайтах с
mxPackages — `mxpackages add msAlfaBank --file=/путь/msalfabank-<версия>.transport.zip`
на стенде, затем реестр в git сайта. Через установщик админки на стенд и прод не ставить.

## Проверки

```bash
composer install          # PHPUnit, PHPStan, Infection, xPDO 2.8.3 в /vendor корня, в пакет не едут
composer test             # PHPUnit без базы
composer test-db          # PHPUnit с базой: bin/test-db.sh, нужен Docker
composer phpstan          # PHPStan, уровень 8 (phpstan.neon.dist)
composer infection        # мутационные тесты, нужен pcov или xdebug; отчёт — build/infection.log
```

Основные тесты (`tests/`) не поднимают MODX и БД: `tests/Support/modx-stubs.php` — заглушки
классов MODX и miniShop2, `TestService` хранит попытки и заказы в памяти (заменяет методы
раздела «Хранение» сервиса и повторяет условия их UPDATE), `FakeClient` отвечает за банк.
Номера П… в `tests/ServiceTest.php` — пункты чек-листа приёмки. Infection требует не ниже
MSI 70% и Covered MSI 81% (`infection.json.dist`); выжившие мутанты — в основном журнал
и приведения типов.

Тесты с базой (`tests/Db/`) — настоящий xPDO 2.8.3 (как в MODX 2.8.3; в composer — из тега
GitHub, на packagist только xPDO 3) и временная MariaDB или MySQL 8 в Docker:
- `StorageTest` — SQL раздела «Хранение»: каждый UPDATE срабатывает один раз и только из
  разрешённого состояния; блокировка `GET_LOCK` между соединениями и её снятие при обрыве;
- `ParallelNotificationTest` — П8 (пять одинаковых уведомлений одновременно) и П9 (две формы
  по два уведомления) отдельными процессами PHP (`tests/Db/worker.php`): заказ проводится
  один раз, одно событие;
- `ResolverTest` — П13: установка, обновление с beta1 и beta3, повторное обновление, сбой
  добавления поля и сбой отметки прежних оплат (поле удаляется, установка прерывается).

```bash
bin/test-db.sh            # MariaDB (latest)
bin/test-db.sh mysql:8    # MySQL 8
```

Скрипт сам поднимает и удаляет контейнеры; базу сайта не трогает. Запрос curl к настоящему
шлюзу (`Client::request`) проверяется на стенде.

Через Docker без локального PHP:

```bash
docker run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$PWD":/app -w /app composer:2 install
docker run --rm -v "$PWD":/app -w /app php:7.4-cli vendor/bin/phpunit
docker run --rm -v "$PWD":/app -w /app php:7.4-cli php -d memory_limit=1G vendor/bin/phpstan analyse --no-progress
docker run --rm -v "$PWD":/app -w /app php:7.4-cli php -d memory_limit=1G vendor/bin/phpstan analyse \
  -c phpstan.db.neon.dist --no-progress
docker run --rm -v "$PWD":/app -w /app php:7.4-cli sh -c \
  'pecl install pcov && docker-php-ext-enable pcov && vendor/bin/infection --threads=4 --no-progress'
```

Стиль — PSR-12 (`phpcs --standard=PSR12`), кроме заглушек MODX (`tests/Support/modx-stubs.php`,
`tests/Db/modx-stubs.php`) и обработчика оплаты: имена их классов задают MODX и miniShop2.
