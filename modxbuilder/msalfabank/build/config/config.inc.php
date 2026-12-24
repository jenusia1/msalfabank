<?php

/*
 * Сборка msAlfaBank сборщиком modxbuilder.
 *
 * Исходники пакета — корень этого репозитория (core/, assets/). MODX, на котором идёт
 * сборка, — переменная окружения MODX_ROOT (каталог с index.php и core/); без неё —
 * корень репозитория, то есть modxbuilder/ лежит внутри сайта, как у mxApi.
 * Архив появится в {MODX_ROOT}core/packages/. Команды — в README.md репозитория.
 *
 * Перед сборкой: version/release ниже, запись в core/components/msalfabank/docs/changelog.txt,
 * при изменении зависимостей — composer install --no-dev в core/components/msalfabank/.
 *
 * Модель таблицы (model/) написана вручную по schema/msalfabank.mysql.schema.xml,
 * генерация моделей сборщиком не используется.
 */

$root = dirname(__DIR__, 4) . '/';
$modxRoot = getenv('MODX_ROOT') ? rtrim(getenv('MODX_ROOT'), '/') . '/' : $root;

$buildConfig = [
    // Имя для показа и категории
    'real_package_name' => 'msAlfaBank',
    // Имя каталога и пространства имён
    'package_name' => 'msalfabank',
    'package_version' => '1.0.0',
    'package_release' => 'beta2',

    'modx_root' => $modxRoot,
    'builder_root' => $root . 'modxbuilder/',
    'tools_root' => $root . 'modxbuilder/tools/',
];

$componentBuild = $buildConfig['builder_root'] . $buildConfig['package_name'] . '/build/';
$buildConfig = array_merge($buildConfig, [
    'root' => $root,
    'build' => $componentBuild,
    'resolvers' => $componentBuild . 'resolvers/',
    'data' => $componentBuild . 'data/',

    'source_core' => $root . "core/components/{$buildConfig['package_name']}/",
    'source_lexicon' => $root . "core/components/{$buildConfig['package_name']}/lexicon/",
    'source_assets' => $root . "assets/components/{$buildConfig['package_name']}/",
    'source_docs' => $root . "core/components/{$buildConfig['package_name']}/docs/",
]);

if (!file_exists($modxRoot . 'core/config/config.inc.php')) {
    exit("MODX не найден в {$modxRoot}: укажите MODX_ROOT — каталог сайта с core/\n");
}

define('MODX_CORE_PATH', $modxRoot . 'core/');
define('MODX_BASE_PATH', $modxRoot);
define('MODX_BASE_URL', '/');

unset($root, $modxRoot, $componentBuild);

return $buildConfig;
