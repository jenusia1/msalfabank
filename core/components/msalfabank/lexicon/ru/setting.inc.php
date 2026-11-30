<?php

$_lang['area_msalfabank_connection'] = 'Подключение';
$_lang['area_msalfabank_payment'] = 'Оплата';
$_lang['area_msalfabank_notification'] = 'Уведомления';
$_lang['area_msalfabank_receipt'] = 'Чек через кассу банка';
$_lang['area_msalfabank_debug'] = 'Отладка';
$_lang['area_msalfabank_extension'] = 'Расширение';

$_lang['setting_msalfabank_service_class'] = 'Класс сервиса';
$_lang['setting_msalfabank_service_class_desc'] = 'MsAlfaBank\Service или его наследник с логикой сайта '
    . '(полное имя класса с пространством имён).';
$_lang['setting_msalfabank_service_file'] = 'Файл класса сервиса';
$_lang['setting_msalfabank_service_file_desc'] = 'Путь к файлу наследника; можно {core_path}, {base_path}, '
    . '{assets_path}. Пусто — класс загружает автозагрузчик.';

$_lang['setting_msalfabank_login'] = 'Логин API';
$_lang['setting_msalfabank_login_desc'] = 'Логин мерчанта с окончанием -api. '
    . 'Для тестовой среды — тестовый логин.';
$_lang['setting_msalfabank_password'] = 'Пароль API';
$_lang['setting_msalfabank_password_desc'] = 'Пароль логина -api.';
$_lang['setting_msalfabank_gateway_url'] = 'Адрес шлюза';
$_lang['setting_msalfabank_gateway_url_desc'] = 'REST шлюза. '
    . 'Прод: r-логин — https://payment.alfabank.ru/payment/rest/, '
    . 'логин без префикса — https://pay.alfabank.ru/payment/rest/. '
    . 'Тест — https://alfa.rbsuat.com/payment/rest/.';

$_lang['setting_msalfabank_two_stage'] = 'Двухстадийная оплата';
$_lang['setting_msalfabank_two_stage_desc'] = 'Холд суммы с последующим списанием (registerPreAuth.do). '
    . 'Должна быть включена банком для мерчанта.';
$_lang['setting_msalfabank_session_timeout'] = 'Время на оплату, секунд';
$_lang['setting_msalfabank_session_timeout_desc'] = 'Сколько живёт ссылка на платёжную страницу банка.';
$_lang['setting_msalfabank_reuse_payment_url'] = 'Повторно открывать прежнюю ссылку';
$_lang['setting_msalfabank_reuse_payment_url_desc'] = 'Выключено — каждый переход к оплате регистрирует '
    . 'заказ в банке заново. Включено — открывается ссылка прошлой попытки, если она жива, сумма та же '
    . 'и банк подтвердил, что заказ ещё не оплачен и не отклонён (лишний запрос к банку).';
$_lang['setting_msalfabank_max_amount'] = 'Максимальная сумма заказа, ₽';
$_lang['setting_msalfabank_max_amount_desc'] = 'Заказ дороже не регистрируется в банке, покупатель видит '
    . 'просьбу выбрать другой способ оплаты. Например, лимит «Подели». 0 — без ограничения.';
$_lang['setting_msalfabank_payable_statuses'] = 'Статусы для оплаты';
$_lang['setting_msalfabank_payable_statuses_desc'] = 'ID статусов заказа через запятую, '
    . 'в которых заказ можно оплатить.';
$_lang['setting_msalfabank_page_success'] = 'Страница успешной оплаты';
$_lang['setting_msalfabank_page_success_desc'] = 'ID ресурса; к адресу добавляется ?msorder=ID заказа. '
    . 'Пусто — главная.';
$_lang['setting_msalfabank_page_fail'] = 'Страница неуспешной оплаты';
$_lang['setting_msalfabank_page_fail_desc'] = 'ID ресурса; к адресу добавляется ?msorder=ID заказа. '
    . 'Пусто — главная.';

$_lang['setting_msalfabank_dynamic_callback'] = 'Адрес уведомлений в заказе';
$_lang['setting_msalfabank_dynamic_callback_desc'] = 'Передавать адрес notification.php в каждом заказе '
    . '(dynamicCallbackUrl). Требует у мерчанта тип callback «Динамический». '
    . 'Выключено — адрес задаёт банк в ЛК.';
$_lang['setting_msalfabank_callback_secret'] = 'Ключ подписи уведомлений (HMAC)';
$_lang['setting_msalfabank_callback_secret_desc'] = 'Симметричный ключ контрольной суммы callback, '
    . 'выдаёт поддержка банка. Без ключа подписи (этого или открытого RSA) '
    . 'уведомления статус заказа не меняют.';
$_lang['setting_msalfabank_callback_public_key'] = 'Открытый ключ подписи уведомлений (RSA)';
$_lang['setting_msalfabank_callback_public_key_desc'] = 'PEM открытого ключа, если банк подписывает '
    . 'уведомления асимметрично. Используется, когда ключ HMAC пуст.';
$_lang['setting_msalfabank_status_paid'] = 'Статус после оплаты';
$_lang['setting_msalfabank_status_paid_desc'] = 'ID статуса заказа после успешной оплаты '
    . '(или холда при двухстадийной).';
$_lang['setting_msalfabank_status_canceled'] = 'Статус после отмены оплаты';
$_lang['setting_msalfabank_status_canceled_desc'] = 'ID статуса заказа после отмены оплаты банком '
    . '(reversed). Пусто — статус не меняется.';

$_lang['setting_msalfabank_send_cart'] = 'Передавать корзину';
$_lang['setting_msalfabank_send_cart_desc'] = 'Корзина для чека кассы, подключённой в ЛК банка. '
    . 'Не включать, если чек отправляет сайт: будет два чека.';
$_lang['setting_msalfabank_tax_system'] = 'Система налогообложения';
$_lang['setting_msalfabank_tax_system_desc'] = '0 — общая, 1 — УСН доход, 2 — УСН доход минус расход, '
    . '3 — ЕНВД, 4 — ЕСХН, 5 — патент.';
$_lang['setting_msalfabank_vat'] = 'Ставка НДС';
$_lang['setting_msalfabank_vat_desc'] = 'Код taxType банка: 0 — без НДС, 1 — 0%, 2 — 10%, 4 — 10/110, '
    . '6 — 20%, 7 — 20/120, 10 — 5%, 11 — 5/105, 12 — 7%, 13 — 7/107, 14 — 22%, 15 — 22/122.';
$_lang['setting_msalfabank_payment_method'] = 'Способ расчёта';
$_lang['setting_msalfabank_payment_method_desc'] = '1 — полная предоплата, 2 — частичная предоплата, '
    . '3 — аванс, 4 — полный расчёт.';
$_lang['setting_msalfabank_payment_object'] = 'Предмет расчёта товаров';
$_lang['setting_msalfabank_payment_object_desc'] = '1 — товар, 2 — подакцизный товар, 3 — работа, '
    . '4 — услуга. Доставка всегда передаётся услугой.';
$_lang['setting_msalfabank_measure'] = 'Мера количества';
$_lang['setting_msalfabank_measure_desc'] = 'ФФД 1.2 — код меры (0 — штуки), ФФД 1.05 — текст («шт»).';

$_lang['setting_msalfabank_debug'] = 'Подробный лог';
$_lang['setting_msalfabank_debug_desc'] = 'Писать в лог MODX запросы к банку (без пароля) '
    . 'и обработку уведомлений.';
