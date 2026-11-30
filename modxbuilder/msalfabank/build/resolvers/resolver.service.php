<?php

/**
 * Регистрирует обработчик оплаты в miniShop2 (ms2_services), чтобы класс msAlfaBankPaymentHandler
 * можно было указать у способа оплаты. При удалении пакета снимает регистрацию.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */

if ($transport->xpdo) {
    /** @var modX $modx */
    $modx = $transport->xpdo;
    /** @var miniShop2 $miniShop2 */
    $miniShop2 = $modx->getService('miniShop2');
    if (!$miniShop2) {
        $modx->log(modX::LOG_LEVEL_ERROR, '[msAlfaBank] miniShop2 не найден: обработчик оплаты не зарегистрирован');
        return false;
    }

    switch ($options[xPDOTransport::PACKAGE_ACTION]) {
        case xPDOTransport::ACTION_INSTALL:
        case xPDOTransport::ACTION_UPGRADE:
            $miniShop2->addService(
                'payment',
                'msAlfaBankPaymentHandler',
                '{core_path}components/msalfabank/handlers/msalfabankpaymenthandler.class.php'
            );
            break;
        case xPDOTransport::ACTION_UNINSTALL:
            $miniShop2->removeService('payment', 'msAlfaBankPaymentHandler');
            break;
    }
}

return true;
