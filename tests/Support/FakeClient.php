<?php

namespace MsAlfaBank\Tests\Support;

use modX;
use MsAlfaBank\Client;

/**
 * Шлюз банка в тестах: ответы задаются по методу, запросы записываются.
 * Метод без ответа — банк не ответил (ошибка curl).
 */
class FakeClient extends Client
{
    /** @var array<string, array<int, array<string, mixed>>> очередь ответов по методу; последний повторяется */
    public $answers = [];
    /** @var array<int, array{method: string, params: array<string, mixed>}> */
    public $requests = [];

    public function __construct()
    {
        parent::__construct(new modX(), 'https://alfa.test/payment/rest/', 'login', 'password');
    }

    /**
     * @param array<string, mixed> $body
     */
    public function answer(string $method, array $body): self
    {
        $this->answers[$method][] = $body;

        return $this;
    }

    /**
     * @param array<string, mixed> $params
     * @return array{ok: bool, httpCode: int, body: array<string, mixed>, error: string}
     */
    public function request(string $method, array $params): array
    {
        $this->requests[] = ['method' => $method, 'params' => $params];
        if (empty($this->answers[$method])) {
            return ['ok' => false, 'httpCode' => 0, 'body' => [], 'error' => 'curl: timeout'];
        }
        $body = count($this->answers[$method]) > 1 ? array_shift($this->answers[$method]) : $this->answers[$method][0];
        $error = !empty($body['errorCode']) ? $body['errorCode'] . ': ' . ($body['errorMessage'] ?? '') : '';

        return ['ok' => $error === '', 'httpCode' => 200, 'body' => $body, 'error' => $error];
    }

    /**
     * Сколько раз вызван метод банка.
     */
    public function calls(string $method): int
    {
        return count(array_filter($this->requests, static function (array $request) use ($method): bool {
            return $request['method'] === $method;
        }));
    }
}
