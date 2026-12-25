<?php

/*
 * Одно уведомление банка в отдельном процессе — как отдельный запрос к notification.php.
 * Аргументы: mdOrder, orderNumber, время старта (unixtime с долями: все процессы стартуют разом).
 * Вывод — JSON: ответ банку (true — 200) и журнал.
 */

use MsAlfaBank\Tests\Db\DbFixture;
use MsAlfaBank\Tests\Db\DbService;
use MsAlfaBank\Tests\Support\FakeClient;

require __DIR__ . '/bootstrap.php';

[, $mdOrder, $orderNumber, $startAt] = $argv;

$modx = DbFixture::modx();
$bank = new FakeClient();
$bank->answer('getOrderStatusExtended.do', DbFixture::bankDeposited());
$service = new DbService($modx, $bank);
/* смена статуса заказа идёт 0,3 с — остальные уведомления приходят в это время */
$service->orderStatusDelay = 300000;
/* соединение с базой — до старта, чтобы все процессы начали одновременно */
$modx->connect();

$wait = (float)$startAt - microtime(true);
if ($wait > 0) {
    usleep((int)($wait * 1000000));
}
$ok = $service->handleNotification(DbFixture::notification($mdOrder, $orderNumber, 'deposited'));

echo json_encode(['ok' => $ok, 'logs' => $modx->logs], JSON_UNESCAPED_UNICODE);
