<?php

/**
 * Резолверы пакета msAlfaBank. Прикреплены к vehicle категории, который в пакете стоит
 * раньше vehicle'ов настроек: на первой установке настроек в базе при их работе ещё нет.
 *
 * @var modxBuilder $this
 */

return [
    'file' => [
        [
            'source' => $this->config['source_core'],
            'target' => "return MODX_CORE_PATH . 'components/';",
        ],
        [
            'source' => $this->config['source_assets'],
            'target' => "return MODX_ASSETS_PATH . 'components/';",
        ],
    ],
    'php' => [
        // Таблица оплат msalfabank_payments
        ['source' => $this->config['resolvers'] . 'resolver.tables.php'],
        // Обработчик оплаты в ms2_services
        ['source' => $this->config['resolvers'] . 'resolver.service.php'],
        // События msAlfaBankOnBeforeRegister и msAlfaBankOnPaymentStatus
        ['source' => $this->config['resolvers'] . 'resolver.events.php'],
        // Удаление настроек вместе с пакетом
        ['source' => $this->config['resolvers'] . 'resolver.settings.php'],
    ],
];
