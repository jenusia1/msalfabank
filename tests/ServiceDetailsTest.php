<?php

namespace MsAlfaBank\Tests;

use msOrderAddress;
use msOrderProduct;
use modUserProfile;
use MsAlfaBank\BankCheck;
use MsAlfaBank\Service;
use MsAlfaBank\Tests\Support\FakeClient;
use MsAlfaBank\Tests\Support\ServiceTestCase;
use MsAlfaBank\Tests\Support\TestService;

/**
 * Подробности сервиса: настройки по умолчанию, параметры запросов к банку, выбор попытки,
 * корзина для чека, журнал.
 */
class ServiceDetailsTest extends ServiceTestCase
{
    /* ---------- Настройки и запуск ---------- */

    public function testConstructorLoadsModelLexiconAndNotificationUrl(): void
    {
        $this->modx->settings += [
            'core_path' => '/srv/core/',
            'assets_url' => '/assets/',
            'site_url' => 'https://shop.test/',
        ];
        $service = new TestService($this->modx, new FakeClient());

        $this->assertSame('/srv/core/components/msalfabank/model/', $this->modx->packages['msalfabank']);
        $this->assertContains('msalfabank:default', $this->modx->lexicon->loaded);
        $this->assertSame('/srv/core/components/msalfabank/', $service->config['corePath']);
        $this->assertSame(
            'https://shop.test/assets/components/msalfabank/notification.php',
            $service->config['notificationUrl']
        );
    }

    public function testConfigOverridesDefaults(): void
    {
        $config = ['notificationUrl' => 'https://x.test/n.php', 'extra' => 1];
        $service = new TestService($this->modx, new FakeClient(), $config);

        $this->assertSame('https://x.test/n.php', $service->config['notificationUrl']);
        $this->assertSame(1, $service->config['extra']);
    }

    public function testDynamicCallbackSendsNotificationUrl(): void
    {
        $this->modx->settings += [
            'site_url' => 'https://shop.test/',
            'assets_url' => '/assets/',
            'msalfabank_dynamic_callback' => 1,
        ];
        $this->service = new TestService($this->modx, $this->bank);
        $this->service->addOrder(self::ORDER, self::STATUS_NEW, self::COST);
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->paymentUrl();

        $this->assertSame(
            'https://shop.test/assets/components/msalfabank/notification.php',
            $this->lastRequest('register.do')['dynamicCallbackUrl']
        );
    }

    public function testRegisterParamsDefaults(): void
    {
        $this->modx->settings['site_url'] = 'https://shop.test/';
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->paymentUrl();

        $params = $this->lastRequest('register.do');
        $this->assertSame('https://shop.test/', $params['returnUrl']);
        $this->assertSame('https://shop.test/', $params['failUrl']);
        $this->assertSame(1200, $params['sessionTimeoutSecs']);
        $this->assertArrayNotHasKey('dynamicCallbackUrl', $params);
        $this->assertArrayNotHasKey('orderBundle', $params);
    }

    public function testReturnPagesAndTwoStage(): void
    {
        $this->modx->settings += [
            'msalfabank_page_success' => 173,
            'msalfabank_page_fail' => 234,
            'msalfabank_session_timeout' => 900,
            'msalfabank_two_stage' => 1,
        ];
        $this->bank->answer('registerPreAuth.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->assertTrue($this->paymentUrl()['ok']);

        $params = $this->lastRequest('registerPreAuth.do');
        $this->assertSame('https://example.test/173?msorder=1', $params['returnUrl']);
        $this->assertSame('https://example.test/234?msorder=1', $params['failUrl']);
        $this->assertSame(900, $params['sessionTimeoutSecs']);
        $this->assertSame(0, $this->bank->calls('register.do'));
    }

    public function testPayableStatusesDefaultAndSpaces(): void
    {
        $this->modx->settings['msalfabank_payable_statuses'] = '';
        $this->setOrderStatus(14);
        $this->assertSame('msalfabank_err_order_status', $this->paymentUrl()['error']);

        $this->modx->settings['msalfabank_payable_statuses'] = ' 14 , ,20';
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);
        $this->assertTrue($this->paymentUrl()['ok']);
    }

    public function testOrderStatusFromDatabaseAsString(): void
    {
        $this->service->orders[self::ORDER]->set('status', '1');
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->assertTrue($this->paymentUrl()['ok']);
    }

    public function testMaxAmountBoundaryAndMessage(): void
    {
        $this->modx->settings['msalfabank_max_amount'] = self::COST;
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);
        $this->assertTrue($this->paymentUrl()['ok']);

        $this->modx->settings['msalfabank_max_amount'] = 5000.4;
        $result = $this->paymentUrl();
        $this->assertSame('msalfabank_err_max_amount {"max":"5 000"}', $result['error']);
        $this->assertSame('', $result['url']);
    }

    public function testKopecksAreRounded(): void
    {
        $this->service->orders[self::ORDER]->set('cost', 10.29);
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->paymentUrl();

        $this->assertSame(1029, $this->lastRequest('register.do')['amount']);
    }

    public function testDefaultStatusPaidIsTwo(): void
    {
        unset($this->modx->settings['msalfabank_status_paid']);
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->notify($payment);

        $this->assertSame(2, $this->orderStatus());
    }

    public function testDefaultStatusCanceledLeavesOrder(): void
    {
        unset($this->modx->settings['msalfabank_status_canceled']);
        $payment = $this->paid();

        $this->notify($payment, 'reversed');

        $this->assertSame([], $this->service->orderStatusChanges);
    }

    /* ---------- Журнал ---------- */

    public function testDebugOnlyWhenEnabled(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);
        $this->notify($payment);
        $this->assertNotLogged('debug:');

        $this->modx->settings['msalfabank_debug'] = 1;
        $this->notify($payment, 'approved');
        $this->assertLogged('debug: уведомление ' . $payment->get('md_order') . ': approved, status 1');
    }

    public function testLogShowsRublesAndPrefix(): void
    {
        $this->setOrderStatus(self::STATUS_CANCELED);
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->notify($payment);

        $this->assertLogged(
            '[msAlfaBank] оплата ' . $payment->get('md_order') . ' заказа 1 на 6 300,00 ₽: заказ в статусе 4'
        );
    }

    public function testEventCarriesOrderAndPayment(): void
    {
        $payment = $this->registered();
        $this->bankSays(2, self::AMOUNT);

        $this->notify($payment);

        $this->assertSame([
            'name' => 'msAlfaBankOnPaymentStatus',
            'status' => 'paid',
            'order' => self::ORDER,
            'payment' => 1,
            'payment_status' => Service::STATUS_PAID,
            'payment_refunded' => 0,
        ], $this->service->events[0]);
    }

    /** Плагин видит в объекте оплаты новый статус и сумму возврата, а не прочитанные до UPDATE */
    public function testEventPaymentObjectIsCurrent(): void
    {
        $this->paid();
        $declined = $this->registered();
        $this->bankSays(2, self::AMOUNT, '643', 100000);

        $this->notify($declined, 'declinedByTimeout');
        $this->service->refund($this->service->orders[self::ORDER], 1);

        $this->assertSame(Service::STATUS_DECLINED, $this->service->events[0]['payment_status']);
        $this->assertSame(Service::STATUS_PARTIALLY_REFUNDED, $this->service->events[1]['payment_status']);
        $this->assertSame(100000, $this->service->events[1]['payment_refunded']);
        $this->assertLogged('всего возвращено 1 000,00 ₽ из 6 300,00 ₽');
    }

    /** У каждого отказа в ссылке — пустой url: обработчик сайта отдаёт его покупателю как есть */
    public function testRefusedPaymentUrlHasEmptyUrl(): void
    {
        $refused = function (string $error): array {
            return ['ok' => false, 'error' => $error, 'url' => ''];
        };

        $this->setOrderStatus(self::STATUS_WORK);
        $this->assertSame($refused('msalfabank_err_order_status'), $this->paymentUrl());
        $this->setOrderStatus(self::STATUS_NEW);

        $this->service->lockBusy = true;
        $this->assertSame($refused('msalfabank_err_busy'), $this->paymentUrl());
        $this->service->lockBusy = false;

        $held = $this->registered(['status' => Service::STATUS_HELD]);
        $this->assertSame($refused('msalfabank_err_already_paid'), $this->paymentUrl());
        $this->assertLogged('сумма заблокирована прежней оплатой, ждёт списания');
        $held->set('status', Service::STATUS_ATTENTION);
        $this->assertSame($refused('msalfabank_err_needs_review'), $this->paymentUrl());
        $this->assertLogged('по заказу есть оплата на проверке менеджера');
        $held->set('status', Service::STATUS_REVERSED);

        $this->registered();
        $this->bankSays(0, 0);
        $this->bank->answer('decline.do', ['errorCode' => '7']);
        $this->assertSame($refused('msalfabank_err_previous_open'), $this->paymentUrl());
        $this->bank->answers['decline.do'] = [['errorCode' => '0']];

        $this->bank->answer('register.do', ['errorCode' => '5']);
        $this->assertSame($refused('msalfabank_err_register'), $this->paymentUrl());

        $this->bank->answers['register.do'] = [['orderId' => 'md-9', 'formUrl' => 'https://alfa.test/9']];
        $this->service->failSave = true;
        $this->assertSame($refused('msalfabank_err_register'), $this->paymentUrl());
    }

    /** Оплата, зачисленная без итога по заказу или с недоплатой, — новой ссылки нет */
    public function testUnsettledOrUnderpaidPaymentBlocksNewForm(): void
    {
        $payment = $this->paid(['settled' => '']);
        $this->assertSame('msalfabank_err_needs_review', $this->paymentUrl()['error']);

        $payment->set('settled', BankCheck::ORDER_UNDERPAID);
        $this->assertSame('msalfabank_err_needs_review', $this->paymentUrl()['error']);

        $payment->set('status', Service::STATUS_REFUNDED);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/2']);
        $this->assertTrue($this->paymentUrl()['ok']);
    }

    public function testNewPaymentIsSavedForItsOrder(): void
    {
        $order = $this->service->addOrder(2, self::STATUS_NEW, 100.0, 'BS2612-2');
        $this->bank->answer(
            'register.do',
            ['orderId' => '11111111-0000-0000-0000-000000000001', 'formUrl' => 'https://alfa.test/f']
        );

        $this->service->getPaymentUrl($order);

        $saved = end($this->service->payments);
        $this->assertNotFalse($saved);
        $this->assertSame(2, $saved->get('order_id'));
        $this->assertSame('11111111-0000-0000-0000-000000000001', $saved->get('md_order'));
        $this->assertSame('BS2612-2', $saved->get('order_number'));
        $this->assertSame(10000, $saved->get('amount'));
        $this->assertSame(Service::STATUS_REGISTERED, $saved->get('status'));
        $before = array_values(array_filter($this->service->events, static function (array $event): bool {
            return $event['name'] === 'msAlfaBankOnBeforeRegister';
        }));
        $this->assertSame(2, $before[0]['order']);
    }

    public function testBankStatusRequestAndSilence(): void
    {
        $payment = $this->registered();

        $this->assertFalse($this->notify($payment));

        $this->assertSame(['orderId' => $payment->get('md_order')], $this->lastRequest('getOrderStatusExtended.do'));
        $this->assertLogged('банк не ответил на запрос статуса: curl: timeout');
    }

    public function testDebugExplainsSkippedOperations(): void
    {
        $this->modx->settings['msalfabank_debug'] = 1;
        $reversed = $this->registered(['status' => Service::STATUS_REVERSED]);
        $pending = $this->registered();
        $this->bankSays(1, self::AMOUNT);

        $this->notify($reversed);
        $this->notify($pending, 'approved');
        $this->notify($pending, 'refunded');

        $this->assertLogged('статус reversed, зачислять нечего');
        $this->assertLogged('сумма заблокирована, ждём списания');
        $this->assertLogged('статус registered, возврат не учтён');
    }

    /** Банк ответил ошибкой, хотя в ответе есть orderStatus 0, — ссылку не переиспользуем */
    public function testReuseNeedsSuccessfulBankAnswer(): void
    {
        $this->modx->settings['msalfabank_reuse_payment_url'] = 1;
        $this->registered();
        $this->bank->answer('getOrderStatusExtended.do', ['errorCode' => '7', 'orderStatus' => 0]);
        $this->bank->answer('decline.do', ['errorCode' => '0']);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/2']);

        $this->assertSame('https://alfa.test/2', $this->paymentUrl()['url']);
    }

    public function testEmptyStatusInListIsNotPayable(): void
    {
        $this->setOrderStatus(0);
        foreach (['1,,20', '1, ,20'] as $statuses) {
            $this->modx->settings['msalfabank_payable_statuses'] = $statuses;
            $this->assertSame('msalfabank_err_order_status', $this->paymentUrl()['error'], $statuses);
        }
    }

    /** Копейки: округление, а не отбрасывание (0,29 ₽ × 100 = 28,999…) */
    public function testKopecksRoundBothWays(): void
    {
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->service->orders[self::ORDER]->set('cost', 0.29);
        $this->paymentUrl();
        $this->assertSame(29, $this->lastRequest('register.do')['amount']);

        $this->service->payments = [];
        $this->service->orders[self::ORDER]->set('cost', 1.1);
        $this->paymentUrl();
        $this->assertSame(110, $this->lastRequest('register.do')['amount']);
    }

    /** Пустая настройка — значение по умолчанию, а не пустая строка */
    public function testEmptySettingFallsBackToDefault(): void
    {
        $this->modx->settings['msalfabank_session_timeout'] = '';
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->paymentUrl();

        $this->assertSame(1200, $this->lastRequest('register.do')['sessionTimeoutSecs']);
    }

    /* ---------- Уведомления: мелочи ---------- */

    public function testDeclinedCardpresent(): void
    {
        $payment = $this->registered();

        $this->assertTrue($this->notify($payment, 'declinedCardpresent'));
        $this->assertSame(Service::STATUS_DECLINED, $payment->get('status'));
    }

    public function testUnknownOperationIsAccepted(): void
    {
        $payment = $this->registered();

        $this->assertTrue($this->notify($payment, 'somethingNew'));
        $this->assertSame(Service::STATUS_REGISTERED, $payment->get('status'));
    }

    public function testBadMdOrderIsNotLookedUp(): void
    {
        $payment = $this->registered(['md_order' => 'not-a-uuid']);

        $this->assertTrue($this->notify($payment));
        $this->assertLogged('оплата не найдена на сайте');
    }

    public function testBankStatusStringsAreAccepted(): void
    {
        $payment = $this->registered();
        $this->bank->answer('getOrderStatusExtended.do', [
            'orderStatus' => '2',
            'currency' => '643',
            'amount' => (string)self::AMOUNT,
            'paymentAmountInfo' => ['depositedAmount' => (string)self::AMOUNT],
        ]);

        $this->assertTrue($this->notify($payment));
        $this->assertSame(self::STATUS_PAID, $this->orderStatus());
    }

    /* ---------- Возврат, отмена, списание: параметры ---------- */

    public function testRefundRequestParamsAndLatestPayment(): void
    {
        $this->paid(['md_order' => '00000000-0000-0000-0000-00000000000a']);
        $latest = $this->paid(['md_order' => '00000000-0000-0000-0000-00000000000b']);
        $this->bankSays(2, self::AMOUNT);
        $this->bank->answer('refund.do', ['errorCode' => '0']);

        $result = $this->service->refund($this->service->orders[self::ORDER], 1000);

        $this->assertSame(['ok' => true, 'error' => ''], $result);
        $this->assertSame(
            ['orderId' => '00000000-0000-0000-0000-00000000000b', 'amount' => 1000],
            $this->lastRequest('refund.do')
        );
        $this->assertSame(1000, $latest->get('refunded_amount'));
    }

    public function testRefundSyncWithEqualAmountChangesNothing(): void
    {
        $payment = $this->paid(['status' => Service::STATUS_PARTIALLY_REFUNDED, 'refunded_amount' => 1000]);
        $this->bankSays(2, self::AMOUNT, '643', 1000);
        $this->bank->answer('refund.do', ['errorCode' => '0']);

        $this->service->refund($this->service->orders[self::ORDER], 500);

        $this->assertSame(1500, $payment->get('refunded_amount'));
        $this->assertSame([Service::STATUS_PARTIALLY_REFUNDED], $this->service->statusEvents());
    }

    public function testReverseAndDepositParams(): void
    {
        $this->paid();
        $order = $this->service->orders[self::ORDER];
        $this->bank->answer('deposit.do', ['errorCode' => '0']);
        $this->bank->answer('reverse.do', ['errorCode' => '0']);

        $this->assertSame(['ok' => true, 'error' => ''], $this->service->deposit($order));
        $this->assertSame(
            ['orderId' => '00000000-0000-0000-0000-000000000001', 'amount' => 0],
            $this->lastRequest('deposit.do')
        );
        $this->assertTrue($this->service->deposit($order, 0)['ok']);

        $this->assertSame(['ok' => true, 'error' => ''], $this->service->reverse($order));
        $this->assertSame(['orderId' => '00000000-0000-0000-0000-000000000001'], $this->lastRequest('reverse.do'));
    }

    public function testReverseBankErrorKeepsPayment(): void
    {
        $payment = $this->paid();
        $this->bank->answer('reverse.do', ['errorCode' => '7', 'errorMessage' => 'ошибка']);

        $result = $this->service->reverse($this->service->orders[self::ORDER]);

        $this->assertSame(['ok' => false, 'error' => '7: ошибка'], $result);
        $this->assertSame(Service::STATUS_PAID, $payment->get('status'));
        $this->assertLogged('reverse.do по 00000000-0000-0000-0000-000000000001: 7: ошибка');
    }

    /* ---------- Новая форма: выбор попыток ---------- */

    public function testOnlyLiveFormsAreDeclinedInOrder(): void
    {
        $this->registered(['created_at' => date('Y-m-d H:i:s', time() - 3600)]);
        $this->registered(['status' => Service::STATUS_DECLINED]);
        $live = $this->registered();
        $this->bankSays(0, 0);
        $this->bank->answer('decline.do', ['errorCode' => '0']);
        $this->bank->answer('register.do', ['orderId' => 'md-4', 'formUrl' => 'https://alfa.test/4']);

        $this->assertTrue($this->paymentUrl()['ok']);

        $this->assertSame(Service::STATUS_DECLINED, $live->get('status'));
        $this->assertSame(['orderId' => $live->get('md_order')], $this->lastRequest('decline.do'));
        $this->assertSame(1, $this->bank->calls('decline.do'));
    }

    public function testClosedFormThenLiveFormIsDeclined(): void
    {
        $this->registered();
        $live = $this->registered();
        $this->bankSays(3, 0);
        $this->bankSays(0, 0);
        $this->bank->answer('decline.do', ['errorCode' => '0']);
        $this->bank->answer('register.do', ['orderId' => 'md-3', 'formUrl' => 'https://alfa.test/3']);

        $this->assertTrue($this->paymentUrl()['ok']);
        $this->assertSame(Service::STATUS_DECLINED, $live->get('status'));
    }

    public function testBankAnswerWithoutStatusStillDeclines(): void
    {
        $old = $this->registered();
        $this->bank->answer('getOrderStatusExtended.do', ['errorCode' => '0']);
        $this->bank->answer('decline.do', ['errorCode' => '0']);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/2']);

        $this->assertTrue($this->paymentUrl()['ok']);
        $this->assertSame(Service::STATUS_DECLINED, $old->get('status'));
    }

    /**
     * @dataProvider incompleteRegisterProvider
     *
     * @param array<string, string> $answer
     */
    public function testIncompleteRegisterAnswerIsError(array $answer): void
    {
        $this->bank->answer('register.do', $answer);

        $this->assertSame('msalfabank_err_register', $this->paymentUrl()['error']);
        $this->assertSame([], $this->service->payments);
    }

    /**
     * @return array<string, array{array<string, string>}>
     */
    public function incompleteRegisterProvider(): array
    {
        return [
            'нет orderId' => [['formUrl' => 'https://alfa.test/f']],
            'нет formUrl' => [['orderId' => 'md-1']],
            'ошибка при полном ответе' => [
                ['errorCode' => '7', 'orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f'],
            ],
        ];
    }

    public function testPluginNumberIsNotRetried(): void
    {
        $this->service = new class ($this->modx, $this->bank) extends TestService {
            protected function invokeEvent(string $name, array $params): array
            {
                if ($name === 'msAlfaBankOnBeforeRegister') {
                    $params['params']['orderNumber'] = 'PLUGIN-1';
                }

                return parent::invokeEvent($name, $params);
            }
        };
        $this->service->addOrder(self::ORDER, self::STATUS_NEW, self::COST);
        $this->bank->answer('register.do', ['errorCode' => '1', 'errorMessage' => 'номер занят']);

        $this->assertSame('msalfabank_err_register', $this->paymentUrl()['error']);
        $this->assertSame(1, $this->bank->calls('register.do'));
    }

    public function testPluginCanForbidPayment(): void
    {
        $this->service = new class ($this->modx, $this->bank) extends TestService {
            protected function invokeEvent(string $name, array $params): array
            {
                return ['success' => false, 'message' => 'нельзя', 'data' => $params];
            }
        };
        $this->service->addOrder(self::ORDER, self::STATUS_NEW, self::COST);

        $this->assertSame(['ok' => false, 'url' => '', 'error' => 'нельзя'], $this->paymentUrl());
        $this->assertSame([], $this->bank->requests);
    }

    public function testReusePicksLatestLiveFormOfSameAmount(): void
    {
        $this->modx->settings['msalfabank_reuse_payment_url'] = 1;
        $this->registered(['form_url' => 'https://alfa.test/old']);
        $this->registered(['form_url' => 'https://alfa.test/latest']);
        $this->registered(['form_url' => 'https://alfa.test/other-amount', 'amount' => 1]);
        $this->bankSays(0, 0);

        $result = $this->paymentUrl();

        $this->assertSame(['ok' => true, 'url' => 'https://alfa.test/latest', 'error' => ''], $result);
        $this->assertSame(1, $this->bank->calls('getOrderStatusExtended.do'));
        $this->assertSame(
            ['orderId' => '00000000-0000-0000-0000-000000000002'],
            $this->lastRequest('getOrderStatusExtended.do')
        );
    }

    public function testReuseSkipsFormCloseToExpiry(): void
    {
        $this->modx->settings['msalfabank_reuse_payment_url'] = 1;
        $this->registered(['created_at' => date('Y-m-d H:i:s', time() - 1170)]);
        $this->bankSays(0, 0);
        $this->bank->answer('decline.do', ['errorCode' => '0']);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/2']);

        $this->assertSame('https://alfa.test/2', $this->paymentUrl()['url']);
    }

    public function testReuseWhenBankSilentGivesNewForm(): void
    {
        $this->modx->settings['msalfabank_reuse_payment_url'] = 1;
        $this->registered(['created_at' => date('Y-m-d H:i:s', time() - 1300)]);
        $this->bank->answer('getOrderStatusExtended.do', ['errorCode' => '0']);
        $this->bank->answer('register.do', ['orderId' => 'md-2', 'formUrl' => 'https://alfa.test/2']);

        $this->assertSame('https://alfa.test/2', $this->paymentUrl()['url']);
    }

    /* ---------- Корзина для чека ---------- */

    public function testCartBundleWithDeliveryAndCustomer(): void
    {
        $this->modx->settings += [
            'msalfabank_send_cart' => 1,
            'msalfabank_tax_system' => 1,
            'msalfabank_vat' => 6,
            'msalfabank_measure' => '0',
            'msalfabank_payment_method' => 4,
            'msalfabank_payment_object' => 1,
        ];
        $order = $this->orderWithCart([[10, 'Подушка', 3000.0, 2], [11, 'Подарок', 0.0, 1]], 300.0);
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->assertTrue($this->service->getPaymentUrl($order)['ok']);

        $params = $this->lastRequest('register.do');
        $this->assertSame(1, $params['taxSystem']);
        $this->assertSame(
            ['email' => 'buyer@example.test', 'phone' => '79990001122'],
            $params['orderBundle']['customerDetails']
        );
        $this->assertSame([
            [
                'positionId' => 1,
                'name' => 'Подушка',
                'quantity' => ['value' => 2, 'measure' => '0'],
                'itemAmount' => 600000,
                'itemPrice' => 300000,
                'itemCode' => '10',
                'tax' => ['taxType' => 6],
                'itemAttributes' => ['attributes' => [
                    ['name' => 'paymentMethod', 'value' => '4'],
                    ['name' => 'paymentObject', 'value' => '1'],
                ]],
            ],
            [
                'positionId' => 2,
                'name' => 'msalfabank_delivery',
                'quantity' => ['value' => 1, 'measure' => '0'],
                'itemAmount' => 30000,
                'itemPrice' => 30000,
                'itemCode' => 'delivery',
                'tax' => ['taxType' => 6],
                'itemAttributes' => ['attributes' => [
                    ['name' => 'paymentMethod', 'value' => '4'],
                    ['name' => 'paymentObject', 'value' => '4'],
                ]],
            ],
        ], $params['orderBundle']['cartItems']['items']);
    }

    public function testCartDefaultsAndLongName(): void
    {
        $this->modx->settings['msalfabank_send_cart'] = 1;
        $order = $this->orderWithCart([[10, str_repeat('я', 120), 6300.0, 1]], 0.0, false);
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->service->getPaymentUrl($order);

        $params = $this->lastRequest('register.do');
        $item = $params['orderBundle']['cartItems']['items'][0];
        $this->assertSame(100, mb_strlen($item['name']));
        $this->assertSame(['taxType' => 0], $item['tax']);
        $this->assertSame('0', $item['quantity']['measure']);
        $this->assertSame('1', $item['itemAttributes']['attributes'][0]['value']);
        $this->assertSame('1', $item['itemAttributes']['attributes'][1]['value']);
        $this->assertSame(0, $params['taxSystem']);
        $this->assertSame([], $params['orderBundle']['customerDetails']);
        $this->assertCount(1, $params['orderBundle']['cartItems']['items']);
    }

    /** Подарок (0 ₽) в начале корзины не обрывает её: сумма — по всем платным позициям */
    public function testCartWithGiftFirstAndSeveralItems(): void
    {
        $this->modx->settings['msalfabank_send_cart'] = 1;
        $order = $this->orderWithCart(
            [[11, 'Подарок', 0.0, 1], [10, 'Подушка', 3000.0, 1], [12, 'Плед', 1650.0, 2]],
            0.0
        );
        $this->bank->answer('register.do', ['orderId' => 'md-1', 'formUrl' => 'https://alfa.test/f']);

        $this->assertTrue($this->service->getPaymentUrl($order)['ok']);

        $items = $this->lastRequest('register.do')['orderBundle']['cartItems']['items'];
        $this->assertSame(['Подушка', 'Плед'], array_column($items, 'name'));
        $this->assertSame([1, 2], array_column($items, 'positionId'));
        $this->assertSame([300000, 330000], array_column($items, 'itemAmount'));
    }

    public function testCartNotMatchingOrderIsError(): void
    {
        $this->modx->settings['msalfabank_send_cart'] = 1;
        $order = $this->orderWithCart([[10, 'Подушка', 3000.0, 1]], 0.0);

        $this->assertSame(
            ['ok' => false, 'error' => 'msalfabank_err_register', 'url' => ''],
            $this->service->getPaymentUrl($order)
        );
        $this->assertLogged('корзина 300000 коп. не совпадает с суммой заказа 630000 коп.');
        $this->assertSame([], $this->bank->requests);
    }

    /* ---------- Решение по заказу без MODX ---------- */

    public function testOrderNumberHelper(): void
    {
        $this->assertSame('BS1', BankCheck::orderNumber('BS1', 0));
        $this->assertSame('BS1', BankCheck::orderNumber('BS1', 1));
        $this->assertSame('BS1/2', BankCheck::orderNumber('BS1', 2));
    }

    /**
     * Заказ с товарами [id, название, цена ₽, количество] и доставкой; сумма заказа — 6 300 ₽.
     *
     * @param array<int, array{int, string, float, int}> $products
     */
    private function orderWithCart(array $products, float $delivery, bool $withCustomer = true): \msOrder
    {
        $items = [];
        foreach ($products as [$id, $name, $price, $count]) {
            $item = new msOrderProduct();
            $item->fromArray(['id' => $id, 'name' => $name, 'price' => $price, 'count' => $count]);
            $items[] = $item;
        }
        $profile = new modUserProfile();
        $profile->set('email', 'buyer@example.test');
        $address = new msOrderAddress();
        $address->set('phone', '+7 (999) 000-11-22');

        $order = new class ($items, $withCustomer ? $profile : null, $withCustomer ? $address : null) extends \msOrder {
            /** @var msOrderProduct[] */
            private $items;
            /** @var array<string, \xPDOObject|null> */
            private $related;

            /**
             * @param msOrderProduct[] $items
             */
            public function __construct(array $items, ?modUserProfile $profile, ?msOrderAddress $address)
            {
                $this->items = $items;
                $this->related = ['UserProfile' => $profile, 'Address' => $address];
            }

            public function getMany(string $alias): array
            {
                return $alias === 'Products' ? $this->items : [];
            }

            public function getOne(string $alias): ?\xPDOObject
            {
                return $this->related[$alias] ?? null;
            }
        };
        $order->fromArray(['id' => self::ORDER, 'status' => self::STATUS_NEW, 'cost' => self::COST, 'num' => 'BS2612-1',
            'delivery_cost' => $delivery]);
        $this->service->orders[self::ORDER] = $order;

        return $order;
    }
}
