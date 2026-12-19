<?php

$dnkEnvPath = dirname(__DIR__, 3) . '/.env';
if (is_file($dnkEnvPath) && is_readable($dnkEnvPath)) {
    $dnkEnvValues = [];
    $dnkEnvLines = file($dnkEnvPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

    if (is_array($dnkEnvLines)) {
        foreach ($dnkEnvLines as $dnkEnvLine) {
            $dnkEnvLine = trim($dnkEnvLine);

            if ($dnkEnvLine === '' || $dnkEnvLine[0] === '#' || $dnkEnvLine[0] === ';') {
                continue;
            }

            $dnkEnvEqualsPosition = strpos($dnkEnvLine, '=');
            if ($dnkEnvEqualsPosition === false) {
                continue;
            }

            $dnkEnvName = trim(substr($dnkEnvLine, 0, $dnkEnvEqualsPosition));
            if ($dnkEnvName === '') {
                continue;
            }

            $dnkEnvValue = trim(substr($dnkEnvLine, $dnkEnvEqualsPosition + 1));
            $dnkEnvQuote = $dnkEnvValue[0] ?? '';

            if (
                $dnkEnvQuote !== ''
                && ($dnkEnvQuote === '"' || $dnkEnvQuote === "'")
                && substr($dnkEnvValue, -1) === $dnkEnvQuote
            ) {
                $dnkEnvValue = substr($dnkEnvValue, 1, -1);
            }

            $dnkEnvValues[$dnkEnvName] = $dnkEnvValue;
        }

        foreach ($dnkEnvValues as $dnkEnvName => $dnkEnvValue) {
            $_ENV[$dnkEnvName] = $dnkEnvValue;
            $_SERVER[$dnkEnvName] = $dnkEnvValue;
            putenv($dnkEnvName . '=' . $dnkEnvValue);
        }
    }
}

$dnkEnv = static function (string $name): string {
    $value = getenv($name);

    if ($value !== false) {
        return $value;
    }

    if (array_key_exists($name, $_ENV)) {
        return (string)$_ENV[$name];
    }

    if (array_key_exists($name, $_SERVER)) {
        return (string)$_SERVER[$name];
    }

    throw new RuntimeException(sprintf('Required environment variable "%s" is not set.', $name));
};

$dnkEnvInt = static function (string $name) use ($dnkEnv): int {
    $value = trim($dnkEnv($name));

    if ($value === '' || filter_var($value, FILTER_VALIDATE_INT) === false) {
        throw new RuntimeException(sprintf('Required environment variable "%s" must be an integer.', $name));
    }

    return (int)$value;
};

$dnkEnvIntList = static function (string $name) use ($dnkEnv): array {
    $parts = preg_split('/\s*,\s*/', trim($dnkEnv($name))) ?: [];
    $ids = [];
    foreach ($parts as $part) {
        if ($part === '' || filter_var($part, FILTER_VALIDATE_INT) === false || (int) $part <= 0) {
            throw new RuntimeException(sprintf(
                'Required environment variable "%s" must be a comma-separated list of positive integers.',
                $name
            ));
        }
        $ids[(int) $part] = (int) $part;
    }

    return array_values($ids);
};

$dnkEnvDefault = static function (string $name, string $default) use ($dnkEnv): string {
    try {
        $value = $dnkEnv($name);
    } catch (RuntimeException $e) {
        return $default;
    }

    return trim($value) !== '' ? $value : $default;
};

define('DNK_CATALOG_IBLOCK_ID', $dnkEnvInt('DNK_CATALOG_IBLOCK_ID'));

/** Инфоблок оттенков (свотчи SKU, dnk:sku.list / IMSHOP groupIdLinks). */
define('DNK_SHADES_IBLOCK_ID', (int) $dnkEnvDefault('DNK_SHADES_IBLOCK_ID', '47'));

/** Инфоблок узкого промо-баннера в шапке (CODE dnk_header_promo). */
define('DNK_HEADER_PROMO_IBLOCK_ID', $dnkEnvInt('DNK_HEADER_PROMO_IBLOCK_ID'));

/** Заявки на покупку подарочных сертификатов (CODE dnk_certificate_requests). */
define('DNK_CERTIFICATE_REQUEST_IBLOCK_ID', $dnkEnvInt('DNK_CERTIFICATE_REQUEST_IBLOCK_ID'));

/** Инфоблок номинальных сертификатов (DETAIL_PICTURE, свойство NOMINAL). */
define('DNK_CERTIFICATE_CATALOG_IBLOCK_ID', $dnkEnvInt('DNK_CERTIFICATE_CATALOG_IBLOCK_ID'));

/** Инфоблок точек самовывоза (магазины: ADDRESS, PHONE, SCHEDULE, MAP). */
define('DNK_PICKUP_STORES_IBLOCK_ID', $dnkEnvInt('DNK_PICKUP_STORES_IBLOCK_ID'));

/** Инфоблок бенефитов (CODE dnk_benefits). 0, пока ID не записан в .env. */
define('DNK_BENEFITS_IBLOCK_ID', (int) $dnkEnvDefault('DNK_BENEFITS_IBLOCK_ID', '0'));

/** Id служб самовывоза в чекауте, через запятую. */
define('DNK_PICKUP_DELIVERY_IDS', $dnkEnvIntList('DNK_PICKUP_DELIVERY_IDS'));

/** Id служб ПВЗ Белпочты для IMSHOP, через запятую. */
define('DNK_BELPOST_DELIVERY_IDS', $dnkEnvIntList('DNK_BELPOST_DELIVERY_IDS'));

/** Id служб ПВЗ Европочты для IMSHOP, через запятую. */
define('DNK_EUROPOST_DELIVERY_IDS', $dnkEnvIntList('DNK_EUROPOST_DELIVERY_IDS'));

/** ID почтового шаблона (событие CUSTOM_MAIL): уведомление менеджера о новой заявке на сертификаты. */
define('DNK_CERTIFICATE_REQUEST_MAIL_TEMPLATE_ID', $dnkEnvInt('DNK_CERTIFICATE_REQUEST_MAIL_TEMPLATE_ID'));

/** ID почтового шаблона (событие CUSTOM_MAIL): запрос пользователя на смену дня рождения. */
define('DNK_BIRTHDAY_CHANGE_REQUEST_MAIL_TEMPLATE_ID', $dnkEnvInt('DNK_BIRTHDAY_CHANGE_REQUEST_MAIL_TEMPLATE_ID'));

/** URL (GET): полный список данных по бонусам. */
define('DNK_BONUS_ENDPOINT', $dnkEnv('DNK_BONUS_ENDPOINT'));

/** URL для POST JSON заказа; пустая строка — отправка отключена (задачи остаются в очереди). */
define('DNK_ORDER_EXPORT_ENDPOINT', $dnkEnv('DNK_ORDER_EXPORT_ENDPOINT'));

/** Логин для авторизации на сервере */
define('DNK_ORDER_EXPORT_LOGIN', $dnkEnv('DNK_ORDER_EXPORT_LOGIN'));

/** Пароль для авторизации на сервере */
define('DNK_ORDER_EXPORT_PASSWORD', $dnkEnv('DNK_ORDER_EXPORT_PASSWORD'));

/** Сколько записей обрабатывать за один запуск агента. */
define('DNK_ORDER_EXPORT_QUEUE_BATCH', $dnkEnvInt('DNK_ORDER_EXPORT_QUEUE_BATCH'));

/** После стольких неудачных попыток статус E. */
define('DNK_ORDER_EXPORT_MAX_ATTEMPTS', $dnkEnvInt('DNK_ORDER_EXPORT_MAX_ATTEMPTS'));

/** Интервал агента в секундах (при PERIOD=Y). */
define('DNK_ORDER_EXPORT_AGENT_INTERVAL', $dnkEnvInt('DNK_ORDER_EXPORT_AGENT_INTERVAL'));

/** Сколько задач очереди бонусов по телефону за один запуск агента. */
define('DNK_BONUS_BALANCE_QUEUE_BATCH', $dnkEnvInt('DNK_BONUS_BALANCE_QUEUE_BATCH'));

/** После стольких неудачных попыток статус E. */
define('DNK_BONUS_BALANCE_QUEUE_MAX_ATTEMPTS', $dnkEnvInt('DNK_BONUS_BALANCE_QUEUE_MAX_ATTEMPTS'));

/** Интервал агента очереди бонусов (секунды, для регистрации в админке). */
define('DNK_BONUS_BALANCE_AGENT_INTERVAL', $dnkEnvInt('DNK_BONUS_BALANCE_AGENT_INTERVAL'));

/** Срок жизни начислений при импорте бонусов (лет). */
define('DNK_BONUS_IMPORT_ACTIVE_YEARS', $dnkEnvInt('DNK_BONUS_IMPORT_ACTIVE_YEARS'));

/** Код бонусной программы в ответе импорта (поле БонуснаяПрограммаЛояльности). */
define('DNK_BONUS_IMPORT_PROGRAM_CODE', $dnkEnv('DNK_BONUS_IMPORT_PROGRAM_CODE'));

/** Ключ JSON: бонусная программа лояльности. */
define('DNK_BONUS_JSON_KEY_PROGRAM', $dnkEnv('DNK_BONUS_JSON_KEY_PROGRAM'));

/** Ключ JSON: UUID контрагентов. */
define('DNK_BONUS_JSON_KEY_COUNTERPARTY_UUIDS', $dnkEnv('DNK_BONUS_JSON_KEY_COUNTERPARTY_UUIDS'));

/** Ключ JSON: начисленный остаток бонусов. */
define('DNK_BONUS_JSON_KEY_BALANCE', $dnkEnv('DNK_BONUS_JSON_KEY_BALANCE'));

/** Ключ JSON: номер телефона партнёра (сопоставление при синхронизации по телефону). */
define('DNK_BONUS_JSON_KEY_PARTNER_PHONE', $dnkEnv('DNK_BONUS_JSON_KEY_PARTNER_PHONE'));

/** Ключ JSON: уровень клиента (UF_LEVEL). */
define('DNK_BONUS_JSON_KEY_CLIENT_LEVEL', $dnkEnv('DNK_BONUS_JSON_KEY_CLIENT_LEVEL'));

/** Ключ JSON: сумма для перехода на следующий уровень (UF_NEXT_LEVEL_COST). */
define('DNK_BONUS_JSON_KEY_NEXT_LEVEL_COST', $dnkEnv('DNK_BONUS_JSON_KEY_NEXT_LEVEL_COST'));

/** Ключ JSON: дата ближайшего списания бонусов (UF_BONUS_EXPIRE_DATE). */
define('DNK_BONUS_JSON_KEY_EXPIRE_DATE', $dnkEnvDefault('DNK_BONUS_JSON_KEY_EXPIRE_DATE', 'ДатаСписание'));

/** Ключ JSON: сумма ближайшего списания бонусов (UF_BONUS_EXPIRE_AMOUNT). */
define('DNK_BONUS_JSON_KEY_EXPIRE_AMOUNT', $dnkEnvDefault('DNK_BONUS_JSON_KEY_EXPIRE_AMOUNT', 'БлижайшееСписание'));

/** Каталог JSON-выгрузок остатков бонусов (относительно DOCUMENT_ROOT). */
define('DNK_BONUS_CLIENT_IMPORT_DIR', $dnkEnv('DNK_BONUS_CLIENT_IMPORT_DIR'));

/** Каталог логов импорта бонусов из файлов (относительно DOCUMENT_ROOT). */
define('DNK_BONUS_CLIENT_IMPORT_LOG_DIR', $dnkEnv('DNK_BONUS_CLIENT_IMPORT_LOG_DIR'));

/** URL (POST JSON): регистрация клиента после OnAfterUserRegister; пустая строка — отправка отключена. */
define('DNK_USER_REGISTER_EXPORT_ENDPOINT', $dnkEnv('DNK_USER_REGISTER_EXPORT_ENDPOINT'));

/** Сколько задач очереди регистрации за один запуск агента. */
define('DNK_USER_REGISTER_EXPORT_QUEUE_BATCH', $dnkEnvInt('DNK_USER_REGISTER_EXPORT_QUEUE_BATCH'));

/** После стольких неудачных попыток статус E. */
define('DNK_USER_REGISTER_EXPORT_MAX_ATTEMPTS', $dnkEnvInt('DNK_USER_REGISTER_EXPORT_MAX_ATTEMPTS'));

/** URL (POST JSON): начисление бонусов за отзывы; пустая строка — отправка отключена. */
define('DNK_REVIEW_BONUS_ENDPOINT', $dnkEnvDefault('DNK_REVIEW_BONUS_ENDPOINT', ''));

/** Сколько задач очереди отзывов за один запуск агента. */
define('DNK_REVIEW_BONUS_QUEUE_BATCH', (int)$dnkEnvDefault('DNK_REVIEW_BONUS_QUEUE_BATCH', '10'));

/** После стольких неудачных попыток статус E. */
define('DNK_REVIEW_BONUS_MAX_ATTEMPTS', (int)$dnkEnvDefault('DNK_REVIEW_BONUS_MAX_ATTEMPTS', '5'));

/** Интервал агента очереди отзывов (секунды, для регистрации в админке). */
define('DNK_REVIEW_BONUS_AGENT_INTERVAL', (int)$dnkEnvDefault('DNK_REVIEW_BONUS_AGENT_INTERVAL', '600'));

/** Базовый URL сайта для абсолютных ссылок в product feed (без завершающего /). */
define('DNK_SITE_URL', rtrim($dnkEnv('DNK_SITE_URL'), '/'));

/**
 * IMSHOP Oplati: базовый URL API кассы (без завершающего /).
 * Если все три DNK_IMSHOP_OPLATI_* пусты, ImshopOplatiPayment берёт requestUrl/regnum/password из настроек модуля oplati.paysystem.
 */
define('DNK_IMSHOP_OPLATI_API_URL', rtrim($dnkEnvDefault('DNK_IMSHOP_OPLATI_API_URL', ''), '/'));

/**
 * IMSHOP Oplati: regNum кассы.
 * Если все три DNK_IMSHOP_OPLATI_* пусты, ImshopOplatiPayment берёт значения из настроек модуля oplati.paysystem.
 */
define('DNK_IMSHOP_OPLATI_REG_NUM', $dnkEnvDefault('DNK_IMSHOP_OPLATI_REG_NUM', ''));

/**
 * IMSHOP Oplati: пароль кассы.
 * Если все три DNK_IMSHOP_OPLATI_* пусты, ImshopOplatiPayment берёт значения из настроек модуля oplati.paysystem.
 */
define('DNK_IMSHOP_OPLATI_PASSWORD', $dnkEnvDefault('DNK_IMSHOP_OPLATI_PASSWORD', ''));

/** Заголовок channel в dnk_products_feed.xml. */
define('DNK_PRODUCT_FEED_CHANNEL_TITLE', $dnkEnvDefault('DNK_PRODUCT_FEED_CHANNEL_TITLE', 'DNK.BY'));

/** Интервал агента product feed (секунды, для регистрации в админке). */
define('DNK_PRODUCT_FEED_AGENT_INTERVAL', $dnkEnvInt('DNK_PRODUCT_FEED_AGENT_INTERVAL'));

/** Интервал агента Facebook product feed (секунды, для регистрации в админке). */
define(
    'DNK_FACEBOOK_PRODUCT_FEED_AGENT_INTERVAL',
    (int) $dnkEnvDefault(
        'DNK_FACEBOOK_PRODUCT_FEED_AGENT_INTERVAL',
        (string) DNK_PRODUCT_FEED_AGENT_INTERVAL
    )
);

/** Интервал агента карты магазинов IMSHOP (секунды, для регистрации в админке). */
define('DNK_IMSHOP_STORES_AGENT_INTERVAL', (int) $dnkEnvDefault('DNK_IMSHOP_STORES_AGENT_INTERVAL', '3600'));

/** Интервал агента генерации FEED_PICTURE (секунды, для регистрации в админке). */
define('DNK_FEED_PICTURE_AGENT_INTERVAL', (int)$dnkEnvDefault('DNK_FEED_PICTURE_AGENT_INTERVAL', '60'));

/** Сколько задач FEED_PICTURE обрабатывать за один запуск агента. */
define('DNK_FEED_PICTURE_QUEUE_BATCH', (int)$dnkEnvDefault('DNK_FEED_PICTURE_QUEUE_BATCH', '5'));

/** После стольких неудачных попыток статус E. */
define('DNK_FEED_PICTURE_MAX_ATTEMPTS', (int)$dnkEnvDefault('DNK_FEED_PICTURE_MAX_ATTEMPTS', '5'));

unset(
    $dnkEnvPath,
    $dnkEnvValues,
    $dnkEnvLines,
    $dnkEnvLine,
    $dnkEnvEqualsPosition,
    $dnkEnvName,
    $dnkEnvValue,
    $dnkEnvQuote,
    $dnkEnv,
    $dnkEnvInt
);