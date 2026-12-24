<?php

namespace MsAlfaBank;

use miniShop2;
use modUserProfile;
use modX;
use msAlfaBankPayment;
use msOrder;
use msOrderAddress;
use msOrderProduct;

/**
 * Интернет-эквайринг Альфа-Банка для miniShop2: регистрация заказа на платёжной странице банка,
 * приём уведомлений об операциях, возврат, отмена и завершение двухстадийной оплаты.
 *
 * Публичные методы возвращают ['ok' => bool, 'error' => string]; error — текст для покупателя
 * или менеджера, подробности пишутся в лог MODX.
 *
 * Точки расширения: наследник класса (настройки msalfabank_service_class и msalfabank_service_file,
 * экземпляр — getInstance()), события msAlfaBankOnBeforeRegister и msAlfaBankOnPaymentStatus.
 */
class Service
{
    public const STATUS_REGISTERED = 'registered';
    public const STATUS_PAID = 'paid';
    public const STATUS_DECLINED = 'declined';
    public const STATUS_REVERSED = 'reversed';
    public const STATUS_REFUNDED = 'refunded';
    public const STATUS_PARTIALLY_REFUNDED = 'partially_refunded';
    /** Банк сообщил об оплате, но сумма или валюта не сходятся с попыткой: разобрать вручную */
    public const STATUS_ATTENTION = 'attention';

    /** Попытки, по которым деньги покупателя дошли до магазина */
    protected const PAID_STATUSES = [self::STATUS_PAID, self::STATUS_PARTIALLY_REFUNDED, self::STATUS_REFUNDED];

    /** Предмет расчёта «услуга» для позиции доставки в корзине банка */
    protected const PAYMENT_OBJECT_SERVICE = 4;
    /** Запас до конца жизни заказа в банке, чтобы не отдать покупателю ссылку, которая истечёт на оплате */
    protected const URL_REUSE_MARGIN = 60;
    /** orderStatus банка: заказ зарегистрирован, не оплачен */
    protected const BANK_STATUS_REGISTERED = 0;
    /** orderStatus банка: сумма заблокирована (двухстадийная оплата) */
    protected const BANK_STATUS_APPROVED = 1;
    /** orderStatus банка: сумма списана */
    protected const BANK_STATUS_DEPOSITED = 2;
    /** orderStatus банка: авторизация отклонена */
    protected const BANK_STATUS_DECLINED = 6;

    /** @var modX */
    public $modx;
    /** @var array */
    public $config;

    /** @var Client|null */
    protected $client;

    public function __construct(modX $modx, array $config = [])
    {
        $this->modx = $modx;

        $corePath = $modx->getOption(
            'msalfabank_core_path',
            $config,
            $modx->getOption('core_path') . 'components/msalfabank/'
        );
        $assetsUrl = $modx->getOption(
            'msalfabank_assets_url',
            $config,
            $modx->getOption('assets_url') . 'components/msalfabank/'
        );
        $this->config = array_merge([
            'corePath' => $corePath,
            'modelPath' => $corePath . 'model/',
            'notificationUrl' => rtrim($modx->getOption('site_url'), '/') . '/' . ltrim($assetsUrl, '/')
                . 'notification.php',
        ], $config);

        $this->modx->addPackage('msalfabank', $this->config['modelPath']);
        $this->modx->lexicon->load('msalfabank:default');
    }

    /**
     * Сервис компонента, один на запрос. Класс — настройка msalfabank_service_class
     * (MsAlfaBank\Service или наследник). Файл наследника — настройка msalfabank_service_file;
     * пусто — класс загружает автозагрузчик (composer пакета или сайта).
     */
    public static function getInstance(modX $modx): ?Service
    {
        $service = $modx->services['msalfabank'] ?? null;
        if ($service instanceof self) {
            return $service;
        }

        $class = ltrim((string)$modx->getOption('msalfabank_service_class', null, self::class, true), '\\');
        $file = str_replace(
            ['{core_path}', '{base_path}', '{assets_path}'],
            [MODX_CORE_PATH, MODX_BASE_PATH, MODX_ASSETS_PATH],
            trim((string)$modx->getOption('msalfabank_service_file', null, '', true))
        );
        if ($file !== '' && is_file($file)) {
            require_once $file;
        }
        if (!class_exists($class) || !is_a($class, self::class, true)) {
            $modx->log(
                modX::LOG_LEVEL_ERROR,
                "[msAlfaBank] класс сервиса {$class} не найден"
                . ($file !== '' ? " (файл {$file})" : '') . ' или не наследует ' . self::class
            );
            return null;
        }

        $service = new $class($modx);
        $modx->services['msalfabank'] = $service;

        return $service;
    }

    /**
     * Ссылка на платёжную страницу банка. Каждый переход к оплате регистрирует заказ в банке
     * заново, прежние неоплаченные формы закрываются; с настройкой reuse_payment_url отдаётся
     * ссылка прошлой попытки, если банк подтвердил, что по ней ещё можно платить.
     *
     * @return array{ok: bool, url: string, error: string}
     */
    public function getPaymentUrl(msOrder $order): array
    {
        if (!in_array((int)$order->get('status'), $this->getPayableStatuses(), true)) {
            return $this->fail('msalfabank_err_order_status') + ['url' => ''];
        }
        $maxAmount = (float)$this->getOption('max_amount', 0);
        if ($maxAmount > 0 && (float)$order->get('cost') > $maxAmount) {
            return $this->fail('msalfabank_err_max_amount', ['max' => number_format($maxAmount, 0, ',', ' ')])
                + ['url' => ''];
        }

        $amount = $this->toKopecks($order->get('cost'));
        if ($this->getOption('reuse_payment_url') && ($payment = $this->findReusablePayment($order, $amount))) {
            return ['ok' => true, 'url' => $payment->get('form_url'), 'error' => ''];
        }
        $error = $this->closePreviousForms($order);
        if ($error !== '') {
            return $this->fail($error) + ['url' => ''];
        }

        $params = $this->getRegisterParams($order, $this->makeOrderNumber($order), $amount);
        if ($params === null) {
            return $this->fail('msalfabank_err_register') + ['url' => ''];
        }

        /* Плагин меняет параметры через $modx->event->returnedValues['params'] или запрещает оплату сообщением */
        $event = $this->invokeEvent('msAlfaBankOnBeforeRegister', ['order' => $order, 'params' => $params]);
        if (!$event['success']) {
            return ['ok' => false, 'url' => '', 'error' => $event['message']];
        }
        $params = $event['data']['params'];
        $orderNumber = (string)$params['orderNumber'];

        $method = $this->getOption('two_stage') ? 'registerPreAuth.do' : 'register.do';
        $response = $this->getClient()->request($method, $params);
        if (!$response['ok'] || empty($response['body']['orderId']) || empty($response['body']['formUrl'])) {
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "заказ {$order->get('id')}: банк не зарегистрировал оплату {$orderNumber}: {$response['error']}"
            );
            return $this->fail('msalfabank_err_register') + ['url' => ''];
        }

        $now = date('Y-m-d H:i:s');
        /** @var msAlfaBankPayment $payment */
        $payment = $this->modx->newObject('msAlfaBankPayment');
        $payment->fromArray([
            'order_id' => $order->get('id'),
            'md_order' => $response['body']['orderId'],
            'order_number' => $orderNumber,
            'amount' => (int)$params['amount'],
            'form_url' => $response['body']['formUrl'],
            'status' => self::STATUS_REGISTERED,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        if (!$payment->save()) {
            $this->log(modX::LOG_LEVEL_ERROR, "заказ {$order->get('id')}: не сохранена оплата {$orderNumber}");
            return $this->fail('msalfabank_err_register') + ['url' => ''];
        }

        return ['ok' => true, 'url' => $payment->get('form_url'), 'error' => ''];
    }

    /**
     * Уведомление банка об операции по заказу. Статус меняется только по уведомлению
     * с верной подписью: без неё покупатель мог бы сам «оплатить» свой заказ запросом.
     * Оплату и возврат пакет перед учётом подтверждает встречным запросом в банк.
     *
     * @param array $params параметры запроса банка (mdOrder, orderNumber, operation, status, checksum…)
     * @return bool true — уведомление принято и банку отвечаем 200, повторять его не нужно;
     *              false — банку FAIL, он повторит уведомление (нет подписи, банк не ответил
     *              на встречный запрос, статус заказа не сменился)
     */
    public function handleNotification(array $params): bool
    {
        $mdOrder = (string)($params['mdOrder'] ?? '');
        $logId = BankCheck::forLog($mdOrder);
        $signature = $this->getSignature();
        if (!$signature->isConfigured()) {
            $this->log(modX::LOG_LEVEL_ERROR, "уведомление {$logId} не обработано: не задан ключ подписи");
            return false;
        }
        if (!$signature->verify($params)) {
            $this->log(modX::LOG_LEVEL_ERROR, "уведомление {$logId} отклонено: неверная подпись");
            return false;
        }

        /** @var msAlfaBankPayment|null $payment */
        $payment = BankCheck::isMdOrder($mdOrder)
            ? $this->modx->getObject('msAlfaBankPayment', ['md_order' => $mdOrder], false)
            : null;
        if (!$payment || $payment->get('order_number') !== (string)($params['orderNumber'] ?? '')) {
            $this->log(modX::LOG_LEVEL_ERROR, "уведомление {$logId}: оплата не найдена на сайте");
            return true;
        }

        $operation = (string)($params['operation'] ?? '');
        $this->debug(
            "уведомление {$mdOrder}: " . BankCheck::forLog($operation) . ', status '
            . BankCheck::forLog((string)($params['status'] ?? ''))
        );
        if (($params['status'] ?? '') !== '1') {
            return true;
        }

        switch ($operation) {
            case 'approved':
            case 'deposited':
                return $this->acceptPayment($payment);
            case 'reversed':
                if ($this->markReversed($payment)) {
                    $this->log(
                        modX::LOG_LEVEL_ERROR,
                        "оплата {$mdOrder} заказа {$payment->get('order_id')} отменена в банке (reversed), "
                        . $this->rub((int)$payment->get('amount'))
                    );
                }
                return true;
            case 'refunded':
                return $this->acceptRefund($payment);
            case 'declinedByTimeout':
            case 'declinedCardpresent':
                $this->changeStatus($payment, self::STATUS_DECLINED, [self::STATUS_REGISTERED]);
                break;
        }

        return true;
    }

    /**
     * Возврат средств по оплаченному заказу; можно частями, пока не вернётся вся сумма.
     *
     * @param int $amount сумма в копейках
     * @param array $refundItems позиции корзины возврата — нужны, если корзина передавалась в банк
     * @return array{ok: bool, error: string}
     */
    public function refund(msOrder $order, int $amount, array $refundItems = []): array
    {
        $payment = $this->findPayment($order, [self::STATUS_PAID, self::STATUS_PARTIALLY_REFUNDED]);
        if (!$payment) {
            return $this->fail('msalfabank_err_payment_nf');
        }
        $refunded = (int)$payment->get('refunded_amount');
        if (!BankCheck::canRefund($amount, (int)$payment->get('amount'), $refunded)) {
            return $this->fail('msalfabank_err_refund_amount');
        }

        $params = ['orderId' => $payment->get('md_order'), 'amount' => $amount];
        if ($refundItems) {
            $params['refundItems'] = ['items' => $refundItems];
        }
        $result = $this->runOperation($payment, 'refund.do', $params);
        if ($result['ok']) {
            $this->applyRefund($payment, $refunded + $amount);
        }

        return $result;
    }

    /**
     * Отмена оплаты заказа (снятие холда или отмена в день оплаты).
     *
     * @return array{ok: bool, error: string}
     */
    public function reverse(msOrder $order): array
    {
        $payment = $this->findPayment($order, [self::STATUS_PAID]);
        if (!$payment) {
            return $this->fail('msalfabank_err_payment_nf');
        }

        $result = $this->runOperation($payment, 'reverse.do', ['orderId' => $payment->get('md_order')]);
        if ($result['ok']) {
            $this->markReversed($payment);
        }

        return $result;
    }

    /**
     * Завершение двухстадийной оплаты — списание захолдированной суммы.
     *
     * @param int $amount сумма в копейках; 0 — вся захолдированная сумма
     * @return array{ok: bool, error: string}
     */
    public function deposit(msOrder $order, int $amount = 0): array
    {
        $payment = $this->findPayment($order, [self::STATUS_PAID]);
        if (!$payment) {
            return $this->fail('msalfabank_err_payment_nf');
        }
        if ($amount < 0 || $amount > (int)$payment->get('amount')) {
            return $this->fail('msalfabank_err_deposit_amount');
        }

        return $this->runOperation(
            $payment,
            'deposit.do',
            ['orderId' => $payment->get('md_order'), 'amount' => $amount]
        );
    }

    /**
     * Зачисление по уведомлению approved/deposited. Банк подтверждает оплату встречным запросом,
     * затем попытка становится paid и заказ — оплаченным (settleOrder). Повтор уведомления
     * по уже оплаченной попытке доводит статус заказа, если прошлый раз он не сменился.
     *
     * @return bool false — банку FAIL: банк не ответил или статус заказа не сменился
     */
    protected function acceptPayment(msAlfaBankPayment $payment): bool
    {
        $mdOrder = $payment->get('md_order');
        $wasPaid = $payment->get('status') === self::STATUS_PAID;
        $from = [self::STATUS_REGISTERED, self::STATUS_DECLINED];
        if (!$wasPaid && !in_array($payment->get('status'), $from, true)) {
            $this->debug("оплата {$mdOrder}: статус {$payment->get('status')}, зачислять нечего");
            return true;
        }
        if ($wasPaid && !$this->isOrderPayable((int)$payment->get('order_id'))) {
            $this->debug("оплата {$mdOrder}: уже зачислена, заказ не ждёт оплаты");
            return true;
        }

        $bank = $this->getBankStatus($payment);
        if ($bank === null) {
            return false;
        }
        $check = BankCheck::bankState($bank, (int)$payment->get('amount'), (bool)$this->getOption('two_stage'));
        switch ($check['state']) {
            case BankCheck::BANK_PENDING:
                $this->debug("оплата {$mdOrder}: банк ещё не списал деньги ({$check['reason']})");
                return true;
            case BankCheck::BANK_NOT_PAID:
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "оплата {$mdOrder} заказа {$payment->get('order_id')}: уведомление об оплате, "
                    . "но банк её не подтверждает ({$check['reason']})"
                );
                return true;
            case BankCheck::BANK_MISMATCH:
                if ($wasPaid || $this->changeStatus($payment, self::STATUS_ATTENTION, $from)) {
                    $this->log(
                        modX::LOG_LEVEL_ERROR,
                        "оплата {$mdOrder} заказа {$payment->get('order_id')}: {$check['reason']}. "
                        . 'Заказ не изменён, сверить с кабинетом банка'
                    );
                }
                return true;
        }

        if (!$wasPaid) {
            if (!$this->setStatus($payment, self::STATUS_PAID, $from)) {
                /* параллельный запрос уже зачислил эту попытку и сам доведёт заказ */
                return true;
            }
            $payment->set('status', self::STATUS_PAID);
        }

        return $this->settleOrder($payment, !$wasPaid);
    }

    /**
     * Заказ после зачисления попытки: «оплачен», если сумма покрывает заказ, заказ ждёт оплаты
     * и других оплат по нему нет. Иначе — запись в журнал и событие со статусом решения
     * (duplicate, underpaid, wrong_status); заказ не меняется.
     *
     * @param bool $fresh попытка зачислена этим уведомлением, а не прошлым
     * @return bool false — статус заказа не сменился, банку FAIL
     */
    protected function settleOrder(msAlfaBankPayment $payment, bool $fresh): bool
    {
        $orderId = (int)$payment->get('order_id');
        /** @var msOrder|null $order */
        $order = $this->modx->getObject('msOrder', $orderId, false);
        if (!$order) {
            $this->log(modX::LOG_LEVEL_ERROR, "оплата {$payment->get('md_order')}: заказ {$orderId} не найден");
            return true;
        }
        $statusPaid = (int)$this->getOption('status_paid', 2);
        $cost = $this->toKopecks($order->get('cost'));
        $decision = BankCheck::orderDecision(
            (int)$payment->get('amount'),
            $cost,
            (int)$order->get('status'),
            $this->getPayableStatuses(),
            $statusPaid,
            $this->hasOtherPaid($payment)
        );

        switch ($decision) {
            case BankCheck::ORDER_SET_PAID:
                if ($statusPaid) {
                    if (!$this->changeOrderStatus($orderId, $statusPaid)) {
                        return false;
                    }
                } elseif (!$fresh) {
                    return true;
                }
                $this->fireStatusEvent($payment, self::STATUS_PAID);
                return true;
            case BankCheck::ORDER_ALREADY_PAID:
                if ($fresh) {
                    $this->fireStatusEvent($payment, self::STATUS_PAID);
                }
                return true;
        }

        if ($fresh) {
            $reasons = [
                BankCheck::ORDER_DUPLICATE => 'по заказу уже есть другая оплата — вторая оплата, вернуть покупателю',
                BankCheck::ORDER_UNDERPAID => 'оплачено меньше суммы заказа ' . $this->rub($cost),
                BankCheck::ORDER_WRONG_STATUS => "заказ в статусе {$order->get('status')}, оплату не ждёт",
            ];
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "оплата {$payment->get('md_order')} заказа {$orderId} на " . $this->rub((int)$payment->get('amount'))
                . ": {$reasons[$decision]}. Статус заказа не изменён"
            );
            $this->fireStatusEvent($payment, $decision);
        }

        return true;
    }

    /**
     * Возврат по уведомлению refunded: сумму возврата сообщает встречный запрос в банк.
     *
     * @return bool false — банк не ответил, банку FAIL
     */
    protected function acceptRefund(msAlfaBankPayment $payment): bool
    {
        if (!in_array($payment->get('status'), [self::STATUS_PAID, self::STATUS_PARTIALLY_REFUNDED], true)) {
            $this->debug("оплата {$payment->get('md_order')}: статус {$payment->get('status')}, возврат не учтён");
            return true;
        }
        $bank = $this->getBankStatus($payment);
        if ($bank === null) {
            return false;
        }
        $refunded = BankCheck::refundedAmount($bank);
        if ($refunded === null) {
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "оплата {$payment->get('md_order')}: банк не сообщил сумму возврата, учтена вся сумма оплаты"
            );
            $refunded = (int)$payment->get('amount');
        }
        $this->applyRefund($payment, $refunded);

        return true;
    }

    /**
     * Учёт возврата: сумма только растёт, полный возврат — refunded, частичный — partially_refunded.
     * Статус заказа не меняется: что делать с заказом, решает менеджер.
     *
     * @param int $refunded возвращено всего, коп.
     */
    protected function applyRefund(msAlfaBankPayment $payment, int $refunded): bool
    {
        $amount = (int)$payment->get('amount');
        $refunded = min($refunded, $amount);
        $status = $refunded >= $amount ? self::STATUS_REFUNDED : self::STATUS_PARTIALLY_REFUNDED;
        $table = $this->modx->getTableName('msAlfaBankPayment');
        $stmt = $this->modx->prepare(
            "UPDATE {$table} SET `status` = ?, `refunded_amount` = ?, `updated_at` = ?"
            . ' WHERE `id` = ? AND `status` IN (?, ?) AND `refunded_amount` < ?'
        );
        $done = $stmt && $stmt->execute([
            $status,
            $refunded,
            date('Y-m-d H:i:s'),
            (int)$payment->get('id'),
            self::STATUS_PAID,
            self::STATUS_PARTIALLY_REFUNDED,
            $refunded,
        ]) && $stmt->rowCount() === 1;
        if (!$done) {
            return false;
        }

        $payment->set('status', $status);
        $payment->set('refunded_amount', $refunded);
        $this->log(
            modX::LOG_LEVEL_ERROR,
            "возврат по оплате {$payment->get('md_order')} заказа {$payment->get('order_id')}: всего возвращено "
            . $this->rub($refunded) . ' из ' . $this->rub($amount)
        );
        $this->fireStatusEvent($payment, $status);

        return true;
    }

    /**
     * Отмена оплаты в банке. Статус заказа (status_canceled) меняется, только если других
     * оплат по заказу нет: отмена лишней второй оплаты не отменяет оплаченный заказ.
     */
    protected function markReversed(msAlfaBankPayment $payment): bool
    {
        return $this->changeStatus(
            $payment,
            self::STATUS_REVERSED,
            [self::STATUS_PAID],
            $this->hasOtherPaid($payment) ? 0 : (int)$this->getOption('status_canceled', 0)
        );
    }

    /**
     * Переход статуса оплаты, затем статус заказа (если задан) и событие msAlfaBankOnPaymentStatus.
     *
     * @param string[] $from статусы, из которых переход разрешён
     * @param int $orderStatus статус заказа miniShop2 после перехода; 0 — не менять
     * @return bool false — переход уже сделан или из текущего статуса не разрешён
     */
    protected function changeStatus(
        msAlfaBankPayment $payment,
        string $status,
        array $from,
        int $orderStatus = 0
    ): bool {
        if (!$this->setStatus($payment, $status, $from)) {
            return false;
        }
        $payment->set('status', $status);
        if ($orderStatus) {
            $this->changeOrderStatus((int)$payment->get('order_id'), $orderStatus);
        }
        $this->fireStatusEvent($payment, $status);

        return true;
    }

    /**
     * Событие msAlfaBankOnPaymentStatus: payment, order, status — статус попытки
     * или решение по заказу (duplicate, underpaid, wrong_status).
     */
    protected function fireStatusEvent(msAlfaBankPayment $payment, string $status): void
    {
        $this->invokeEvent('msAlfaBankOnPaymentStatus', [
            'payment' => $payment,
            'order' => $this->modx->getObject('msOrder', (int)$payment->get('order_id'), false),
            'status' => $status,
        ]);
    }

    /**
     * Ответ банка на getOrderStatusExtended.do; null — банк не ответил (записано в журнал).
     */
    protected function getBankStatus(msAlfaBankPayment $payment): ?array
    {
        $response = $this->getClient()->request('getOrderStatusExtended.do', ['orderId' => $payment->get('md_order')]);
        if (!$response['ok']) {
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "оплата {$payment->get('md_order')}: банк не ответил на запрос статуса: {$response['error']}"
            );
            return null;
        }

        return $response['body'];
    }

    /** По заказу есть другая попытка, по которой деньги дошли до магазина */
    protected function hasOtherPaid(msAlfaBankPayment $payment): bool
    {
        return (bool)$this->modx->getCount('msAlfaBankPayment', [
            'order_id' => $payment->get('order_id'),
            'id:!=' => $payment->get('id'),
            'status:IN' => self::PAID_STATUSES,
        ]);
    }

    protected function isOrderPayable(int $orderId): bool
    {
        /** @var msOrder|null $order */
        $order = $this->modx->getObject('msOrder', $orderId, false);

        return $order && in_array((int)$order->get('status'), $this->getPayableStatuses(), true);
    }

    /**
     * Перед новой формой закрыть в банке прежние неоплаченные этого заказа, чтобы покупатель
     * не оплатил обе. Форма, которую банк уже не примет (вышел срок), не трогается.
     *
     * @return string ключ лексикона ошибки; пусто — можно регистрировать новую форму
     */
    protected function closePreviousForms(msOrder $order): string
    {
        $lifetime = (int)$this->getOption('session_timeout', 1200);
        $payments = $this->modx->getCollection('msAlfaBankPayment', [
            'order_id' => $order->get('id'),
            'status' => self::STATUS_REGISTERED,
            'created_at:>' => date('Y-m-d H:i:s', time() - $lifetime),
        ], false);
        /** @var msAlfaBankPayment $payment */
        foreach ($payments as $payment) {
            $bank = $this->getBankStatus($payment);
            $bankStatus = $bank !== null && isset($bank['orderStatus']) ? (int)$bank['orderStatus'] : null;
            if ($bankStatus === self::BANK_STATUS_APPROVED || $bankStatus === self::BANK_STATUS_DEPOSITED) {
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "заказ {$order->get('id')}: прежняя форма {$payment->get('md_order')} уже оплачена, "
                    . 'новая не создана — ждём уведомление банка'
                );
                return 'msalfabank_err_already_paid';
            }
            if ($bankStatus !== null && $bankStatus !== self::BANK_STATUS_REGISTERED) {
                continue;
            }
            $result = $this->runOperation($payment, 'decline.do', ['orderId' => $payment->get('md_order')]);
            if ($result['ok']) {
                $this->changeStatus($payment, self::STATUS_DECLINED, [self::STATUS_REGISTERED]);
            }
        }

        return '';
    }

    /**
     * Атомарный переход статуса оплаты: повтор уведомления или параллельный запрос
     * не применят одну операцию дважды. UPDATE идёт мимо кэша запросов xPDO (cache_db),
     * поэтому записи оплат читаются без кэша.
     *
     * @param string[] $from статусы, из которых переход разрешён
     */
    protected function setStatus(msAlfaBankPayment $payment, string $status, array $from): bool
    {
        $table = $this->modx->getTableName('msAlfaBankPayment');
        $in = implode(',', array_fill(0, count($from), '?'));
        $stmt = $this->modx->prepare(
            "UPDATE {$table} SET `status` = ?, `updated_at` = ? WHERE `id` = ? AND `status` IN ({$in})"
        );
        $done = $stmt
            && $stmt->execute(array_merge([$status, date('Y-m-d H:i:s'), (int)$payment->get('id')], $from))
            && $stmt->rowCount() === 1;
        if ($done) {
            $this->debug("оплата {$payment->get('md_order')}: статус {$status}");
        }

        return $done;
    }

    protected function changeOrderStatus(int $orderId, int $status): bool
    {
        $result = $this->getMiniShop2()->changeOrderStatus($orderId, $status);
        if ($result !== true) {
            $this->log(modX::LOG_LEVEL_ERROR, "заказ {$orderId}: статус {$status} не установлен: {$result}");
            return false;
        }

        return true;
    }

    /**
     * @return array{success: bool, message: string, data: array} data — параметры с учётом returnedValues
     */
    protected function invokeEvent(string $name, array $params): array
    {
        return $this->getMiniShop2()->invokeEvent($name, $params);
    }

    protected function getMiniShop2(): miniShop2
    {
        return $this->modx->getService('miniShop2');
    }

    /**
     * @return array{ok: bool, error: string}
     */
    protected function runOperation(msAlfaBankPayment $payment, string $method, array $params): array
    {
        $response = $this->getClient()->request($method, $params);
        if (!$response['ok']) {
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "заказ {$payment->get('order_id')}: {$method} по {$payment->get('md_order')}: {$response['error']}"
            );
            return ['ok' => false, 'error' => $response['error']];
        }

        return ['ok' => true, 'error' => ''];
    }

    /**
     * Последняя попытка на ту же сумму, ссылка которой ещё жива и по которой банк ждёт оплату.
     * Отклонённую банком попытку помечает declined: по её ссылке оплатить уже нельзя.
     */
    protected function findReusablePayment(msOrder $order, int $amount): ?msAlfaBankPayment
    {
        $lifetime = (int)$this->getOption('session_timeout', 1200) - self::URL_REUSE_MARGIN;
        $query = $this->modx->newQuery('msAlfaBankPayment', [
            'order_id' => $order->get('id'),
            'status' => self::STATUS_REGISTERED,
            'amount' => $amount,
            'created_at:>' => date('Y-m-d H:i:s', time() - $lifetime),
        ]);
        $query->sortby('id', 'DESC');
        $query->limit(1);
        /** @var msAlfaBankPayment|null $payment */
        $payment = $this->modx->getObject('msAlfaBankPayment', $query, false);
        if (!$payment) {
            return null;
        }

        $response = $this->getClient()->request('getOrderStatusExtended.do', ['orderId' => $payment->get('md_order')]);
        $bankStatus = $response['ok'] && isset($response['body']['orderStatus'])
            ? (int)$response['body']['orderStatus']
            : null;
        if ($bankStatus === self::BANK_STATUS_DECLINED) {
            $this->changeStatus($payment, self::STATUS_DECLINED, [self::STATUS_REGISTERED]);
        }

        return $bankStatus === self::BANK_STATUS_REGISTERED ? $payment : null;
    }

    /**
     * @param string[] $statuses
     */
    protected function findPayment(msOrder $order, array $statuses): ?msAlfaBankPayment
    {
        $query = $this->modx->newQuery('msAlfaBankPayment', [
            'order_id' => $order->get('id'),
            'status:IN' => $statuses,
        ]);
        $query->sortby('id', 'DESC');
        $query->limit(1);

        return $this->modx->getObject('msAlfaBankPayment', $query, false);
    }

    /**
     * Номер заказа в банке уникален для мерчанта: первая попытка оплаты — номер заказа,
     * следующие — номер заказа и «/попытка» (BS2611-2/2).
     */
    protected function makeOrderNumber(msOrder $order): string
    {
        $attempt = $this->modx->getCount('msAlfaBankPayment', ['order_id' => $order->get('id')]) + 1;

        return $attempt === 1 ? $order->get('num') : $order->get('num') . '/' . $attempt;
    }

    /**
     * @return array|null null — корзина не сходится с суммой заказа
     */
    protected function getRegisterParams(msOrder $order, string $orderNumber, int $amount): ?array
    {
        $params = [
            'orderNumber' => $orderNumber,
            'amount' => $amount,
            'returnUrl' => $this->getReturnUrl($order, 'page_success'),
            'failUrl' => $this->getReturnUrl($order, 'page_fail'),
            'sessionTimeoutSecs' => (int)$this->getOption('session_timeout', 1200),
        ];
        if ($this->getOption('dynamic_callback')) {
            $params['dynamicCallbackUrl'] = $this->config['notificationUrl'];
        }
        if ($this->getOption('send_cart')) {
            $bundle = $this->getOrderBundle($order, $amount);
            if ($bundle === null) {
                return null;
            }
            $params['orderBundle'] = $bundle;
            $params['taxSystem'] = (int)$this->getOption('tax_system', 0);
        }

        return $params;
    }

    protected function getReturnUrl(msOrder $order, string $pageSetting): string
    {
        $pageId = (int)$this->getOption($pageSetting, 0);
        if (!$pageId) {
            return $this->modx->getOption('site_url');
        }

        return $this->modx->makeUrl($pageId, $order->get('context'), ['msorder' => $order->get('id')], 'full');
    }

    /**
     * Корзина для чека кассы банка. Позиции с нулевой ценой не передаются: касса их не примет.
     *
     * @return array|null null — сумма позиций не совпала с суммой заказа
     */
    protected function getOrderBundle(msOrder $order, int $amount): ?array
    {
        $items = [];
        $total = 0;
        /** @var msOrderProduct $product */
        foreach ($order->getMany('Products') as $product) {
            $price = $this->toKopecks($product->get('price'));
            if ($price === 0) {
                continue;
            }
            $count = (int)$product->get('count');
            $items[] = $this->makeCartItem(
                count($items) + 1,
                (string)$product->get('name'),
                (string)$product->get('id'),
                $price,
                $count,
                (int)$this->getOption('payment_object', 1)
            );
            $total += $price * $count;
        }

        $delivery = $this->toKopecks($order->get('delivery_cost'));
        if ($delivery > 0) {
            $items[] = $this->makeCartItem(
                count($items) + 1,
                $this->modx->lexicon('msalfabank_delivery'),
                'delivery',
                $delivery,
                1,
                self::PAYMENT_OBJECT_SERVICE
            );
            $total += $delivery;
        }

        if ($total !== $amount) {
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "заказ {$order->get('id')}: корзина {$total} коп. не совпадает с суммой заказа {$amount} коп."
            );
            return null;
        }

        return [
            'customerDetails' => $this->getCustomerDetails($order),
            'cartItems' => ['items' => $items],
        ];
    }

    protected function makeCartItem(
        int $position,
        string $name,
        string $code,
        int $price,
        int $count,
        int $paymentObject
    ): array {
        return [
            'positionId' => $position,
            'name' => mb_substr($name, 0, 100),
            'quantity' => ['value' => $count, 'measure' => $this->getOption('measure', '0')],
            'itemAmount' => $price * $count,
            'itemPrice' => $price,
            'itemCode' => $code,
            'tax' => ['taxType' => (int)$this->getOption('vat', 0)],
            'itemAttributes' => [
                'attributes' => [
                    ['name' => 'paymentMethod', 'value' => (string)$this->getOption('payment_method', 1)],
                    ['name' => 'paymentObject', 'value' => (string)$paymentObject],
                ],
            ],
        ];
    }

    protected function getCustomerDetails(msOrder $order): array
    {
        $details = [];
        /** @var modUserProfile $profile */
        if (($profile = $order->getOne('UserProfile')) && $profile->get('email')) {
            $details['email'] = $profile->get('email');
        }
        /** @var msOrderAddress $address */
        $address = $order->getOne('Address');
        $phone = $address ? preg_replace('/\D+/', '', (string)$address->get('phone')) : '';
        if ($phone !== '') {
            $details['phone'] = $phone;
        }

        return $details;
    }

    /**
     * @return int[]
     */
    protected function getPayableStatuses(): array
    {
        return array_map('intval', array_filter(array_map(
            'trim',
            explode(',', (string)$this->getOption('payable_statuses', '1'))
        )));
    }

    protected function toKopecks($value): int
    {
        return (int)round((float)$value * 100);
    }

    /** Сумма для журнала: 1846000 → «18 460,00 ₽» */
    protected function rub(int $kopecks): string
    {
        return number_format($kopecks / 100, 2, ',', ' ') . ' ₽';
    }

    protected function getClient(): Client
    {
        if (!$this->client) {
            $this->client = new Client(
                $this->modx,
                (string)$this->getOption('gateway_url', ''),
                (string)$this->getOption('login', ''),
                (string)$this->getOption('password', ''),
                (bool)$this->getOption('debug', false)
            );
        }

        return $this->client;
    }

    protected function getSignature(): Signature
    {
        return new Signature(
            (string)$this->getOption('callback_secret', ''),
            (string)$this->getOption('callback_public_key', '')
        );
    }

    /**
     * @return mixed
     */
    protected function getOption(string $key, $default = null)
    {
        return $this->modx->getOption('msalfabank_' . $key, $this->config, $default, true);
    }

    /**
     * @return array{ok: bool, error: string}
     */
    protected function fail(string $lexiconKey, array $placeholders = []): array
    {
        return ['ok' => false, 'error' => $this->modx->lexicon($lexiconKey, $placeholders)];
    }

    protected function log(int $level, string $message): void
    {
        $this->modx->log($level, '[msAlfaBank] ' . $message);
    }

    /** Отладочная запись; уровень ERROR, потому что на сайтах в лог MODX пишутся только ошибки */
    protected function debug(string $message): void
    {
        if ($this->getOption('debug', false)) {
            $this->log(modX::LOG_LEVEL_ERROR, 'debug: ' . $message);
        }
    }
}
