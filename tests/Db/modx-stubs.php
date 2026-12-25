<?php

/*
 * Заглушки MODX для проверок с базой. Имена классов — как в MODX (modX, msOrder), поэтому файл
 * не проверяется по PSR-12, как и tests/Support/modx-stubs.php (README, «Проверки»).
 * modX здесь — настоящий xPDO с тем немногим, что сервис берёт у MODX (лексикон, журнал);
 * msOrder — простой объект: заказы и miniShop2 подменяет DbService.
 * Пути MODX — каталоги репозитория: модель пакета берётся из core/components/msalfabank.
 */

define('MODX_CORE_PATH', dirname(__DIR__, 2) . '/core/');
define('MODX_BASE_PATH', dirname(__DIR__, 2) . '/');
define('MODX_ASSETS_PATH', dirname(__DIR__, 2) . '/assets/');

/**
 * Лексикон: ключи без перевода — тесту важен ключ, а не текст.
 */
class modLexicon
{
    public function load(string ...$topics): void
    {
    }
}

class modX extends xPDO
{
    public const TABLE_PREFIX = 'msab_test_';

    /** @var modLexicon */
    public $lexicon;
    /** @var array<string, object> */
    public $services = [];
    /** @var string[] записи журнала */
    public $logs = [];

    /**
     * @param array<string, mixed> $settings настройки msalfabank_*
     */
    public function __construct(array $settings = [])
    {
        parent::__construct(
            (string)getenv('MSALFABANK_DB_DSN'),
            (string)getenv('MSALFABANK_DB_USER'),
            (string)getenv('MSALFABANK_DB_PASS'),
            $settings + [
                xPDO::OPT_TABLE_PREFIX => self::TABLE_PREFIX,
                xPDO::OPT_CACHE_PATH => sys_get_temp_dir() . '/msalfabank-xpdo-cache/',
                'msalfabank_core_path' => MODX_CORE_PATH . 'components/msalfabank/',
                'site_url' => 'https://shop.test/',
                'assets_url' => '/assets/',
            ],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]
        );
        $this->lexicon = new modLexicon();
    }

    /**
     * @param int $level
     * @param string $msg
     * @param string $target
     * @param string $def
     * @param string $file
     * @param string $line
     * @return void
     */
    public function log($level, $msg, $target = '', $def = '', $file = '', $line = '')
    {
        if ($level <= xPDO::LOG_LEVEL_ERROR) {
            $this->logs[] = (string)$msg;
        }
    }

    /**
     * @param string $key
     * @param array<string, string> $params
     */
    public function lexicon($key, $params = []): string
    {
        return $key;
    }
}

/**
 * Заказ: id, status, cost, num — из таблицы test_orders (DbService::loadOrder).
 */
class msOrder
{
    /** @var array<string, mixed> */
    private $fields = [];

    /**
     * @param array<string, mixed> $fields
     */
    public function fromArray(array $fields): void
    {
        $this->fields = array_merge($this->fields, $fields);
    }

    /**
     * @return mixed
     */
    public function get(string $key)
    {
        return $this->fields[$key] ?? null;
    }
}
