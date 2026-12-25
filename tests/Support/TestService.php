<?php

namespace MsAlfaBank\Tests\Support;

use modX;
use msAlfaBankPayment;
use MsAlfaBank\Service;
use msOrder;

/**
 * Сервис с хранением в памяти: попытки, заказы, блокировка и смена статуса заказа заменены,
 * условия атомарных UPDATE повторены (переход только из разрешённых статусов, итог — один раз,
 * сумма возврата только растёт). Как и база, чтение отдаёт копию записи: изменения UPDATE
 * не попадают в объекты, которые сервис уже держит. Остальная логика — штатная.
 * $payments — «таблица»: тесты читают из неё сохранённое состояние.
 */
class TestService extends Service
{
    /** @var array<int, msAlfaBankPayment> */
    public $payments = [];
    /** @var array<int, msOrder> */
    public $orders = [];
    /** @var array<int, array{order: int, status: int}> */
    public $orderStatusChanges = [];
    /**
     * @var array<int, array{name: string, status: string, order: int|null, payment: int|null,
     *     payment_status: string|null, payment_refunded: int|null}>
     */
    public $events = [];
    /** @var array<int, bool> */
    public $locks = [];
    /** @var bool заказ всегда занят другим запросом */
    public $lockBusy = false;
    /** @var bool смена статуса заказа не проходит */
    public $failOrderStatus = false;
    /** @var bool запись новой попытки не сохраняется */
    public $failSave = false;
    /** @var callable|null вызывается внутри смены статуса заказа — «параллельный» запрос */
    public $duringOrderStatus;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(modX $modx, FakeClient $client, array $config = [])
    {
        parent::__construct($modx, $config);
        $this->client = $client;
    }

    public function addOrder(int $id, int $status, float $cost, string $num = ''): msOrder
    {
        $order = new msOrder();
        $order->fromArray(['id' => $id, 'status' => $status, 'cost' => $cost, 'num' => $num ?: "BS2612-{$id}"]);
        $this->orders[$id] = $order;

        return $order;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public function addPayment(array $fields): msAlfaBankPayment
    {
        $id = count($this->payments) + 1;
        $payment = new msAlfaBankPayment();
        $payment->fromArray($fields + [
            'id' => $id,
            'order_id' => 1,
            'md_order' => sprintf('00000000-0000-0000-0000-%012d', $id),
            'order_number' => "BS2612-1/{$id}",
            'amount' => 0,
            'refunded_amount' => 0,
            'form_url' => "https://alfa.test/form/{$id}",
            'status' => self::STATUS_REGISTERED,
            'settled' => self::SETTLED_NONE,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->payments[$id] = $payment;

        return $payment;
    }

    /**
     * События msAlfaBankOnPaymentStatus: статусы по порядку.
     *
     * @return string[]
     */
    public function statusEvents(): array
    {
        $events = array_filter($this->events, static function (array $event): bool {
            return $event['name'] === 'msAlfaBankOnPaymentStatus';
        });

        return array_values(array_column($events, 'status'));
    }

    protected function attempts(int $orderId): array
    {
        $attempts = array_filter($this->payments, static function (msAlfaBankPayment $payment) use ($orderId): bool {
            return (int)$payment->get('order_id') === $orderId;
        });
        ksort($attempts);

        return array_map(static function (msAlfaBankPayment $payment): msAlfaBankPayment {
            return clone $payment;
        }, array_values($attempts));
    }

    protected function findPaymentByMdOrder(string $mdOrder): ?msAlfaBankPayment
    {
        foreach ($this->payments as $payment) {
            if ($payment->get('md_order') === $mdOrder) {
                return clone $payment;
            }
        }

        return null;
    }

    protected function reloadPayment(msAlfaBankPayment $payment): msAlfaBankPayment
    {
        $stored = $this->payments[(int)$payment->get('id')] ?? null;

        return $stored ? clone $stored : $payment;
    }

    protected function loadOrder(int $orderId): ?msOrder
    {
        return $this->orders[$orderId] ?? null;
    }

    protected function savePayment(array $fields): ?msAlfaBankPayment
    {
        return $this->failSave ? null : $this->addPayment($fields);
    }

    protected function setStatus(msAlfaBankPayment $payment, string $status, array $from): bool
    {
        $stored = $this->payments[(int)$payment->get('id')];
        if (!in_array($stored->get('status'), $from, true)) {
            return false;
        }
        $stored->set('status', $status);

        return true;
    }

    protected function markSettled(msAlfaBankPayment $payment, string $decision): bool
    {
        $stored = $this->payments[(int)$payment->get('id')];
        if ($stored->get('settled') !== self::SETTLED_NONE) {
            return false;
        }
        $stored->set('settled', $decision);
        /* как штатный markSettled: объект в руках сервиса тоже получает итог */
        $payment->set('settled', $decision);

        return true;
    }

    protected function storeRefund(msAlfaBankPayment $payment, string $status, int $refunded): bool
    {
        $stored = $this->payments[(int)$payment->get('id')];
        $from = [self::STATUS_PAID, self::STATUS_PARTIALLY_REFUNDED, self::STATUS_ATTENTION];
        if (!in_array($stored->get('status'), $from, true) || (int)$stored->get('refunded_amount') >= $refunded) {
            return false;
        }
        $stored->set('status', $status);
        $stored->set('refunded_amount', $refunded);

        return true;
    }

    protected function storeDepositAmount(msAlfaBankPayment $payment, int $amount): bool
    {
        $stored = $this->payments[(int)$payment->get('id')];
        $from = [self::STATUS_HELD, self::STATUS_PAID];
        if (!in_array($stored->get('status'), $from, true) || (int)$stored->get('amount') <= $amount) {
            return false;
        }
        $stored->set('amount', $amount);

        return true;
    }

    protected function lockOrder(int $orderId): bool
    {
        if ($this->lockBusy || !empty($this->locks[$orderId])) {
            return false;
        }
        $this->locks[$orderId] = true;

        return true;
    }

    protected function unlockOrder(int $orderId): void
    {
        unset($this->locks[$orderId]);
    }

    protected function changeOrderStatus(int $orderId, int $status): bool
    {
        if ($this->duringOrderStatus) {
            ($this->duringOrderStatus)();
        }
        if ($this->failOrderStatus) {
            return false;
        }
        $this->orders[$orderId]->set('status', $status);
        $this->orderStatusChanges[] = ['order' => $orderId, 'status' => $status];

        return true;
    }

    protected function invokeEvent(string $name, array $params): array
    {
        $order = $params['order'] ?? null;
        $payment = $params['payment'] ?? null;
        $this->events[] = [
            'name' => $name,
            'status' => (string)($params['status'] ?? ''),
            'order' => $order instanceof msOrder ? (int)$order->get('id') : null,
            'payment' => $payment instanceof msAlfaBankPayment ? (int)$payment->get('id') : null,
            /* что видит плагин в объекте оплаты */
            'payment_status' => $payment instanceof msAlfaBankPayment ? (string)$payment->get('status') : null,
            'payment_refunded' => $payment instanceof msAlfaBankPayment ? (int)$payment->get('refunded_amount') : null,
        ];

        return ['success' => true, 'message' => '', 'data' => $params];
    }
}
