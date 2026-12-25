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
 * Работа с базой — в protected-методах раздела «Хранение»: наследник (и тесты) может их заменить.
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
    /** Двухстадийная оплата: сумма заблокирована, заказ ждёт списания (deposit) */
    public const STATUS_HELD = 'held';

    /** Итог зачисления попытки (поле settled): ещё не решён — заказ ждёт этого уведомления */
    public const SETTLED_NONE = '';
    /** Итог зачисления: попытка оплачена до 1.0.0-beta4, где итог не записывался */
    public const SETTLED_LEGACY = 'legacy';

    /** Попытки, по которым деньги у магазина и не возвращены полностью */
    protected const PAID_STATUSES = [self::STATUS_PAID, self::STATUS_PARTIALLY_REFUNDED];
    /** Итоги зачисления, при которых попытка провела заказ */
    protected const SETTLED_ORDER = [BankCheck::ORDER_SET_PAID, self::SETTLED_LEGACY];

    /** Предмет расчёта «услуга» для позиции доставки в корзине банка */
    protected const PAYMENT_OBJECT_SERVICE = 4;
    /** Запас до конца жизни заказа в банке, чтобы не отдать покупателю ссылку, которая истечёт на оплате */
    protected const URL_REUSE_MARGIN = 60;
    /** Сколько номеров заказа попробовать, если банк считает номер занятым */
    protected const ORDER_NUMBER_TRIES = 3;
    /**
     * Ожидание блокировки заказа, с: дольше — ответ банку FAIL (он повторит уведомление),
     * покупателю и менеджеру — «повторите через минуту»
     */
    protected const LOCK_TIMEOUT = 15;
    /** orderStatus банка: заказ зарегистрирован, не оплачен */
    protected const BANK_STATUS_REGISTERED = 0;
    /** orderStatus банка: сумма заблокирована (двухстадийная оплата) */
    protected const BANK_STATUS_APPROVED = 1;
    /** orderStatus банка: сумма списана */
    protected const BANK_STATUS_DEPOSITED = 2;
    /** orderStatus банка: идёт проверка 3-D Secure — покупатель платит прямо сейчас */
    protected const BANK_STATUS_ACS = 5;
    /** orderStatus банка: авторизация отклонена */
    protected const BANK_STATUS_DECLINED = 6;

    /** @var modX */
    public $modx;
    /** @var array<string, mixed> */
    public $config;

    /** @var Client|null */
    protected $client;

    /**
     * @param array<string, mixed> $config
     */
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
     * Новой ссылки нет, пока по заказу есть оплата, которую разбирает менеджер, холд или прежняя
     * форма не закрылась: иначе покупатель заплатил бы второй раз. Выдача ссылки идёт под блокировкой
     * заказа: двойной клик не создаст две живые формы.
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
        $orderId = (int)$order->get('id');
        if (!$this->lockOrder($orderId)) {
            return $this->fail('msalfabank_err_busy') + ['url' => ''];
        }
        try {
            return $this->issuePaymentUrl($order);
        } finally {
            $this->unlockOrder($orderId);
        }
    }

    /**
     * Выдача ссылки под блокировкой заказа: getPaymentUrl().
     *
     * @return array{ok: bool, url: string, error: string}
     */
    protected function issuePaymentUrl(msOrder $order): array
    {
        $attempts = $this->attempts((int)$order->get('id'));
        $blocker = $this->paymentBlocker($attempts);
        if ($blocker !== '') {
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "заказ {$order->get('id')}: новая форма не создана — "
                . ($blocker === 'msalfabank_err_already_paid'
                    ? 'сумма заблокирована прежней оплатой, ждёт списания'
                    : 'по заказу есть оплата на проверке менеджера')
            );
            return $this->fail($blocker) + ['url' => ''];
        }

        $amount = $this->toKopecks($order->get('cost'));
        if ($this->getOption('reuse_payment_url') && ($payment = $this->findReusablePayment($order, $amount))) {
            return ['ok' => true, 'url' => (string)$payment->get('form_url'), 'error' => ''];
        }
        $error = $this->closePreviousForms($order);
        if ($error !== '') {
            return $this->fail($error) + ['url' => ''];
        }

        $attempt = count($attempts) + 1;
        $number = $this->makeOrderNumber($order, $attempt);
        $params = $this->getRegisterParams($order, $number, $amount);
        if ($params === null) {
            return $this->fail('msalfabank_err_register') + ['url' => ''];
        }

        /* Плагин меняет параметры через $modx->event->returnedValues['params'] или запрещает оплату сообщением */
        $event = $this->invokeEvent('msAlfaBankOnBeforeRegister', ['order' => $order, 'params' => $params]);
        if (!$event['success']) {
            return ['ok' => false, 'url' => '', 'error' => $event['message']];
        }
        $params = $event['data']['params'];

        $response = $this->register($order, $params, $attempt);
        if ($response === null) {
            return $this->fail('msalfabank_err_register') + ['url' => ''];
        }

        $payment = $this->savePayment([
            'order_id' => (int)$order->get('id'),
            'md_order' => (string)$response['orderId'],
            'order_number' => (string)$params['orderNumber'],
            'amount' => (int)$params['amount'],
            'form_url' => (string)$response['formUrl'],
        ]);
        if (!$payment) {
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "заказ {$order->get('id')}: не сохранена оплата {$params['orderNumber']} ({$response['orderId']})"
            );
            return $this->fail('msalfabank_err_register') + ['url' => ''];
        }

        return ['ok' => true, 'url' => (string)$payment->get('form_url'), 'error' => ''];
    }

    /**
     * Уведомление банка об операции по заказу. Статус меняется только по уведомлению
     * с верной подписью: без неё покупатель мог бы сам «оплатить» свой заказ запросом.
     * Оплату и возврат пакет перед учётом подтверждает встречным запросом в банк.
     *
     * @param array<string, scalar> $params параметры запроса банка (mdOrder, orderNumber, operation, status…)
     * @return bool true — уведомление принято и банку отвечаем 200, повторять его не нужно;
     *              false — банку FAIL, он повторит уведомление (нет подписи, банк не ответил
     *              на встречный запрос, оплата ещё не подтверждена, заказ не проведён)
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

        $payment = BankCheck::isMdOrder($mdOrder) ? $this->findPaymentByMdOrder($mdOrder) : null;
        if (!$payment || $payment->get('order_number') !== (string)($params['orderNumber'] ?? '')) {
            $this->log(modX::LOG_LEVEL_ERROR, "уведомление {$logId}: оплата не найдена на сайте");
            return true;
        }

        $operation = (string)($params['operation'] ?? '');
        $this->debug(
            "уведомление {$mdOrder}: " . BankCheck::forLog($operation) . ', status '
            . BankCheck::forLog((string)($params['status'] ?? ''))
        );
        if ((string)($params['status'] ?? '') !== '1') {
            return true;
        }

        $orderId = (int)$payment->get('order_id');
        if (!$this->lockOrder($orderId)) {
            $this->log(
                modX::LOG_LEVEL_ERROR,
                "уведомление {$mdOrder}: заказ {$orderId} занят другой операцией, банку FAIL — банк повторит"
            );
            return false;
        }
        try {
            return $this->applyNotification($this->reloadPayment($payment), $operation);
        } finally {
            $this->unlockOrder($orderId);
        }
    }

    /**
     * Операция из уведомления, под блокировкой заказа: одновременные повторы уведомления,
     * оплаты разных форм, возврат и выдача новой ссылки по одному заказу идут по очереди.
     *
     * @return bool false — банку FAIL
     */
    protected function applyNotification(msAlfaBankPayment $payment, string $operation): bool
    {
        $mdOrder = $payment->get('md_order');
        switch ($operation) {
            case 'approved':
            case 'deposited':
                return $this->acceptPayment($payment, $operation);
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
     * Защита от повторного возврата: перед возвратом сумма уже возвращённого сверяется с банком,
     * и если банк провёл возврат, о котором сайт не знал (ответ на прошлый запрос не дошёл), этот
     * возврат учитывается, а новый не делается — менеджер видит итог и решает, нужен ли ещё.
     * Если ответа на refund.do нет, результат проверяется встречным запросом.
     *
     * @param int $amount сумма в копейках
     * @param array<int, array<string, mixed>> $refundItems позиции корзины возврата — если корзина передавалась
     * @return array{ok: bool, error: string}
     */
    public function refund(msOrder $order, int $amount, array $refundItems = []): array
    {
        return $this->withOrderLock($order, function () use ($order, $amount, $refundItems): array {
            $payment = $this->findPayment($order, [...self::PAID_STATUSES, self::STATUS_ATTENTION]);
            if (!$payment) {
                return $this->fail('msalfabank_err_payment_nf');
            }
            $known = (int)$payment->get('refunded_amount');
            $refunded = $this->syncRefunded($payment);
            if ($refunded === null) {
                return $this->fail('msalfabank_err_bank');
            }
            if ($refunded > $known) {
                return $this->fail('msalfabank_err_refund_synced', ['refunded' => $this->rub($refunded)]);
            }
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
                return $result;
            }

            /* ответа нет или он с ошибкой: банк мог провести возврат — проверяем */
            $after = $this->syncRefunded($payment);
            if ($after === null) {
                return $this->fail('msalfabank_err_refund_unknown');
            }
            if ($after >= $refunded + $amount) {
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "возврат по оплате {$payment->get('md_order')}: refund.do ответил ошибкой, но банк подтвердил "
                    . 'возврат ' . $this->rub($amount) . ' — учтён'
                );
                return ['ok' => true, 'error' => ''];
            }

            return $result;
        });
    }

    /**
     * Отмена оплаты заказа: снятие холда (held) или отмена оплаты в день оплаты.
     *
     * @return array{ok: bool, error: string}
     */
    public function reverse(msOrder $order): array
    {
        return $this->withOrderLock($order, function () use ($order): array {
            $payment = $this->findPayment($order, [self::STATUS_PAID, self::STATUS_ATTENTION, self::STATUS_HELD]);
            if (!$payment) {
                return $this->fail('msalfabank_err_payment_nf');
            }

            $result = $this->runOperation($payment, 'reverse.do', ['orderId' => $payment->get('md_order')]);
            if ($result['ok']) {
                $this->markReversed($payment);
            }

            return $result;
        });
    }

    /**
     * Завершение двухстадийной оплаты — списание заблокированной суммы. Заказ становится «оплачен»
     * по уведомлению deposited. При частичном списании сумма попытки уменьшается до списанной:
     * ей должна соответствовать сумма заказа, иначе это недоплата (underpaid).
     *
     * @param int $amount сумма в копейках; 0 — вся заблокированная сумма
     * @return array{ok: bool, error: string}
     */
    public function deposit(msOrder $order, int $amount = 0): array
    {
        return $this->withOrderLock($order, function () use ($order, $amount): array {
            /* paid — холд, принятый до 1.0.0-beta4, когда он сразу ставил «оплачен» */
            $payment = $this->findPayment($order, [self::STATUS_HELD, self::STATUS_PAID]);
            if (!$payment) {
                return $this->fail('msalfabank_err_payment_nf');
            }
            $held = (int)$payment->get('amount');
            if ($amount < 0 || $amount > $held) {
                return $this->fail('msalfabank_err_deposit_amount');
            }

            $result = $this->runOperation(
                $payment,
                'deposit.do',
                ['orderId' => $payment->get('md_order'), 'amount' => $amount]
            );
            if ($result['ok'] && $amount > 0 && $amount < $held && $this->storeDepositAmount($payment, $amount)) {
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "оплата {$payment->get('md_order')} заказа {$payment->get('order_id')}: списано "
                    . $this->rub($amount) . ' из заблокированных ' . $this->rub($held)
                );
            }

            return $result;
        });
    }

    /**
     * Операция менеджера под блокировкой заказа; заказ занят — msalfabank_err_busy.
     *
     * @param callable(): array{ok: bool, error: string} $operation
     * @return array{ok: bool, error: string}
     */
    protected function withOrderLock(msOrder $order, callable $operation): array
    {
        $orderId = (int)$order->get('id');
        if (!$this->lockOrder($orderId)) {
            return $this->fail('msalfabank_err_busy');
        }
        try {
            return $operation();
        } finally {
            $this->unlockOrder($orderId);
        }
    }

    /**
     * Сколько возвращено по оплате, по данным банка; возврат, о котором сайт не знал, учитывается.
     *
     * @return int|null коп.; null — банк не ответил
     */
    protected function syncRefunded(msAlfaBankPayment $payment): ?int
    {
        $bank = $this->getBankStatus($payment);
        if ($bank === null) {
            return null;
        }
        $refunded = (int)$payment->get('refunded_amount');
        $bankRefunded = BankCheck::refundedAmount($bank);
        if ($bankRefunded !== null && $bankRefunded > $refunded && $this->applyRefund($payment, $bankRefunded)) {
            return (int)$payment->get('refunded_amount');
        }

        return $refunded;
    }

    /**
     * Зачисление по уведомлению approved/deposited (вызывается под блокировкой заказа). Банк
     * подтверждает оплату встречным запросом, попытка становится paid, затем settleOrder() решает,
     * что делать с заказом. Двухстадийная оплата: блокировка суммы — попытка held, заказ не меняется
     * до списания.
     *
     * @return bool false — банку FAIL: банк не ответил или ещё не подтвердил списание,
     *              статус заказа не сменился
     */
    protected function acceptPayment(msAlfaBankPayment $payment, string $operation): bool
    {
        $mdOrder = $payment->get('md_order');
        $status = (string)$payment->get('status');
        if (in_array($status, self::PAID_STATUSES, true)) {
            /* попытка уже зачислена; если заказ тогда не провёлся — доводим */
            return (string)$payment->get('settled') !== self::SETTLED_NONE || $this->settleOrder($payment);
        }
        $from = [self::STATUS_REGISTERED, self::STATUS_DECLINED, self::STATUS_HELD];
        if (!in_array($status, $from, true)) {
            $this->debug("оплата {$mdOrder}: статус {$status}, зачислять нечего");
            return true;
        }

        $bank = $this->getBankStatus($payment);
        if ($bank === null) {
            return false;
        }
        $check = BankCheck::bankState($bank, (int)$payment->get('amount'), (bool)$this->getOption('two_stage'));
        switch ($check['state']) {
            case BankCheck::BANK_PENDING:
                if (BankCheck::canWaitForDeposit($operation, $bank)) {
                    $this->debug("оплата {$mdOrder}: сумма заблокирована, ждём списания ({$check['reason']})");
                    return true;
                }
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "оплата {$mdOrder} заказа {$payment->get('order_id')}: уведомление {$operation}, а банк ещё "
                    . "не подтвердил списание ({$check['reason']}). Банку FAIL, ждём повтора"
                );
                return false;
            case BankCheck::BANK_NOT_PAID:
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "оплата {$mdOrder} заказа {$payment->get('order_id')}: уведомление об оплате, "
                    . "но банк её не подтверждает ({$check['reason']})"
                );
                return true;
            case BankCheck::BANK_MISMATCH:
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "оплата {$mdOrder} заказа {$payment->get('order_id')}: {$check['reason']}. "
                    . 'Заказ не изменён, сверить с кабинетом банка'
                );
                $this->changeStatus($payment, self::STATUS_ATTENTION, $from);
                return true;
            case BankCheck::BANK_HELD:
                $notHeld = [self::STATUS_REGISTERED, self::STATUS_DECLINED];
                if ($this->changeStatus($payment, self::STATUS_HELD, $notHeld)) {
                    $this->log(
                        modX::LOG_LEVEL_ERROR,
                        "оплата {$mdOrder} заказа {$payment->get('order_id')}: сумма "
                        . $this->rub((int)$payment->get('amount')) . ' заблокирована, ждёт списания (deposit). '
                        . 'Статус заказа не изменён'
                    );
                }
                return true;
        }

        if (!$this->setStatus($payment, self::STATUS_PAID, $from)) {
            return true;
        }
        $payment->set('status', self::STATUS_PAID);

        return $this->settleOrder($payment);
    }

    /**
     * Заказ после зачисления попытки. Итог записывается в попытку один раз (поле settled):
     * повтор уведомления ничего не повторяет. Заказ «оплачен», если сумма покрывает заказ,
     * заказ ждёт оплаты и его не провела другая оплата Альфы. Иначе — запись в журнал и событие
     * со статусом решения (duplicate, already_paid, underpaid, wrong_status); заказ не меняется.
     *
     * @return bool false — статус заказа не сменился, банку FAIL
     */
    protected function settleOrder(msAlfaBankPayment $payment): bool
    {
        $orderId = (int)$payment->get('order_id');
        $order = $this->loadOrder($orderId);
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
            $this->hasOtherSettled($payment)
        );

        if ($decision === BankCheck::ORDER_SET_PAID) {
            if ($statusPaid && !$this->changeOrderStatus($orderId, $statusPaid)) {
                return false;
            }
            if ($this->markSettled($payment, $decision)) {
                $this->fireStatusEvent($payment, self::STATUS_PAID);
            }
            return true;
        }

        if (!$this->markSettled($payment, $decision)) {
            return true;
        }
        $reasons = [
            BankCheck::ORDER_DUPLICATE => 'заказ уже провела другая оплата Альфы — эта вторая, вернуть покупателю',
            BankCheck::ORDER_ALREADY_PAID => 'заказ уже оплачен другим способом — эта оплата лишняя, вернуть '
                . 'покупателю или сверить',
            BankCheck::ORDER_UNDERPAID => 'оплачено меньше суммы заказа ' . $this->rub($cost),
            BankCheck::ORDER_WRONG_STATUS => "заказ в статусе {$order->get('status')}, оплату не ждёт",
        ];
        $this->log(
            modX::LOG_LEVEL_ERROR,
            "оплата {$payment->get('md_order')} заказа {$orderId} на " . $this->rub((int)$payment->get('amount'))
            . ": {$reasons[$decision]}. Статус заказа не изменён"
        );
        $this->fireStatusEvent($payment, $decision);

        return true;
    }

    /**
     * Возврат по уведомлению refunded: сумму возврата сообщает встречный запрос в банк.
     *
     * @return bool false — банк не ответил, банку FAIL
     */
    protected function acceptRefund(msAlfaBankPayment $payment): bool
    {
        if (!in_array($payment->get('status'), [...self::PAID_STATUSES, self::STATUS_ATTENTION], true)) {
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
     * Учёт возврата: сумма только растёт, полный возврат — refunded, частичный — partially_refunded
     * (у попытки на проверке — остаётся attention). Статус заказа не меняется: что делать с заказом,
     * решает менеджер.
     *
     * @param int $refunded возвращено всего, коп.
     */
    protected function applyRefund(msAlfaBankPayment $payment, int $refunded): bool
    {
        $amount = (int)$payment->get('amount');
        $refunded = min($refunded, $amount);
        if ($refunded >= $amount) {
            $status = self::STATUS_REFUNDED;
        } elseif ($payment->get('status') === self::STATUS_ATTENTION) {
            $status = self::STATUS_ATTENTION;
        } else {
            $status = self::STATUS_PARTIALLY_REFUNDED;
        }
        if (!$this->storeRefund($payment, $status, $refunded)) {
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
     * Отмена оплаты в банке (в том числе снятие холда). Статус заказа (status_canceled) меняется,
     * только если эта оплата провела заказ и другой такой нет: отмена лишней второй оплаты
     * или холда не отменяет заказ.
     */
    protected function markReversed(msAlfaBankPayment $payment): bool
    {
        $settledOrder = in_array((string)$payment->get('settled'), self::SETTLED_ORDER, true);

        return $this->changeStatus(
            $payment,
            self::STATUS_REVERSED,
            [self::STATUS_PAID, self::STATUS_ATTENTION, self::STATUS_HELD],
            $settledOrder && !$this->hasOtherSettled($payment) ? (int)$this->getOption('status_canceled', 0) : 0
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
     * Событие msAlfaBankOnPaymentStatus: payment, order, status — статус попытки (paid, attention,
     * reversed, refunded…) или решение по заказу (duplicate, already_paid, underpaid, wrong_status).
     */
    protected function fireStatusEvent(msAlfaBankPayment $payment, string $status): void
    {
        $this->invokeEvent('msAlfaBankOnPaymentStatus', [
            'payment' => $payment,
            'order' => $this->loadOrder((int)$payment->get('order_id')),
            'status' => $status,
        ]);
    }

    /**
     * Ответ банка на getOrderStatusExtended.do; null — банк не ответил (записано в журнал).
     *
     * @return array<string, mixed>|null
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

    /** Заказ уже провела другая попытка, и её не вернули полностью */
    protected function hasOtherSettled(msAlfaBankPayment $payment): bool
    {
        foreach ($this->attempts((int)$payment->get('order_id')) as $other) {
            if (
                $other->get('id') !== $payment->get('id')
                && in_array((string)$other->get('settled'), self::SETTLED_ORDER, true)
                && in_array((string)$other->get('status'), self::PAID_STATUSES, true)
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Почему новую форму выдавать нельзя: по заказу есть деньги, которые ещё не учтены или разбираются
     * вручную — сумма не сошлась (attention), недоплата, оплата зачислена, а заказ не проведён; или сумма
     * заблокирована (held) и ждёт списания. Новая форма на полную сумму дала бы вторую оплату.
     *
     * @param msAlfaBankPayment[] $attempts
     * @return string ключ лексикона ошибки; пусто — можно
     */
    protected function paymentBlocker(array $attempts): string
    {
        foreach ($attempts as $payment) {
            $status = (string)$payment->get('status');
            $settled = (string)$payment->get('settled');
            if ($status === self::STATUS_HELD) {
                return 'msalfabank_err_already_paid';
            }
            if (
                $status === self::STATUS_ATTENTION
                || (in_array($status, self::PAID_STATUSES, true)
                    && in_array($settled, [self::SETTLED_NONE, BankCheck::ORDER_UNDERPAID], true))
            ) {
                return 'msalfabank_err_needs_review';
            }
        }

        return '';
    }

    /**
     * Перед новой формой закрыть в банке прежние неоплаченные этого заказа, чтобы покупатель
     * не оплатил обе. Форма, которую банк уже не примет (вышел срок), не трогается.
     * Не закрылась (банк отказал или не ответил) — новой формы нет. Прежняя форма оплачена,
     * а уведомление ещё не дошло — оплата зачисляется сразу (как по уведомлению), новой формы нет.
     * Вызывается под блокировкой заказа.
     *
     * @return string ключ лексикона ошибки; пусто — можно регистрировать новую форму
     */
    protected function closePreviousForms(msOrder $order): string
    {
        $since = time() - (int)$this->getOption('session_timeout', 1200);
        foreach ($this->attempts((int)$order->get('id')) as $payment) {
            if (
                $payment->get('status') !== self::STATUS_REGISTERED
                || strtotime((string)$payment->get('created_at')) <= $since
            ) {
                continue;
            }
            $bank = $this->getBankStatus($payment);
            $bankStatus = $bank !== null && isset($bank['orderStatus']) ? (int)$bank['orderStatus'] : null;
            if ($bankStatus === self::BANK_STATUS_APPROVED || $bankStatus === self::BANK_STATUS_DEPOSITED) {
                /* у одностадийной orderStatus 1 — операция ещё проводится: зачислит уведомление deposited */
                $accept = $bankStatus === self::BANK_STATUS_DEPOSITED || $this->getOption('two_stage');
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "заказ {$order->get('id')}: прежняя форма {$payment->get('md_order')} уже оплачена "
                    . "(orderStatus {$bankStatus}), новая не создана"
                    . ($accept ? ' — оплата зачисляется, не дожидаясь уведомления' : ' — ждём уведомление банка')
                );
                if ($accept) {
                    /* банк уже подтвердил списание или холд: как по уведомлению deposited — без ожидания */
                    $this->acceptPayment($payment, 'deposited');
                }
                return 'msalfabank_err_already_paid';
            }
            if ($bankStatus === self::BANK_STATUS_ACS) {
                return 'msalfabank_err_in_progress';
            }
            if ($bankStatus !== null && $bankStatus !== self::BANK_STATUS_REGISTERED) {
                continue;
            }
            $result = $this->runOperation($payment, 'decline.do', ['orderId' => $payment->get('md_order')]);
            if (!$result['ok']) {
                return 'msalfabank_err_previous_open';
            }
            $this->changeStatus($payment, self::STATUS_DECLINED, [self::STATUS_REGISTERED]);
        }

        return '';
    }

    /**
     * register.do (registerPreAuth.do). Банк счёл номер занятым (форма создана, а запись на сайте
     * не сохранилась) — следующий номер, если номер не задал плагин.
     *
     * @param array<string, mixed> $params
     * @return array{orderId: string, formUrl: string}|null
     */
    protected function register(msOrder $order, array &$params, int $attempt): ?array
    {
        $method = $this->getOption('two_stage') ? 'registerPreAuth.do' : 'register.do';
        for ($try = 1;; $try++) {
            $response = $this->getClient()->request($method, $params);
            if ($response['ok'] && !empty($response['body']['orderId']) && !empty($response['body']['formUrl'])) {
                return [
                    'orderId' => (string)$response['body']['orderId'],
                    'formUrl' => (string)$response['body']['formUrl'],
                ];
            }
            $ownNumber = $params['orderNumber'] === $this->makeOrderNumber($order, $attempt);
            if (!BankCheck::isDuplicateNumber($response['body']) || !$ownNumber || $try >= self::ORDER_NUMBER_TRIES) {
                $this->log(
                    modX::LOG_LEVEL_ERROR,
                    "заказ {$order->get('id')}: банк не зарегистрировал оплату {$params['orderNumber']}: "
                    . $response['error']
                );
                return null;
            }
            $attempt++;
            $params['orderNumber'] = $this->makeOrderNumber($order, $attempt);
        }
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
     * @param array<string, mixed> $params
     * @return array{success: bool, message: string, data: array<string, mixed>} data — с учётом returnedValues
     */
    protected function invokeEvent(string $name, array $params): array
    {
        return $this->getMiniShop2()->invokeEvent($name, $params);
    }

    protected function getMiniShop2(): miniShop2
    {
        $miniShop2 = $this->modx->getService('miniShop2');
        if (!$miniShop2 instanceof miniShop2) {
            throw new \RuntimeException('[msAlfaBank] miniShop2 не загружен');
        }

        return $miniShop2;
    }

    /**
     * @param array<string, mixed> $params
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
        $since = time() - ((int)$this->getOption('session_timeout', 1200) - self::URL_REUSE_MARGIN);
        $payment = null;
        foreach (array_reverse($this->attempts((int)$order->get('id'))) as $attempt) {
            if (
                $attempt->get('status') === self::STATUS_REGISTERED
                && (int)$attempt->get('amount') === $amount
                && strtotime((string)$attempt->get('created_at')) > $since
            ) {
                $payment = $attempt;
                break;
            }
        }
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
     * Последняя попытка заказа в одном из статусов.
     *
     * @param string[] $statuses
     */
    protected function findPayment(msOrder $order, array $statuses): ?msAlfaBankPayment
    {
        foreach (array_reverse($this->attempts((int)$order->get('id'))) as $payment) {
            if (in_array((string)$payment->get('status'), $statuses, true)) {
                return $payment;
            }
        }

        return null;
    }

    /**
     * Номер заказа в банке для попытки: BankCheck::orderNumber().
     */
    protected function makeOrderNumber(msOrder $order, int $attempt): string
    {
        return BankCheck::orderNumber((string)$order->get('num'), $attempt);
    }

    /**
     * @return array<string, mixed>|null null — корзина не сходится с суммой заказа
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
            return (string)$this->modx->getOption('site_url');
        }

        return $this->modx->makeUrl($pageId, $order->get('context'), ['msorder' => $order->get('id')], 'full');
    }

    /**
     * Корзина для чека кассы банка. Позиции с нулевой ценой не передаются: касса их не примет.
     *
     * @return array<string, mixed>|null null — сумма позиций не совпала с суммой заказа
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

    /**
     * @return array<string, mixed>
     */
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

    /**
     * @return array<string, string>
     */
    protected function getCustomerDetails(msOrder $order): array
    {
        $details = [];
        /** @var modUserProfile|null $profile */
        $profile = $order->getOne('UserProfile');
        if ($profile && $profile->get('email')) {
            $details['email'] = (string)$profile->get('email');
        }
        /** @var msOrderAddress|null $address */
        $address = $order->getOne('Address');
        $phone = $address ? (string)preg_replace('/\D+/', '', (string)$address->get('phone')) : '';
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

    /**
     * @param mixed $value
     */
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

    /* ---------------- Хранение: попытки оплаты, заказы, блокировка ---------------- */

    /**
     * Попытки оплаты заказа по возрастанию id. Мимо кэша запросов xPDO (cache_db): статусы
     * меняет UPDATE, а не save().
     *
     * @return msAlfaBankPayment[]
     */
    protected function attempts(int $orderId): array
    {
        $query = $this->modx->newQuery('msAlfaBankPayment', ['order_id' => $orderId]);
        $query->sortby('id', 'ASC');
        /** @var msAlfaBankPayment[] $attempts */
        $attempts = $this->modx->getCollection('msAlfaBankPayment', $query, false);

        return array_values($attempts);
    }

    protected function findPaymentByMdOrder(string $mdOrder): ?msAlfaBankPayment
    {
        /** @var msAlfaBankPayment|null $payment */
        $payment = $this->modx->getObject('msAlfaBankPayment', ['md_order' => $mdOrder], false);

        return $payment;
    }

    /** Свежая запись попытки: пока ждали блокировку, её мог изменить другой запрос */
    protected function reloadPayment(msAlfaBankPayment $payment): msAlfaBankPayment
    {
        /** @var msAlfaBankPayment|null $fresh */
        $fresh = $this->modx->getObject('msAlfaBankPayment', (int)$payment->get('id'), false);

        return $fresh ?: $payment;
    }

    protected function loadOrder(int $orderId): ?msOrder
    {
        /** @var msOrder|null $order */
        $order = $this->modx->getObject('msOrder', $orderId, false);

        return $order;
    }

    /**
     * Новая попытка в статусе registered.
     *
     * @param array{order_id: int, md_order: string, order_number: string, amount: int, form_url: string} $fields
     */
    protected function savePayment(array $fields): ?msAlfaBankPayment
    {
        $now = date('Y-m-d H:i:s');
        /** @var msAlfaBankPayment $payment */
        $payment = $this->modx->newObject('msAlfaBankPayment');
        $payment->fromArray($fields + [
            'status' => self::STATUS_REGISTERED,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $payment->save() ? $payment : null;
    }

    /**
     * Атомарный переход статуса оплаты: повтор уведомления или параллельный запрос
     * не применят одну операцию дважды.
     *
     * @param string[] $from статусы, из которых переход разрешён
     */
    protected function setStatus(msAlfaBankPayment $payment, string $status, array $from): bool
    {
        $in = implode(',', array_fill(0, count($from), '?'));
        $done = $this->execute(
            "SET `status` = ?, `updated_at` = ? WHERE `id` = ? AND `status` IN ({$in})",
            array_merge([$status, date('Y-m-d H:i:s'), (int)$payment->get('id')], $from)
        );
        if ($done) {
            $this->debug("оплата {$payment->get('md_order')}: статус {$status}");
        }

        return $done;
    }

    /** Итог зачисления — один раз: повтор уведомления не повторит событие и задачу менеджеру */
    protected function markSettled(msAlfaBankPayment $payment, string $decision): bool
    {
        $done = $this->execute(
            'SET `settled` = ?, `updated_at` = ? WHERE `id` = ? AND `settled` = ?',
            [$decision, date('Y-m-d H:i:s'), (int)$payment->get('id'), self::SETTLED_NONE]
        );
        if ($done) {
            $payment->set('settled', $decision);
        }

        return $done;
    }

    /** Сумма попытки после частичного списания холда */
    protected function storeDepositAmount(msAlfaBankPayment $payment, int $amount): bool
    {
        return $this->execute(
            'SET `amount` = ?, `updated_at` = ? WHERE `id` = ? AND `status` IN (?, ?) AND `amount` > ?',
            [
                $amount,
                date('Y-m-d H:i:s'),
                (int)$payment->get('id'),
                self::STATUS_HELD,
                self::STATUS_PAID,
                $amount,
            ]
        );
    }

    /** Сумма возврата только растёт: старое уведомление не уменьшит учтённый возврат */
    protected function storeRefund(msAlfaBankPayment $payment, string $status, int $refunded): bool
    {
        return $this->execute(
            'SET `status` = ?, `refunded_amount` = ?, `updated_at` = ?'
            . ' WHERE `id` = ? AND `status` IN (?, ?, ?) AND `refunded_amount` < ?',
            [
                $status,
                $refunded,
                date('Y-m-d H:i:s'),
                (int)$payment->get('id'),
                self::STATUS_PAID,
                self::STATUS_PARTIALLY_REFUNDED,
                self::STATUS_ATTENTION,
                $refunded,
            ]
        );
    }

    /**
     * UPDATE таблицы попыток; true — изменена ровно одна строка.
     *
     * @param array<int, int|string> $bind
     */
    protected function execute(string $setWhere, array $bind): bool
    {
        $table = $this->modx->getTableName('msAlfaBankPayment');
        $stmt = $this->modx->prepare("UPDATE {$table} {$setWhere}");

        return $stmt && $stmt->execute($bind) && $stmt->rowCount() === 1;
    }

    /**
     * Блокировка заказа на время зачисления или возврата (GET_LOCK MySQL, снимается и при обрыве
     * соединения). false — не дождались за LOCK_TIMEOUT.
     */
    protected function lockOrder(int $orderId): bool
    {
        $stmt = $this->modx->prepare('SELECT GET_LOCK(?, ?)');

        return $stmt
            && $stmt->execute([$this->lockName($orderId), static::LOCK_TIMEOUT])
            && (int)$stmt->fetchColumn() === 1;
    }

    protected function unlockOrder(int $orderId): void
    {
        $stmt = $this->modx->prepare('SELECT RELEASE_LOCK(?)');
        if ($stmt) {
            $stmt->execute([$this->lockName($orderId)]);
        }
    }

    protected function lockName(int $orderId): string
    {
        return 'msalfabank_order_' . $orderId;
    }

    /* ---------------- Служебное ---------------- */

    /**
     * @param mixed $default
     * @return mixed
     */
    protected function getOption(string $key, $default = null)
    {
        return $this->modx->getOption('msalfabank_' . $key, $this->config, $default, true);
    }

    /**
     * @param array<string, string> $placeholders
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
