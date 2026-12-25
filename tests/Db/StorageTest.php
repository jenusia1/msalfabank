<?php

namespace MsAlfaBank\Tests\Db;

use MsAlfaBank\BankCheck;
use MsAlfaBank\Service;

/**
 * Раздел «Хранение» сервиса на настоящей базе: каждый UPDATE меняет попытку один раз
 * и только из разрешённого состояния; блокировка заказа работает между соединениями.
 */
class StorageTest extends DbTestCase
{
    public function testSavedPaymentIsFoundAndListedInOrder(): void
    {
        $first = $this->insertPayment();
        $second = $this->insertPayment();

        $this->assertSame(Service::STATUS_REGISTERED, $this->stored($first, 'status'));
        $this->assertSame('', $this->stored($first, 'settled'));
        $this->assertSame('0', (string)$this->stored($first, 'refunded_amount'));
        $this->assertNotNull($this->stored($first, 'created_at'));

        $found = $this->service->call('findPaymentByMdOrder', '00000000-0000-0000-0000-000000000002');
        $this->assertSame((int)$second->get('id'), (int)$found->get('id'));
        $this->assertNull($this->service->call('findPaymentByMdOrder', '00000000-0000-0000-0000-000000000009'));

        $attempts = $this->service->call('attempts', DbFixture::ORDER);
        $this->assertSame(
            [(int)$first->get('id'), (int)$second->get('id')],
            array_map(static function ($payment): int {
                return (int)$payment->get('id');
            }, $attempts)
        );
        $this->assertSame([], $this->service->call('attempts', 99));
    }

    /** Повторный номер заказа в банке не сохраняется: уникальный индекс */
    public function testDuplicateOrderNumberIsNotSaved(): void
    {
        $this->insertPayment();

        $this->assertNull($this->service->call('savePayment', [
            'order_id' => DbFixture::ORDER,
            'md_order' => '00000000-0000-0000-0000-0000000000ff',
            'order_number' => 'BS2612-1',
            'amount' => 1,
            'form_url' => '',
        ]));
    }

    /** Статусы меняет UPDATE, мимо объекта: reloadPayment() и attempts() видят новое */
    public function testReloadSeesChangesOfOtherRequest(): void
    {
        $payment = $this->insertPayment();
        $this->modx->exec('UPDATE ' . DbFixture::table('msalfabank_payments') . " SET status = 'paid'");

        $this->assertSame(Service::STATUS_PAID, $this->service->call('reloadPayment', $payment)->get('status'));
        $this->assertSame(Service::STATUS_PAID, $this->service->call('attempts', DbFixture::ORDER)[0]->get('status'));
    }

    public function testStatusChangesOnlyFromAllowedAndOnce(): void
    {
        $payment = $this->insertPayment();

        $from = [Service::STATUS_REGISTERED];
        $this->assertTrue($this->service->call('setStatus', $payment, Service::STATUS_PAID, $from));
        $this->assertFalse($this->service->call('setStatus', $payment, Service::STATUS_PAID, $from));
        $this->assertFalse($this->service->call('setStatus', $payment, Service::STATUS_DECLINED, $from));
        $this->assertSame(Service::STATUS_PAID, $this->stored($payment, 'status'));
        $this->assertNotNull($this->stored($payment, 'updated_at'));
    }

    public function testSettledIsWrittenOnce(): void
    {
        $payment = $this->insertPayment(['status' => Service::STATUS_PAID]);

        $this->assertTrue($this->service->call('markSettled', $payment, BankCheck::ORDER_SET_PAID));
        $this->assertFalse($this->service->call('markSettled', $payment, BankCheck::ORDER_DUPLICATE));
        $this->assertSame(BankCheck::ORDER_SET_PAID, $this->stored($payment, 'settled'));
        $this->assertSame(BankCheck::ORDER_SET_PAID, $payment->get('settled'));
    }

    public function testRefundAmountOnlyGrows(): void
    {
        $payment = $this->insertPayment(['status' => Service::STATUS_PAID]);

        $this->assertTrue($this->service->call('storeRefund', $payment, Service::STATUS_PARTIALLY_REFUNDED, 100000));
        $this->assertFalse($this->service->call('storeRefund', $payment, Service::STATUS_PARTIALLY_REFUNDED, 50000));
        $this->assertFalse($this->service->call('storeRefund', $payment, Service::STATUS_PARTIALLY_REFUNDED, 100000));
        $this->assertTrue($this->service->call('storeRefund', $payment, Service::STATUS_REFUNDED, DbFixture::AMOUNT));
        $this->assertSame(Service::STATUS_REFUNDED, $this->stored($payment, 'status'));
        $this->assertSame(DbFixture::AMOUNT, (int)$this->stored($payment, 'refunded_amount'));
        /* полностью возвращённая — больше не меняется */
        $this->assertFalse(
            $this->service->call('storeRefund', $payment, Service::STATUS_REFUNDED, DbFixture::AMOUNT + 1)
        );
    }

    public function testRefundOfUnpaidIsNotStored(): void
    {
        $payment = $this->insertPayment();

        $this->assertFalse($this->service->call('storeRefund', $payment, Service::STATUS_REFUNDED, 100));
        $this->assertSame('0', (string)$this->stored($payment, 'refunded_amount'));
    }

    public function testDepositAmountOnlyDecreasesOnHold(): void
    {
        $held = $this->insertPayment(['status' => Service::STATUS_HELD]);
        $registered = $this->insertPayment();

        $this->assertTrue($this->service->call('storeDepositAmount', $held, 500000));
        $this->assertFalse($this->service->call('storeDepositAmount', $held, 600000));
        $this->assertFalse($this->service->call('storeDepositAmount', $registered, 1));
        $this->assertSame(500000, (int)$this->stored($held, 'amount'));
        $this->assertSame(DbFixture::AMOUNT, (int)$this->stored($registered, 'amount'));
    }

    /** Блокировка заказа видна из другого соединения (другого запроса) и снимается */
    public function testOrderLockBetweenConnections(): void
    {
        $other = new NoWaitDbService(DbFixture::modx());

        $this->assertTrue($this->service->call('lockOrder', DbFixture::ORDER));
        $this->assertFalse($other->call('lockOrder', DbFixture::ORDER));
        $this->assertTrue($other->call('lockOrder', 2), 'другой заказ не заблокирован');

        $this->service->call('unlockOrder', DbFixture::ORDER);
        $this->assertTrue($other->call('lockOrder', DbFixture::ORDER));
        $other->call('unlockOrder', DbFixture::ORDER);
        $other->call('unlockOrder', 2);
    }

    /** Запрос оборвался, не сняв блокировку, — блокировка снимается вместе с соединением */
    public function testLockIsReleasedWhenConnectionDrops(): void
    {
        $dropped = DbFixture::modx();
        $this->assertTrue((new DbService($dropped))->call('lockOrder', DbFixture::ORDER));
        $other = new NoWaitDbService(DbFixture::modx());
        $this->assertFalse($other->call('lockOrder', DbFixture::ORDER));

        /* соединение запроса обрывается (процесс PHP упал или убит) */
        $connectionId = (int)$dropped->query('SELECT CONNECTION_ID()')->fetchColumn();
        $this->assertNotFalse($this->modx->exec("KILL {$connectionId}"));

        $this->assertTrue($other->call('lockOrder', DbFixture::ORDER));
        $other->call('unlockOrder', DbFixture::ORDER);
    }

    /** Ожидание блокировки ограничено: занятый заказ — отказ после LOCK_TIMEOUT, а не зависание */
    public function testBusyOrderNotificationIsFail(): void
    {
        $payment = $this->insertPayment();
        $other = new NoWaitDbService(DbFixture::modx());
        $this->assertTrue($this->service->call('lockOrder', DbFixture::ORDER));

        $ok = $other->handleNotification(DbFixture::notification(
            (string)$payment->get('md_order'),
            (string)$payment->get('order_number'),
            'deposited'
        ));

        $this->assertFalse($ok);
        $this->assertSame(Service::STATUS_REGISTERED, $this->stored($payment, 'status'));
        $this->service->call('unlockOrder', DbFixture::ORDER);
    }
}
