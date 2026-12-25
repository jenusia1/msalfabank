<?php

namespace MsAlfaBank\Tests\Db;

use modX;

/**
 * Общее для тестов с базой и процессов-«уведомлений» (worker.php): настройки, таблицы, подпись.
 */
final class DbFixture
{
    public const SECRET = 'test-secret';
    public const ORDER = 1;
    public const AMOUNT = 630000;
    public const STATUS_NEW = 1;
    public const STATUS_PAID = 2;

    /**
     * @return array<string, mixed>
     */
    public static function settings(): array
    {
        return [
            'msalfabank_callback_secret' => self::SECRET,
            'msalfabank_payable_statuses' => (string)self::STATUS_NEW,
            'msalfabank_status_paid' => self::STATUS_PAID,
            'msalfabank_status_canceled' => 4,
        ];
    }

    /**
     * Новое соединение с моделью пакета. xPDO 2 читает карту класса один раз на процесс (include_once),
     * второму экземпляру в том же процессе (второе соединение для проверки блокировки) карта
     * передаётся явно. В MODX на запрос один экземпляр — там этого нет.
     */
    public static function modx(): modX
    {
        $modx = new modX(self::settings());
        $modx->addPackage('msalfabank', MODX_CORE_PATH . 'components/msalfabank/model/');
        $modx->loadClass('msAlfaBankPayment');
        if (empty($modx->map['msAlfaBankPayment'])) {
            /** @var array<string, array<string, mixed>> $xpdo_meta_map заполняет файл карты */
            $xpdo_meta_map = [];
            include MODX_CORE_PATH . 'components/msalfabank/model/msalfabank/mysql/msalfabankpayment.map.inc.php';
            $modx->map['msAlfaBankPayment'] = $xpdo_meta_map['msAlfaBankPayment'];
        }

        return $modx;
    }

    public static function table(string $name): string
    {
        return '`' . modX::TABLE_PREFIX . $name . '`';
    }

    /**
     * Пустые таблицы: попытки оплаты (по модели пакета), заказы, смены статуса заказа, события.
     */
    public static function reset(modX $modx): void
    {
        foreach (['msalfabank_payments', 'test_orders', 'test_order_log', 'test_events'] as $name) {
            $modx->exec('DROP VIEW IF EXISTS ' . self::table($name));
            $modx->exec('DROP TABLE IF EXISTS ' . self::table($name));
        }
        $modx->exec('CREATE TABLE ' . self::table('test_orders')
            . ' (id INT PRIMARY KEY, status INT NOT NULL, cost DECIMAL(12,2) NOT NULL, num VARCHAR(20) NOT NULL)');
        $modx->exec('CREATE TABLE ' . self::table('test_order_log')
            . ' (id INT AUTO_INCREMENT PRIMARY KEY, order_id INT NOT NULL, status INT NOT NULL)');
        $modx->exec('CREATE TABLE ' . self::table('test_events')
            . ' (id INT AUTO_INCREMENT PRIMARY KEY, name VARCHAR(50), status VARCHAR(30), payment_id INT)');
        $modx->exec('INSERT INTO ' . self::table('test_orders') . ' VALUES ('
            . self::ORDER . ', ' . self::STATUS_NEW . ', ' . (self::AMOUNT / 100) . ", 'BS2612-1')");
    }

    public static function createPaymentsTable(modX $modx): void
    {
        $manager = $modx->getManager();
        if (!$manager || !$manager->createObjectContainer('msAlfaBankPayment')) {
            throw new \RuntimeException('таблица попыток не создана: ' . implode("\n", $modx->logs));
        }
    }

    /**
     * Подписанное уведомление банка.
     *
     * @return array<string, string>
     */
    public static function notification(string $mdOrder, string $orderNumber, string $operation): array
    {
        $params = ['mdOrder' => $mdOrder, 'orderNumber' => $orderNumber, 'operation' => $operation, 'status' => '1'];
        ksort($params, SORT_STRING);
        $data = '';
        foreach ($params as $name => $value) {
            $data .= $name . ';' . $value . ';';
        }
        $params['checksum'] = strtoupper(hash_hmac('sha256', $data, self::SECRET));

        return $params;
    }

    /**
     * Ответ банка getOrderStatusExtended.do: деньги списаны.
     *
     * @return array<string, mixed>
     */
    public static function bankDeposited(int $amount = self::AMOUNT): array
    {
        return [
            'errorCode' => '0',
            'orderStatus' => 2,
            'amount' => $amount,
            'currency' => '643',
            'paymentAmountInfo' => ['depositedAmount' => $amount],
        ];
    }
}
