<?php

namespace Dnk\PhpInterface;

use Aspro\Bonus\Enums\HistoryOperations as BonusHistoryOperationsEnum;
use Aspro\Bonus\Helper as BonusHelper;
use Aspro\Bonus\History\User as BonusUser;
use Aspro\Bonus\ORM\HistoryOperationsTable;
use Bitrix\Blog\CommentTable;
use Bitrix\Iblock\ElementTable;
use Bitrix\Main\Context;
use Bitrix\Main\Loader;
use Bitrix\Main\Mail\Event as MailEvent;
use Bitrix\Main\Type\Date;
use Bitrix\Main\Type\DateTime;
use Bitrix\Main\UserPhoneAuthTable;
use Bitrix\Main\UserTable;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Sale\BasketItemBase;
use Bitrix\Sale\Internals\BasketTable;

/**
 * Общие вспомогательные методы для php_interface.
 */
final class Utils
{
    private const DNK_BONUS_IMPORT_DETAIL_MARKER = '[DNK_BONUS_IMPORT]';

    /** Группы Bitrix, соответствующие уровню клиента из импорта бонусов. */
    private const BONUS_CLIENT_LEVEL_GROUP_MAP = [
        1 => 9,
        2 => 10,
        3 => 11,
        5 => 12,
    ];

    /** Уровень «Сотрудник» (без блока «до следующего уровня»). */
    private const BONUS_CLIENT_LEVEL_EMPLOYEE = 5;

    public const CATALOG_IMPORT_CODE_PROPERTY_PRIMARY = 'CML2_BAR_CODE';

    public const CATALOG_IMPORT_CODE_PROPERTY_FALLBACK = 'SHTRIKHKOD';

    private const FINISHED_ORDER_STATUS_ID = 'F';

    private const REVIEW_COMMENT_ANCHOR = '#catalog_comments';

    /** Наименования уровней клиента (для отображения в ЛК). */
    private const BONUS_CLIENT_LEVEL_NAMES = [
        1 => 'Beauty Basic',
        2 => 'Beauty Medium',
        3 => 'Beauty Premium',
        self::BONUS_CLIENT_LEVEL_EMPLOYEE => 'Сотрудник',
    ];

    public static function isTechnicalBuyerEmail(string $email): bool
    {
        return preg_match('/^buyer[0-9]+/i', trim($email)) === 1;
    }

    /**
     * Форматирует дату рождения пользователя для отображения (дд.мм.гггг).
     */
    public static function formatUserBirthDateForDisplay(mixed $birthday): string
    {
        if ($birthday === null || $birthday === '') {
            return '';
        }

        if ($birthday instanceof Date) {
            return $birthday->format('d.m.Y');
        }

        if ($birthday instanceof \DateTimeInterface) {
            return $birthday->format('d.m.Y');
        }

        $s = trim((string)$birthday);
        if ($s === '') {
            return '';
        }

        $fromDot = \DateTime::createFromFormat('d.m.Y', $s);
        if ($fromDot instanceof \DateTime && $fromDot->format('d.m.Y') === $s) {
            return $s;
        }

        $fromIso = \DateTime::createFromFormat('Y-m-d', $s);
        if ($fromIso instanceof \DateTime && $fromIso->format('Y-m-d') === $s) {
            return $fromIso->format('d.m.Y');
        }

        $ts = strtotime($s);

        return $ts !== false ? date('d.m.Y', $ts) : '';
    }

    public static function isUserBirthdayFilled(mixed $birthday): bool
    {
        return self::formatUserBirthDateForDisplay($birthday) !== '';
    }

    /**
     * Парсит ввод даты рождения из формы профиля (дд.мм.гггг).
     */
    public static function parseProfileBirthDateInput(string $input): ?\DateTime
    {
        $s = trim($input);
        if ($s === '') {
            return null;
        }

        $dt = \DateTime::createFromFormat('d.m.Y', $s);
        if (!$dt instanceof \DateTime || $dt->format('d.m.Y') !== $s) {
            return null;
        }

        $y = (int)$dt->format('Y');
        if ($y < 1900 || $y > (int)date('Y')) {
            return null;
        }

        return $dt;
    }

    /**
     * Отправляет менеджеру письмо CUSTOM_MAIL с запросом на смену дня рождения.
     */
    public static function sendBirthdayChangeRequestMail(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        if (!defined('DNK_BIRTHDAY_CHANGE_REQUEST_MAIL_TEMPLATE_ID')
            || (int)DNK_BIRTHDAY_CHANGE_REQUEST_MAIL_TEMPLATE_ID <= 0
        ) {
            return false;
        }

        $user = UserTable::getRow([
            'select' => ['ID', 'NAME', 'LAST_NAME', 'SECOND_NAME', 'EMAIL', 'PERSONAL_PHONE', 'PERSONAL_BIRTHDAY'],
            'filter' => ['=ID' => $userId],
        ]);

        if ($user === null) {
            return false;
        }

        $birthdayDisplay = self::formatUserBirthDateForDisplay($user['PERSONAL_BIRTHDAY'] ?? null);
        if ($birthdayDisplay === '') {
            return false;
        }

        $fio = trim(implode(' ', array_filter([
            (string)($user['LAST_NAME'] ?? ''),
            (string)($user['NAME'] ?? ''),
            (string)($user['SECOND_NAME'] ?? ''),
        ])));

        $siteIdForMail = (defined('SITE_ID') && is_string(SITE_ID) && SITE_ID !== '')
            ? SITE_ID
            : '';
        if ($siteIdForMail === '') {
            $appCtx = Context::getCurrent();
            if ($appCtx !== null) {
                $lid = $appCtx->getSite();
                $siteIdForMail = ($lid !== null && $lid !== '') ? $lid : 's1';
            } else {
                $siteIdForMail = 's1';
            }
        }

        $langMail = '';
        if (defined('LANGUAGE_ID') && is_string(LANGUAGE_ID) && LANGUAGE_ID !== '') {
            $langMail = LANGUAGE_ID;
        } else {
            $appCtxLang = Context::getCurrent();
            if ($appCtxLang !== null) {
                $langId = $appCtxLang->getLanguage();
                if ($langId !== null && $langId !== '') {
                    $langMail = (string)$langId;
                }
            }
        }

        $mailResult = MailEvent::send([
            'EVENT_NAME' => 'CUSTOM_MAIL',
            'LID' => $siteIdForMail,
            'LANGUAGE_ID' => $langMail,
            'MESSAGE_ID' => (int)DNK_BIRTHDAY_CHANGE_REQUEST_MAIL_TEMPLATE_ID,
            'C_FIELDS' => [
                'USER_ID' => (string)$userId,
                'USER_EMAIL' => (string)($user['EMAIL'] ?? ''),
                'USER_NAME' => $fio,
                'USER_PHONE' => (string)($user['PERSONAL_PHONE'] ?? ''),
                'PERSONAL_BIRTHDAY' => $birthdayDisplay,
                'REQUEST_DATE' => date('d.m.Y H:i:s'),
            ],
        ]);

        if (!$mailResult->isSuccess()) {
            $mailErr = [];
            foreach ($mailResult->getErrors() as $errItem) {
                $mailErr[] = $errItem->getMessage();
            }
            if ($mailErr !== []) {
                error_log(sprintf(
                    '[dnk:profile] CUSTOM_MAIL birthday change request failed userId=%d: %s',
                    $userId,
                    implode('; ', $mailErr)
                ));
            }

            return false;
        }

        return true;
    }

    /**
     * Если авторизованный пользователь есть в очереди переавторизации — удалить запись,
     * переавторизовать и перенаправить на текущую страницу.
     */
    public static function processUserReauthorizeIfNeeded(): void
    {
        global $USER;

        if (!is_object($USER) || !($USER instanceof \CUser) || !$USER->IsAuthorized()) {
            return;
        }

        $userId = (int)$USER->GetID();
        if ($userId <= 0) {
            return;
        }

        $row = UserReauthorizeQueueTable::getList([
            'filter' => ['=USER_ID' => $userId],
            'select' => ['ID'],
            'limit' => 1,
        ])->fetch();

        if ($row === false) {
            return;
        }

        UserReauthorizeQueueTable::delete((int)$row['ID']);
        $USER->Authorize($userId, true);

        $redirectUrl = self::resolveCurrentRequestUri();
        LocalRedirect($redirectUrl);
    }

    /**
     * Текущий URI запроса (путь и query string) для LocalRedirect.
     */
    private static function resolveCurrentRequestUri(): string
    {
        $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
        if ($uri !== '' && $uri[0] === '/') {
            return $uri;
        }

        return '/';
    }

    /**
     * Безопасное значение для CSS font-size (px, rem, em, % или число — трактуется как px).
     */
    public static function sanitizeCssFontSize(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^\d+(\.\d+)?(px|rem|em|%)$/i', $value)) {
            return strtolower($value);
        }
        if (preg_match('/^\d+(\.\d+)?$/', $value)) {
            return $value . 'px';
        }

        return '';
    }

    public static function roundMoney(float $value): float
    {
        return round($value, 2);
    }

    /**
     * @return float|int
     */
    public static function normalizeQuantity(float $quantity)
    {
        if (abs($quantity - round($quantity)) < 1e-6) {
            return (int)round($quantity);
        }

        return round($quantity, 3);
    }

    public static function resolveDiscountName(): string
    {
        return 'Скидка';
    }

    /**
     * Нормализация телефона до цифр (сравнение с полем из выгрузки бонусов).
     */
    public static function normalizeBonusPhoneDigits(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }

    /**
     * Парсинг суммы «НачисленоОстаток» из ответа импорта бонусов.
     */
    public static function parseBonusImportAmount(mixed $value): float
    {
        if ($value === null || $value === '') {
            return 0.0;
        }
        $raw = str_replace(',', '.', (string)$value);

        return is_numeric($raw) ? max(0.0, (float)$raw) : 0.0;
    }

    /**
     * Парсинг даты ближайшего списания бонусов из импорта.
     */
    public static function parseBonusImportExpireDate(mixed $value): ?Date
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Date) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Date::createFromTimestamp($value->getTimestamp());
        }

        $raw = trim((string)$value);
        if ($raw === '') {
            return null;
        }

        foreach (['d.m.Y', 'Y-m-d'] as $format) {
            $date = \DateTime::createFromFormat('!' . $format, $raw);
            if ($date instanceof \DateTime && $date->format($format) === $raw) {
                return Date::createFromTimestamp($date->getTimestamp());
            }
        }

        return null;
    }

    public static function isBlankBonusImportValue(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_object($value)) {
            return false;
        }

        return trim((string)$value) === '';
    }

    /**
     * Парсинг «УровеньКлиента» из JSON-импорта бонусов (допустимые значения: 1, 2, 3, 5).
     */
    public static function parseBonusImportClientLevel(mixed $value): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (!is_numeric($value)) {
            return null;
        }

        $level = (int)$value;

        return array_key_exists($level, self::BONUS_CLIENT_LEVEL_GROUP_MAP) ? $level : null;
    }

    /**
     * Строка в лог импорта бонусов из файла (upload/clientbonus_logs/{basename}.log).
     */
    public static function logClientBonusImportLine(string $logDirRel, string $sourceBasename, string $message): void
    {
        $logDirRel = trim(str_replace('\\', '/', $logDirRel), '/');
        if ($logDirRel === '') {
            return;
        }

        $docRoot = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        if ($docRoot === '') {
            return;
        }

        $logDir = $docRoot . '/' . $logDirRel;
        if (!is_dir($logDir) && !\CheckDirPath($logDir . '/')) {
            return;
        }

        self::ensureBonusImportLogDirHtaccess($logDir);

        $base = pathinfo($sourceBasename, PATHINFO_FILENAME);
        if ($base === '') {
            $base = 'import';
        }

        $line = date('Y-m-d H:i:s') . ' ' . $message . PHP_EOL;
        file_put_contents($logDir . '/' . $base . '.log', $line, FILE_APPEND | LOCK_EX);
    }

    /**
     * Non-blocking flock for cron/agent mutual exclusion (same idea as FeedPictureAgent).
     * Lock file: `{DOCUMENT_ROOT}/upload/tmp/dnk_agent_locks/{name}.lock`, or sys temp if no doc root.
     *
     * @return array{handle: resource|null, reason: string} reason is `busy` when another process holds the lock
     */
    public static function acquireAgentLock(string $lockName): array
    {
        $safeName = preg_replace('/[^a-zA-Z0-9._-]/', '_', $lockName) ?? '';
        if ($safeName === '') {
            $safeName = 'agent';
        }

        $docRoot = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
        if ($docRoot !== '') {
            $dir = $docRoot . '/upload/tmp/dnk_agent_locks';
        } else {
            $dir = rtrim(str_replace('\\', '/', sys_get_temp_dir()), '/') . '/dnk_agent_locks';
        }

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return ['handle' => null, 'reason' => 'cannot create ' . $dir];
        }

        $lockPath = $dir . '/' . $safeName . '.lock';
        $lockFh = fopen($lockPath, 'c+');
        if ($lockFh === false) {
            return ['handle' => null, 'reason' => 'cannot open ' . $lockPath];
        }

        if (!flock($lockFh, LOCK_EX | LOCK_NB)) {
            fclose($lockFh);

            return ['handle' => null, 'reason' => 'busy'];
        }

        return ['handle' => $lockFh, 'reason' => ''];
    }

    /**
     * @param resource|null $handle
     */
    public static function releaseAgentLock($handle): void
    {
        if (!is_resource($handle)) {
            return;
        }

        flock($handle, LOCK_UN);
        fclose($handle);
    }

    /**
     * Write an agent/queue error to Bitrix event log without secrets in DESCRIPTION.
     *
     * @param array<string, scalar|null> $context Safe key/value context (ids, http status, short errors)
     */
    public static function logAgentEvent(
        string $auditTypeId,
        string $severity,
        string $description,
        string $itemId = '',
        array $context = []
    ): void {
        $severity = strtoupper(trim($severity));
        if (!in_array($severity, ['ERROR', 'WARNING', 'INFO', 'SECURITY'], true)) {
            $severity = 'ERROR';
        }

        $safeDescription = self::sanitizeAgentLogMessage($description);
        if ($context !== []) {
            $parts = [];
            foreach ($context as $key => $value) {
                if ($value === null || $value === '') {
                    continue;
                }
                $parts[] = $key . '=' . self::sanitizeAgentLogMessage((string)$value);
            }
            if ($parts !== []) {
                $safeDescription .= ' [' . implode('; ', $parts) . ']';
            }
        }

        $safeDescription = mb_substr($safeDescription, 0, 2000);

        \CEventLog::Add([
            'SEVERITY' => $severity,
            'AUDIT_TYPE_ID' => $auditTypeId,
            'MODULE_ID' => 'dnk',
            'ITEM_ID' => $itemId !== '' ? $itemId : '0',
            'DESCRIPTION' => $safeDescription,
        ]);
    }

    /**
     * Strip passwords, tokens, API keys and Authorization values from log text.
     */
    public static function sanitizeAgentLogMessage(string $message): string
    {
        $message = preg_replace(
            '/(?i)\b(password|passwd|pwd|pass|token|api[_-]?key|secret|authorization)\b\s*[:=]\s*\S+/',
            '$1=***',
            $message
        ) ?? $message;
        $message = preg_replace('/(?i)\bBearer\s+\S+/', 'Bearer ***', $message) ?? $message;
        $message = preg_replace('/(?i)\bBasic\s+[A-Za-z0-9+\/=]+/', 'Basic ***', $message) ?? $message;

        return $message;
    }

    /**
     * Запрет HTTP-доступа к каталогу логов импорта бонусов (Apache 2.2).
     */
    private static function ensureBonusImportLogDirHtaccess(string $logDir): void
    {
        $htaccessPath = rtrim($logDir, '/\\') . '/.htaccess';
        if (is_file($htaccessPath)) {
            return;
        }

        file_put_contents($htaccessPath, "deny from all\n");
    }

    /**
     * Абсолютный путь к каталогу относительно DOCUMENT_ROOT.
     */
    public static function resolveDocumentRootSubdir(string $relativePath): string
    {
        $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
        $docRoot = rtrim(str_replace('\\', '/', (string)($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');

        return $relativePath === '' ? $docRoot : $docRoot . '/' . $relativePath;
    }

    /**
     * Поиск ID пользователя по телефону из JSON-выгрузки бонусов.
     */
    public static function findUserIdByBonusImportPhone(string $rawPhone): ?int
    {
        $resolved = self::resolveUserIdsByBonusImportPhones([$rawPhone]);

        return $resolved['found'][self::normalizeBonusPhoneDigits($rawPhone)] ?? null;
    }

    /**
     * Сопоставление телефонов из выгрузки с пользователями сайта.
     *
     * @param list<string> $rawPhones
     * @return array{
     *     found: array<string, int>,
     *     not_found: list<string>,
     *     ambiguous: list<string>
     * }
     */
    public static function resolveUserIdsByBonusImportPhones(array $rawPhones): array
    {
        $digitsByRaw = [];
        foreach ($rawPhones as $rawPhone) {
            $digits = self::normalizeBonusPhoneDigits((string)$rawPhone);
            if ($digits === '') {
                continue;
            }
            $digitsByRaw[$digits] = (string)$rawPhone;
        }

        $uniqueDigits = array_keys($digitsByRaw);
        if ($uniqueDigits === []) {
            return [
                'found' => [],
                'not_found' => [],
                'ambiguous' => [],
            ];
        }

        $found = [];
        $ambiguous = [];
        $pending = array_fill_keys($uniqueDigits, true);

        $variantToDigits = [];
        foreach ($uniqueDigits as $digits) {
            foreach (self::buildBonusImportPhoneAuthVariants($digitsByRaw[$digits]) as $variant) {
                $variantToDigits[$variant][$digits] = true;
            }
        }

        $variants = array_keys($variantToDigits);
        foreach (array_chunk($variants, 500) as $variantChunk) {
            $res = UserPhoneAuthTable::getList([
                'filter' => ['@PHONE_NUMBER' => $variantChunk],
                'select' => ['USER_ID', 'PHONE_NUMBER'],
            ]);
            while ($row = $res->fetch()) {
                $phoneKey = (string)($row['PHONE_NUMBER'] ?? '');
                if ($phoneKey === '' || !isset($variantToDigits[$phoneKey])) {
                    continue;
                }
                $userId = (int)($row['USER_ID'] ?? 0);
                if ($userId <= 0) {
                    continue;
                }
                foreach (array_keys($variantToDigits[$phoneKey]) as $digits) {
                    if (!isset($pending[$digits])) {
                        continue;
                    }
                    if (isset($found[$digits]) && $found[$digits] !== $userId) {
                        $ambiguous[$digits] = true;
                        unset($found[$digits], $pending[$digits]);
                        continue;
                    }
                    if (isset($ambiguous[$digits])) {
                        continue;
                    }
                    $found[$digits] = $userId;
                    unset($pending[$digits]);
                }
            }
        }

        $stillPending = array_keys($pending);
        foreach ($stillPending as $digits) {
            if (isset($ambiguous[$digits])) {
                continue;
            }

            $userIds = self::findUserIdsByBonusPhoneDigitsFallback($digits);
            if (count($userIds) > 1) {
                $ambiguous[$digits] = true;
                unset($found[$digits]);
                continue;
            }
            if (count($userIds) === 1) {
                $found[$digits] = $userIds[0];
                unset($pending[$digits]);
            }
        }

        $notFound = array_keys($pending);

        return [
            'found' => $found,
            'not_found' => $notFound,
            'ambiguous' => array_keys($ambiguous),
        ];
    }

    /**
     * @return list<string>
     */
    private static function buildBonusImportPhoneAuthVariants(string $rawPhone): array
    {
        $rawPhone = trim($rawPhone);
        if ($rawPhone === '') {
            return [];
        }

        $variants = [];
        $addVariant = static function (string $value) use (&$variants): void {
            $value = trim($value);
            if ($value !== '') {
                $variants[$value] = true;
            }
        };

        try {
            $addVariant(UserPhoneAuthTable::normalizePhoneNumber($rawPhone));
        } catch (\Throwable) {
        }

        $digits = self::normalizeBonusPhoneDigits($rawPhone);
        if ($digits !== '') {
            $addVariant($digits);
            if ($rawPhone[0] !== '+') {
                try {
                    $addVariant(UserPhoneAuthTable::normalizePhoneNumber('+' . $digits));
                } catch (\Throwable) {
                }
            }
        }

        return array_keys($variants);
    }

    /**
     * Fallback: PERSONAL_PHONE / WORK_PHONE с точным совпадением нормализованных цифр.
     *
     * @return list<int>
     */
    private static function findUserIdsByBonusPhoneDigitsFallback(string $digits): array
    {
        if ($digits === '') {
            return [];
        }

        $candidates = [$digits, '+' . $digits];
        try {
            $normalized = UserPhoneAuthTable::normalizePhoneNumber('+' . $digits);
            if ($normalized !== '') {
                $candidates[] = $normalized;
            }
        } catch (\Throwable) {
        }

        $candidates = array_values(array_unique($candidates));
        $filter = ['LOGIC' => 'OR'];
        foreach ($candidates as $candidate) {
            $filter[] = ['=PERSONAL_PHONE' => $candidate];
            $filter[] = ['=WORK_PHONE' => $candidate];
        }

        $matched = [];
        $res = UserTable::getList([
            'filter' => $filter,
            'select' => ['ID', 'PERSONAL_PHONE', 'WORK_PHONE'],
        ]);
        while ($row = $res->fetch()) {
            $userId = (int)($row['ID'] ?? 0);
            if ($userId <= 0) {
                continue;
            }
            foreach (['PERSONAL_PHONE', 'WORK_PHONE'] as $field) {
                $fieldDigits = self::normalizeBonusPhoneDigits((string)($row[$field] ?? ''));
                if ($fieldDigits === $digits) {
                    $matched[$userId] = true;
                }
            }
        }

        return array_keys($matched);
    }

    /**
     * Текущий бонусный баланс пользователя Aspro (aspro.bonus). 0 при выключенном модуле или неверном ID.
     */
    public static function getAsproBonusBalance(int $userId): float
    {
        if ($userId <= 0 || !Loader::includeModule('aspro.bonus')) {
            return 0.0;
        }

        return (float) BonusUser::getBalance($userId);
    }

    /**
     * Данные для блока уровня клиента в ЛК: уровень по уровневой группе (или 1 по умолчанию только для UI),
     * наименование уровня и сумма до следующего уровня из UF_NEXT_LEVEL_COST.
     *
     * @return array{
     *     level: int,
     *     name: string,
     *     next_level_cost: float|null,
     *     show_next_level: bool
     * }
     */
    public static function getUserBonusClientLevelDisplayData(int $userId): array
    {
        $defaultLevel = 1;
        $empty = [
            'level' => $defaultLevel,
            'name' => self::BONUS_CLIENT_LEVEL_NAMES[$defaultLevel] ?? '',
            'next_level_cost' => null,
            'show_next_level' => false,
        ];

        if ($userId <= 0) {
            return $empty;
        }

        $level = self::resolveUserBonusClientLevelFromGroups($userId);
        if ($level === null) {
            $level = $defaultLevel;
        }

        $name = self::BONUS_CLIENT_LEVEL_NAMES[$level] ?? self::BONUS_CLIENT_LEVEL_NAMES[$defaultLevel] ?? '';

        $nextLevelCost = self::getUserNextLevelCost($userId);
        $showNextLevel = ($level === 1 || $level === 2)
            && $nextLevelCost !== null
            && $nextLevelCost > 0.0;

        return [
            'level' => $level,
            'name' => $name,
            'next_level_cost' => $showNextLevel ? $nextLevelCost : null,
            'show_next_level' => $showNextLevel,
        ];
    }

    /**
     * Уровень и сумма до следующего уровня из UF_LEVEL и UF_NEXT_LEVEL_COST.
     * null, если UF_LEVEL пустой или не 1, 2, 3, 5.
     *
     * @return array{
     *     level: int,
     *     name: string,
     *     next_name: string|null,
     *     next_level_cost: float|null
     * }|null
     */
    public static function getUserUfLoyaltyDisplayData(int $userId): ?array
    {
        $level = self::getUserBonusClientLevel($userId);
        if ($level === null) {
            return null;
        }

        $name = self::BONUS_CLIENT_LEVEL_NAMES[$level] ?? '';
        if ($name === '') {
            return null;
        }

        $nextLevelId = [1 => 2, 2 => 3][$level] ?? null;
        $nextName = is_int($nextLevelId) ? (self::BONUS_CLIENT_LEVEL_NAMES[$nextLevelId] ?? '') : '';
        $nextCost = $nextName !== '' ? self::getUserNextLevelCost($userId) : null;
        $showNext = $nextName !== '' && $nextCost !== null && $nextCost > 0.0;

        return [
            'level' => $level,
            'name' => $name,
            'next_name' => $showNext ? $nextName : null,
            'next_level_cost' => $showNext ? $nextCost : null,
        ];
    }

    /**
     * Строки DETAIL_TEXT элементов инфоблока бенефитов с этим уровнем.
     *
     * @return list<string>
     */
    public static function getLoyaltyBenefitLines(int $level): array
    {
        if (
            $level <= 0
            || !defined('DNK_BENEFITS_IBLOCK_ID')
            || (int) DNK_BENEFITS_IBLOCK_ID <= 0
            || !Loader::includeModule('iblock')
        ) {
            return [];
        }

        $iblockId = (int) DNK_BENEFITS_IBLOCK_ID;
        $lines = [];
        $res = \CIBlockElement::GetList(
            ['SORT' => 'ASC', 'ID' => 'ASC'],
            [
                'IBLOCK_ID' => $iblockId,
                'ACTIVE' => 'Y',
            ],
            false,
            false,
            ['ID', 'DETAIL_TEXT']
        );
        while ($row = $res->Fetch()) {
            $elementId = (int) ($row['ID'] ?? 0);
            if ($elementId <= 0 || !self::elementHasLevel($iblockId, $elementId, $level)) {
                continue;
            }
            foreach (self::benefitLines((string) ($row['DETAIL_TEXT'] ?? '')) as $line) {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * Числовое свойство LEVEL в фильтре GetList не находит значение 3, если оно лежит только в VALUE.
     */
    private static function elementHasLevel(int $iblockId, int $elementId, int $level): bool
    {
        $prop = \CIBlockElement::GetProperty($iblockId, $elementId, [], ['CODE' => 'LEVEL'])->Fetch();
        if (!is_array($prop)) {
            return false;
        }

        $raw = str_replace(',', '.', trim((string) ($prop['VALUE'] ?? '')));
        if ($raw === '' || !is_numeric($raw)) {
            return false;
        }

        return (int) $raw === $level;
    }

    /**
     * @return list<string>
     */
    private static function benefitLines(string $text): array
    {
        $text = preg_replace('#<br\b[^>]*>#i', "\n", $text) ?? $text;
        $text = preg_replace('#</p>#i', "\n", $text) ?? $text;
        $text = preg_replace_callback(
            '#<li\b[^>]*>((?:(?!</?li\b).)*)</li>#isu',
            static function (array $match): string {
                $item = trim(preg_replace('/\s+/u', ' ', strip_tags($match[1])) ?? '');

                return $item === '' ? '' : "\n" . $item . "\n";
            },
            $text
        ) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $line = trim(preg_replace('/[ \t]+/u', ' ', $line) ?? $line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }

    /**
     * Уровень клиента по уровневой группе Bitrix (9, 10, 11, 12) или null, если группы нет.
     */
    private static function resolveUserBonusClientLevelFromGroups(int $userId): ?int
    {
        $groupToLevel = array_flip(self::BONUS_CLIENT_LEVEL_GROUP_MAP);
        $userGroups = array_map('intval', \CUser::GetUserGroup($userId));

        foreach ($userGroups as $groupId) {
            if (isset($groupToLevel[$groupId])) {
                return (int)$groupToLevel[$groupId];
            }
        }

        return null;
    }

    /**
     * UF_NEXT_LEVEL_COST пользователя или null, если поле пустое/некорректное.
     */
    private static function getUserNextLevelCost(int $userId): ?float
    {
        $res = \CUser::GetByID($userId);
        $row = $res->Fetch();
        if (!is_array($row)) {
            return null;
        }

        $raw = $row['UF_NEXT_LEVEL_COST'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }

        if (!is_numeric($raw)) {
            return null;
        }

        return max(0.0, (float)$raw);
    }

    /**
     * Данные для предупреждения о ближайшем списании бонусов в ЛК.
     *
     * @return array{
     *     amount: float,
     *     date: string,
     *     show: bool
     * }
     */
    public static function getUserBonusExpirationDisplayData(int $userId): array
    {
        $empty = [
            'amount' => 0.0,
            'date' => '',
            'show' => false,
        ];

        if ($userId <= 0) {
            return $empty;
        }

        $res = \CUser::GetByID($userId);
        $row = $res->Fetch();
        if (!is_array($row)) {
            return $empty;
        }

        $amount = self::parseBonusImportAmount($row['UF_BONUS_EXPIRE_AMOUNT'] ?? null);
        $date = self::parseBonusImportExpireDate($row['UF_BONUS_EXPIRE_DATE'] ?? null);
        if ($amount <= 0.0 || $date === null) {
            return $empty;
        }

        $dateFormatted = $date->format('d.m.Y');
        $expirationDate = \DateTimeImmutable::createFromFormat('!d.m.Y', $dateFormatted);
        if (!$expirationDate instanceof \DateTimeImmutable) {
            return $empty;
        }

        $today = new \DateTimeImmutable('today');
        $limit = $today->modify('+3 months');
        if ($expirationDate < $today || $expirationDate > $limit) {
            return $empty;
        }

        return [
            'amount' => $amount,
            'date' => $dateFormatted,
            'show' => true,
        ];
    }

    /**
     * GET DNK_BONUS_ENDPOINT: полный JSON-список бонусов или null при ошибке.
     *
     * @return array<int, mixed>|null
     */
    public static function fetchBonusEndpointJsonList(): ?array
    {
        $url = defined('DNK_BONUS_ENDPOINT') ? trim((string)DNK_BONUS_ENDPOINT) : '';
        if ($url === '') {
            return null;
        }

        $body = self::requestBonusEndpoint($url);
        if ($body === null) {
            return null;
        }

        $list = json_decode($body, true);

        return is_array($list) ? $list : null;
    }

    /**
     * GET {DNK_BONUS_ENDPOINT}/{номер} — баланс по одному телефону (обёртка над fetchBonusImportDataByPhoneDigits).
     */
    public static function fetchBonusBalanceByPhoneDigits(string $phoneDigits): ?float
    {
        $data = self::fetchBonusImportDataByPhoneDigits($phoneDigits);

        return $data !== null ? $data['balance'] : null;
    }

    /**
     * GET {DNK_BONUS_ENDPOINT}/{номер} — разбор как у агента импорта (баланс, уровень, сумма перехода).
     *
     * @return array{
     *     balance: float,
     *     client_level: int|null,
     *     next_level_cost: float|null,
     *     has_client_level: bool,
     *     has_next_level_cost: bool
     * }|null
     */
    public static function fetchBonusImportDataByPhoneDigits(string $phoneDigits): ?array
    {
        $phoneDigits = self::normalizeBonusPhoneDigits($phoneDigits);
        if ($phoneDigits === '') {
            return null;
        }

        $base = defined('DNK_BONUS_ENDPOINT') ? trim((string)DNK_BONUS_ENDPOINT) : '';
        if ($base === '') {
            return null;
        }

        $url = rtrim($base, '/') . '/' . $phoneDigits;
        $body = self::requestBonusEndpoint($url);
        if ($body === null) {
            return null;
        }

        $decoded = json_decode($body, true);

        return self::resolveBonusImportFromBonusJsonDecoded($decoded);
    }

    /**
     * Запрос {DNK_BONUS_ENDPOINT}/{телефон}, начисление остатка как у агента импорта.
     * Если ответ не удалось разобрать — баланс не меняется.
     */
    public static function syncDnkImportBonusesForUserByPhone(int $userId): void
    {
        self::trySyncDnkImportBonusesForUserByPhone($userId);
    }

    /**
     * Синхронизация бонусов по телефону. false — не удалось (сеть, нет телефона, парсинг и т.д.).
     *
     * @param string|null $errorDetail Краткая причина неудачи (для лога/очереди).
     */
    public static function trySyncDnkImportBonusesForUserByPhone(int $userId, ?string &$errorDetail = null): bool
    {
        $errorDetail = null;

        if ($userId <= 0) {
            $errorDetail = 'invalid_user_id';

            return false;
        }

        $base = defined('DNK_BONUS_ENDPOINT') ? trim((string)DNK_BONUS_ENDPOINT) : '';
        if ($base === '') {
            $errorDetail = 'DNK_BONUS_ENDPOINT_empty';

            return false;
        }

        if (!Loader::includeModule('aspro.bonus')) {
            $errorDetail = 'aspro.bonus_not_loaded';

            return false;
        }

        $phoneDigits = self::resolveUserPhoneDigitsForBonus($userId);
        if ($phoneDigits === null || $phoneDigits === '') {
            $errorDetail = 'no_phone';

            return false;
        }

        $resolved = self::fetchBonusImportDataByPhoneDigits($phoneDigits);
        if ($resolved === null) {
            $errorDetail = 'bonus_api_or_parse_failed';

            return false;
        }

        self::replaceDnkImportBonusesForUser($userId, $resolved['balance']);
        self::syncDnkBonusImportUserLevelFromFile(
            $userId,
            $resolved['client_level'],
            $resolved['next_level_cost'],
            $resolved['has_client_level'],
            $resolved['has_next_level_cost']
        );
        self::syncDnkBonusImportExpirationFromFile(
            $userId,
            $resolved['expire_date'],
            $resolved['expire_amount'],
            $resolved['has_expire_date'],
            $resolved['has_expire_amount']
        );

        return true;
    }

    /**
     * Поставить пользователя в очередь на получение бонусов по телефону (без дубля при уже ожидающей задаче).
     * Запись в статусе ошибки снова переводится в ожидание.
     */
    public static function enqueueBonusBalanceSyncIfNotPending(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $endpoint = defined('DNK_BONUS_ENDPOINT') ? trim((string)DNK_BONUS_ENDPOINT) : '';
        if ($endpoint === '') {
            return;
        }

        $row = BonusBalanceQueueTable::getList([
            'filter' => ['=USER_ID' => $userId],
            'select' => ['ID', 'STATUS'],
            'limit' => 1,
        ])->fetch();

        $now = new DateTime();

        if ($row !== false) {
            if ($row['STATUS'] === BonusBalanceQueueTable::STATUS_PENDING) {
                return;
            }
            if ($row['STATUS'] === BonusBalanceQueueTable::STATUS_ERROR) {
                BonusBalanceQueueTable::update((int)$row['ID'], [
                    'STATUS' => BonusBalanceQueueTable::STATUS_PENDING,
                    'ATTEMPTS' => 0,
                    'LAST_ERROR' => null,
                    'DATE_INSERT' => $now,
                    'DATE_UPDATE' => $now,
                ]);
            }

            return;
        }

        BonusBalanceQueueTable::add([
            'USER_ID' => $userId,
            'STATUS' => BonusBalanceQueueTable::STATUS_PENDING,
            'ATTEMPTS' => 0,
            'DATE_INSERT' => $now,
        ]);
    }

    /**
     * Поставить пользователя в очередь на POST профиля после регистрации (без дубля при уже ожидающей задаче).
     * Запись в статусе ошибки снова переводится в ожидание.
     */
    public static function enqueueUserRegisterExportIfNotPending(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $endpoint = defined('DNK_USER_REGISTER_EXPORT_ENDPOINT') ? trim((string)DNK_USER_REGISTER_EXPORT_ENDPOINT) : '';
        if ($endpoint === '') {
            return;
        }

        $row = UserRegisterExportQueueTable::getList([
            'filter' => ['=USER_ID' => $userId],
            'select' => ['ID', 'STATUS'],
            'limit' => 1,
        ])->fetch();

        $now = new DateTime();

        if ($row !== false) {
            if ($row['STATUS'] === UserRegisterExportQueueTable::STATUS_PENDING) {
                return;
            }
            if ($row['STATUS'] === UserRegisterExportQueueTable::STATUS_ERROR) {
                UserRegisterExportQueueTable::update((int)$row['ID'], [
                    'STATUS' => UserRegisterExportQueueTable::STATUS_PENDING,
                    'ATTEMPTS' => 0,
                    'LAST_ERROR' => null,
                    'DATE_INSERT' => $now,
                    'DATE_UPDATE' => $now,
                ]);
            }

            return;
        }

        UserRegisterExportQueueTable::add([
            'USER_ID' => $userId,
            'STATUS' => UserRegisterExportQueueTable::STATUS_PENDING,
            'ATTEMPTS' => 0,
            'DATE_INSERT' => $now,
        ]);
    }

    /**
     * POST профиля на DNK_USER_REGISTER_EXPORT_ENDPOINT; при успехе — XML_ID = первый UUID из КонтрагентыUUID (если XML_ID был пуст).
     *
     * @param string|null $errorDetail Краткая причина неудачи (для очереди).
     */
    public static function tryPostUserRegisterExportAndUpdateXmlId(int $userId, ?string &$errorDetail = null): bool
    {
        $errorDetail = null;

        if ($userId <= 0) {
            $errorDetail = 'invalid_user_id';

            return false;
        }

        $url = defined('DNK_USER_REGISTER_EXPORT_ENDPOINT') ? trim((string)DNK_USER_REGISTER_EXPORT_ENDPOINT) : '';
        if ($url === '') {
            $errorDetail = 'DNK_USER_REGISTER_EXPORT_ENDPOINT_empty';

            return false;
        }

        $payload = self::buildUserRegisterExportPayload($userId);
        if ($payload === null) {
            $errorDetail = 'no_phone_or_user';

            return false;
        }

        $json = json_encode($payload, JSON_UNESCAPED_UNICODE);
        if ($json === false) {
            $errorDetail = 'json_encode_failed';

            return false;
        }

        $httpResult = self::requestUserRegisterExportPost($url, $json);
        
        if (!$httpResult['ok']) {
            $errorDetail = $httpResult['error'];

            return false;
        }

        $decoded = json_decode($httpResult['body'], true);
        $uuid = self::extractFirstCounterpartyUuidFromRegisterResponse($decoded);
        if ($uuid === null || $uuid === '') {
            $errorDetail = 'no_counterparty_uuid_in_response';

            return false;
        }

        $userRow = UserTable::getList([
            'filter' => ['=ID' => $userId],
            'select' => ['ID', 'XML_ID'],
            'limit' => 1,
        ])->fetch();

        if ($userRow === false) {
            $errorDetail = 'user_not_found';

            return false;
        }

        $currentXml = trim((string)($userRow['XML_ID'] ?? ''));
        if ($currentXml === '') {
            $result = (new \CUser)->Update($userId, ['XML_ID' => $uuid]);
            if (!$result) {
                $errorDetail = 'user_xml_id_update_failed';

                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function buildUserRegisterExportPayload(int $userId): ?array
    {
        $phoneDigits = self::resolveUserPhoneDigitsForBonus($userId);
        if ($phoneDigits === null || $phoneDigits === '') {
            return null;
        }

        $user = UserTable::getList([
            'filter' => ['=ID' => $userId],
            'select' => ['NAME', 'LAST_NAME', 'EMAIL', 'PERSONAL_BIRTHDAY', 'PERSONAL_GENDER', 'LOGIN'],
            'limit' => 1,
        ])->fetch();

        if ($user === false) {
            return null;
        }

        $first = trim((string)($user['NAME'] ?? ''));
        $last = trim((string)($user['LAST_NAME'] ?? ''));
        $client = trim($first . ' ' . $last);
        if ($client === '') {
            $email = trim((string)($user['EMAIL'] ?? ''));
            $client = $email !== '' ? $email : trim((string)($user['LOGIN'] ?? ''));
        }

        $payload = [
            'client' => $client,
            'phone' => (int)$phoneDigits,
            'email' => trim((string)($user['EMAIL'] ?? '')),
        ];

        $birth = self::formatUserBirthDateForRegisterExport($user['PERSONAL_BIRTHDAY'] ?? null);
        if ($birth !== null) {
            $payload['birth_date'] = $birth;
        }

        $gender = self::mapPersonalGenderToRegisterApi($user['PERSONAL_GENDER'] ?? null);
        if ($gender !== null) {
            $payload['gender'] = $gender;
        }

        return $payload;
    }

    /**
     * @return array{ok: bool, body: string, error: string}
     */
    private static function requestUserRegisterExportPost(string $url, string $body): array
    {
        $http = new HttpClient([
            'socketTimeout' => 15,
            'streamTimeout' => 15,
        ]);
        $http->setHeader('Content-Type', 'application/json; charset=UTF-8');
        $http->setHeader('Accept', 'application/json');

        if (defined('DNK_ORDER_EXPORT_LOGIN') && defined('DNK_ORDER_EXPORT_PASSWORD')) {
            $http->setAuthorization((string)DNK_ORDER_EXPORT_LOGIN, (string)DNK_ORDER_EXPORT_PASSWORD);
        }

        try {
            $response = $http->post($url, $body);
        } catch (\Throwable $e) {
            return ['ok' => false, 'body' => '', 'error' => $e->getMessage()];
        }

        $status = $http->getStatus();
        $responseStr = is_string($response) ? $response : '';

        if ($status < 200 || $status >= 300) {
            $err = 'HTTP ' . $status;
            if ($responseStr !== '') {
                $err .= ': ' . mb_substr($responseStr, 0, 500);
            }

            return ['ok' => false, 'body' => $responseStr, 'error' => $err];
        }

        return ['ok' => true, 'body' => $responseStr, 'error' => ''];
    }

    /**
     * @param mixed $decoded Результат json_decode ответа регистрации клиента.
     */
    private static function extractFirstCounterpartyUuidFromRegisterResponse(mixed $decoded): ?string
    {
        if (!is_array($decoded) || $decoded === []) {
            return null;
        }

        $firstRow = null;
        if (array_is_list($decoded)) {
            $firstRow = $decoded[0] ?? null;
        } else {
            $firstRow = $decoded;
        }

        if (!is_array($firstRow)) {
            return null;
        }

        $key = DNK_BONUS_JSON_KEY_COUNTERPARTY_UUIDS;
        $list = $firstRow[$key] ?? null;
        if (!is_array($list)) {
            return null;
        }

        foreach ($list as $item) {
            $s = trim((string)$item);
            if ($s !== '') {
                return $s;
            }
        }

        return null;
    }

    private static function formatUserBirthDateForRegisterExport(mixed $birthday): ?string
    {
        $display = self::formatUserBirthDateForDisplay($birthday);
        if ($display === '') {
            return null;
        }

        $dt = \DateTime::createFromFormat('d.m.Y', $display);

        return $dt instanceof \DateTime ? $dt->format('Y-m-d') : null;
    }

    private static function mapPersonalGenderToRegisterApi(mixed $personalGender): ?string
    {
        $g = strtoupper(trim((string)$personalGender));
        if ($g === 'M') {
            return 'm';
        }
        if ($g === 'F') {
            return 'f';
        }

        return null;
    }

    private static function requestBonusEndpoint(string $url): ?string
    {
        if ($url === '') {
            return null;
        }

        $http = new HttpClient([
            'socketTimeout' => 15,
            'streamTimeout' => 15,
        ]);
        $http->setHeader('Accept', 'application/json');

        if (defined('DNK_ORDER_EXPORT_LOGIN') && defined('DNK_ORDER_EXPORT_PASSWORD')) {
            $http->setAuthorization((string)DNK_ORDER_EXPORT_LOGIN, (string)DNK_ORDER_EXPORT_PASSWORD);
        }

        try {
            $body = $http->get($url);
        } catch (\Throwable $e) {
            return null;
        }

        $status = $http->getStatus();
        if ($status < 200 || $status >= 300) {
            return null;
        }

        if (!is_string($body) || $body === '') {
            return null;
        }

        return $body;
    }

    /**
     * @param mixed $decoded Результат json_decode для ответа по телефону.
     *
     * @return array{
     *     balance: float,
     *     client_level: int|null,
     *     next_level_cost: float|null,
     *     expire_date: Date|null,
     *     expire_amount: float|null,
     *     has_client_level: bool,
     *     has_next_level_cost: bool,
     *     has_expire_date: bool,
     *     has_expire_amount: bool
     * }|null
     */
    private static function resolveBonusImportFromBonusJsonDecoded(mixed $decoded): ?array
    {
        if (!is_array($decoded) || $decoded === []) {
            return null;
        }

        $entry = self::createEmptyBonusImportJsonEntry();

        if (array_is_list($decoded)) {
            $matched = false;
            foreach ($decoded as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $merged = self::mergeBonusImportJsonRowIntoEntry(self::createEmptyBonusImportJsonEntry(), $item);
                if ($merged !== null) {
                    $entry = $merged;
                    $matched = true;
                }
            }

            return $matched ? $entry : null;
        }

        return self::mergeBonusImportJsonRowIntoEntry(self::createEmptyBonusImportJsonEntry(), $decoded);
    }

    /**
     * @return array{
     *     balance: float,
     *     client_level: int|null,
     *     next_level_cost: float|null,
     *     expire_date: Date|null,
     *     expire_amount: float|null,
     *     has_client_level: bool,
     *     has_next_level_cost: bool,
     *     has_expire_date: bool,
     *     has_expire_amount: bool
     * }
     */
    private static function createEmptyBonusImportJsonEntry(): array
    {
        return [
            'balance' => 0.0,
            'client_level' => null,
            'next_level_cost' => null,
            'expire_date' => null,
            'expire_amount' => null,
            'has_client_level' => false,
            'has_next_level_cost' => false,
            'has_expire_date' => false,
            'has_expire_amount' => false,
        ];
    }

    /**
     * Одна строка ответа: фильтр программы, баланс и поля уровня (как в BonusFetchAgent).
     *
     * @param array<string, mixed> $row
     * @param array{
     *     balance: float,
     *     client_level: int|null,
     *     next_level_cost: float|null,
     *     expire_date: Date|null,
     *     expire_amount: float|null,
     *     has_client_level: bool,
     *     has_next_level_cost: bool,
     *     has_expire_date: bool,
     *     has_expire_amount: bool
     * } $entry
     * @return array{
     *     balance: float,
     *     client_level: int|null,
     *     next_level_cost: float|null,
     *     expire_date: Date|null,
     *     expire_amount: float|null,
     *     has_client_level: bool,
     *     has_next_level_cost: bool,
     *     has_expire_date: bool,
     *     has_expire_amount: bool
     * }|null
     */
    private static function mergeBonusImportJsonRowIntoEntry(array $entry, array $row): ?array
    {
        if (!self::bonusImportJsonRowPassesProgramFilter($row)) {
            return null;
        }

        $keyBalance = DNK_BONUS_JSON_KEY_BALANCE;
        if (!array_key_exists($keyBalance, $row)) {
            return null;
        }

        $entry['balance'] = self::parseBonusImportAmount($row[$keyBalance]);

        if (array_key_exists(DNK_BONUS_JSON_KEY_CLIENT_LEVEL, $row)) {
            $parsedLevel = self::parseBonusImportClientLevel($row[DNK_BONUS_JSON_KEY_CLIENT_LEVEL]);
            if ($parsedLevel !== null) {
                $entry['client_level'] = $parsedLevel;
                $entry['has_client_level'] = true;
            }
        }

        if (array_key_exists(DNK_BONUS_JSON_KEY_NEXT_LEVEL_COST, $row)) {
            $entry['next_level_cost'] = self::parseBonusImportAmount($row[DNK_BONUS_JSON_KEY_NEXT_LEVEL_COST] ?? null);
            $entry['has_next_level_cost'] = true;
        }

        $hasInvalidExpireDate = false;
        if (array_key_exists(DNK_BONUS_JSON_KEY_EXPIRE_DATE, $row)) {
            $rawExpireDate = $row[DNK_BONUS_JSON_KEY_EXPIRE_DATE] ?? null;
            $parsedExpireDate = self::parseBonusImportExpireDate($rawExpireDate);
            if ($parsedExpireDate !== null || self::isBlankBonusImportValue($rawExpireDate)) {
                $entry['expire_date'] = $parsedExpireDate;
                $entry['has_expire_date'] = true;
            } else {
                $hasInvalidExpireDate = true;
            }
        }

        if (!$hasInvalidExpireDate && array_key_exists(DNK_BONUS_JSON_KEY_EXPIRE_AMOUNT, $row)) {
            $entry['expire_amount'] = self::parseBonusImportAmount($row[DNK_BONUS_JSON_KEY_EXPIRE_AMOUNT] ?? null);
            $entry['has_expire_amount'] = true;
        }

        return $entry;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function bonusImportJsonRowPassesProgramFilter(array $row): bool
    {
        $codeDnk = strtolower((string)DNK_BONUS_IMPORT_PROGRAM_CODE);
        $keyProgram = DNK_BONUS_JSON_KEY_PROGRAM;
        if (!isset($row[$keyProgram])) {
            return true;
        }

        $prog = strtolower(trim((string)$row[$keyProgram]));

        return $prog === '' || $prog === $codeDnk;
    }

    private static function resolveUserPhoneDigitsForBonus(int $userId): ?string
    {
        $row = UserPhoneAuthTable::getByPrimary($userId)->fetch();
        if ($row !== false && isset($row['PHONE_NUMBER'])) {
            $p = trim((string)$row['PHONE_NUMBER']);
            if ($p !== '') {
                $d = self::normalizeBonusPhoneDigits($p);

                return $d !== '' ? $d : null;
            }
        }

        $user = UserTable::getList([
            'filter' => ['=ID' => $userId],
            'select' => ['PERSONAL_PHONE', 'WORK_PHONE'],
            'limit' => 1,
        ])->fetch();

        if ($user === false) {
            return null;
        }

        foreach (['PERSONAL_PHONE', 'WORK_PHONE'] as $field) {
            $p = trim((string)($user[$field] ?? ''));
            if ($p !== '') {
                $d = self::normalizeBonusPhoneDigits($p);

                return $d !== '' ? $d : null;
            }
        }

        return null;
    }

    /**
     * Блок клиента для JSON экспорта заказа: внешний UUID из b_user.XML_ID и телефон (только цифры, как для бонусов).
     *
     * @return array{xml_id: string, phone: string}
     */
    public static function buildOrderExportClientBlock(int $userId): array
    {
        $xmlId = '';
        $phone = '';

        if ($userId <= 0) {
            return [
                'xml_id' => $xmlId,
                'phone' => $phone,
            ];
        }

        $userRow = UserTable::getList([
            'filter' => ['=ID' => $userId],
            'select' => ['XML_ID'],
            'limit' => 1,
        ])->fetch();

        if ($userRow !== false) {
            $xmlId = trim((string)($userRow['XML_ID'] ?? ''));
        }

        $digits = self::resolveUserPhoneDigitsForBonus($userId);
        if ($digits !== null && $digits !== '') {
            $phone = $digits;
        }

        return [
            'xml_id' => $xmlId,
            'phone' => $phone,
        ];
    }

    public static function resolveProductXmlId(BasketItemBase $basketItem): string
    {
        $xmlId = (string)$basketItem->getField('PRODUCT_XML_ID');
        if ($xmlId !== '') {
            return $xmlId;
        }

        $productId = (int)$basketItem->getProductId();
        if ($productId <= 0 || !Loader::includeModule('iblock')) {
            return '';
        }

        $row = ElementTable::getList([
            'select' => ['XML_ID'],
            'filter' => ['=ID' => $productId],
            'limit' => 1,
        ])->fetch();

        return $row && isset($row['XML_ID']) ? (string)$row['XML_ID'] : '';
    }

    /**
     * Поиск ID пользователя по внешнему UUID (поле XML_ID пользователя).
     */
    public static function findUserIdByExternalUuid(string $uuid): ?int
    {
        $uuid = trim($uuid);
        if ($uuid === '') {
            return null;
        }

        $map = self::findUserIdsByExternalUuids([$uuid]);

        return $map[$uuid] ?? null;
    }

    /**
     * Одна выборка: соответствие внешнего UUID → ID пользователя (поле XML_ID).
     *
     * @param list<string> $uuids
     * @return array<string, int> uuid (как в БД) => user id
     */
    public static function findUserIdsByExternalUuids(array $uuids): array
    {
        $normalized = [];
        foreach ($uuids as $u) {
            $s = trim((string)$u);
            if ($s !== '') {
                $normalized[$s] = true;
            }
        }
        $unique = array_keys($normalized);
        if ($unique === []) {
            return [];
        }

        $out = [];
        $res = UserTable::getList([
            'filter' => ['@XML_ID' => $unique],
            'select' => ['ID', 'XML_ID'],
        ]);
        while ($row = $res->fetch()) {
            $key = (string)($row['XML_ID'] ?? '');
            if ($key === '') {
                continue;
            }
            $out[$key] = (int)$row['ID'];
        }

        return $out;
    }

    /**
     * Синхронизация остатка бонусов с 1С: значение из внешней системы — единственный актуальный баланс.
     * Удаляются все строки истории Aspro Bonus по пользователю; баланс UF_ASPRO_BONUS_COUNT сбрасывается и при сумме > 0 создаётся одна операция импорта.
     *
     * @param float $amount Сумма из внешней системы (НачисленоОстаток), неотрицательная.
     */
    public static function replaceDnkImportBonusesForUser(int $userId, float $amount): void
    {
        if ($userId <= 0) {
            return;
        }

        if (!Loader::includeModule('aspro.bonus')) {
            return;
        }

        $amount = max(0.0, $amount);
        self::deleteAllBonusHistoryForUser($userId);
        self::setAsproBonusUserBalanceAbsolute($userId, 0.0);

        if ($amount <= 0.0) {
            return;
        }

        self::addDnkImportAccrualOperation($userId, $amount);
    }

    /**
     * Синхронизация уровня клиента и суммы перехода (файловый импорт или ответ API по телефону).
     * При смене UF_LEVEL — очередь переавторизации и смена уровневой группы пользователя.
     *
     * @param int|null $clientLevel Нормализованный уровень (1, 2, 3, 5) или null при невалидном значении.
     * @param float|null $nextLevelCost Сумма для перехода (неотрицательная).
     */
    public static function syncDnkBonusImportUserLevelFromFile(
        int $userId,
        ?int $clientLevel,
        ?float $nextLevelCost,
        bool $hasClientLevel,
        bool $hasNextLevelCost
    ): void {
        if ($userId <= 0 || (!$hasClientLevel && !$hasNextLevelCost)) {
            return;
        }

        $currentLevel = self::getUserBonusClientLevel($userId);
        $ufFields = [];

        if ($hasNextLevelCost && $nextLevelCost !== null) {
            $ufFields['UF_NEXT_LEVEL_COST'] = max(0.0, $nextLevelCost);
        }

        $levelChanged = false;
        if ($hasClientLevel && $clientLevel !== null) {
            $ufFields['UF_LEVEL'] = $clientLevel;
            $levelChanged = $currentLevel !== $clientLevel;
        }

        if ($ufFields !== []) {
            $GLOBALS['USER_FIELD_MANAGER']->Update('USER', $userId, $ufFields);
        }

        if (!$levelChanged || $clientLevel === null) {
            return;
        }

        self::enqueueUserReauthorize($userId);
        self::syncUserBonusClientLevelGroup($userId, $clientLevel);
    }

    /**
     * Синхронизация ближайшего списания бонусов из файлового импорта или ответа API по телефону.
     *
     * @param Date|null $expireDate Дата списания или null для очистки при наличии ключа в источнике.
     * @param float|null $expireAmount Сумма списания или null для очистки при наличии ключа в источнике.
     */
    public static function syncDnkBonusImportExpirationFromFile(
        int $userId,
        ?Date $expireDate,
        ?float $expireAmount,
        bool $hasExpireDate,
        bool $hasExpireAmount
    ): void {
        if ($userId <= 0 || (!$hasExpireDate && !$hasExpireAmount)) {
            return;
        }

        $ufFields = [];

        if ($hasExpireDate) {
            $ufFields['UF_BONUS_EXPIRE_DATE'] = $expireDate instanceof Date ? $expireDate->format('d.m.Y') : '';
        }

        if ($hasExpireAmount) {
            $ufFields['UF_BONUS_EXPIRE_AMOUNT'] = $expireAmount !== null ? max(0.0, $expireAmount) : '';
        }

        if ($ufFields !== []) {
            $GLOBALS['USER_FIELD_MANAGER']->Update('USER', $userId, $ufFields);
        }
    }

    /**
     * Текущий UF_LEVEL пользователя (нормализованный int или null).
     */
    private static function getUserBonusClientLevel(int $userId): ?int
    {
        if ($userId <= 0) {
            return null;
        }

        $res = \CUser::GetByID($userId);
        $row = $res->Fetch();
        if (!is_array($row)) {
            return null;
        }

        return self::parseBonusImportClientLevel($row['UF_LEVEL'] ?? null);
    }

    /**
     * Добавить пользователя в очередь переавторизации (без дубля по USER_ID).
     */
    private static function enqueueUserReauthorize(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        $existing = UserReauthorizeQueueTable::getList([
            'filter' => ['=USER_ID' => $userId],
            'select' => ['ID'],
            'limit' => 1,
        ])->fetch();

        if ($existing !== false) {
            return;
        }

        $addResult = UserReauthorizeQueueTable::add(['USER_ID' => $userId]);
        if (!$addResult->isSuccess()) {
            return;
        }
    }

    /**
     * Снять прежнюю уровневую группу и назначить группу нового уровня; прочие группы не трогаются.
     */
    private static function syncUserBonusClientLevelGroup(int $userId, int $clientLevel): void
    {
        $newGroupId = self::BONUS_CLIENT_LEVEL_GROUP_MAP[$clientLevel] ?? null;
        if ($newGroupId === null) {
            return;
        }

        $levelGroupIds = array_values(self::BONUS_CLIENT_LEVEL_GROUP_MAP);
        $currentGroups = array_map('intval', \CUser::GetUserGroup($userId));
        $filtered = array_values(array_unique(array_diff($currentGroups, $levelGroupIds)));
        $filtered[] = $newGroupId;
        sort($filtered);

        $user = new \CUser();
        $user->SetUserGroup($userId, $filtered);
    }

    /**
     * Удаление всех операций истории бонусов по пользователю (включая неактивные).
     */
    private static function deleteAllBonusHistoryForUser(int $userId): void
    {
        if ($userId <= 0) {
            return;
        }

        do {
            $res = HistoryOperationsTable::getList([
                'filter' => ['=USER_ID' => $userId],
                'select' => ['ID'],
                'limit' => 500,
            ]);

            $rowsInBatch = 0;
            $deletedOk = 0;

            while ($row = $res->fetch()) {
                $rowsInBatch++;
                $deleteResult = HistoryOperationsTable::delete((int)$row['ID']);
                if ($deleteResult->isSuccess()) {
                    $deletedOk++;
                }
            }

            if ($rowsInBatch === 0) {
                break;
            }

            if ($deletedOk === 0) {
                break;
            }
        } while (true);
    }

    /**
     * Абсолютное значение баланса Aspro Bonus (как в Aspro\Bonus\History\User, без записей в истории).
     */
    private static function setAsproBonusUserBalanceAbsolute(int $userId, float $balance): void
    {
        if ($userId <= 0) {
            return;
        }

        $balance = max(0.0, $balance);

        $GLOBALS['USER_FIELD_MANAGER']->Update('USER', $userId, [
            BonusUser::PROPERTY_BONUS_COUNT => $balance,
        ]);
    }

    /**
     * Одна операция импорта: вызывать только когда баланс пользователя уже сброшен в 0 (см. replaceDnkImportBonusesForUser).
     */
    private static function addDnkImportAccrualOperation(int $userId, float $amount): void
    {
        $years = defined('DNK_BONUS_IMPORT_ACTIVE_YEARS') ? (int)DNK_BONUS_IMPORT_ACTIVE_YEARS : 2;
        if ($years < 1) {
            $years = 2;
        }

        $typeAdd = BonusHelper::getString(BonusHistoryOperationsEnum::ADD_BY_ORDER);
        $detailInfo = self::DNK_BONUS_IMPORT_DETAIL_MARKER . ' Импорт остатка бонусов';

        $activeTo = Date::createFromTimestamp(strtotime('+' . $years . ' years'));

        $fields = [
            'NAME' => 'Начисление',
            'TYPE' => $typeAdd,
            'USER_ID' => $userId,
            'ORDER_ID' => 0,
            'SUMM_BONUSES' => $amount,
            'BONUSES_BEFORE' => 0.0,
            'BONUSES_AFTER' => $amount,
            'BALANCE' => $amount,
            'DETAIL_INFO' => $detailInfo,
            'ACTIVE_TO' => $activeTo,
        ];

        $result = HistoryOperationsTable::add($fields);
        if (!$result->isSuccess()) {
            return;
        }

        self::setAsproBonusUserBalanceAbsolute($userId, $amount);
    }

    /**
     * Строка описания свойства инфоблока по символьному коду (CODE).
     *
     * @return array<string, mixed>|null
     */
    public static function getIblockPropertyByCode(int $iblockId, string $code): ?array
    {
        if ($iblockId <= 0 || $code === '') {
            return null;
        }
        if (!\CModule::IncludeModule('iblock')) {
            return null;
        }
        $res = \CIBlockProperty::GetList(
            [],
            [
                'IBLOCK_ID' => $iblockId,
                'CODE' => $code,
            ]
        );
        $row = $res->Fetch();

        return is_array($row) ? $row : null;
    }

    /**
     * Корректный положительный ID перечисления для значения свойства типа список (L).
     */
    public static function coerceIblockListEnumId(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    public const MARKER_NOVINKA_VALUE = 'Новинка';

    public const MARKER_NOVINKA_XML_ID = 'NEW';

    /**
     * @param array<string, mixed>|null $markerEnumRow результат CIBlockPropertyEnum::GetByID
     */
    public static function isMarkerNovinkaEnumRow(?array $markerEnumRow): bool
    {
        if ($markerEnumRow === null) {
            return false;
        }

        $value = trim((string) ($markerEnumRow['VALUE'] ?? ''));
        if ($value !== '' && mb_strtolower($value, 'UTF-8') === mb_strtolower(self::MARKER_NOVINKA_VALUE, 'UTF-8')) {
            return true;
        }

        $xmlId = trim((string) ($markerEnumRow['XML_ID'] ?? ''));

        return strcasecmp($xmlId, self::MARKER_NOVINKA_XML_ID) === 0;
    }

    /**
     * Карта ID варианта списка => XML_ID для свойства типа L в инфоблоке.
     *
     * @return array<int, string>
     */
    public static function buildIblockListPropertyEnumXmlIdMap(int $iblockId, string $propertyCode): array
    {
        $map = [];
        $arProp = self::getIblockPropertyByCode($iblockId, $propertyCode);
        if (!$arProp || (string) ($arProp['PROPERTY_TYPE'] ?? '') !== 'L') {
            return $map;
        }

        $propertyId = (int) ($arProp['ID'] ?? 0);
        if ($propertyId <= 0) {
            return $map;
        }

        $rsEnum = \CIBlockPropertyEnum::GetList(
            ['SORT' => 'ASC', 'ID' => 'ASC'],
            ['PROPERTY_ID' => $propertyId]
        );
        while ($enum = $rsEnum->Fetch()) {
            $enumId = (int) ($enum['ID'] ?? 0);
            $xmlId = trim((string) ($enum['XML_ID'] ?? ''));
            if ($enumId > 0 && $xmlId !== '') {
                $map[$enumId] = $xmlId;
            }
        }

        return $map;
    }

    /**
     * ID варианта списка (свойство типа L) по коду свойства и XML_ID в инфоблоке.
     */
    public static function getIblockListPropertyEnumIdByXmlId(int $iblockId, string $propertyCode, string $xmlId): ?int
    {
        $xmlId = trim($xmlId);
        if ($iblockId <= 0 || $propertyCode === '' || $xmlId === '') {
            return null;
        }
        $arProp = self::getIblockPropertyByCode($iblockId, $propertyCode);
        if (!$arProp || (string) ($arProp['PROPERTY_TYPE'] ?? '') !== 'L') {
            return null;
        }
        $rsEnum = \CIBlockPropertyEnum::GetList(
            ['SORT' => 'ASC'],
            [
                'PROPERTY_ID' => (int)$arProp['ID'],
                'XML_ID' => $xmlId,
            ]
        );
        $arEnum = $rsEnum->Fetch();
        if (!$arEnum) {
            return null;
        }

        return (int)$arEnum['ID'];
    }

    /**
     * ID элемента инфоблока по полю XML_ID.
     */
    public static function getIblockElementIdByXmlId(int $iblockId, string $xmlId): ?int
    {
        $xmlId = trim($xmlId);
        if ($iblockId <= 0 || $xmlId === '') {
            return null;
        }
        if (!Loader::includeModule('iblock')) {
            return null;
        }

        $row = ElementTable::getList([
            'filter' => [
                '=IBLOCK_ID' => $iblockId,
                '=XML_ID' => $xmlId,
            ],
            'select' => ['ID'],
            'limit' => 1,
        ])->fetch();

        if ($row === false) {
            return null;
        }

        $id = (int)($row['ID'] ?? 0);

        return $id > 0 ? $id : null;
    }

    /**
     * Детальный текст заявки на покупку сертификатов: plain для DETAIL_TEXT, HTML для #DETAIL_INFO# в письме.
     *
     * @param array{
     *     contactName: string,
     *     contactPhone: string,
     *     contactEmail?: string,
     *     deliveryLabel: string,
     *     paymentLabel: string,
     *     lines: list<array{name: string, nominal: float, qty: int, lineSum: float}>,
     *     subtotal?: float,
     *     deliveryPrice?: float,
     *     total: float,
     *     address?: string,
     *     comment?: string,
     *     pickupPoint?: array{name: string, address?: string, phone?: string, schedule?: string}
     * } $data
     * @return array{plain: string, html: string}
     */
    public static function buildCertificateRequestOrderDetails(array $data): array
    {
        $name = trim((string)($data['contactName'] ?? ''));
        $phone = trim((string)($data['contactPhone'] ?? ''));
        $email = trim((string)($data['contactEmail'] ?? ''));
        $delivery = trim((string)($data['deliveryLabel'] ?? ''));
        $payment = trim((string)($data['paymentLabel'] ?? ''));
        $lines = isset($data['lines']) && is_array($data['lines']) ? $data['lines'] : [];
        $subtotal = round((float)($data['subtotal'] ?? 0), 2);
        $deliveryPrice = round((float)($data['deliveryPrice'] ?? 0), 2);
        $total = round((float)($data['total'] ?? 0), 2);
        if ($subtotal <= 0 && $lines !== []) {
            foreach ($lines as $line) {
                if (!is_array($line)) {
                    continue;
                }
                $subtotal += round((float)($line['lineSum'] ?? 0), 2);
            }
            $subtotal = round($subtotal, 2);
        }
        if ($total <= 0 && $subtotal > 0) {
            $total = round($subtotal + $deliveryPrice, 2);
        }
        $address = trim((string)($data['address'] ?? ''));
        $comment = trim((string)($data['comment'] ?? ''));

        $plainLines = [];
        $htmlLi = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $n = trim((string)($line['name'] ?? ''));
            if ($n === '') {
                $n = 'Сертификат';
            }
            $nom = round((float)($line['nominal'] ?? 0), 4);
            $qty = (int)($line['qty'] ?? 0);
            if ($qty < 1) {
                continue;
            }
            $sum = round((float)($line['lineSum'] ?? 0), 2);
            $fmtNom = self::formatCertificateMoneyAmount($nom);
            $fmtSum = self::formatCertificateMoneyAmount($sum);
            $plainLines[] = $n . ' — ' . $fmtNom . ' × ' . $qty . ' = ' . $fmtSum;
            $htmlLi[] = '<li>' . self::escapeHtmlForCertificateEmail($n) . ' — '
                . self::escapeHtmlForCertificateEmail($fmtNom) . ' × ' . (string)$qty
                . ' = ' . self::escapeHtmlForCertificateEmail($fmtSum) . '</li>';
        }

        $plain = "Контакт\n";
        $plain .= 'Имя: ' . $name . "\n";
        $plain .= 'Телефон: ' . $phone . "\n";
        if ($email !== '') {
            $plain .= 'E-mail: ' . $email . "\n";
        }
        $plain .= "\nДоставка: " . $delivery . "\n";
        if ($address !== '') {
            $plain .= 'Адрес доставки: ' . $address . "\n";
        }
        $plain .= 'Оплата: ' . $payment . "\n";

        $pickupPoint = isset($data['pickupPoint']) && is_array($data['pickupPoint']) ? $data['pickupPoint'] : null;
        if ($pickupPoint !== null && trim((string)($pickupPoint['name'] ?? '')) !== '') {
            $plain .= "\nПункт самовывоза\n";
            $plain .= 'Название: ' . trim((string)$pickupPoint['name']) . "\n";
            $pickupAddress = trim((string)($pickupPoint['address'] ?? ''));
            if ($pickupAddress !== '') {
                $plain .= 'Адрес: ' . $pickupAddress . "\n";
            }
            $pickupPhone = trim((string)($pickupPoint['phone'] ?? ''));
            if ($pickupPhone !== '') {
                $plain .= 'Телефон: ' . $pickupPhone . "\n";
            }
            $pickupSchedule = trim((string)($pickupPoint['schedule'] ?? ''));
            if ($pickupSchedule !== '') {
                $plain .= 'Режим работы: ' . $pickupSchedule . "\n";
            }
        }

        $plain .= "\nСостав заказа\n";
        $plain .= implode("\n", $plainLines);
        $plain .= "\n\nСумма сертификатов: " . self::formatCertificateMoneyAmount($subtotal);
        $plain .= "\nДоставка: " . self::formatCertificateMoneyAmount($deliveryPrice);
        $plain .= "\nИтого к оплате: " . self::formatCertificateMoneyAmount($total);
        if ($comment !== '') {
            $plain .= "\n\nКомментарий\n" . $comment;
        }

        $html = '<p><strong>Контакт</strong><br>'
            . self::escapeHtmlForCertificateEmail('Имя: ' . $name) . '<br>'
            . self::escapeHtmlForCertificateEmail('Телефон: ' . $phone);
        if ($email !== '') {
            $html .= '<br>' . self::escapeHtmlForCertificateEmail('E-mail: ' . $email);
        }
        $html .= '</p>'
            . '<p><strong>Доставка</strong><br>' . self::escapeHtmlForCertificateEmail($delivery);
        if ($address !== '') {
            $html .= '<br>' . self::escapeHtmlForCertificateEmail('Адрес: ' . $address);
        }
        $html .= '</p>'
            . '<p><strong>Оплата</strong><br>' . self::escapeHtmlForCertificateEmail($payment) . '</p>';

        if ($pickupPoint !== null && trim((string)($pickupPoint['name'] ?? '')) !== '') {
            $html .= '<p><strong>Пункт самовывоза</strong><br>'
                . self::escapeHtmlForCertificateEmail('Название: ' . trim((string)$pickupPoint['name']));
            $pickupAddressHtml = trim((string)($pickupPoint['address'] ?? ''));
            if ($pickupAddressHtml !== '') {
                $html .= '<br>' . self::escapeHtmlForCertificateEmail('Адрес: ' . $pickupAddressHtml);
            }
            $pickupPhoneHtml = trim((string)($pickupPoint['phone'] ?? ''));
            if ($pickupPhoneHtml !== '') {
                $html .= '<br>' . self::escapeHtmlForCertificateEmail('Телефон: ' . $pickupPhoneHtml);
            }
            $pickupScheduleHtml = trim((string)($pickupPoint['schedule'] ?? ''));
            if ($pickupScheduleHtml !== '') {
                $html .= '<br>' . self::escapeHtmlForCertificateEmail('Режим работы: ' . $pickupScheduleHtml);
            }
            $html .= '</p>';
        }

        $html .= '<p><strong>Состав заказа</strong></p>'
            . '<ul>' . implode('', $htmlLi) . '</ul>'
            . '<p><strong>Сумма сертификатов</strong>: '
            . self::escapeHtmlForCertificateEmail(self::formatCertificateMoneyAmount($subtotal)) . '</p>'
            . '<p><strong>Стоимость доставки</strong>: '
            . self::escapeHtmlForCertificateEmail(self::formatCertificateMoneyAmount($deliveryPrice)) . '</p>'
            . '<p><strong>Итого к оплате</strong>: '
            . self::escapeHtmlForCertificateEmail(self::formatCertificateMoneyAmount($total)) . '</p>';
        if ($comment !== '') {
            $html .= '<p><strong>Комментарий</strong><br>'
                . nl2br(self::escapeHtmlForCertificateEmail($comment), false) . '</p>';
        }

        return ['plain' => $plain, 'html' => $html];
    }

    private static function formatCertificateMoneyAmount(float $amount): string
    {
        if (Loader::includeModule('currency')) {
            return (string)\CCurrencyLang::CurrencyFormat($amount, 'BYN', true);
        }

        return number_format($amount, 2, ',', '') . ' BYN';
    }

    private static function escapeHtmlForCertificateEmail(string $text): string
    {
        return htmlspecialcharsbx($text, ENT_QUOTES | ENT_SUBSTITUTE);
    }

    private const SKU_GROUPING_PROPERTY_CODE = 'GRUPPIROVKATOVAROVNASAYTE';

    private const SKU_SHADE_PROPERTY_CODE = 'OTTENOK';

    private const SKU_VOLUME_PROPERTY_CODE = 'NOMINALNYY_OBEM';

    public const SKU_VARIANT_MODE_SHADE = 'shade';

    public const SKU_VARIANT_MODE_VOLUME = 'volume';

    /**
     * Видимые варианты группы: сначала OTTENOK + ИБ оттенков, при пустом результате — NOMINALNYY_OBEM.
     *
     * @return array{mode: string, visible: array<int, true>}
     */
    public static function resolveSkuGroupVariantElementIds(
        int $iblockId,
        string $groupingValue,
        int $shadesIblockId
    ): array {
        $enumXmlIdMap = self::buildIblockListPropertyEnumXmlIdMap($iblockId, self::SKU_SHADE_PROPERTY_CODE);
        $visible = self::getVisibleSkuGroupElementIds(
            $iblockId,
            $groupingValue,
            $shadesIblockId,
            $enumXmlIdMap
        );
        if ($visible !== []) {
            return [
                'mode' => self::SKU_VARIANT_MODE_SHADE,
                'visible' => $visible,
            ];
        }

        return [
            'mode' => self::SKU_VARIANT_MODE_VOLUME,
            'visible' => self::getVisibleSkuGroupElementIdsByVolume($iblockId, $groupingValue),
        ];
    }

    /**
     * Число «других» вариантов в группе (как dnk:sku.list): оттенок или номинальный объём.
     *
     * @param list<int|string> $elementIds
     * @return array<int, int> elementId => extraCount (0 — плашку не показывать)
     */
    public static function getSkuGroupExtraCountMap(int $iblockId, int $shadesIblockId, array $elementIds): array
    {
        $result = [];
        $elementIds = array_values(array_unique(array_filter(
            array_map(static fn($id) => (int) $id, $elementIds),
            static fn(int $id) => $id > 0
        )));
        foreach ($elementIds as $elementId) {
            $result[$elementId] = 0;
        }

        if ($iblockId <= 0 || $elementIds === [] || !Loader::includeModule('iblock')) {
            return $result;
        }

        $elementToGroup = [];
        $rs = \CIBlockElement::GetList(
            [],
            [
                'IBLOCK_ID' => $iblockId,
                'ID' => $elementIds,
                'ACTIVE' => 'Y',
            ],
            false,
            false,
            ['ID', 'PROPERTY_' . self::SKU_GROUPING_PROPERTY_CODE]
        );
        while ($ob = $rs->GetNext()) {
            $groupingValue = self::normalizeSkuGroupingPropertyValue(
                $ob['PROPERTY_' . self::SKU_GROUPING_PROPERTY_CODE . '_VALUE']
                    ?? $ob['PROPERTY_' . self::SKU_GROUPING_PROPERTY_CODE]
                    ?? null
            );
            if ($groupingValue === null) {
                continue;
            }
            $elementToGroup[(int) $ob['ID']] = $groupingValue;
        }

        if ($elementToGroup === []) {
            return $result;
        }

        $groupCache = [];

        foreach ($elementToGroup as $elementId => $groupingValue) {
            $cacheKey = self::buildSkuGroupingCacheKey($groupingValue);
            if (!isset($groupCache[$cacheKey])) {
                $groupCache[$cacheKey] = self::resolveSkuGroupVariantElementIds(
                    $iblockId,
                    $groupingValue,
                    $shadesIblockId
                )['visible'];
            }

            $visibleIds = $groupCache[$cacheKey];
            $visibleCount = count($visibleIds);
            if ($visibleCount <= 1 || !isset($visibleIds[$elementId])) {
                continue;
            }

            $result[$elementId] = $visibleCount - 1;
        }

        return $result;
    }

    /**
     * Склонение «вариант» для русского текста плашки (N уже в форме «ещё N»).
     */
    public static function formatSkuVariantsWordRu(int $count): string
    {
        $count = abs($count) % 100;
        $mod10 = $count % 10;
        if ($count > 10 && $count < 20) {
            return 'вариантов';
        }
        if ($mod10 > 1 && $mod10 < 5) {
            return 'варианта';
        }
        if ($mod10 === 1) {
            return 'вариант';
        }

        return 'вариантов';
    }

    /**
     * Варианты группы для перелинковки карточек (как dnk:sku.list): оттенок или объём.
     *
     * @return array{
     *     mode: string,
     *     items: list<array{id: int, value: string, imageFileId: int}>
     * }
     */
    public static function getSkuGroupVariantItems(
        int $iblockId,
        string $groupingValue,
        int $shadesIblockId
    ): array {
        $empty = [
            'mode' => self::SKU_VARIANT_MODE_SHADE,
            'items' => [],
        ];

        $groupingValue = trim($groupingValue);
        if ($iblockId <= 0 || $groupingValue === '' || !Loader::includeModule('iblock')) {
            return $empty;
        }

        $resolution = self::resolveSkuGroupVariantElementIds($iblockId, $groupingValue, $shadesIblockId);
        $visibleIds = $resolution['visible'];
        $mode = $resolution['mode'];
        if ($visibleIds === []) {
            return [
                'mode' => $mode,
                'items' => [],
            ];
        }

        $ottenokEnumXmlIdMap = self::buildIblockListPropertyEnumXmlIdMap(
            $iblockId,
            self::SKU_SHADE_PROPERTY_CODE
        );

        $rs = \CIBlockElement::GetList(
            ['SORT' => 'ASC', 'NAME' => 'ASC'],
            [
                'IBLOCK_ID' => $iblockId,
                'ACTIVE' => 'Y',
                'PROPERTY_' . self::SKU_GROUPING_PROPERTY_CODE => $groupingValue,
            ],
            false,
            false,
            [
                'ID',
                'DETAIL_PICTURE',
                'PREVIEW_PICTURE',
                'PROPERTY_' . self::SKU_SHADE_PROPERTY_CODE,
                'PROPERTY_' . self::SKU_VOLUME_PROPERTY_CODE,
            ]
        );

        $rawItems = [];
        while ($ob = $rs->GetNext()) {
            $id = (int) $ob['ID'];
            if (!isset($visibleIds[$id])) {
                continue;
            }

            $productPictureId = (int) ($ob['DETAIL_PICTURE'] ?: $ob['PREVIEW_PICTURE']);
            $enumId = self::coerceIblockListEnumId(
                $ob['PROPERTY_' . self::SKU_SHADE_PROPERTY_CODE . '_ENUM_ID'] ?? null
            );
            $ottenokXmlId = ($enumId !== null && isset($ottenokEnumXmlIdMap[$enumId]))
                ? trim((string) $ottenokEnumXmlIdMap[$enumId])
                : '';

            $volumeLabel = trim((string) (
                $ob['PROPERTY_' . self::SKU_VOLUME_PROPERTY_CODE . '_VALUE']
                    ?? $ob['PROPERTY_' . self::SKU_VOLUME_PROPERTY_CODE]
                    ?? ''
            ));

            $rawItems[] = [
                'id' => $id,
                'productPictureId' => $productPictureId,
                'ottenokXmlId' => $ottenokXmlId,
                'volumeLabel' => $volumeLabel,
            ];
        }

        if ($mode === self::SKU_VARIANT_MODE_VOLUME) {
            $items = [];
            foreach ($rawItems as $row) {
                if ($row['volumeLabel'] === '') {
                    continue;
                }
                $items[] = [
                    'id' => $row['id'],
                    'value' => $row['volumeLabel'],
                    'imageFileId' => 0,
                ];
            }
            self::sortSkuVolumeItemsByLabelAsc($items);

            return [
                'mode' => $mode,
                'items' => $items,
            ];
        }

        $ottenokXmlIds = [];
        foreach ($rawItems as $row) {
            if ($row['ottenokXmlId'] !== '') {
                $ottenokXmlIds[$row['ottenokXmlId']] = true;
            }
        }

        $shadesMap = ($shadesIblockId > 0 && $ottenokXmlIds !== [])
            ? self::loadSkuShadeItemsByXmlIds($shadesIblockId, array_keys($ottenokXmlIds))
            : [];

        $items = [];
        foreach ($rawItems as $row) {
            $xmlId = $row['ottenokXmlId'];
            if ($xmlId === '' || !isset($shadesMap[$xmlId])) {
                continue;
            }

            $shade = $shadesMap[$xmlId];
            $shadeName = trim((string) ($shade['NAME'] ?? ''));
            if ($shadeName === '') {
                continue;
            }

            $imageFileId = (int) ($shade['PICTURE_ID'] ?? 0);
            if ($imageFileId <= 0) {
                $imageFileId = (int) $row['productPictureId'];
            }

            $items[] = [
                'id' => $row['id'],
                'value' => $shadeName,
                'imageFileId' => $imageFileId > 0 ? $imageFileId : 0,
            ];
        }

        return [
            'mode' => self::SKU_VARIANT_MODE_SHADE,
            'items' => $items,
        ];
    }

    /**
     * @param mixed $value
     */
    private static function normalizeSkuGroupingPropertyValue($value): ?string
    {
        if ($value === null || $value === '' || $value === false) {
            return null;
        }
        if (is_array($value)) {
            $value = !empty($value) ? reset($value) : null;
            if ($value === null || $value === '') {
                return null;
            }
        }

        return (string) $value;
    }

    private static function buildSkuGroupingCacheKey(string $groupingValue): string
    {
        return md5($groupingValue);
    }

    /**
     * @param array<int, string> $enumXmlIdMap
     * @return array<int, true> visible element IDs as keys
     */
    private static function getVisibleSkuGroupElementIds(
        int $iblockId,
        string $groupingValue,
        int $shadesIblockId,
        array $enumXmlIdMap
    ): array {
        $rawItems = [];
        $rs = \CIBlockElement::GetList(
            ['SORT' => 'ASC', 'NAME' => 'ASC'],
            [
                'IBLOCK_ID' => $iblockId,
                'ACTIVE' => 'Y',
                'PROPERTY_' . self::SKU_GROUPING_PROPERTY_CODE => $groupingValue,
            ],
            false,
            false,
            [
                'ID',
                'PROPERTY_' . self::SKU_SHADE_PROPERTY_CODE,
            ]
        );

        while ($ob = $rs->GetNext()) {
            $enumId = self::coerceIblockListEnumId(
                $ob['PROPERTY_' . self::SKU_SHADE_PROPERTY_CODE . '_ENUM_ID'] ?? null
            );
            $ottenokXmlId = ($enumId !== null && isset($enumXmlIdMap[$enumId]))
                ? $enumXmlIdMap[$enumId]
                : '';

            $rawItems[] = [
                'ID' => (int) $ob['ID'],
                'OTTENOK_XML_ID' => trim((string) $ottenokXmlId),
            ];
        }

        $ottenokXmlIds = [];
        foreach ($rawItems as $row) {
            if ($row['OTTENOK_XML_ID'] !== '') {
                $ottenokXmlIds[$row['OTTENOK_XML_ID']] = true;
            }
        }

        $shadesMap = ($shadesIblockId > 0 && $ottenokXmlIds !== [])
            ? self::loadActiveShadeXmlIds($shadesIblockId, array_keys($ottenokXmlIds))
            : [];

        $visible = [];
        foreach ($rawItems as $row) {
            $xmlId = $row['OTTENOK_XML_ID'];
            if ($xmlId === '' || !isset($shadesMap[$xmlId])) {
                continue;
            }
            $visible[$row['ID']] = true;
        }

        return $visible;
    }

    /**
     * @return array<int, true>
     */
    private static function getVisibleSkuGroupElementIdsByVolume(int $iblockId, string $groupingValue): array
    {
        $visible = [];
        $rs = \CIBlockElement::GetList(
            ['SORT' => 'ASC', 'NAME' => 'ASC'],
            [
                'IBLOCK_ID' => $iblockId,
                'ACTIVE' => 'Y',
                'PROPERTY_' . self::SKU_GROUPING_PROPERTY_CODE => $groupingValue,
            ],
            false,
            false,
            [
                'ID',
                'PROPERTY_' . self::SKU_VOLUME_PROPERTY_CODE,
            ]
        );

        while ($ob = $rs->GetNext()) {
            $enumId = self::coerceIblockListEnumId(
                $ob['PROPERTY_' . self::SKU_VOLUME_PROPERTY_CODE . '_ENUM_ID'] ?? null
            );
            if ($enumId === null) {
                continue;
            }

            $volumeLabel = trim((string) (
                $ob['PROPERTY_' . self::SKU_VOLUME_PROPERTY_CODE . '_VALUE']
                ?? $ob['PROPERTY_' . self::SKU_VOLUME_PROPERTY_CODE]
                ?? ''
            ));
            if ($volumeLabel === '') {
                continue;
            }

            $visible[(int) $ob['ID']] = true;
        }

        return $visible;
    }

    /**
     * @param list<string> $xmlIds
     * @return array<string, true>
     */
    private static function loadActiveShadeXmlIds(int $shadesIblockId, array $xmlIds): array
    {
        $xmlIds = array_values(array_filter(array_unique(array_map('strval', $xmlIds))));
        if ($shadesIblockId <= 0 || $xmlIds === []) {
            return [];
        }

        $map = [];
        $rs = \CIBlockElement::GetList(
            ['SORT' => 'ASC', 'NAME' => 'ASC'],
            [
                'IBLOCK_ID' => $shadesIblockId,
                'ACTIVE' => 'Y',
                'XML_ID' => $xmlIds,
            ],
            false,
            false,
            ['ID', 'XML_ID']
        );

        while ($ob = $rs->GetNext()) {
            $xmlId = trim((string) ($ob['XML_ID'] ?? ''));
            if ($xmlId !== '') {
                $map[$xmlId] = true;
            }
        }

        return $map;
    }

    /**
     * @param list<string> $xmlIds
     * @return array<string, array{NAME: string, PICTURE_ID: int}>
     */
    private static function loadSkuShadeItemsByXmlIds(int $shadesIblockId, array $xmlIds): array
    {
        $xmlIds = array_values(array_filter(array_unique(array_map('strval', $xmlIds))));
        if ($shadesIblockId <= 0 || $xmlIds === []) {
            return [];
        }

        $map = [];
        $rs = \CIBlockElement::GetList(
            ['SORT' => 'ASC', 'NAME' => 'ASC'],
            [
                'IBLOCK_ID' => $shadesIblockId,
                'ACTIVE' => 'Y',
                'XML_ID' => $xmlIds,
            ],
            false,
            false,
            ['ID', 'NAME', 'XML_ID', 'DETAIL_PICTURE']
        );

        while ($ob = $rs->GetNext()) {
            $xmlId = trim((string) ($ob['XML_ID'] ?? ''));
            if ($xmlId === '') {
                continue;
            }

            $map[$xmlId] = [
                'NAME' => (string) ($ob['NAME'] ?? ''),
                'PICTURE_ID' => (int) ($ob['DETAIL_PICTURE'] ?? 0),
            ];
        }

        return $map;
    }

    /**
     * @param list<array{id: int, value: string, imageFileId: int}> $items
     */
    private static function sortSkuVolumeItemsByLabelAsc(array &$items): void
    {
        usort($items, static function (array $a, array $b): int {
            $keyA = self::skuVolumeLabelToSortKey((string) ($a['value'] ?? ''));
            $keyB = self::skuVolumeLabelToSortKey((string) ($b['value'] ?? ''));
            if ($keyA !== $keyB) {
                return $keyA <=> $keyB;
            }

            return strcmp((string) ($a['value'] ?? ''), (string) ($b['value'] ?? ''));
        });
    }

    /**
     * Числовой ключ для сортировки подписи объёма (мл/л) по возрастанию.
     */
    private static function skuVolumeLabelToSortKey(string $label): float
    {
        $label = mb_strtolower(str_replace(',', '.', trim($label)));
        if ($label === '') {
            return PHP_FLOAT_MAX;
        }

        $compact = preg_replace('/\h/u', '', $label) ?? $label;
        if (!preg_match('/(\d+(?:\.\d+)?)(мл|ml|л|l)?/u', $compact, $matches)) {
            return PHP_FLOAT_MAX;
        }

        $value = (float) $matches[1];
        $unit = $matches[2] ?? 'мл';

        if ($unit === 'л' || $unit === 'l') {
            return $value * 1000.0;
        }

        return $value;
    }

    /**
     * Нормализация кода товара из выгрузки отзывов (ML_ONLINER / штрихкод).
     */
    public static function normalizeCatalogImportCode(string $code): string
    {
        return trim($code);
    }

    /**
     * Карта код → ID элемента каталога: сначала CML2_BAR_CODE, иначе SHTRIKHKOD.
     *
     * @return array{
     *     found: array<string, int>,
     *     ambiguous: array<string, true>
     * }
     */
    public static function buildCatalogElementIdMapByImportCode(int $iblockId): array
    {
        $found = [];
        $ambiguous = [];

        if ($iblockId <= 0 || !Loader::includeModule('iblock')) {
            return [
                'found' => $found,
                'ambiguous' => $ambiguous,
            ];
        }

        $primaryByCode = [];
        $fallbackByCode = [];

        $res = \CIBlockElement::GetList(
            ['ID' => 'ASC'],
            ['IBLOCK_ID' => $iblockId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            false,
            [
                'ID',
                'PROPERTY_' . self::CATALOG_IMPORT_CODE_PROPERTY_PRIMARY,
                'PROPERTY_' . self::CATALOG_IMPORT_CODE_PROPERTY_FALLBACK,
            ]
        );

        while ($row = $res->Fetch()) {
            $elementId = (int) ($row['ID'] ?? 0);
            if ($elementId <= 0) {
                continue;
            }

            foreach (self::extractCatalogImportCodesFromElementRow(
                $row,
                self::CATALOG_IMPORT_CODE_PROPERTY_PRIMARY
            ) as $code) {
                $primaryByCode[$code][$elementId] = true;
            }

            foreach (self::extractCatalogImportCodesFromElementRow(
                $row,
                self::CATALOG_IMPORT_CODE_PROPERTY_FALLBACK
            ) as $code) {
                $fallbackByCode[$code][$elementId] = true;
            }
        }

        self::mergeCatalogImportCodeMap($found, $ambiguous, $primaryByCode);
        self::mergeCatalogImportCodeMap($found, $ambiguous, $fallbackByCode, true);

        return [
            'found' => $found,
            'ambiguous' => $ambiguous,
        ];
    }

    /**
     * Поиск элемента каталога по коду из старого ML_ONLINER.
     *
     * @param array{found: array<string, int>, ambiguous: array<string, true>}|null $map
     * @return array{id: int|null, status: 'empty'|'found'|'not_found'|'ambiguous'}
     */
    public static function findCatalogElementIdByImportCode(
        int $iblockId,
        string $code,
        ?array $map = null
    ): array {
        $normalized = self::normalizeCatalogImportCode($code);
        if ($normalized === '') {
            return [
                'id' => null,
                'status' => 'empty',
            ];
        }

        $map ??= self::buildCatalogElementIdMapByImportCode($iblockId);

        if (isset($map['ambiguous'][$normalized])) {
            return [
                'id' => null,
                'status' => 'ambiguous',
            ];
        }

        $elementId = (int) ($map['found'][$normalized] ?? 0);
        if ($elementId > 0) {
            return [
                'id' => $elementId,
                'status' => 'found',
            ];
        }

        return [
            'id' => null,
            'status' => 'not_found',
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private static function extractCatalogImportCodesFromElementRow(array $row, string $propertyCode): array
    {
        $candidates = [
            $row['PROPERTY_' . $propertyCode . '_VALUE'] ?? null,
            $row['PROPERTY_' . $propertyCode] ?? null,
        ];

        $codes = [];
        foreach ($candidates as $value) {
            if ($value === null || $value === false || $value === '') {
                continue;
            }
            if (is_array($value)) {
                foreach ($value as $item) {
                    if (is_array($item)) {
                        $item = $item['VALUE'] ?? $item['value'] ?? '';
                    }
                    $normalized = self::normalizeCatalogImportCode((string) $item);
                    if ($normalized !== '') {
                        $codes[$normalized] = true;
                    }
                }
                continue;
            }

            $normalized = self::normalizeCatalogImportCode((string) $value);
            if ($normalized !== '') {
                $codes[$normalized] = true;
            }
        }

        return array_keys($codes);
    }

    /**
     * @param array<string, int> $found
     * @param array<string, true> $ambiguous
     * @param array<string, array<int, true>> $source
     */
    private static function mergeCatalogImportCodeMap(
        array &$found,
        array &$ambiguous,
        array $source,
        bool $skipExisting = false
    ): void {
        foreach ($source as $code => $elementIds) {
            if ($skipExisting && (isset($found[$code]) || isset($ambiguous[$code]))) {
                continue;
            }

            $ids = array_keys($elementIds);
            if (count($ids) !== 1) {
                $ambiguous[$code] = true;
                unset($found[$code]);
                continue;
            }

            $found[$code] = $ids[0];
        }
    }

    /**
     * Outputs rel=canonical for a catalog section URL, not the current request URL.
     * Callers must pass the section page path so smart-filter SEF, pagination and sort stay out of canonical.
     */
    public static function addCatalogSectionCanonicalUrl(string $sectionPageUrl): void
    {
        $sectionPageUrl = trim($sectionPageUrl);
        if ($sectionPageUrl === '' || str_contains($sectionPageUrl, '#')) {
            return;
        }

        $request = Context::getCurrent()->getRequest();
        if ($request->isAjaxRequest()) {
            return;
        }

        if (class_exists(\TSolution::class) && \TSolution::checkAjaxRequest()) {
            return;
        }

        if (!preg_match('#^https?://#i', $sectionPageUrl)) {
            $sectionPageUrl = (string) \CHTTP::URN2URI($sectionPageUrl);
        }

        if ($sectionPageUrl === '') {
            return;
        }

        global $APPLICATION;
        $APPLICATION->AddHeadString(
            '<link rel="canonical" href="' . htmlspecialcharsbx($sectionPageUrl) . '" />',
            true
        );
    }

    /**
     * Resolves SECTION_PAGE_URL via CIBlockSection::GetNext() (computed field, not stored in DB).
     */
    public static function getIblockSectionPageUrl(int $iblockId, int $sectionId): string
    {
        if ($iblockId <= 0 || $sectionId <= 0 || !Loader::includeModule('iblock')) {
            return '';
        }

        $rs = \CIBlockSection::GetList(
            [],
            [
                'IBLOCK_ID' => $iblockId,
                'ID' => $sectionId,
                'GLOBAL_ACTIVE' => 'Y',
            ],
            false,
            ['ID', 'IBLOCK_ID', 'CODE', 'EXTERNAL_ID', 'IBLOCK_SECTION_ID', 'SECTION_PAGE_URL']
        );

        $row = $rs->GetNext();
        if (!is_array($row)) {
            return '';
        }

        $sectionPageUrl = trim((string) ($row['SECTION_PAGE_URL'] ?? ''));
        if ($sectionPageUrl === '' || str_contains($sectionPageUrl, '#')) {
            return '';
        }

        return $sectionPageUrl;
    }

    /**
     * Товары из завершённых заказов (статус F), по которым пользователь ещё не оставил отзыв.
     * Порядок: от более нового заказа к более старому.
     *
     * @return list<array{id: int, name: string, picture: string, url: string}>
     */
    public static function getProductsAwaitingReview(int $userId, string $siteId = ''): array
    {
        if ($userId <= 0 || !defined('DNK_CATALOG_IBLOCK_ID') || (int) DNK_CATALOG_IBLOCK_ID <= 0) {
            return [];
        }

        $siteId = trim($siteId);
        if ($siteId === '' && defined('SITE_ID')) {
            $siteId = (string) SITE_ID;
        }
        if ($siteId === '') {
            return [];
        }

        if (
            !Loader::includeModule('sale')
            || !Loader::includeModule('iblock')
            || !Loader::includeModule('catalog')
        ) {
            return [];
        }

        $elementIds = self::collectPurchasedCatalogElementIds($userId, $siteId);
        if ($elementIds === []) {
            return [];
        }

        $products = self::loadCatalogProductsForReview($elementIds);
        if ($products === []) {
            return [];
        }

        $reviewedPostIds = self::findReviewedBlogPostIds($userId, $products);

        $awaiting = [];
        foreach ($elementIds as $elementId) {
            if (!isset($products[$elementId])) {
                continue;
            }

            $product = $products[$elementId];
            if ($product['post_id'] > 0 && isset($reviewedPostIds[$product['post_id']])) {
                continue;
            }

            $awaiting[] = [
                'id' => $elementId,
                'name' => $product['name'],
                'picture' => $product['picture'],
                'url' => $product['url'],
            ];
        }

        return $awaiting;
    }

    /**
     * Уникальные ID элементов каталога из корзин завершённых заказов, от нового заказа к старому.
     *
     * @return list<int>
     */
    private static function collectPurchasedCatalogElementIds(int $userId, string $siteId): array
    {
        $rows = BasketTable::getList([
            'select' => ['ID', 'PRODUCT_ID'],
            'filter' => [
                '=ORDER.USER_ID' => $userId,
                '=ORDER.STATUS_ID' => self::FINISHED_ORDER_STATUS_ID,
                '=ORDER.CANCELED' => 'N',
                '=ORDER.LID' => $siteId,
                '=MODULE' => 'catalog',
                '>ORDER_ID' => 0,
                '>PRODUCT_ID' => 0,
            ],
            'order' => [
                'ORDER.DATE_INSERT' => 'DESC',
                'ID' => 'ASC',
            ],
        ]);

        $productIds = [];
        while ($row = $rows->fetch()) {
            $productId = (int) ($row['PRODUCT_ID'] ?? 0);
            if ($productId > 0) {
                $productIds[] = $productId;
            }
        }

        if ($productIds === []) {
            return [];
        }

        $parentsByOfferId = \CCatalogSku::getProductList(array_values(array_unique($productIds)));
        if (!is_array($parentsByOfferId)) {
            $parentsByOfferId = [];
        }

        $elementIds = [];
        $seen = [];
        foreach ($productIds as $productId) {
            $elementId = (int) ($parentsByOfferId[$productId]['ID'] ?? $productId);
            if ($elementId <= 0 || isset($seen[$elementId])) {
                continue;
            }

            $seen[$elementId] = true;
            $elementIds[] = $elementId;
        }

        return $elementIds;
    }

    /**
     * Активные товары каталога с адресом карточки и ID поста блога отзывов.
     *
     * @param list<int> $elementIds
     * @return array<int, array{name: string, picture: string, url: string, post_id: int}>
     */
    private static function loadCatalogProductsForReview(array $elementIds): array
    {
        $catalogIblockId = (int) DNK_CATALOG_IBLOCK_ID;
        $certificateIblockId = defined('DNK_CERTIFICATE_CATALOG_IBLOCK_ID')
            ? (int) DNK_CERTIFICATE_CATALOG_IBLOCK_ID
            : 0;
        if ($certificateIblockId > 0 && $certificateIblockId === $catalogIblockId) {
            return [];
        }

        $res = \CIBlockElement::GetList(
            [],
            [
                'IBLOCK_ID' => $catalogIblockId,
                'ID' => $elementIds,
                'ACTIVE' => 'Y',
            ],
            false,
            false,
            [
                'ID',
                'IBLOCK_ID',
                'IBLOCK_SECTION_ID',
                'CODE',
                'EXTERNAL_ID',
                'IBLOCK_CODE',
                'IBLOCK_EXTERNAL_ID',
                'IBLOCK_TYPE_ID',
                'NAME',
                'PREVIEW_PICTURE',
                'DETAIL_PICTURE',
                'DETAIL_PAGE_URL',
                'PROPERTY_BLOG_POST_ID',
            ]
        );

        $products = [];
        while ($row = $res->GetNext(false)) {
            if (!is_array($row)) {
                continue;
            }

            $elementId = (int) ($row['ID'] ?? 0);
            $detailUrl = trim((string) ($row['DETAIL_PAGE_URL'] ?? ''));
            if ($elementId <= 0 || $detailUrl === '' || str_contains($detailUrl, '#')) {
                continue;
            }

            $pictureId = (int) ($row['PREVIEW_PICTURE'] ?? 0);
            if ($pictureId <= 0) {
                $pictureId = (int) ($row['DETAIL_PICTURE'] ?? 0);
            }
            $picture = $pictureId > 0 ? (string) \CFile::GetPath($pictureId) : '';

            $products[$elementId] = [
                'name' => trim((string) ($row['NAME'] ?? '')),
                'picture' => $picture,
                'url' => $detailUrl . self::REVIEW_COMMENT_ANCHOR,
                'post_id' => (int) ($row['PROPERTY_BLOG_POST_ID_VALUE'] ?? 0),
            ];
        }

        return $products;
    }

    /**
     * ID постов блога, на которые пользователь уже оставил корневой отзыв.
     *
     * @param array<int, array{name: string, picture: string, url: string, post_id: int}> $products
     * @return array<int, true>
     */
    private static function findReviewedBlogPostIds(int $userId, array $products): array
    {
        if (!Loader::includeModule('blog')) {
            return [];
        }

        $postIds = [];
        foreach ($products as $product) {
            if ($product['post_id'] > 0) {
                $postIds[$product['post_id']] = $product['post_id'];
            }
        }
        if ($postIds === []) {
            return [];
        }

        $comments = CommentTable::getList([
            'select' => ['POST_ID'],
            'filter' => [
                '=AUTHOR_ID' => $userId,
                '@POST_ID' => array_values($postIds),
                [
                    'LOGIC' => 'OR',
                    ['=PARENT_ID' => null],
                    ['=PARENT_ID' => 0],
                ],
            ],
        ]);

        $reviewed = [];
        while ($comment = $comments->fetch()) {
            $postId = (int) ($comment['POST_ID'] ?? 0);
            if ($postId > 0) {
                $reviewed[$postId] = true;
            }
        }

        return $reviewed;
    }
}
