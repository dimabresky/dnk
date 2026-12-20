# DNK.BY — интернет-магазин косметики

Проект на **1С-Битрикс: Управление сайтом** (редакция «Интернет-магазин», ядро **≥ 26.150.0**) с шаблоном Аспро «Премьер».

Инструкции для ИИ-агентов (структура репозитория, модули, Git/релиз, security): [`AGENTS.md`](AGENTS.md).

## Назначение

Продажа косметики: каталог, корзина, заказы, бонусная программа, интеграции (IMSHOP, оплаты, фиды, обмен с учётными системами).

## Стек (кратко)

- **Bitrix Framework** — модули, события, компоненты.
- Кастомная логика — в `local/` (php_interface, модули, компоненты, tools, ajax, imshop).
- Общие хелперы — `local/php_interface/include/classes/Utils.php`.
- Бонусы — модуль `aspro.bonus` **только на сервере** (не в git); см. [`local/BONUSES.md`](local/BONUSES.md).
- Стикеры HIT (NEW) — [`local/modules/dnk.stickers`](local/modules/dnk.stickers/README.md).

Полная таблица путей, модулей, компонентов `dnk:*` и маршрутов IMSHOP — в [`AGENTS.md`](AGENTS.md).

## Развёртывание

1. Установить Битрикс по [документации](https://dev.1c-bitrix.ru/).
2. Восстановить `bitrix/php_interface/dbconn.php` и `bitrix/.settings.php` (секреты не коммитить).
3. Создать `.env` в корне сайта по таблице ниже; константы читаются из [`local/php_interface/include/constants.php`](local/php_interface/include/constants.php).
4. Инициализировать submodules:

```bash
git submodule update --init --recursive
```

5. **Сертификаты:** задать `DNK_CERTIFICATE_CATALOG_IBLOCK_ID`, установить ИБ заявок **только из CLI**:

```bash
php local/tools/install_certificate_requests_iblock.php
# или: php local/tools/install_certificate_requests_iblock.php <CERT_IBLOCK_ID>
```

`local/tools/` закрыт от HTTP (`Require all denied`). Добавить `DNK_CERTIFICATE_REQUEST_IBLOCK_ID` по выводу скрипта. Для заявок от гостей выдать группе право добавления элементов в ИБ заявок. Подробнее: [`local/components/dnk/certificate.buy/README.md`](local/components/dnk/certificate.buy/README.md).

6. **Бонусы:** каталоги импорта/логов и JSON-ключи — в таблице `.env` и в [`local/BONUSES.md`](local/BONUSES.md). User fields: `php local/tools/install_bonus_user_fields.php`.
7. Каталог `upload/` и кэши ядра обычно не в репозитории — см. `.gitignore`.

## Git и деплой (кратко)

- Фичи: ветка от `dev` → PR в **`dev`** (не коммитить напрямую в `dev`/`master`). Conventional Commits (EN).
- Продакшен: только по явной команде — PR `dev` → `master` (`chore(release): …`). Merge в `master` запускает [`.github/workflows/deploy-production.yml`](.github/workflows/deploy-production.yml): `concurrency: production-deploy`, проверка `php -l` по `local/`, затем `rsync -a` **без `--delete`** в `/home/bitrix/www` (исключения: `.git/`, `.github/`, `.cursor/`, `.gitignore`, `.gitmodules`, `AGENTS.md`, `README.md`, `local/BONUSES.md`). Удалённые из репо файлы на проде остаются — чистить вручную.

Полный поток и чеклист — в [`AGENTS.md`](AGENTS.md).

## Переменные окружения (`.env`)

Источник правды: [`local/php_interface/include/constants.php`](local/php_interface/include/constants.php). При добавлении переменной обновляйте и constants, и эту таблицу.

| Переменная | По умолчанию | Обязательна | Назначение |
|------------|--------------|-------------|------------|
| `DNK_CATALOG_IBLOCK_ID` | — | да | ID инфоблока каталога |
| `DNK_SHADES_IBLOCK_ID` | `47` | нет | ИБ оттенков (свотчи SKU / IMSHOP groupIdLinks) |
| `DNK_HEADER_PROMO_IBLOCK_ID` | — | да | ИБ узкого промо-баннера в шапке (`dnk_header_promo`) |
| `DNK_CERTIFICATE_REQUEST_IBLOCK_ID` | — | да | ИБ заявок на сертификаты (`dnk_certificate_requests`) |
| `DNK_CERTIFICATE_CATALOG_IBLOCK_ID` | — | да | ИБ номинальных сертификатов (`NOMINAL`, `DETAIL_PICTURE`) |
| `DNK_PICKUP_STORES_IBLOCK_ID` | — | да | ИБ точек самовывоза (`ADDRESS`, `PHONE`, `SCHEDULE`, `MAP`) |
| `DNK_BENEFITS_IBLOCK_ID` | `0` | нет | ИБ бенефитов (`dnk_benefits`); `0` пока ID не задан |
| `DNK_PICKUP_DELIVERY_IDS` | — | да | Id служб самовывоза в чекауте, через запятую |
| `DNK_CERTIFICATE_REQUEST_MAIL_TEMPLATE_ID` | — | да | ID почтового шаблона (`CUSTOM_MAIL`) — заявка на сертификаты |
| `DNK_BIRTHDAY_CHANGE_REQUEST_MAIL_TEMPLATE_ID` | — | да | ID почтового шаблона (`CUSTOM_MAIL`) — смена дня рождения |
| `DNK_BONUS_ENDPOINT` | — | да | URL (GET) полного списка данных по бонусам |
| `DNK_ORDER_EXPORT_ENDPOINT` | — | да | URL POST JSON заказа; пустая строка — отправка выкл. |
| `DNK_ORDER_EXPORT_LOGIN` | — | да | Логин Basic Auth экспорта заказов |
| `DNK_ORDER_EXPORT_PASSWORD` | — | да | Пароль Basic Auth экспорта заказов |
| `DNK_ORDER_EXPORT_QUEUE_BATCH` | — | да | Размер батча очереди экспорта заказов |
| `DNK_ORDER_EXPORT_MAX_ATTEMPTS` | — | да | Макс. попыток до статуса `E` |
| `DNK_ORDER_EXPORT_AGENT_INTERVAL` | — | да | Интервал агента экспорта заказов (сек.) |
| `DNK_BONUS_BALANCE_QUEUE_BATCH` | — | да | Батч очереди синхронизации бонусов по телефону |
| `DNK_BONUS_BALANCE_QUEUE_MAX_ATTEMPTS` | — | да | Макс. попыток очереди бонусов |
| `DNK_BONUS_BALANCE_AGENT_INTERVAL` | — | да | Интервал агента очереди бонусов (сек.) |
| `DNK_BONUS_IMPORT_ACTIVE_YEARS` | — | да | Срок жизни начислений при импорте (лет) |
| `DNK_BONUS_IMPORT_PROGRAM_CODE` | — | да | Код бонусной программы в JSON-импорте |
| `DNK_BONUS_JSON_KEY_PROGRAM` | — | да | Ключ JSON: бонусная программа |
| `DNK_BONUS_JSON_KEY_COUNTERPARTY_UUIDS` | — | да | Ключ JSON: UUID контрагентов |
| `DNK_BONUS_JSON_KEY_BALANCE` | — | да | Ключ JSON: остаток бонусов |
| `DNK_BONUS_JSON_KEY_PARTNER_PHONE` | — | да | Ключ JSON: телефон партнёра |
| `DNK_BONUS_JSON_KEY_CLIENT_LEVEL` | — | да | Ключ JSON: уровень клиента (`UF_LEVEL`) |
| `DNK_BONUS_JSON_KEY_NEXT_LEVEL_COST` | — | да | Ключ JSON: сумма до следующего уровня |
| `DNK_BONUS_JSON_KEY_EXPIRE_DATE` | `ДатаСписание` | нет | Ключ JSON: дата ближайшего списания |
| `DNK_BONUS_JSON_KEY_EXPIRE_AMOUNT` | `БлижайшееСписание` | нет | Ключ JSON: сумма ближайшего списания |
| `DNK_BONUS_CLIENT_IMPORT_DIR` | — | да | Каталог JSON-выгрузок (отн. `DOCUMENT_ROOT`) |
| `DNK_BONUS_CLIENT_IMPORT_LOG_DIR` | — | да | Каталог логов импорта (отн. `DOCUMENT_ROOT`) |
| `DNK_USER_REGISTER_EXPORT_ENDPOINT` | — | да | URL POST регистрации; пустая строка — выкл. |
| `DNK_USER_REGISTER_EXPORT_QUEUE_BATCH` | — | да | Батч очереди регистрации |
| `DNK_USER_REGISTER_EXPORT_MAX_ATTEMPTS` | — | да | Макс. попыток очереди регистрации |
| `DNK_REVIEW_BONUS_ENDPOINT` | _(пусто)_ | нет | URL POST начисления бонусов за отзывы; пусто — выкл. |
| `DNK_REVIEW_BONUS_QUEUE_BATCH` | `10` | нет | Батч очереди отзывов |
| `DNK_REVIEW_BONUS_MAX_ATTEMPTS` | `5` | нет | Макс. попыток очереди отзывов |
| `DNK_REVIEW_BONUS_AGENT_INTERVAL` | `600` | нет | Интервал агента очереди отзывов (сек.) |
| `DNK_SITE_URL` | — | да | Базовый URL сайта для фидов (без `/` в конце) |
| `DNK_IMSHOP_OPLATI_API_URL` | _(пусто)_ | нет* | IMSHOP Oplati: базовый URL API кассы |
| `DNK_IMSHOP_OPLATI_REG_NUM` | _(пусто)_ | нет* | IMSHOP Oplati: regNum кассы |
| `DNK_IMSHOP_OPLATI_PASSWORD` | _(пусто)_ | нет* | IMSHOP Oplati: пароль кассы |
| `DNK_PRODUCT_FEED_CHANNEL_TITLE` | `DNK.BY` | нет | Заголовок channel в `dnk_products_feed.xml` |
| `DNK_PRODUCT_FEED_AGENT_INTERVAL` | — | да | Интервал агента product feed (сек.) |
| `DNK_FACEBOOK_PRODUCT_FEED_AGENT_INTERVAL` | = `DNK_PRODUCT_FEED_AGENT_INTERVAL` | нет | Интервал агента Facebook product feed |
| `DNK_IMSHOP_STORES_AGENT_INTERVAL` | `3600` | нет | Интервал агента карты магазинов IMSHOP |
| `DNK_FEED_PICTURE_AGENT_INTERVAL` | `60` | нет | Интервал агента `FEED_PICTURE` |
| `DNK_FEED_PICTURE_QUEUE_BATCH` | `5` | нет | Батч очереди `FEED_PICTURE` |
| `DNK_FEED_PICTURE_MAX_ATTEMPTS` | `5` | нет | Макс. попыток `FEED_PICTURE` |

\* Если все три `DNK_IMSHOP_OPLATI_*` пусты, значения берутся из настроек модуля `oplati.paysystem` (`requestUrl` / `regnum` / `password`).

## Документация по фичам

| Тема | Документ |
|------|----------|
| Агенты / архитектура / Git | [`AGENTS.md`](AGENTS.md) |
| Бонусы (aspro.bonus + импорт) | [`local/BONUSES.md`](local/BONUSES.md) |
| Стикеры HIT | [`local/modules/dnk.stickers/README.md`](local/modules/dnk.stickers/README.md) |
| Покупка сертификатов | [`local/components/dnk/certificate.buy/README.md`](local/components/dnk/certificate.buy/README.md) |
| Промо-полоса в шапке | [`local/components/dnk/header.promo.bar/README.md`](local/components/dnk/header.promo.bar/README.md) |
| Фоновый sync бонусов | [`local/components/dnk/user.bonus.background.sync/README.md`](local/components/dnk/user.bonus.background.sync/README.md) |
| API Битрикс | https://dev.1c-bitrix.ru/api_help/ |
| Курс разработчика | https://dev.1c-bitrix.ru/learning/course/index.php?COURSE_ID=43 |

---

*Внутренний проект; актуальные контакты и окружения — у команды разработки.*
