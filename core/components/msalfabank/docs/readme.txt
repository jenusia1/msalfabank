msAlfaBank — интернет-эквайринг Альфа-Банка для miniShop2

Покупатель после оформления заказа уходит на платёжную страницу банка. Набор способов оплаты
на ней (карта, СБП, «Подели», Alfa Pay) задаётся в личном кабинете банка: «Конструктор
платёжной страницы» → «Платёжные методы». Статус заказа меняет callback-уведомление банка.

Требования
- MODX 2.8, PHP 7.4+, miniShop2 2.9 (установить до msAlfaBank).
- Корневой сертификат УЦ Минцифры в системном хранилище сервера: им подписаны шлюзы банка.
- HTTPS сайта с сертификатом доверенного УЦ: банк не шлёт уведомления на самоподписанный.

Подключение
1. Установить пакет. Он создаёт настройки msalfabank_*, таблицу msalfabank_payments
   и регистрирует обработчик оплаты в miniShop2.
2. Настройки (пространство имён msalfabank): логин -api, пароль, адрес шлюза
   (тест — https://alfa.rbsuat.com/payment/rest/; прод r-логина — https://payment.alfabank.ru/payment/rest/,
   логина без префикса — https://pay.alfabank.ru/payment/rest/), страницы успешной и неуспешной оплаты.
3. Способ оплаты miniShop2: класс-обработчик msAlfaBankPaymentHandler, привязка к доставкам.
4. Письмо в acquiring@alfabank.ru: включить callback-уведомления с контрольной суммой
   (операции deposited, approved, reversed, refunded, declinedByTimeout), адрес
   https://<сайт>/assets/components/msalfabank/notification.php, выдать ключ подписи.
   Ключ — в msalfabank_callback_secret (HMAC) или msalfabank_callback_public_key (RSA).
   Без ключа уведомления статус заказа не меняют.

Чек
По умолчанию корзина в банк не передаётся: чек отправляет сайт. Если чек пробивает касса,
подключённая в личном кабинете банка, — включить msalfabank_send_cart и заполнить настройки чека.

Возврат, отмена, списание холда
Методы сервиса для кода сайта:
  require_once MODX_CORE_PATH . 'components/msalfabank/vendor/autoload.php';
  $msAlfaBank = MsAlfaBank\Service::getInstance($modx);
  $msAlfaBank->refund($order, $amountKopecks, $refundItems);
  $msAlfaBank->reverse($order);
  $msAlfaBank->deposit($order, $amountKopecks);
Каждый возвращает ['ok' => bool, 'error' => string]. getInstance() учитывает свой класс сайта.

Расширение
1. Свой класс сервиса: наследник MsAlfaBank\Service. Настройки: msalfabank_service_class —
   полное имя класса, msalfabank_service_file — путь к его файлу (пусто, если класс
   загружает автозагрузчик сайта). Методы protected: makeOrderNumber, getRegisterParams,
   getReturnUrl, getOrderBundle, makeCartItem, getCustomerDetails, markPaid, markReversed,
   changeStatus и др. Пример — файл {core_path}components/mysite/alfabank.php:
     class MySiteAlfaBank extends \MsAlfaBank\Service
     {
         protected function getReturnUrl(msOrder $order, string $pageSetting): string { ... }
     }
   Автозагрузчик msAlfaBank к этому моменту уже подключён: файл наследника загружает
   MsAlfaBank\Service::getInstance().
2. Свой обработчик оплаты: наследник msAlfaBankPaymentHandler, зарегистрировать
   $miniShop2->addService('payment', 'MyHandler', '<путь к файлу>') и указать у способа оплаты.
3. События (плагины):
   - msAlfaBankOnBeforeRegister — перед регистрацией заказа в банке. Параметры: order (msOrder),
     params (запрос register.do). Изменить запрос: $modx->event->returnedValues['params'] = $params;
     запретить оплату: $modx->event->output('Текст для покупателя');
   - msAlfaBankOnPaymentStatus — после смены статуса оплаты и статуса заказа. Параметры:
     payment (msAlfaBankPayment), order (msOrder), status (paid, reversed, refunded, declined).

«Подели»
Кнопка «Подели» появляется на платёжной странице банка, если сервис подключён к мерчанту.
По требованию банка сначала подключается обычный эквайринг и проводится одна реальная оплата,
после этого в «Конструкторе платёжной страницы» можно оставить только «Подели».
Тестовой среды для «Подели» у банка нет.
