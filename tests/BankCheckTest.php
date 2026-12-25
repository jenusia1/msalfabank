<?php

namespace MsAlfaBank\Tests;

use MsAlfaBank\BankCheck;
use PHPUnit\Framework\TestCase;

/**
 * Правила зачисления и возврата без MODX: ответ банка getOrderStatusExtended.do
 * и решение по заказу после оплаты.
 */
class BankCheckTest extends TestCase
{
    private const AMOUNT = 1846000;
    private const PAYABLE = [1, 14];
    private const STATUS_PAID = 2;

    public function testDepositedFullAmountIsPaid(): void
    {
        $this->assertBank(BankCheck::BANK_PAID, $this->bank(2, self::AMOUNT));
    }

    public function testDepositedWithoutAmountInfoUsesOrderAmount(): void
    {
        $this->assertBank(BankCheck::BANK_PAID, ['orderStatus' => 2, 'amount' => self::AMOUNT, 'currency' => '643']);
    }

    public function testDepositedLessIsMismatch(): void
    {
        $this->assertBank(BankCheck::BANK_MISMATCH, $this->bank(2, self::AMOUNT - 100));
    }

    public function testOldRubleCodeIsPaid(): void
    {
        $this->assertBank(BankCheck::BANK_PAID, ['currency' => '810'] + $this->bank(2, self::AMOUNT));
    }

    public function testOtherCurrencyIsMismatch(): void
    {
        $this->assertBank(BankCheck::BANK_MISMATCH, ['currency' => '840'] + $this->bank(2, self::AMOUNT));
    }

    public function testRegisteredIsPending(): void
    {
        $this->assertBank(BankCheck::BANK_PENDING, $this->bank(0, 0));
    }

    public function testApprovedOneStageIsPending(): void
    {
        $this->assertBank(BankCheck::BANK_PENDING, $this->bank(1, self::AMOUNT));
    }

    /** Двухстадийная: блокировка — холд, не оплата; сумма и валюта проверяются так же */
    public function testApprovedTwoStageIsHeld(): void
    {
        $this->assertBank(BankCheck::BANK_HELD, $this->bank(1, self::AMOUNT), true);
        $this->assertBank(BankCheck::BANK_MISMATCH, $this->bank(1, self::AMOUNT - 1), true);
        $this->assertBank(BankCheck::BANK_PAID, $this->bank(2, self::AMOUNT), true);
    }

    /**
     * @dataProvider notPaidStatuses
     */
    public function testDeclinedReversedRefundedAreNotPaid(int $status): void
    {
        $this->assertBank(BankCheck::BANK_NOT_PAID, $this->bank($status, self::AMOUNT));
    }

    /**
     * @return array<string, array{int}>
     */
    public function notPaidStatuses(): array
    {
        return ['reversed' => [3], 'refunded' => [4], 'acs' => [5], 'declined' => [6]];
    }

    public function testNoOrderStatusIsNotPaid(): void
    {
        $this->assertBank(BankCheck::BANK_NOT_PAID, ['errorCode' => '0']);
    }

    public function testOrderSetPaid(): void
    {
        $this->assertSame(BankCheck::ORDER_SET_PAID, $this->decision(self::AMOUNT, 1));
        $this->assertSame(BankCheck::ORDER_SET_PAID, $this->decision(self::AMOUNT, 14));
    }

    public function testOrderOverpaidStillSetPaid(): void
    {
        $this->assertSame(BankCheck::ORDER_SET_PAID, $this->decision(self::AMOUNT - 100, 1));
    }

    public function testOrderUnderpaid(): void
    {
        $this->assertSame(BankCheck::ORDER_UNDERPAID, $this->decision(self::AMOUNT + 100, 1));
    }

    public function testOrderWrongStatus(): void
    {
        $this->assertSame(BankCheck::ORDER_WRONG_STATUS, $this->decision(self::AMOUNT, 4));
    }

    public function testOrderAlreadyPaid(): void
    {
        $this->assertSame(BankCheck::ORDER_ALREADY_PAID, $this->decision(self::AMOUNT, self::STATUS_PAID));
    }

    public function testOrderDuplicateWins(): void
    {
        $this->assertSame(BankCheck::ORDER_DUPLICATE, $this->decision(self::AMOUNT, 1, true));
        $this->assertSame(BankCheck::ORDER_DUPLICATE, $this->decision(self::AMOUNT, self::STATUS_PAID, true));
    }

    public function testOrderStatusPaidZeroNeverAlreadyPaid(): void
    {
        $this->assertSame(
            BankCheck::ORDER_SET_PAID,
            BankCheck::orderDecision(self::AMOUNT, self::AMOUNT, 1, self::PAYABLE, 0, false)
        );
    }

    public function testRefundedAmount(): void
    {
        $this->assertSame(500000, BankCheck::refundedAmount(['paymentAmountInfo' => ['refundedAmount' => 500000]]));
        $this->assertSame(0, BankCheck::refundedAmount(['paymentAmountInfo' => ['refundedAmount' => -5]]));
        $this->assertNull(BankCheck::refundedAmount(['orderStatus' => 4]));
        $this->assertNull(BankCheck::refundedAmount(['paymentAmountInfo' => ['refundedAmount' => 'x']]));
    }

    public function testCanRefund(): void
    {
        $this->assertTrue(BankCheck::canRefund(100, 1000, 0));
        $this->assertTrue(BankCheck::canRefund(400, 1000, 600));
        $this->assertFalse(BankCheck::canRefund(401, 1000, 600));
        $this->assertFalse(BankCheck::canRefund(0, 1000, 0));
        $this->assertFalse(BankCheck::canRefund(-1, 1000, 0));
    }

    public function testIsMdOrder(): void
    {
        $this->assertTrue(BankCheck::isMdOrder('002cad21-07fe-7a5a-af73-7c220278eab6'));
        $this->assertFalse(BankCheck::isMdOrder(''));
        $this->assertFalse(BankCheck::isMdOrder("002cad21-07fe-7a5a-af73-7c220278eab6\n"));
        $this->assertFalse(BankCheck::isMdOrder(str_repeat('a', 6000)));
    }

    public function testForLogStripsControlCharsAndTrims(): void
    {
        $this->assertSame('a b', BankCheck::forLog("a\r\nb"));
        $this->assertSame(65, mb_strlen(BankCheck::forLog(str_repeat('я', 6000))));
        $this->assertSame(str_repeat('я', 64), BankCheck::forLog(str_repeat('я', 64)));
        $this->assertSame(str_repeat('я', 3) . '…', BankCheck::forLog(str_repeat('я', 4), 3));
        $this->assertSame('ff', BankCheck::forLog("\xff"));
        $this->assertStringNotContainsString("\n", BankCheck::forLog("x\n[2026-12-24] (ERROR) поддельная строка"));
    }

    public function testCanWaitForDepositOnlyOnOneStageHold(): void
    {
        $this->assertTrue(BankCheck::canWaitForDeposit('approved', ['orderStatus' => 1]));
        $this->assertTrue(BankCheck::canWaitForDeposit('approved', ['orderStatus' => '1']));
        $this->assertFalse(BankCheck::canWaitForDeposit('deposited', ['orderStatus' => 1]));
        $this->assertFalse(BankCheck::canWaitForDeposit('deposited', ['orderStatus' => 0]));
        $this->assertFalse(BankCheck::canWaitForDeposit('approved', ['orderStatus' => 0]));
        $this->assertFalse(BankCheck::canWaitForDeposit('approved', []));
    }

    public function testIsDuplicateNumber(): void
    {
        $this->assertTrue(BankCheck::isDuplicateNumber(['errorCode' => '1']));
        $this->assertTrue(BankCheck::isDuplicateNumber(['errorCode' => 1]));
        $this->assertFalse(BankCheck::isDuplicateNumber(['errorCode' => '0']));
        $this->assertFalse(BankCheck::isDuplicateNumber(['errorCode' => '7']));
        $this->assertFalse(BankCheck::isDuplicateNumber([]));
    }

    public function testStatusAsStringFromBank(): void
    {
        $body = $this->bank(2, self::AMOUNT);
        $body['orderStatus'] = '2';
        $body['currency'] = 643;
        $this->assertBank(BankCheck::BANK_PAID, $body);

        $body['orderStatus'] = '1';
        $this->assertBank(BankCheck::BANK_PENDING, $body);
    }

    public function testRefundedAmountAsString(): void
    {
        $this->assertSame(500, BankCheck::refundedAmount(['paymentAmountInfo' => ['refundedAmount' => '500']]));
        $this->assertNull(BankCheck::refundedAmount(['paymentAmountInfo' => 'x']));
        $this->assertNull(BankCheck::refundedAmount(['paymentAmountInfo' => []]));
        $this->assertNull(BankCheck::refundedAmount([]));
    }

    /** Без paymentAmountInfo (или с нечисловой суммой в нём) — сумма заказа в банке */
    public function testPaidAmountFallsBackToOrderAmount(): void
    {
        $this->assertBank(BankCheck::BANK_PAID, ['orderStatus' => 2, 'amount' => self::AMOUNT, 'currency' => '643']);
        $this->assertBank(BankCheck::BANK_PAID, [
            'orderStatus' => 2,
            'amount' => self::AMOUNT,
            'paymentAmountInfo' => ['depositedAmount' => 'нет'],
        ]);
        $this->assertBank(BankCheck::BANK_MISMATCH, ['orderStatus' => 2, 'amount' => self::AMOUNT - 1]);
        $this->assertSame(
            BankCheck::BANK_PAID,
            BankCheck::bankState(['orderStatus' => 2], 0, false)['state'],
            'нет ни суммы, ни paymentAmountInfo — 0'
        );
    }

    public function testForLogHexAndCutPosition(): void
    {
        $this->assertSame(str_repeat('ff', 32), BankCheck::forLog(str_repeat("\xff", 40)));
        $this->assertSame('abc…', BankCheck::forLog('abcd', 3));
    }

    /**
     * @return array<string, mixed>
     */
    private function bank(int $status, int $amount): array
    {
        $key = $status === 1 ? 'approvedAmount' : 'depositedAmount';

        return [
            'errorCode' => '0',
            'orderStatus' => $status,
            'amount' => self::AMOUNT,
            'currency' => '643',
            'paymentAmountInfo' => [$key => $amount],
        ];
    }

    /**
     * @param array<string, mixed> $body
     */
    private function assertBank(string $expected, array $body, bool $twoStage = false): void
    {
        $result = BankCheck::bankState($body, self::AMOUNT, $twoStage);
        $this->assertSame($expected, $result['state'], $result['reason']);
    }

    private function decision(int $orderCost, int $orderStatus, bool $otherSettled = false): string
    {
        return BankCheck::orderDecision(
            self::AMOUNT,
            $orderCost,
            $orderStatus,
            self::PAYABLE,
            self::STATUS_PAID,
            $otherSettled
        );
    }
}
