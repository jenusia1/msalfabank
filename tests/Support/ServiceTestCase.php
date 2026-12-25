<?php

namespace MsAlfaBank\Tests\Support;

use modX;
use msAlfaBankPayment;
use MsAlfaBank\BankCheck;
use MsAlfaBank\Service;
use PHPUnit\Framework\TestCase;

/**
 * Общее для тестов сервиса: заказ на 6 300 ₽ в статусе «новый», банк без ответов,
 * подписанные уведомления и проверки журнала.
 */
abstract class ServiceTestCase extends TestCase
{
    protected const SECRET = 'test-secret';
    protected const ORDER = 1;
    /** 6 300,00 ₽ */
    protected const COST = 6300.0;
    protected const AMOUNT = 630000;
    protected const STATUS_NEW = 1;
    protected const STATUS_PAID = 2;
    protected const STATUS_WORK = 3;
    protected const STATUS_CANCELED = 4;

    /** @var modX */
    protected $modx;
    /** @var FakeClient */
    protected $bank;
    /** @var TestService */
    protected $service;

    protected function setUp(): void
    {
        $this->modx = new modX();
        $this->modx->settings = [
            'msalfabank_callback_secret' => self::SECRET,
            'msalfabank_payable_statuses' => '1,14,20',
            'msalfabank_status_paid' => self::STATUS_PAID,
            'msalfabank_status_canceled' => self::STATUS_CANCELED,
        ];
        $this->bank = new FakeClient();
        $this->service = new TestService($this->modx, $this->bank);
        $this->service->addOrder(self::ORDER, self::STATUS_NEW, self::COST);
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected function registered(array $fields = []): msAlfaBankPayment
    {
        $id = count($this->service->payments) + 1;

        return $this->service->addPayment($fields + [
            'order_id' => self::ORDER,
            'amount' => self::AMOUNT,
            'order_number' => $id === 1 ? 'BS2612-1' : "BS2612-1/{$id}",
        ]);
    }

    /**
     * @param array<string, mixed> $fields
     */
    protected function paid(array $fields = []): msAlfaBankPayment
    {
        return $this->registered($fields + ['status' => Service::STATUS_PAID, 'settled' => BankCheck::ORDER_SET_PAID]);
    }

    protected function bankSays(int $status, int $amount, string $currency = '643', ?int $refunded = null): void
    {
        $info = [$status === 1 ? 'approvedAmount' : 'depositedAmount' => $amount];
        if ($refunded !== null) {
            $info['refundedAmount'] = $refunded;
        }
        $this->bank->answer('getOrderStatusExtended.do', [
            'errorCode' => '0',
            'orderStatus' => $status,
            'amount' => self::AMOUNT,
            'currency' => $currency,
            'paymentAmountInfo' => $info,
        ]);
    }

    protected function notify(msAlfaBankPayment $payment, string $operation = 'deposited'): bool
    {
        return $this->service->handleNotification($this->params($payment, $operation));
    }

    /**
     * @return array<string, string>
     */
    protected function params(msAlfaBankPayment $payment, string $operation, string $status = '1'): array
    {
        $params = [
            'mdOrder' => (string)$payment->get('md_order'),
            'orderNumber' => (string)$payment->get('order_number'),
            'operation' => $operation,
            'status' => $status,
        ];
        $params['checksum'] = $this->checksum($params);

        return $params;
    }

    /**
     * @param array<string, string> $params
     */
    protected function checksum(array $params): string
    {
        unset($params['checksum']);
        ksort($params, SORT_STRING);
        $data = '';
        foreach ($params as $name => $value) {
            $data .= $name . ';' . $value . ';';
        }

        return strtoupper(hash_hmac('sha256', $data, self::SECRET));
    }

    protected function setOrderStatus(int $status): void
    {
        $this->service->orders[self::ORDER]->set('status', $status);
    }

    protected function orderStatus(): int
    {
        return (int)$this->service->orders[self::ORDER]->get('status');
    }

    /**
     * @return array{ok: bool, url: string, error: string}
     */
    protected function paymentUrl(): array
    {
        return $this->service->getPaymentUrl($this->service->orders[self::ORDER]);
    }

    /**
     * Параметры последнего запроса к методу банка.
     *
     * @return array<string, mixed>
     */
    protected function lastRequest(string $method): array
    {
        $requests = array_filter($this->bank->requests, static function (array $request) use ($method): bool {
            return $request['method'] === $method;
        });
        $last = end($requests);
        $this->assertNotFalse($last, "запроса {$method} не было");

        return $last['params'];
    }

    protected function assertLogged(string $fragment): void
    {
        foreach ($this->modx->logs as $line) {
            if (strpos($line, $fragment) !== false) {
                $this->addToAssertionCount(1);
                return;
            }
        }
        $this->fail("в журнале нет «{$fragment}»:\n" . implode("\n", $this->modx->logs));
    }

    /** Сколько записей журнала содержат фрагмент: повтор операции не должен писать второй раз */
    protected function assertLoggedTimes(int $times, string $fragment): void
    {
        $found = array_filter($this->modx->logs, static function (string $line) use ($fragment): bool {
            return strpos($line, $fragment) !== false;
        });
        $this->assertCount($times, $found, "«{$fragment}» в журнале:\n" . implode("\n", $this->modx->logs));
    }

    protected function assertNotLogged(string $fragment): void
    {
        foreach ($this->modx->logs as $line) {
            $this->assertStringNotContainsString($fragment, $line);
        }
        $this->addToAssertionCount(1);
    }
}
