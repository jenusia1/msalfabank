<?php

namespace MsAlfaBank;

/**
 * Решения по оплате без MODX и базы: что ответил банк на getOrderStatusExtended.do
 * и что делать с заказом после зачисления. Сервис собирает данные, решает этот класс —
 * так каждое правило проверяется тестом.
 */
final class BankCheck
{
    /** Банк подтвердил оплату на сумму попытки: деньги списаны */
    public const BANK_PAID = 'paid';
    /** Двухстадийная оплата: сумма попытки заблокирована, списания ещё не было */
    public const BANK_HELD = 'held';
    /** Деньги ещё не списаны: уведомление пришло раньше, чем банк закончил операцию */
    public const BANK_PENDING = 'pending';
    /** Банк не подтверждает оплату: отклонена, отменена или возвращена */
    public const BANK_NOT_PAID = 'not_paid';
    /** Оплата есть, но сумма или валюта не те, что у попытки */
    public const BANK_MISMATCH = 'mismatch';

    /** Поставить заказу статус «оплачен» */
    public const ORDER_SET_PAID = 'set_paid';
    /** Заказ уже «оплачен», но не оплатой Альфы: другим способом или вручную — эта оплата лишняя */
    public const ORDER_ALREADY_PAID = 'already_paid';
    /** Заказ уже провела другая оплата Альфы — эта вторая, вернуть покупателю */
    public const ORDER_DUPLICATE = 'duplicate';
    /** Оплачено меньше текущей суммы заказа */
    public const ORDER_UNDERPAID = 'underpaid';
    /** Заказ в статусе, из которого оплачивать нельзя (отменён, в работе) */
    public const ORDER_WRONG_STATUS = 'wrong_status';

    /** Операция уведомления: сумма заблокирована (у одностадийной оплаты — ещё проводится) */
    public const OPERATION_APPROVED = 'approved';

    /** errorCode register.do: заказ с таким номером уже зарегистрирован у мерчанта */
    private const ERROR_DUPLICATE_NUMBER = 1;

    /** orderStatus банка */
    private const STATUS_REGISTERED = 0;
    private const STATUS_APPROVED = 1;
    private const STATUS_DEPOSITED = 2;

    /** Код рубля ISO 4217: 643; банк (в том числе тестовый шлюз) может отдать и прежний 810 */
    private const CURRENCY_RUB = '643';
    private const CURRENCIES_RUB = [self::CURRENCY_RUB, '810'];

    /** Номер заказа в банке (mdOrder) — UUID */
    private const MD_ORDER_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i';

    /**
     * Состояние оплаты по ответу банка.
     *
     * @param array<string, mixed> $body ответ getOrderStatusExtended.do
     * @param int $amount сумма попытки, коп.
     * @param bool $twoStage двухстадийная оплата: блокировка денег (orderStatus 1) — холд, ждёт списания
     *                       deposit(); у одностадийной orderStatus 1 — операция ещё проводится
     * @return array{state: string, reason: string}
     */
    public static function bankState(array $body, int $amount, bool $twoStage): array
    {
        if (!isset($body['orderStatus'])) {
            return self::state(self::BANK_NOT_PAID, 'в ответе банка нет orderStatus');
        }
        $status = (int)$body['orderStatus'];
        if ($status === self::STATUS_REGISTERED || ($status === self::STATUS_APPROVED && !$twoStage)) {
            return self::state(self::BANK_PENDING, "orderStatus {$status}");
        }
        if ($status !== self::STATUS_DEPOSITED && $status !== self::STATUS_APPROVED) {
            return self::state(self::BANK_NOT_PAID, "orderStatus {$status}");
        }
        $confirmed = $status === self::STATUS_DEPOSITED ? self::BANK_PAID : self::BANK_HELD;

        $currency = (string)($body['currency'] ?? self::CURRENCY_RUB);
        if (!in_array($currency, self::CURRENCIES_RUB, true)) {
            return self::state(self::BANK_MISMATCH, "валюта {$currency}");
        }
        $paid = self::paidAmount($body, $status);
        if ($paid !== $amount) {
            return self::state(self::BANK_MISMATCH, "банк подтвердил {$paid} коп., попытка на {$amount} коп.");
        }

        return self::state($confirmed, "orderStatus {$status}");
    }

    /**
     * Банк ещё не подтвердил оплату, о которой сообщил уведомлением: можно ли ответить банку «принято».
     * Только холд одностадийной оплаты (approved, orderStatus 1): списание придёт отдельным уведомлением.
     * Иначе (deposited, а банк ещё 0 или 1) «принято» потеряло бы оплату — банк не повторит уведомление.
     *
     * @param array<string, mixed> $body ответ getOrderStatusExtended.do
     */
    public static function canWaitForDeposit(string $operation, array $body): bool
    {
        return $operation === self::OPERATION_APPROVED
            && isset($body['orderStatus'])
            && (int)$body['orderStatus'] === self::STATUS_APPROVED;
    }

    /**
     * Банк отказал в регистрации, потому что номер заказа уже занят (форма создана, а запись на сайте
     * не сохранилась): нужно взять следующий номер.
     *
     * @param array<string, mixed> $body ответ register.do
     */
    public static function isDuplicateNumber(array $body): bool
    {
        return isset($body['errorCode']) && (int)$body['errorCode'] === self::ERROR_DUPLICATE_NUMBER;
    }

    /**
     * Номер заказа в банке уникален для мерчанта: первая попытка — номер заказа, следующие — с «/попыткой»
     * (BS2611-2/2).
     */
    public static function orderNumber(string $orderNum, int $attempt): string
    {
        return $attempt <= 1 ? $orderNum : $orderNum . '/' . $attempt;
    }

    /**
     * Что делать с заказом после оплаты.
     *
     * @param int[] $payableStatuses статусы заказа, из которых его можно оплатить
     * @param bool $otherSettled заказ уже провела другая оплата Альфы (и её не вернули полностью)
     */
    public static function orderDecision(
        int $paymentAmount,
        int $orderCost,
        int $orderStatus,
        array $payableStatuses,
        int $statusPaid,
        bool $otherSettled
    ): string {
        if ($otherSettled) {
            return self::ORDER_DUPLICATE;
        }
        if ($statusPaid && $orderStatus === $statusPaid) {
            return self::ORDER_ALREADY_PAID;
        }
        if (!in_array($orderStatus, $payableStatuses, true)) {
            return self::ORDER_WRONG_STATUS;
        }
        if ($paymentAmount < $orderCost) {
            return self::ORDER_UNDERPAID;
        }

        return self::ORDER_SET_PAID;
    }

    /**
     * Сколько возвращено покупателю по ответу банка, коп.; null — банк не сообщил.
     *
     * @param array<string, mixed> $body ответ getOrderStatusExtended.do
     */
    public static function refundedAmount(array $body): ?int
    {
        $info = $body['paymentAmountInfo'] ?? null;
        if (!is_array($info) || !isset($info['refundedAmount']) || !is_numeric($info['refundedAmount'])) {
            return null;
        }

        return max(0, (int)$info['refundedAmount']);
    }

    /**
     * Можно ли вернуть сумму: больше нуля и не больше остатка после прошлых возвратов.
     */
    public static function canRefund(int $amount, int $paid, int $refunded): bool
    {
        return $amount > 0 && $amount <= $paid - $refunded;
    }

    public static function isMdOrder(string $value): bool
    {
        return (bool)preg_match(self::MD_ORDER_PATTERN, $value);
    }

    /**
     * Значение из запроса для журнала: без управляющих символов и не длиннее $max —
     * чтобы чужой запрос не раздувал журнал и не подделывал в нём строки.
     */
    public static function forLog(string $value, int $max = 64): string
    {
        /* не UTF-8 — в журнал hex: preg_replace с /u на такой строке вернул бы null */
        $clean = mb_check_encoding($value, 'UTF-8')
            ? (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value)
            : bin2hex(substr($value, 0, intdiv($max, 2)));

        return mb_strlen($clean) > $max ? mb_substr($clean, 0, $max) . '…' : $clean;
    }

    /**
     * Сумма, которую банк подтвердил: списанная (deposited) или заблокированная (approved).
     * Без paymentAmountInfo — сумма заказа в банке.
     *
     * @param array<string, mixed> $body
     */
    private static function paidAmount(array $body, int $status): int
    {
        $info = is_array($body['paymentAmountInfo'] ?? null) ? $body['paymentAmountInfo'] : [];
        $key = $status === self::STATUS_DEPOSITED ? 'depositedAmount' : 'approvedAmount';
        if (isset($info[$key]) && is_numeric($info[$key])) {
            return (int)$info[$key];
        }

        return (int)($body['amount'] ?? 0);
    }

    /**
     * @return array{state: string, reason: string}
     */
    private static function state(string $state, string $reason): array
    {
        return ['state' => $state, 'reason' => $reason];
    }
}
