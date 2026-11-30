<?php

/**
 * При удалении пакета стирает его настройки. Vehicle настроек их не удаляет:
 * UPDATE_OBJECT = false, который бережёт значения при обновлении, запрещает и удаление.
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
            break;
        case xPDOTransport::ACTION_UNINSTALL:
            $modx->removeCollection('modSystemSetting', ['namespace' => 'msalfabank']);
            break;
    }
}

return true;
