<?php

namespace MsAlfaBank;

/**
 * Решения по оплате без MODX и базы: что ответил банк на getOrderStatusExtended.do
 * и что делать с заказом после зачисления. Сервис собирает данные, решает этот класс —
 * так каждое правило проверяется тестом.
 */
final class BankCheck
{
    /** Банк подтвердил оплату на сумму попытки */
    public const BANK_PAID = 'paid';
    /** Деньги ещё не списаны: уведомление пришло раньше, чем банк закончил операцию */
    public const BANK_PENDING = 'pending';
    /** Банк не подтверждает оплату: отклонена, отменена или возвращена */
    public const BANK_NOT_PAID = 'not_paid';
    /** Оплата есть, но сумма или валюта не те, что у попытки */
    public const BANK_MISMATCH = 'mismatch';

    /** Поставить заказу статус «оплачен» */
    public const ORDER_SET_PAID = 'set_paid';
    /** Заказ уже в статусе «оплачен» */
    public const ORDER_ALREADY_PAID = 'already_paid';
    /** По заказу уже есть другая оплаченная попытка */
    public const ORDER_DUPLICATE = 'duplicate';
    /** Оплачено меньше текущей суммы заказа */
    public const ORDER_UNDERPAID = 'underpaid';
    /** Заказ в статусе, из которого оплачивать нельзя (отменён, в работе) */
    public const ORDER_WRONG_STATUS = 'wrong_status';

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
     * @param array $body ответ getOrderStatusExtended.do
     * @param int $amount сумма попытки, коп.
     * @param bool $twoStage двухстадийная оплата: «оплачено» уже при блокировке денег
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

        $currency = (string)($body['currency'] ?? self::CURRENCY_RUB);
        if (!in_array($currency, self::CURRENCIES_RUB, true)) {
            return self::state(self::BANK_MISMATCH, "валюта {$currency}");
        }
        $paid = self::paidAmount($body, $status);
        if ($paid !== $amount) {
            return self::state(self::BANK_MISMATCH, "банк подтвердил {$paid} коп., попытка на {$amount} коп.");
        }

        return self::state(self::BANK_PAID, "orderStatus {$status}");
    }

    /**
     * Что делать с заказом после оплаты.
     *
     * @param int[] $payableStatuses статусы заказа, из которых его можно оплатить
     * @param bool $otherPaid по заказу есть другая оплаченная попытка
     */
    public static function orderDecision(
        int $paymentAmount,
        int $orderCost,
        int $orderStatus,
        array $payableStatuses,
        int $statusPaid,
        bool $otherPaid
    ): string {
        if ($otherPaid) {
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
        $clean = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $value);
        if (!mb_check_encoding($clean, 'UTF-8')) {
            $clean = bin2hex(substr($value, 0, intdiv($max, 2)));
        }

        return mb_strlen($clean) > $max ? mb_substr($clean, 0, $max) . '…' : $clean;
    }

    /**
     * Сумма, которую банк подтвердил: списанная (deposited) или заблокированная (approved).
     * Без paymentAmountInfo — сумма заказа в банке.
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
