<?php

namespace MsAlfaBank\Tests\Db;

use modX;
use MsAlfaBank\Client;
use MsAlfaBank\Service;
use msOrder;
use PDO;

/**
 * Сервис на настоящей базе: раздел «Хранение» и блокировка — штатные. Заменены только
 * заказ и miniShop2: заказы — таблица test_orders, смена статуса заказа — запись в test_order_log,
 * события — test_events. Так видно, сколько раз заказ провели и сколько событий отправили.
 */
class DbService extends Service
{
    /** @var int задержка смены статуса заказа, мкс: окно, в которое приходят параллельные уведомления */
    public $orderStatusDelay = 0;

    public function __construct(modX $modx, ?Client $client = null)
    {
        parent::__construct($modx);
        $this->client = $client;
    }

    /**
     * Вызов protected-метода из теста.
     *
     * @param mixed ...$args
     * @return mixed
     */
    public function call(string $method, ...$args)
    {
        return $this->$method(...$args);
    }

    protected function loadOrder(int $orderId): ?msOrder
    {
        $stmt = $this->modx->prepare('SELECT * FROM ' . DbFixture::table('test_orders') . ' WHERE id = ?');
        if (!$stmt || !$stmt->execute([$orderId]) || !($row = $stmt->fetch(PDO::FETCH_ASSOC))) {
            return null;
        }
        $order = new msOrder();
        $order->fromArray($row);

        return $order;
    }

    protected function changeOrderStatus(int $orderId, int $status): bool
    {
        usleep($this->orderStatusDelay);
        $this->modx->exec(
            'UPDATE ' . DbFixture::table('test_orders') . " SET status = {$status} WHERE id = {$orderId}"
        );
        $this->modx->exec(
            'INSERT INTO ' . DbFixture::table('test_order_log') . " (order_id, status) VALUES ({$orderId}, {$status})"
        );

        return true;
    }

    protected function invokeEvent(string $name, array $params): array
    {
        $payment = $params['payment'] ?? null;
        $stmt = $this->modx->prepare(
            'INSERT INTO ' . DbFixture::table('test_events') . ' (name, status, payment_id) VALUES (?, ?, ?)'
        );
        if ($stmt) {
            $stmt->execute([$name, (string)($params['status'] ?? ''), $payment ? (int)$payment->get('id') : 0]);
        }

        return ['success' => true, 'message' => '', 'data' => $params];
    }
}
