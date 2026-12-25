<?php

/**
 * Таблица оплат msalfabank_payments: создаётся при установке и обновлении
 * (createObjectContainer пропускает существующую), новые поля добавляются в уже
 * существующую таблицу. Поле не добавилось — установка прерывается с ошибкой: без него
 * пакет не учтёт оплату. При удалении пакета таблица остаётся — это история оплат заказов;
 * удалить её можно вручную.
 *
 * @var xPDOTransport $transport
 * @var array<string, mixed> $options
 */

/** @var modX|null $modx */
$modx = $transport->xpdo;
if (!$modx) {
    return true;
}

$action = $options[xPDOTransport::PACKAGE_ACTION];
if ($action !== xPDOTransport::ACTION_INSTALL && $action !== xPDOTransport::ACTION_UPGRADE) {
    return true;
}

$modx->addPackage('msalfabank', MODX_CORE_PATH . 'components/msalfabank/model/');
$manager = $modx->getManager();
if (!$manager) {
    $modx->log(modX::LOG_LEVEL_ERROR, '[msAlfaBank] нет менеджера базы xPDO, таблица оплат не проверена');
    return false;
}
$manager->createObjectContainer('msAlfaBankPayment');
$table = $modx->getTableName('msAlfaBankPayment');
$stmt = $modx->query("SHOW COLUMNS FROM {$table}");
$columns = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
if (!$columns) {
    $modx->log(modX::LOG_LEVEL_ERROR, "[msAlfaBank] таблица {$table} не создана или недоступна");
    return false;
}

// поля, появившиеся после 1.0.0-beta1: поле => после какого
foreach (['refunded_amount' => 'amount', 'settled' => 'status'] as $field => $after) {
    if (in_array($field, $columns, true)) {
        continue;
    }
    if (!$manager->addField('msAlfaBankPayment', $field, ['after' => $after])) {
        $modx->log(modX::LOG_LEVEL_ERROR, "[msAlfaBank] не добавлено поле {$field} в {$table}, установка прервана");
        return false;
    }
    if ($field !== 'settled') {
        continue;
    }
    // оплаты до 1.0.0-beta4: итог зачисления не записывался, считаем, что заказ они провели
    $marked = $modx->exec(
        "UPDATE {$table} SET `settled` = 'legacy'"
        . " WHERE `settled` = '' AND `status` IN ('paid', 'partially_refunded', 'refunded', 'reversed')"
    );
    if ($marked === false) {
        // без отметки прежние оплаты сочлись бы непроведёнными; поле убираем, чтобы повторная
        // установка добавила его и отметила оплаты заново
        $manager->removeField('msAlfaBankPayment', $field);
        $modx->log(
            modX::LOG_LEVEL_ERROR,
            "[msAlfaBank] не отмечены прежние оплаты в {$table} (settled = legacy), установка прервана"
        );
        return false;
    }
}

return true;
