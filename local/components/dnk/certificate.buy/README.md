# Компонент `dnk:certificate.buy`

Покупка подарочных сертификатов: список номиналов, количество, доставка/оплата, создание заявки в инфоблоке.

Путь: `local/components/dnk/certificate.buy/`.

## Инфоблоки и `.env`

ID инфоблоков задаются **только** в `.env` / [`constants.php`](../../../php_interface/include/constants.php) — через параметры `IncludeComponent` не передаются:

| Константа | Назначение |
|-----------|------------|
| `DNK_CERTIFICATE_CATALOG_IBLOCK_ID` | Номинальные сертификаты (`NOMINAL`, `DETAIL_PICTURE`) |
| `DNK_CERTIFICATE_REQUEST_IBLOCK_ID` | Заявки (`dnk_certificate_requests`) |
| `DNK_PICKUP_STORES_IBLOCK_ID` | Точки самовывоза (`ADDRESS`, `PHONE`, `SCHEDULE`, `MAP`) |
| `DNK_CERTIFICATE_REQUEST_MAIL_TEMPLATE_ID` | ID почтового шаблона события `CUSTOM_MAIL` |

В свойстве `DELIVERY` инфоблока заявок должно быть значение списка с XML_ID `pickup` («Самовывоз»). Для новых установок его создаёт install-скрипт; на существующем стенде — вручную в админке или повторным запуском скрипта.

## Установка инфоблока заявок

Только **CLI** (`local/tools/` закрыт от HTTP через `.htaccess`):

```bash
php local/tools/install_certificate_requests_iblock.php
# или с явным ID каталога сертификатов:
php local/tools/install_certificate_requests_iblock.php <CERT_IBLOCK_ID>
```

Без аргумента берётся `DNK_CERTIFICATE_CATALOG_IBLOCK_ID` из `.env`. По выводу скрипта добавьте `DNK_CERTIFICATE_REQUEST_IBLOCK_ID` в `.env`.

Для создания заявок от гостей выдайте нужной группе право **добавления элементов** в ИБ заявок.

## Подключение

```php
$APPLICATION->IncludeComponent('dnk:certificate.buy', '', [], false);
```

Дополнительный параметр — только **время кеширования списка** (`CACHE_TIME`, по умолчанию `3600`), через настройку компонента или массив `IncludeComponent`.

## Почтовое уведомление

После успешной заявки в очередь ставится `Bitrix\Main\Mail\Event::send` с `EVENT_NAME = CUSTOM_MAIL` и шаблоном `DNK_CERTIFICATE_REQUEST_MAIL_TEMPLATE_ID`. У шаблона должна быть привязка к сайту. Параметры письма: `#IBLOCK_ID#`, `#ID#`, `#DETAIL_INFO#`.

## Статусы заявок

Свойство списка `STATUS` в ИБ заявок:

| XML_ID | Подпись |
|--------|---------|
| `accepted` | Принят (по умолчанию) |
| `in_progress` | В обработке |
| `ready` | Готов |

На **новой** установке свойство создаётся `install_certificate_requests_iblock.php`. На **существующем** стенде повторно запустите тот же скрипт из CLI — добавится `STATUS`, для старых элементов проставится «Принят».

При оформлении заявки компонент записывает статус «Принят». Смена статуса — в админке Bitrix. Личный кабинет: `{SEF_FOLDER ЛК}/certificate_requests/` (шаблон `certificate_requests.php`, компонент `dnk:certificate.request.list`) — только просмотр. Ссылка также на странице «Персональные данные».
