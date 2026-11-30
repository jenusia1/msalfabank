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
- `tests/`, `phpunit.xml`, `composer.json` в корне — тесты без MODX.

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

## Тесты

```bash
composer install          # PHPUnit в /vendor корня, в пакет не едет
vendor/bin/phpunit
```

Без локального composer: `docker run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp/composer -v "$PWD":/app -w /app composer:2 install`.
