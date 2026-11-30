<?php

/**
 * Таблица оплат msalfabank_payments: создаётся при установке и обновлении
 * (createObjectContainer пропускает существующую). При удалении пакета остаётся —
 * это история оплат заказов; удалить её можно вручную.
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
            $modx->getManager()->createObjectContainer('msAlfaBankPayment');
            break;
        case xPDOTransport::ACTION_UNINSTALL:
            break;
    }
}

return true;
