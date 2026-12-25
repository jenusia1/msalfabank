<?php

/*
 * Проверки с базой: настоящий xPDO 2.8.3 и тестовая база из переменных окружения.
 * Заглушки MODX — modx-stubs.php рядом.
 */

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require_once $root . '/vendor/modxcms/xpdo/xpdo/xpdo.class.php';
require_once $root . '/vendor/modxcms/xpdo/xpdo/transport/xpdotransport.class.php';

if (!getenv('MSALFABANK_DB_DSN')) {
    fwrite(STDERR, "Не задана тестовая база: MSALFABANK_DB_DSN, MSALFABANK_DB_USER, MSALFABANK_DB_PASS\n");
    exit(1);
}

require __DIR__ . '/modx-stubs.php';
