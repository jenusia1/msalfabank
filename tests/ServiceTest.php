<?php

namespace MsAlfaBank\Tests;

use MsAlfaBank\BankCheck;
use MsAlfaBank\Service;
use MsAlfaBank\Tests\Support\ServiceTestCase;

/**
 * Сервис без MODX и банка: уведомления, решение по заказу, новая форма, возврат и отмена.
 * Номера П… — пункты чек-листа приёмки задачи QW 2612-358.
 */
class ServiceTest extends ServiceTestCase
{
    /** Ответ банка: номер заказа уже занят */
    private const NUMBER_TAKEN = ['errorCode' => '1', 'errorMessage' => 'Заказ с таким номером уже обработан'];

    /* ---------- Оплата проходит ---------- */

    public function testDepositedPaysOrderOnce(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($payment));

        $this->assertSame(Service::STATUS_PAID, $payment->get('status'));
        $this->assertSame(BankCheck::ORDER_SET_PAID, $payment->get('settled'));
        $this->assertSame(
            [['order' => self::ORDER, 'status' => self::STATUS_PAID]],
            $this->service->orderStatusChanges
        );
        $this->assertSame([Service::STATUS_PAID], $this->service->statusEvents());
    }

    /** П12 */
    public function testOldRubleCodePays(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT, '810');

        $this->assertTrue($this->notify($payment));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());
    }

    public function testOrderStatusNotChangedIsFailAndRetrySettles(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);
        $this->service->failOrderStatus = true;

        $this->assertFalse($this->notify($payment));
        $this->assertSame(Service::STATUS_PAID, $payment->get('status'));
        $this->assertSame(Service::SETTLED_NONE, $payment->get('settled'));
        $this->assertSame([], $this->service->statusEvents());

        $this->service->failOrderStatus = false;
        $this->assertTrue($this->notify($payment));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());
        $this->assertSame([Service::STATUS_PAID], $this->service->statusEvents());
    }

    public function testStatusPaidZeroLeavesOrderStatus(): void
    {
        $this->modx->settings['msalfabank_status_paid'] = 0;
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($payment));
        $this->assertSame([], $this->service->orderStatusChanges);
        $this->assertSame([Service::STATUS_PAID], $this->service->statusEvents());
        $this->assertSame(BankCheck::ORDER_SET_PAID, $payment->get('settled'));
    }

    /* ---------- П1, П2: сумма, валюта, недоплата ---------- */

    /**
     * П1
     *
     * @dataProvider mismatchProvider
     */
    public function testMismatchGoesToAttention(int $bankAmount, string $currency): void
    {
        $payment = $this->registered();
        $this->bankSays(2, $bankAmount, $currency);

        $this->assertTrue($this->notify($payment));

        $this->assertSame(Service::STATUS_ATTENTION, $payment->get('status'));
        $this->assertSame([], $this->service->orderStatusChanges);
        $this->assertSame([Service::STATUS_ATTENTION], $this->service->statusEvents());
        $this->assertLogged('сверить с кабинетом банка');
    }

    /**
     * @return array<string, array{int, string}>
     */
    public function mismatchProvider(): array
    {
        return [
            'сумма меньше' => [self::AMOUNT - 100, '643'],
            'сумма больше' => [self::AMOUNT + 100, '643'],
            'валюта' => [self::AMOUNT, '840'],
        ];
    }

    public function testAttentionRepeatDoesNothing(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT - 100);
        $this->notify($payment);

        $this->assertTrue($this->notify($payment));
        $this->assertSame([Service::STATUS_ATTENTION], $this->service->statusEvents());
    }

    /** П2 */
    public function testUnderpaidLeavesOrderAndBlocksNewForm(): void
    {
        $this->service->orders[self::ORDER]->set('cost', self::COST + 1000);
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($payment));

        $this->assertSame([], $this->service->orderStatusChanges);
        $this->assertSame([BankCheck::ORDER_UNDERPAID], $this->service->statusEvents());
        $this->assertSame(BankCheck::ORDER_UNDERPAID, $payment->get('settled'));
        $this->assertLogged('оплачено меньше суммы заказа');

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);
        $this->assertFalse($result['ok']);
        $this->assertSame('msalfabank_err_needs_review', $result['error']);
    }

    public function testAttentionBlocksNewForm(): void
    {
        $this->registered(['status' => Service::STATUS_ATTENTION]);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertSame('msalfabank_err_needs_review', $result['error']);
        $this->assertSame(0, $this->bank->calls('register.do'));
    }

    /* ---------- П3, П4, П5: заказ не ждёт этой оплаты ---------- */

    /** П3 */
    public function testSecondPaymentIsDuplicate(): void
    {
        $this->registered(['status' => Service::STATUS_PAID, 'settled' => BankCheck::ORDER_SET_PAID]);
        $this->setOrderStatus(self::STATUS_PAID);
        $second = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($second));

        $this->assertSame([], $this->service->orderStatusChanges);
        $this->assertSame([BankCheck::ORDER_DUPLICATE], $this->service->statusEvents());
        $this->assertLogged('эта вторая, вернуть покупателю');
    }

    public function testLegacyPaymentCountsAsSettled(): void
    {
        $this->registered(['status' => Service::STATUS_PAID, 'settled' => Service::SETTLED_LEGACY]);
        $this->setOrderStatus(self::STATUS_PAID);
        $second = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->notify($second);

        $this->assertSame([BankCheck::ORDER_DUPLICATE], $this->service->statusEvents());
    }

    /** П4 */
    public function testOrderPaidElsewhereIsAlreadyPaid(): void
    {
        $this->setOrderStatus(self::STATUS_PAID);
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($payment));

        $this->assertSame([], $this->service->orderStatusChanges);
        $this->assertSame([BankCheck::ORDER_ALREADY_PAID], $this->service->statusEvents());
        $this->assertLogged('уже оплачен другим способом');
    }

    /**
     * П5
     *
     * @dataProvider wrongStatusProvider
     */
    public function testOrderNotWaitingIsWrongStatus(int $orderStatus): void
    {
        $this->setOrderStatus($orderStatus);
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($payment));

        $this->assertSame([], $this->service->orderStatusChanges);
        $this->assertSame([BankCheck::ORDER_WRONG_STATUS], $this->service->statusEvents());
        $this->assertLogged("заказ в статусе {$orderStatus}, оплату не ждёт");
    }

    /**
     * @return array<string, array{int}>
     */
    public function wrongStatusProvider(): array
    {
        return ['отменён' => [self::STATUS_CANCELED], 'в работе' => [self::STATUS_WORK]];
    }

    public function testMissingOrderIsLoggedAndAccepted(): void
    {
        $payment = $this->registered(['order_id' => 99]);
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($payment));
        $this->assertLogged('заказ 99 не найден');
    }

    /* ---------- П6, П7: банк ещё не подтвердил ---------- */

    /**
     * П6
     *
     * @dataProvider notYetDepositedProvider
     */
    public function testDepositedBeforeBankConfirmsIsFailThenRetryPays(int $bankStatus): void
    {
        $payment = $this->registered();
        $this->bankSays($bankStatus, self::AMOUNT);

        $this->assertFalse($this->notify($payment, 'deposited'));
        $this->assertSame(Service::STATUS_REGISTERED, $payment->get('status'));
        $this->assertLogged('Банку FAIL, ждём повтора');

        $this->bank->answers = [];
        $this->bankSays(2, self::AMOUNT);
        $this->assertTrue($this->notify($payment, 'deposited'));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());
    }

    /**
     * @return array<string, array{int}>
     */
    public function notYetDepositedProvider(): array
    {
        return ['зарегистрирован' => [0], 'холд' => [1]];
    }

    /** П7 */
    public function testApprovedHoldOfOneStageWaitsForDeposit(): void
    {
        $payment = $this->registered();
        $this->bankSays(1, self::AMOUNT);

        $this->assertTrue($this->notify($payment, 'approved'));

        $this->assertSame(Service::STATUS_REGISTERED, $payment->get('status'));
        $this->assertSame([], $this->service->orderStatusChanges);
        $this->assertSame([], $this->service->statusEvents());
    }

    public function testApprovedWhileBankSaysRegisteredIsFail(): void
    {
        $payment = $this->registered();
        $this->bankSays(0, 0);

        $this->assertFalse($this->notify($payment, 'approved'));
    }

    /** Двухстадийная: холд не ставит «Оплачен», списание (deposited) — ставит */
    public function testTwoStageHoldWaitsForDeposit(): void
    {
        $this->modx->settings['msalfabank_two_stage'] = 1;
        $payment = $this->registered();
        $this->bankSays(1, self::AMOUNT);

        $this->assertTrue($this->notify($payment, 'approved'));
        $this->assertTrue($this->notify($payment, 'approved'));
        $this->assertSame(Service::STATUS_HELD, $payment->get('status'));
        $this->assertSame(self::STATUS_NEW, $this->orderStatus());
        $this->assertSame([Service::STATUS_HELD], $this->service->statusEvents());
        $this->assertLoggedTimes(1, 'заблокирована, ждёт списания');

        $this->bank->answers = [];
        $this->bankSays(2, self::AMOUNT);
        $this->assertTrue($this->notify($payment));
        $this->assertSame(Service::STATUS_PAID, $payment->get('status'));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());
        $this->assertSame([Service::STATUS_HELD, Service::STATUS_PAID], $this->service->statusEvents());
    }

    public function testTwoStageHoldWithOtherAmountNeedsReview(): void
    {
        $this->modx->settings['msalfabank_two_stage'] = 1;
        $payment = $this->registered();
        $this->bankSays(1, self::AMOUNT - 100);

        $this->assertTrue($this->notify($payment, 'approved'));
        $this->assertSame(Service::STATUS_ATTENTION, $payment->get('status'));
        $this->assertSame(self::STATUS_NEW, $this->orderStatus());
    }

    public function testHoldBlocksNewFormAndCanBeReversed(): void
    {
        $this->setOrderStatus(self::STATUS_NEW);
        $payment = $this->registered(['status' => Service::STATUS_HELD]);

        $this->assertSame('msalfabank_err_already_paid', $this->paymentUrl()['error']);
        $this->assertSame(0, $this->bank->calls('register.do'));

        $this->bank->answer('reverse.do', ['errorCode' => '0']);
        $this->assertTrue($this->service->reverse($this->service->orders[self::ORDER])['ok']);
        $this->assertSame(Service::STATUS_REVERSED, $payment->get('status'));
        $this->assertSame([], $this->service->orderStatusChanges);
    }

    public function testReversedHoldFromBankLeavesOrder(): void
    {
        $payment = $this->registered(['status' => Service::STATUS_HELD]);

        $this->assertTrue($this->notify($payment, 'reversed'));
        $this->assertTrue($this->notify($payment, 'reversed'));
        $this->assertLoggedTimes(1, 'отменена в банке (reversed)');
        $this->assertSame([Service::STATUS_REVERSED], $this->service->statusEvents());
        $this->assertSame(Service::STATUS_REVERSED, $payment->get('status'));
        $this->assertSame([], $this->service->orderStatusChanges);
    }

    public function testDepositOfHold(): void
    {
        $payment = $this->registered(['status' => Service::STATUS_HELD]);
        $this->bank->answer('deposit.do', ['errorCode' => '0']);

        $this->assertSame(['ok' => true, 'error' => ''], $this->service->deposit($this->service->orders[self::ORDER]));
        $this->assertSame(self::AMOUNT, $payment->get('amount'));
        $this->assertSame([], $this->service->locks);
    }

    /** Частичное списание: сумма попытки — списанная, уведомление по ней проводит заказ на эту сумму */
    public function testPartialDepositChangesAttemptAmount(): void
    {
        $this->modx->settings['msalfabank_two_stage'] = 1;
        $payment = $this->registered(['status' => Service::STATUS_HELD]);
        $this->bank->answer('deposit.do', ['errorCode' => '0']);

        $this->assertTrue($this->service->deposit($this->service->orders[self::ORDER], 500000)['ok']);
        $this->assertSame(500000, $payment->get('amount'));
        $this->assertLogged('списано 5 000,00 ₽ из заблокированных 6 300,00 ₽');

        $this->service->orders[self::ORDER]->set('cost', 5000.0);
        $this->bankSays(2, 500000);
        $this->assertTrue($this->notify($payment));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());
    }

    public function testFailedDepositKeepsAmount(): void
    {
        $payment = $this->registered(['status' => Service::STATUS_HELD]);
        $this->bank->answer('deposit.do', ['errorCode' => '7', 'errorMessage' => 'нельзя']);

        $this->assertFalse($this->service->deposit($this->service->orders[self::ORDER], 500000)['ok']);
        $this->assertSame(self::AMOUNT, $payment->get('amount'));
    }

    /** Холд, принятый до beta4 (тогда он ставил paid), списывается так же */
    public function testDepositOfLegacyHold(): void
    {
        $this->paid();
        $this->bank->answer('deposit.do', ['errorCode' => '0']);

        $this->assertTrue($this->service->deposit($this->service->orders[self::ORDER])['ok']);
    }

    public function testManagerOperationsWaitForBusyOrder(): void
    {
        $this->paid();
        $this->service->lockBusy = true;
        $order = $this->service->orders[self::ORDER];

        $busy = ['ok' => false, 'error' => 'msalfabank_err_busy'];
        $this->assertSame($busy, $this->service->refund($order, 100));
        $this->assertSame($busy, $this->service->reverse($order));
        $this->assertSame($busy, $this->service->deposit($order));
        $this->assertSame('msalfabank_err_busy', $this->paymentUrl()['error']);
        $this->assertSame([], $this->bank->requests);
    }

    public function testBankRejectsPaymentIsLoggedAndAccepted(): void
    {
        $payment = $this->registered();
        $this->bankSays(6, 0);

        $this->assertTrue($this->notify($payment));
        $this->assertSame(Service::STATUS_REGISTERED, $payment->get('status'));
        $this->assertLogged('банк её не подтверждает');
    }

    /* ---------- П8: повторы и одновременность ---------- */

    /** П8 */
    public function testFiveRepeatsChangeOrderOnce(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        for ($i = 0; $i < 5; $i++) {
            $this->assertTrue($this->notify($payment));
        }

        $this->assertCount(1, $this->service->orderStatusChanges);
        $this->assertSame([Service::STATUS_PAID], $this->service->statusEvents());
        $this->assertSame(1, $this->bank->calls('getOrderStatusExtended.do'));
    }

    /** П8: повтор пришёл, пока первое уведомление меняет статус заказа */
    public function testConcurrentRepeatWaitsForLock(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);
        $results = [];
        $this->service->duringOrderStatus = function () use ($payment, &$results): void {
            $this->service->duringOrderStatus = null;
            $results[] = $this->notify($payment);
        };

        $this->assertTrue($this->notify($payment));

        $this->assertSame([false], $results);
        $this->assertCount(1, $this->service->orderStatusChanges);
        $this->assertSame([Service::STATUS_PAID], $this->service->statusEvents());
        $this->assertSame([], $this->service->locks);
    }

    public function testBusyOrderIsFail(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);
        $this->service->lockBusy = true;

        $this->assertFalse($this->notify($payment));
        $this->assertSame(Service::STATUS_REGISTERED, $payment->get('status'));
        $this->assertLogged('занят другой операцией, банку FAIL');
        $this->assertSame([], $this->bank->requests);
    }

    /** Под блокировкой — все операции уведомлений, не только оплата */
    public function testRefundAndReverseNotificationsWaitForBusyOrder(): void
    {
        $payment = $this->paid();
        $this->service->lockBusy = true;

        $this->assertFalse($this->notify($payment, 'refunded'));
        $this->assertFalse($this->notify($payment, 'reversed'));
        $this->assertSame(Service::STATUS_PAID, $payment->get('status'));
    }

    /* ---------- П9: две формы одного заказа ---------- */

    /** П9 */
    public function testFirstFailedSecondPaidThenFirstRepeatIsDuplicate(): void
    {
        $first = $this->registered();
        $second = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->service->failOrderStatus = true;
        $this->assertFalse($this->notify($first));
        $this->service->failOrderStatus = false;

        $this->assertTrue($this->notify($second));
        $this->assertSame(BankCheck::ORDER_SET_PAID, $second->get('settled'));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());

        $this->assertTrue($this->notify($first));
        $this->assertSame(BankCheck::ORDER_DUPLICATE, $first->get('settled'));
        $this->assertCount(1, $this->service->orderStatusChanges);
        $this->assertSame([Service::STATUS_PAID, BankCheck::ORDER_DUPLICATE], $this->service->statusEvents());
    }

    /* ---------- П10: возвраты ---------- */

    /** П10: после полного возврата новая оплата проводит заказ */
    public function testFullyRefundedPaymentDoesNotBlockNewOne(): void
    {
        $this->registered([
            'status' => Service::STATUS_REFUNDED,
            'settled' => BankCheck::ORDER_SET_PAID,
            'refunded_amount' => self::AMOUNT,
        ]);
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($payment));

        $this->assertSame(BankCheck::ORDER_SET_PAID, $payment->get('settled'));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());
    }

    /** П10: частичный возврат учтён */
    public function testRefundNotificationPartialThenFull(): void
    {
        $payment = $this->paid();
        $this->bankSays(2, self::AMOUNT, '643', 100000);
        $this->assertTrue($this->notify($payment, 'refunded'));
        $this->assertSame(Service::STATUS_PARTIALLY_REFUNDED, $payment->get('status'));
        $this->assertSame(100000, $payment->get('refunded_amount'));

        $this->bank->answers = [];
        $this->bankSays(2, self::AMOUNT, '643', self::AMOUNT);
        $this->assertTrue($this->notify($payment, 'refunded'));
        $this->assertSame(Service::STATUS_REFUNDED, $payment->get('status'));
        $this->assertSame(
            [Service::STATUS_PARTIALLY_REFUNDED, Service::STATUS_REFUNDED],
            array_slice($this->service->statusEvents(), -2)
        );
    }

    public function testOldRefundNotificationDoesNotLowerAmount(): void
    {
        $payment = $this->paid(['status' => Service::STATUS_PARTIALLY_REFUNDED, 'refunded_amount' => 200000]);
        $this->bankSays(2, self::AMOUNT, '643', 100000);

        $this->assertTrue($this->notify($payment, 'refunded'));
        $this->assertSame(200000, $payment->get('refunded_amount'));
    }

    public function testRefundWithoutAmountCountsWholePayment(): void
    {
        $payment = $this->paid();
        $this->bankSays(2, self::AMOUNT);

        $this->assertTrue($this->notify($payment, 'refunded'));
        $this->assertSame(Service::STATUS_REFUNDED, $payment->get('status'));
        $this->assertLogged('банк не сообщил сумму возврата');
    }

    public function testRefundOfAttentionKeepsAttentionUntilFull(): void
    {
        $payment = $this->registered(['status' => Service::STATUS_ATTENTION, 'amount' => self::AMOUNT]);
        $this->bankSays(2, self::AMOUNT, '643', 100000);

        $this->assertTrue($this->notify($payment, 'refunded'));
        $this->assertSame(Service::STATUS_ATTENTION, $payment->get('status'));
        $this->assertSame(100000, $payment->get('refunded_amount'));
    }

    public function testRefundNotificationForUnpaidIsIgnored(): void
    {
        $payment = $this->registered();

        $this->assertTrue($this->notify($payment, 'refunded'));
        $this->assertSame(0, $this->bank->calls('getOrderStatusExtended.do'));
    }

    public function testRefundNotificationWhenBankSilentIsFail(): void
    {
        $payment = $this->paid();

        $this->assertFalse($this->notify($payment, 'refunded'));
    }

    /**
     * Повтор возврата после таймаута: прошлый возврат 1 000 ₽ прошёл в банке, но ответ до сайта
     * не дошёл, менеджер повторяет те же 1 000 ₽ — второй возврат не делается.
     */
    public function testRepeatAfterLostAnswerDoesNotRefundTwice(): void
    {
        $payment = $this->paid();
        $this->bankSays(2, self::AMOUNT, '643', 100000);
        $this->bank->answer('refund.do', ['errorCode' => '0']);

        $repeat = $this->service->refund($this->service->orders[self::ORDER], 100000);

        $this->assertSame('msalfabank_err_refund_synced {"refunded":"1 000,00 ₽"}', $repeat['error']);
        $this->assertFalse($repeat['ok']);
        $this->assertSame(0, $this->bank->calls('refund.do'));
        $this->assertSame(100000, $payment->get('refunded_amount'));
        $this->assertSame(Service::STATUS_PARTIALLY_REFUNDED, $payment->get('status'));

        /* итог учтён — следующий возврат менеджер делает осознанно */
        $rest = $this->service->refund($this->service->orders[self::ORDER], self::AMOUNT - 100000);
        $this->assertTrue($rest['ok']);
        $this->assertSame(Service::STATUS_REFUNDED, $payment->get('status'));
        $this->assertSame([], $this->service->locks);
    }

    public function testRefundOverRestIsRefused(): void
    {
        $payment = $this->paid(['status' => Service::STATUS_PARTIALLY_REFUNDED, 'refunded_amount' => 100000]);
        $this->bankSays(2, self::AMOUNT, '643', 100000);

        $result = $this->service->refund($this->service->orders[self::ORDER], self::AMOUNT);

        $this->assertSame('msalfabank_err_refund_amount', $result['error']);
        $this->assertSame(0, $this->bank->calls('refund.do'));
        $this->assertSame(100000, $payment->get('refunded_amount'));
    }

    /** Ответ на refund.do не дошёл, а банк возврат провёл — возврат учтён, менеджер видит успех */
    public function testRefundTimeoutButBankRefunded(): void
    {
        $payment = $this->paid();
        $this->bankSays(2, self::AMOUNT, '643', 0);
        $this->bankSays(2, self::AMOUNT, '643', 100000);

        $result = $this->service->refund($this->service->orders[self::ORDER], 100000);

        $this->assertSame(['ok' => true, 'error' => ''], $result);
        $this->assertSame(100000, $payment->get('refunded_amount'));
        $this->assertLogged('refund.do ответил ошибкой, но банк подтвердил возврат 1 000,00 ₽');
    }

    /** Ответа нет, и проверить не удалось — менеджер предупреждён: перед повтором проверить в банке */
    public function testRefundTimeoutAndBankSilent(): void
    {
        $payment = $this->paid();
        $this->bankSays(2, self::AMOUNT, '643', 0);
        $this->bank->answer('getOrderStatusExtended.do', ['errorCode' => '5', 'errorMessage' => 'недоступен']);

        $result = $this->service->refund($this->service->orders[self::ORDER], 100000);

        $this->assertSame('msalfabank_err_refund_unknown', $result['error']);
        $this->assertSame(0, $payment->get('refunded_amount'));
    }

    /** Банк отказал в возврате — ничего не учтено, текст ошибки банка */
    public function testRefundRefusedByBank(): void
    {
        $payment = $this->paid();
        $this->bankSays(2, self::AMOUNT, '643', 0);
        $this->bank->answer('refund.do', ['errorCode' => '7', 'errorMessage' => 'отказ']);

        $result = $this->service->refund($this->service->orders[self::ORDER], 100000);

        $this->assertSame(['ok' => false, 'error' => '7: отказ'], $result);
        $this->assertSame(0, $payment->get('refunded_amount'));
    }

    public function testRefundWithItemsSendsThem(): void
    {
        $this->paid();
        $this->bankSays(2, self::AMOUNT);
        $this->bank->answer('refund.do', ['errorCode' => '0']);

        $this->service->refund($this->service->orders[self::ORDER], 1000, [['positionId' => 1]]);

        $refund = array_values(array_filter($this->bank->requests, static function (array $request): bool {
            return $request['method'] === 'refund.do';
        }))[0];
        $this->assertSame(['items' => [['positionId' => 1]]], $refund['params']['refundItems']);
    }

    public function testRefundErrors(): void
    {
        $order = $this->service->orders[self::ORDER];
        $this->assertSame('msalfabank_err_payment_nf', $this->service->refund($order, 1000)['error']);

        $this->paid();
        $this->service->lockBusy = true;
        $this->assertSame('msalfabank_err_busy', $this->service->refund($order, 1000)['error']);

        $this->service->lockBusy = false;
        $this->assertSame('msalfabank_err_bank', $this->service->refund($order, 1000)['error']);
        $this->assertSame([], $this->service->locks);

        $this->bankSays(2, self::AMOUNT);
        $this->assertSame('msalfabank_err_refund_amount', $this->service->refund($order, 0)['error']);
    }

    public function testRefundBankErrorKeepsAmount(): void
    {
        $payment = $this->paid();
        $this->bankSays(2, self::AMOUNT);
        $this->bank->answer('refund.do', ['errorCode' => '7', 'errorMessage' => 'Системная ошибка']);

        $result = $this->service->refund($this->service->orders[self::ORDER], 1000);

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $payment->get('refunded_amount'));
    }

    /* ---------- Отмена и списание ---------- */

    public function testReversedOfSettledPaymentCancelsOrder(): void
    {
        $payment = $this->paid();
        $this->setOrderStatus(self::STATUS_PAID);

        $this->assertTrue($this->notify($payment, 'reversed'));

        $this->assertSame(Service::STATUS_REVERSED, $payment->get('status'));
        $this->assertSame(
            [['order' => self::ORDER, 'status' => self::STATUS_CANCELED]],
            $this->service->orderStatusChanges
        );
        $this->assertLogged('отменена в банке');
    }

    public function testReversedDuplicateKeepsOrder(): void
    {
        $this->paid();
        $duplicate = $this->paid(['settled' => BankCheck::ORDER_DUPLICATE]);
        $this->setOrderStatus(self::STATUS_PAID);

        $this->assertTrue($this->notify($duplicate, 'reversed'));

        $this->assertSame(Service::STATUS_REVERSED, $duplicate->get('status'));
        $this->assertSame([], $this->service->orderStatusChanges);
    }

    public function testReversedWhenAnotherPaymentSettledKeepsOrder(): void
    {
        $first = $this->paid();
        $this->paid();

        $this->assertTrue($this->notify($first, 'reversed'));
        $this->assertSame([], $this->service->orderStatusChanges);
    }

    public function testReverseAndDeposit(): void
    {
        $order = $this->service->orders[self::ORDER];
        $this->assertSame('msalfabank_err_payment_nf', $this->service->reverse($order)['error']);
        $this->assertSame('msalfabank_err_payment_nf', $this->service->deposit($order)['error']);

        $payment = $this->paid();
        $this->assertSame('msalfabank_err_deposit_amount', $this->service->deposit($order, -1)['error']);
        $this->assertSame('msalfabank_err_deposit_amount', $this->service->deposit($order, self::AMOUNT + 1)['error']);
        $this->bank->answer('deposit.do', ['errorCode' => '0']);
        $this->assertTrue($this->service->deposit($order, self::AMOUNT)['ok']);

        $this->bank->answer('reverse.do', ['errorCode' => '0']);
        $this->assertTrue($this->service->reverse($order)['ok']);
        $this->assertSame(Service::STATUS_REVERSED, $payment->get('status'));
    }

    public function testDeclinedByTimeout(): void
    {
        $payment = $this->registered();

        $this->assertTrue($this->notify($payment, 'declinedByTimeout'));
        $this->assertSame(Service::STATUS_DECLINED, $payment->get('status'));
    }

    /* ---------- Подпись и чужие уведомления ---------- */

    public function testWrongSignatureIsFail(): void
    {
        $payment = $this->registered();
        $params = $this->params($payment, 'deposited');
        $params['checksum'] = str_repeat('0', 64);

        $this->assertFalse($this->service->handleNotification($params));
        $this->assertLogged('неверная подпись');
    }

    public function testNoSecretIsFail(): void
    {
        $payment = $this->registered();
        $params = $this->params($payment, 'deposited');
        unset($this->modx->settings['msalfabank_callback_secret']);

        $this->assertFalse($this->service->handleNotification($params));
        $this->assertLogged('не задан ключ подписи');
    }

    public function testUnknownPaymentIsAccepted(): void
    {
        $payment = $this->registered();
        $params = $this->params($payment, 'deposited');
        $params['orderNumber'] = 'BS-OTHER';
        $params['checksum'] = $this->checksum($params);

        $this->assertTrue($this->service->handleNotification($params));
        $this->assertLogged('оплата не найдена на сайте');
        $this->assertSame([], $this->bank->requests);
    }

    public function testUnsuccessfulOperationIsIgnored(): void
    {
        $payment = $this->registered();
        $params = $this->params($payment, 'deposited', '0');

        $this->assertTrue($this->service->handleNotification($params));
        $this->assertSame([], $this->bank->requests);
    }

    /* ---------- П11, П14: новая форма ---------- */

    public function testNewFormRegistersAndSaves(): void
    {
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/form/new']);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertTrue($result['ok']);
        $this->assertSame('https://alfa.test/form/new', $result['url']);
        $this->assertSame('BS2612-1', $this->bank->requests[0]['params']['orderNumber']);
        $this->assertSame(self::AMOUNT, $this->bank->requests[0]['params']['amount']);
        $this->assertSame(1200, $this->bank->requests[0]['params']['sessionTimeoutSecs']);
    }

    /** П14: открытая форма закрывается, новая — со следующим номером */
    public function testOpenFormIsDeclinedBeforeNewOne(): void
    {
        $old = $this->registered(['order_number' => 'BS2612-1']);
        $this->bankSays(0, 0);
        $this->bank->answer('decline.do', ['errorCode' => '0']);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/form/2']);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertTrue($result['ok']);
        $this->assertSame(Service::STATUS_DECLINED, $old->get('status'));
        $this->assertSame('BS2612-1/2', $this->lastRequest('register.do')['orderNumber']);
    }

    /** П14: прежняя форма оплачена — новой нет */
    /** П14, ревью п. 3: прежняя форма оплачена, уведомление не дошло — заказ проводится сразу */
    public function testPaidOldFormSettlesOrderAndBlocksNewOne(): void
    {
        $old = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $result = $this->paymentUrl();

        $this->assertSame('msalfabank_err_already_paid', $result['error']);
        $this->assertSame(0, $this->bank->calls('register.do'));
        $this->assertSame(Service::STATUS_PAID, $old->get('status'));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());
        $this->assertSame([], $this->service->locks);

        /* уведомление банка дошло позже — второй раз ничего не происходит */
        $this->assertTrue($this->notify($old));
        $this->assertSame([Service::STATUS_PAID], $this->service->statusEvents());
    }

    /** Одностадийная, банк ещё проводит (orderStatus 1): новой формы нет, зачислит уведомление */
    public function testOldFormBeingDepositedWaitsForNotification(): void
    {
        $old = $this->registered();
        $this->bankSays(1, self::AMOUNT);

        $this->assertSame('msalfabank_err_already_paid', $this->paymentUrl()['error']);
        $this->assertSame(Service::STATUS_REGISTERED, $old->get('status'));
        $this->assertLogged('ждём уведомление банка');
    }

    public function testHeldOldFormIsAcceptedAsHold(): void
    {
        $this->modx->settings['msalfabank_two_stage'] = 1;
        $old = $this->registered();
        $this->bankSays(1, self::AMOUNT);

        $this->assertSame('msalfabank_err_already_paid', $this->paymentUrl()['error']);
        $this->assertSame(Service::STATUS_HELD, $old->get('status'));
        $this->assertSame(self::STATUS_NEW, $this->orderStatus());
    }

    public function testOldFormIn3dsBlocksNewOne(): void
    {
        $this->registered();
        $this->bankSays(5, 0);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertSame('msalfabank_err_in_progress', $result['error']);
    }

    /** П11, П14: банк молчит или не закрыл форму — новой ссылки нет */
    public function testSilentBankBlocksNewForm(): void
    {
        $old = $this->registered();

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertSame('msalfabank_err_previous_open', $result['error']);
        $this->assertSame(Service::STATUS_REGISTERED, $old->get('status'));
        $this->assertSame(0, $this->bank->calls('register.do'));
    }

    public function testDeclineRefusedBlocksNewForm(): void
    {
        $this->registered();
        $this->bankSays(0, 0);
        $this->bank->answer('decline.do', ['errorCode' => '8', 'errorMessage' => 'нет прав']);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertSame('msalfabank_err_previous_open', $result['error']);
    }

    public function testExpiredAndDeclinedFormsAreSkipped(): void
    {
        $this->registered(['created_at' => date('Y-m-d H:i:s', time() - 1300)]);
        $this->registered(['status' => Service::STATUS_DECLINED]);
        $this->bank->answer('register.do', ['orderId' => 'md-3', 'formUrl' => 'https://alfa.test/form/3']);

        $this->assertTrue($this->service->getPaymentUrl($this->service->orders[self::ORDER])['ok']);
        $this->assertSame(0, $this->bank->calls('decline.do'));
        $this->assertSame('BS2612-1/3', $this->lastRequest('register.do')['orderNumber']);
    }

    public function testFormClosedInBankIsSkipped(): void
    {
        $old = $this->registered();
        $this->bankSays(6, 0);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/form/2']);

        $this->assertTrue($this->service->getPaymentUrl($this->service->orders[self::ORDER])['ok']);
        $this->assertSame(0, $this->bank->calls('decline.do'));
        $this->assertSame(Service::STATUS_REGISTERED, $old->get('status'));
    }

    /** Номер занят в банке (запись прошлой формы не сохранилась) — следующий номер */
    public function testBusyNumberTakesNext(): void
    {
        $this->bank->answer('register.do', self::NUMBER_TAKEN);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/form/2']);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertTrue($result['ok']);
        $numbers = array_column(array_column($this->bank->requests, 'params'), 'orderNumber');
        $this->assertSame(['BS2612-1', 'BS2612-1/2'], $numbers);
    }

    public function testBusyNumberGivesUpAfterTries(): void
    {
        $this->bank->answer('register.do', self::NUMBER_TAKEN);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertSame('msalfabank_err_register', $result['error']);
        $this->assertSame(3, $this->bank->calls('register.do'));
        $this->assertLogged('банк не зарегистрировал оплату');
    }

    public function testOtherRegisterErrorIsNotRetried(): void
    {
        $this->bank->answer('register.do', ['errorCode' => '5', 'errorMessage' => 'Доступ запрещён']);

        $this->assertSame('msalfabank_err_register', $this->paymentUrl()['error']);
        $this->assertSame(1, $this->bank->calls('register.do'));
    }

    public function testUnsavedFormIsError(): void
    {
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/form/new']);
        $this->service->failSave = true;

        $this->assertSame('msalfabank_err_register', $this->paymentUrl()['error']);
        $this->assertLogged('не сохранена оплата');
    }

    public function testFormRefusedForStatusAndAmount(): void
    {
        $order = $this->service->orders[self::ORDER];
        $this->setOrderStatus(self::STATUS_CANCELED);
        $this->assertSame('msalfabank_err_order_status', $this->service->getPaymentUrl($order)['error']);

        $this->setOrderStatus(self::STATUS_NEW);
        $this->modx->settings['msalfabank_max_amount'] = 5000;
        $this->assertStringStartsWith('msalfabank_err_max_amount', $this->service->getPaymentUrl($order)['error']);
        $this->assertSame([], $this->bank->requests);
    }

    public function testReuseGivesLiveFormOfSameAmount(): void
    {
        $this->modx->settings['msalfabank_reuse_payment_url'] = 1;
        $this->registered(['amount' => self::AMOUNT, 'form_url' => 'https://alfa.test/form/live']);
        $this->bankSays(0, 0);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertSame('https://alfa.test/form/live', $result['url']);
        $this->assertSame(0, $this->bank->calls('register.do'));
    }

    public function testReuseSkipsFormDeclinedInBank(): void
    {
        $this->modx->settings['msalfabank_reuse_payment_url'] = 1;
        $old = $this->registered(['amount' => self::AMOUNT]);
        $this->bankSays(6, 0);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/form/2']);

        $result = $this->service->getPaymentUrl($this->service->orders[self::ORDER]);

        $this->assertSame('https://alfa.test/form/2', $result['url']);
        $this->assertSame(Service::STATUS_DECLINED, $old->get('status'));
    }
}
