<?php

/**
 * Заглушки MODX и miniShop2: тесты сервиса без MODX и анализ PHPStan.
 * Повторяют только то, чем пользуется пакет; работы с базой нет — её в тестах
 * заменяет TestService.
 */

// phpcs:disable PSR1.Classes.ClassDeclaration.MultipleClasses, Squiz.Classes.ValidClassName.NotCamelCaps
// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols, PSR1.Methods.CamelCapsMethodName.NotCamelCaps

defined('MODX_CORE_PATH') || define('MODX_CORE_PATH', '/tmp/core/');
defined('MODX_BASE_PATH') || define('MODX_BASE_PATH', '/tmp/');
defined('MODX_ASSETS_PATH') || define('MODX_ASSETS_PATH', '/tmp/assets/');

if (class_exists('modX', false)) {
    return;
}

class xPDOObject
{
    /** @var array<string, mixed> */
    protected $_fields = [];

    /**
     * @return mixed
     */
    public function get(string $key)
    {
        return $this->_fields[$key] ?? null;
    }

    /**
     * @param mixed $value
     */
    public function set(string $key, $value): bool
    {
        $this->_fields[$key] = $value;

        return true;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function fromArray(array $fields): void
    {
        foreach ($fields as $key => $value) {
            $this->set($key, $value);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return $this->_fields;
    }

    public function save(): bool
    {
        return true;
    }

    public function getOne(string $alias): ?xPDOObject
    {
        return null;
    }

    /**
     * @return xPDOObject[]
     */
    public function getMany(string $alias): array
    {
        return [];
    }
}

class xPDOSimpleObject extends xPDOObject
{
}

class xPDOQuery
{
    public function sortby(string $column, string $direction = 'ASC'): self
    {
        return $this;
    }
}

class modLexicon
{
    /** @var string[] загруженные темы */
    public $loaded = [];

    public function load(string ...$topics): void
    {
        array_push($this->loaded, ...$topics);
    }
}

class modX
{
    public const LOG_LEVEL_ERROR = 1;

    /** @var modLexicon */
    public $lexicon;
    /** @var array<string, object> */
    public $services = [];
    /** @var array<string, mixed> настройки MODX */
    public $settings = [];
    /** @var string[] записи журнала */
    public $logs = [];
    /** @var array<string, string> подключённые пакеты xPDO: имя => путь к модели */
    public $packages = [];

    public function __construct()
    {
        $this->lexicon = new modLexicon();
    }

    /**
     * @param array<string, mixed>|null $options
     * @param mixed $default
     * @return mixed
     */
    public function getOption(string $key, ?array $options = null, $default = null, bool $skipEmpty = false)
    {
        if (is_array($options) && array_key_exists($key, $options)) {
            return $options[$key];
        }
        if (array_key_exists($key, $this->settings) && !($skipEmpty && $this->settings[$key] === '')) {
            return $this->settings[$key];
        }

        return $default;
    }

    public function log(int $level, string $message): void
    {
        $this->logs[] = $message;
    }

    /**
     * @param array<string, string> $params
     */
    public function lexicon(string $key, array $params = []): string
    {
        return $params ? $key . ' ' . json_encode($params, JSON_UNESCAPED_UNICODE) : $key;
    }

    public function addPackage(string $name, string $path): bool
    {
        $this->packages[$name] = $path;

        return true;
    }

    public function getService(string $name): ?object
    {
        return $this->services[$name] ?? null;
    }

    /**
     * @param array<string, mixed>|null $criteria
     */
    public function newQuery(string $class, ?array $criteria = null): xPDOQuery
    {
        throw new LogicException('в тестах база не используется');
    }

    /**
     * @param xPDOQuery|array<string, mixed>|null $criteria
     * @return xPDOObject[]
     */
    public function getCollection(string $class, $criteria = null, bool $cacheFlag = true): array
    {
        throw new LogicException('в тестах база не используется');
    }

    /**
     * @param xPDOQuery|array<string, mixed>|int $criteria
     */
    public function getObject(string $class, $criteria, bool $cacheFlag = true): ?xPDOObject
    {
        throw new LogicException('в тестах база не используется');
    }

    public function newObject(string $class): xPDOObject
    {
        throw new LogicException('в тестах база не используется');
    }

    /**
     * @return PDOStatement|false
     */
    public function prepare(string $sql)
    {
        throw new LogicException('в тестах база не используется');
    }

    public function getTableName(string $class): string
    {
        return '`modx_' . strtolower($class) . '`';
    }

    /**
     * @param mixed $context
     * @param array<string, mixed> $args
     */
    public function makeUrl(int $id, $context = '', array $args = [], string $scheme = ''): string
    {
        return 'https://example.test/' . $id . '?' . http_build_query($args);
    }
}

class msOrder extends xPDOSimpleObject
{
}

class msOrderProduct extends xPDOSimpleObject
{
}

class msOrderAddress extends xPDOSimpleObject
{
}

class modUserProfile extends xPDOSimpleObject
{
}

class msAlfaBankPayment extends xPDOSimpleObject
{
}

interface msPaymentInterface
{
    /**
     * @return array<string, mixed>|string
     */
    public function send(msOrder $order);
}

class msPaymentHandler
{
    /** @var modX */
    public $modx;

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|string
     */
    public function error(string $message, array $data = [])
    {
        return $message;
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|string
     */
    public function success(string $message, array $data = [])
    {
        return $data;
    }
}

class miniShop2
{
    /**
     * @return bool|string true или текст ошибки
     */
    public function changeOrderStatus(int $orderId, int $status)
    {
        return true;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{success: bool, message: string, data: array<string, mixed>}
     */
    public function invokeEvent(string $name, array $params): array
    {
        return ['success' => true, 'message' => '', 'data' => $params];
    }
}
