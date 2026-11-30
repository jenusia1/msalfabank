#!/usr/bin/env php
<?php

/**
 * Установка собранного архива на сайт MODX_ROOT — только для локальной проверки сборки,
 * как «Установщик» в админке. На стенды и прод пакет ставит mxPackages по реестру (README.md).
 *
 *   MODX_ROOT=/path/to/site/ php modxbuilder/msalfabank/build/install.package.php
 */

$buildConfig = include __DIR__ . '/config/config.inc.php';

include_once $buildConfig['modx_root'] . 'core/config/config.inc.php';
include_once $buildConfig['modx_root'] . 'core/model/modx/modx.class.php';

$modx = new modX();
$modx->initialize('mgr');
$modx->setLogLevel(modX::LOG_LEVEL_INFO);
$modx->setLogTarget('ECHO');

$signature = strtolower($buildConfig['real_package_name']) . '-' . $buildConfig['package_version']
    . '-' . $buildConfig['package_release'];
if (!file_exists(MODX_CORE_PATH . "packages/{$signature}.transport.zip")) {
    exit("Нет архива core/packages/{$signature}.transport.zip: сначала build.package.php\n");
}

/** @var modTransportPackage $package */
$package = $modx->getObject('transport.modTransportPackage', ['signature' => $signature]);
if (!$package) {
    $version = array_map('intval', explode('.', $buildConfig['package_version']));
    $package = $modx->newObject('transport.modTransportPackage');
    $package->fromArray([
        'signature' => $signature,
        'created' => date('Y-m-d H:i:s'),
        'state' => 1,
        'workspace' => 1,
        'provider' => 0,
        'source' => $signature . '.transport.zip',
        'package_name' => $buildConfig['real_package_name'],
        'version_major' => $version[0] ?? 0,
        'version_minor' => $version[1] ?? 0,
        'version_patch' => $version[2] ?? 0,
        'release' => $buildConfig['package_release'],
    ], '', true, true);
    $package->save();
}

if (!$package->install()) {
    $modx->log(modX::LOG_LEVEL_ERROR, "Пакет {$signature} не установлен");
    exit(1);
}
$modx->runProcessor('system/clearcache');
$modx->log(modX::LOG_LEVEL_INFO, "Пакет {$signature} установлен");
