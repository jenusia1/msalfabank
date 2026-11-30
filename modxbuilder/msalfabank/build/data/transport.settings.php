<?php

/**
 * Системные настройки msAlfaBank: ключ без префикса msalfabank_ => [xtype, значение, область].
 * Подписи — в lexicon/{ru,en}/setting.inc.php. Едут с UPDATE_OBJECT = false:
 * при обновлении пакета значения на сайте не меняются.
 *
 * @var modxBuilder $this
 * @var string $namespace
 */

$definitions = [
    'login' => ['textfield', '', 'connection'],
    'password' => ['text-password', '', 'connection'],
    'gateway_url' => ['textfield', 'https://payment.alfabank.ru/payment/rest/', 'connection'],

    'two_stage' => ['combo-boolean', '0', 'payment'],
    'session_timeout' => ['numberfield', '1200', 'payment'],
    'payable_statuses' => ['textfield', '1', 'payment'],
    'max_amount' => ['numberfield', '0', 'payment'],
    'reuse_payment_url' => ['combo-boolean', '0', 'payment'],
    'page_success' => ['numberfield', '', 'payment'],
    'page_fail' => ['numberfield', '', 'payment'],

    'dynamic_callback' => ['combo-boolean', '0', 'notification'],
    'callback_secret' => ['text-password', '', 'notification'],
    'callback_public_key' => ['textarea', '', 'notification'],
    'status_paid' => ['numberfield', '2', 'notification'],
    'status_canceled' => ['numberfield', '', 'notification'],

    'send_cart' => ['combo-boolean', '0', 'receipt'],
    'tax_system' => ['numberfield', '0', 'receipt'],
    'vat' => ['numberfield', '0', 'receipt'],
    'payment_method' => ['numberfield', '1', 'receipt'],
    'payment_object' => ['numberfield', '1', 'receipt'],
    'measure' => ['textfield', '0', 'receipt'],

    'debug' => ['combo-boolean', '0', 'debug'],

    'service_class' => ['textfield', 'MsAlfaBank\\Service', 'extension'],
    'service_file' => ['textfield', '', 'extension'],
];

$settings = [];
foreach ($definitions as $key => [$xtype, $value, $area]) {
    /** @var modSystemSetting $setting */
    $setting = $this->modx->newObject('modSystemSetting');
    $setting->fromArray([
        'key' => $namespace . '_' . $key,
        'value' => $value,
        'xtype' => $xtype,
        'namespace' => $namespace,
        'area' => $namespace . '_' . $area,
        'editedon' => null,
    ], '', true, true);
    $settings[] = $setting;
}

unset($definitions, $key, $xtype, $value, $area, $setting);

return $settings;
