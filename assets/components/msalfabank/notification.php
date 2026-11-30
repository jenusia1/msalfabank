<?php

/**
 * Приёмник callback-уведомлений Альфа-Банка. Банк повторяет уведомление,
 * пока не получит HTTP 200.
 */

define('MODX_API_MODE', true);

$path = __DIR__;
while (!file_exists($path . '/index.php') && strlen($path) > 1) {
    $path = dirname($path);
}
require_once $path . '/index.php';

/** @var modX $modx */
$modx->getService('error', 'error.modError');
$modx->setLogLevel(modX::LOG_LEVEL_ERROR);
$modx->setLogTarget('FILE');

require_once $modx->getOption('msalfabank_core_path', null, MODX_CORE_PATH . 'components/msalfabank/')
    . 'vendor/autoload.php';
$msAlfaBank = MsAlfaBank\Service::getInstance($modx);

$params = array_filter(array_merge($_GET, $_POST), 'is_scalar');
$accepted = $msAlfaBank && $msAlfaBank->handleNotification($params);

http_response_code($accepted ? 200 : 400);
echo $accepted ? 'OK' : 'FAIL';
