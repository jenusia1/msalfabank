<?php

/**
 * Системные события msAlfaBank — на установке и обновлении, без дублей; при удалении пакета
 * удаляются. Параметры событий — docs/readme.txt, раздел «Расширение».
 *
 *   msAlfaBankOnBeforeRegister — перед регистрацией заказа в банке;
 *   msAlfaBankOnPaymentStatus  — после смены статуса оплаты.
 *
 * @var xPDOTransport $transport
 * @var array $options
 */

if ($transport->xpdo) {
    /** @var modX $modx */
    $modx = $transport->xpdo;

    $events = [
        'msAlfaBankOnBeforeRegister',
        'msAlfaBankOnPaymentStatus',
    ];

    switch ($options[xPDOTransport::PACKAGE_ACTION]) {
        case xPDOTransport::ACTION_INSTALL:
        case xPDOTransport::ACTION_UPGRADE:
            foreach ($events as $name) {
                if ($modx->getCount('modEvent', ['name' => $name])) {
                    continue;
                }
                /** @var modEvent $event */
                $event = $modx->newObject('modEvent');
                $event->fromArray(['name' => $name, 'service' => 6, 'groupname' => 'msAlfaBank'], '', true, true);
                $event->save();
                $modx->log(modX::LOG_LEVEL_INFO, '[msAlfaBank] Зарегистрировано событие ' . $name);
            }
            break;
        case xPDOTransport::ACTION_UNINSTALL:
            foreach ($events as $name) {
                if ($event = $modx->getObject('modEvent', ['name' => $name])) {
                    $event->remove();
                }
            }
            break;
    }
}

return true;
