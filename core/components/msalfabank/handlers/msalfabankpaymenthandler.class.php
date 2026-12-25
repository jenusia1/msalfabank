<?php

use MsAlfaBank\Service;

if (!class_exists('msPaymentInterface')) {
    require_once MODX_CORE_PATH . 'components/minishop2/model/minishop2/mspaymenthandler.class.php';
}

/**
 * Обработчик оплаты miniShop2: после оформления заказа уводит покупателя на платёжную
 * страницу Альфа-Банка. Статус заказа меняет уведомление банка (assets/.../notification.php).
 * Наследник указывается классом способа оплаты после регистрации в ms2_services.
 *
 * Класс в стиле MODX, а не PSR-4: miniShop2 загружает обработчик по имени класса и пути к файлу.
 */
class msAlfaBankPaymentHandler extends msPaymentHandler implements msPaymentInterface
{
    /**
     * @return array<string, mixed>|string
     */
    public function send(msOrder $order)
    {
        $msAlfaBank = $this->getService();
        if (!$msAlfaBank) {
            return $this->error('msalfabank_err_register');
        }
        $result = $msAlfaBank->getPaymentUrl($order);
        if (!$result['ok']) {
            return $this->error($result['error']);
        }

        return $this->success('', ['redirect' => $result['url']]);
    }

    protected function getService(): ?Service
    {
        $corePath = $this->modx->getOption(
            'msalfabank_core_path',
            null,
            $this->modx->getOption('core_path') . 'components/msalfabank/'
        );
        require_once $corePath . 'vendor/autoload.php';
        $this->modx->lexicon->load('msalfabank:default');

        return Service::getInstance($this->modx);
    }
}
