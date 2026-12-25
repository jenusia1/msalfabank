<?php

namespace MsAlfaBank\Tests\Db;

/**
 * Не ждёт блокировку заказа: занят — сразу отказ. Для проверки «занят» без 15 секунд ожидания.
 */
class NoWaitDbService extends DbService
{
    protected const LOCK_TIMEOUT = 0;
}
