<?php

/*
 * Тесты без MODX и базы: автозагрузчик composer и заглушки классов MODX и miniShop2.
 * Проверки с базой — tests/Db/phpunit.xml.dist, свой bootstrap с настоящим xPDO.
 */

require dirname(__DIR__) . '/vendor/autoload.php';
require __DIR__ . '/Support/modx-stubs.php';
