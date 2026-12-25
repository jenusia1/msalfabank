<?php

namespace MsAlfaBank\Tests\Db;

use MsAlfaBank\BankCheck;
use MsAlfaBank\Service;

/**
 * Одновременные уведомления — отдельные процессы PHP со своими соединениями, как запросы банка
 * к notification.php. Смена статуса заказа идёт 0,3 с: остальные уведомления приходят в это время.
 */
class ParallelNotificationTest extends DbTestCase
{
    /** П8: пять одинаковых уведомлений одновременно — одна смена статуса, одно событие */
    public function testFiveSimultaneousNotificationsSettleOrderOnce(): void
    {
        $payment = $this->insertPayment();

        $results = $this->runWorkers(array_fill(0, 5, $payment));

        $this->assertSame([true, true, true, true, true], array_column($results, 'ok'), $this->describe($results));
        $this->assertSame([['order_id' => '1', 'status' => '2']], $this->orderLog());
        $this->assertSame([['status' => 'paid']], $this->events());
        $this->assertSame(Service::STATUS_PAID, $this->stored($payment, 'status'));
        $this->assertSame(BankCheck::ORDER_SET_PAID, $this->stored($payment, 'settled'));
    }

    /** П9: оплачены две формы, уведомления по обеим одновременно — заказ провела одна, вторая duplicate */
    public function testTwoPaidFormsAtOnceSettleOneAndMarkOtherDuplicate(): void
    {
        $first = $this->insertPayment();
        $second = $this->insertPayment();

        $results = $this->runWorkers([$first, $second, $first, $second]);

        $this->assertSame([true, true, true, true], array_column($results, 'ok'), $this->describe($results));
        $this->assertSame([['order_id' => '1', 'status' => '2']], $this->orderLog());
        $settled = [$this->stored($first, 'settled'), $this->stored($second, 'settled')];
        sort($settled);
        $this->assertSame([BankCheck::ORDER_DUPLICATE, BankCheck::ORDER_SET_PAID], $settled);
        $events = array_column($this->events(), 'status');
        sort($events);
        $this->assertSame([BankCheck::ORDER_DUPLICATE, 'paid'], $events);
    }

    /**
     * @param \msAlfaBankPayment[] $payments по уведомлению на каждый элемент
     * @return array<int, array{ok: bool, logs: string[]}>
     */
    private function runWorkers(array $payments): array
    {
        $startAt = sprintf('%.6F', microtime(true) + 1.0);
        $processes = [];
        foreach ($payments as $i => $payment) {
            $command = [
                PHP_BINARY,
                __DIR__ . '/worker.php',
                (string)$payment->get('md_order'),
                (string)$payment->get('order_number'),
                $startAt,
            ];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $this->assertIsResource($process);
            $processes[$i] = [$process, $pipes];
        }

        $results = [];
        foreach ($processes as $i => [$process, $pipes]) {
            $out = (string)stream_get_contents($pipes[1]);
            $err = (string)stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
            $result = json_decode($out, true);
            $this->assertIsArray($result, "процесс {$i}, код {$code}: {$out} {$err}");
            $this->assertIsBool($result['ok'] ?? null, "процесс {$i}: {$out}");
            $results[$i] = ['ok' => $result['ok'], 'logs' => array_map('strval', (array)($result['logs'] ?? []))];
        }

        return $results;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function orderLog(): array
    {
        return $this->rows('SELECT order_id, status FROM ' . DbFixture::table('test_order_log') . ' ORDER BY id');
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function events(): array
    {
        return $this->rows(
            'SELECT status FROM ' . DbFixture::table('test_events')
            . " WHERE name = 'msAlfaBankOnPaymentStatus' ORDER BY id"
        );
    }

    /**
     * @param array<int, array{ok: bool, logs: string[]}> $results
     */
    private function describe(array $results): string
    {
        return json_encode($results, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '';
    }
}
