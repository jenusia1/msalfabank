<?php

/**
 * Таблица оплат msalfabank_payments: создаётся при установке и обновлении
 * (createObjectContainer пропускает существующую), новые поля добавляются в уже
 * существующую таблицу. При удалении пакета остаётся — это история оплат заказов;
 * удалить её можно вручную.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */

if ($transport->xpdo) {
    /** @var modX $modx */
    $modx = $transport->xpdo;

    switch ($options[xPDOTransport::PACKAGE_ACTION]) {
        case xPDOTransport::ACTION_INSTALL:
        case xPDOTransport::ACTION_UPGRADE:
            $modx->addPackage('msalfabank', MODX_CORE_PATH . 'components/msalfabank/model/');
            $manager = $modx->getManager();
            $manager->createObjectContainer('msAlfaBankPayment');
            // поля, появившиеся после 1.0.0-beta1
            $table = $modx->getTableName('msAlfaBankPayment');
            $stmt = $modx->query("SHOW COLUMNS FROM {$table}");
            $columns = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
            foreach (['refunded_amount' => 'amount'] as $field => $after) {
                if (!$columns || in_array($field, $columns, true)) {
                    continue;
                }
                if (!$manager->addField('msAlfaBankPayment', $field, ['after' => $after])) {
                    $modx->log(modX::LOG_LEVEL_ERROR, "[msAlfaBank] не добавлено поле {$field} в {$table}");
                }
            }
            break;
        case xPDOTransport::ACTION_UNINSTALL:
            break;
    }
}

return true;
