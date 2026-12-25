<?php

namespace MsAlfaBank\Tests\Db;

use modX;
use msAlfaBankPayment;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Пустые таблицы перед каждым тестом и запросы для проверок.
 */
abstract class DbTestCase extends TestCase
{
    /** @var modX */
    protected $modx;
    /** @var DbService */
    protected $service;

    protected function setUp(): void
    {
        $this->modx = DbFixture::modx();
        DbFixture::reset($this->modx);
        DbFixture::createPaymentsTable($this->modx);
        $this->service = new DbService($this->modx);
    }

    /**
     * Попытка оплаты прямо в таблице.
     *
     * @param array<string, mixed> $fields
     */
    protected function insertPayment(array $fields = []): msAlfaBankPayment
    {
        $id = (int)$this->value('SELECT COUNT(*) FROM ' . DbFixture::table('msalfabank_payments')) + 1;
        $payment = $this->service->call('savePayment', [
            'order_id' => DbFixture::ORDER,
            'md_order' => sprintf('00000000-0000-0000-0000-%012d', $id),
            'order_number' => $id === 1 ? 'BS2612-1' : "BS2612-1/{$id}",
            'amount' => DbFixture::AMOUNT,
            'form_url' => "https://alfa.test/form/{$id}",
        ]);
        $this->assertInstanceOf(msAlfaBankPayment::class, $payment);
        if ($fields) {
            $sets = implode(', ', array_map(static function (string $field): string {
                return "`{$field}` = ?";
            }, array_keys($fields)));
            $stmt = $this->modx->prepare(
                'UPDATE ' . DbFixture::table('msalfabank_payments') . " SET {$sets} WHERE id = ?"
            );
            $this->assertTrue($stmt && $stmt->execute([...array_values($fields), (int)$payment->get('id')]));
        }

        return $payment;
    }

    /**
     * @param array<int, mixed> $bind
     * @return mixed
     */
    protected function value(string $sql, array $bind = [])
    {
        $stmt = $this->modx->prepare($sql);
        $this->assertNotFalse($stmt, $sql);
        $this->assertTrue($stmt->execute($bind), $sql . ': ' . implode(' ', $stmt->errorInfo()));

        return $stmt->fetchColumn();
    }

    /**
     * @param array<int, mixed> $bind
     * @return array<int, array<string, mixed>>
     */
    protected function rows(string $sql, array $bind = []): array
    {
        $stmt = $this->modx->prepare($sql);
        $this->assertNotFalse($stmt, $sql);
        $this->assertTrue($stmt->execute($bind), $sql . ': ' . implode(' ', $stmt->errorInfo()));

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Поле попытки в базе.
     *
     * @return mixed
     */
    protected function stored(msAlfaBankPayment $payment, string $field)
    {
        return $this->value(
            "SELECT `{$field}` FROM " . DbFixture::table('msalfabank_payments') . ' WHERE id = ?',
            [(int)$payment->get('id')]
        );
    }
}
