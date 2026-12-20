<?php

namespace Dnk\PhpInterface;

use Bitrix\Main\Type\DateTime;

/**
 * Агент: POST данных пользователя после регистрации на DNK_USER_REGISTER_EXPORT_ENDPOINT.
 * Зарегистрировать в админке: агенты — PHP-строка:
 * \Dnk\PhpInterface\UserRegisterExportQueueAgent::runUserRegisterExportQueueAgent();
 * Интервал — DNK_USER_REGISTER_EXPORT_AGENT_INTERVAL (сек), периодический.
 */
final class UserRegisterExportQueueAgent
{
    private const AUDIT_TYPE = 'DNK_USER_REGISTER_EXPORT_QUEUE';

    public static function runUserRegisterExportQueueAgent(): string
    {
        $return = "\\Dnk\\PhpInterface\\UserRegisterExportQueueAgent::runUserRegisterExportQueueAgent();";

        $endpoint = defined('DNK_USER_REGISTER_EXPORT_ENDPOINT') ? trim((string)DNK_USER_REGISTER_EXPORT_ENDPOINT) : '';
        if ($endpoint === '') {
            return $return;
        }

        $lock = Utils::acquireAgentLock('user_register_export_queue');
        if ($lock['handle'] === null) {
            if ($lock['reason'] !== 'busy') {
                Utils::logAgentEvent(
                    self::AUDIT_TYPE . '_LOCK',
                    'WARNING',
                    'UserRegisterExportQueueAgent lock unavailable',
                    '',
                    ['reason' => $lock['reason']]
                );
            }

            return $return;
        }

        try {
            self::processQueue();
        } catch (\Throwable $e) {
            Utils::logAgentEvent(
                self::AUDIT_TYPE . '_EXCEPTION',
                'ERROR',
                'UserRegisterExportQueueAgent uncaught exception: ' . $e->getMessage()
            );
        } finally {
            Utils::releaseAgentLock($lock['handle']);
        }

        return $return;
    }

    private static function processQueue(): void
    {
        $batch = defined('DNK_USER_REGISTER_EXPORT_QUEUE_BATCH') ? (int)DNK_USER_REGISTER_EXPORT_QUEUE_BATCH : 10;
        if ($batch < 1) {
            $batch = 10;
        }
        $maxAttempts = defined('DNK_USER_REGISTER_EXPORT_MAX_ATTEMPTS') ? (int)DNK_USER_REGISTER_EXPORT_MAX_ATTEMPTS : 5;
        if ($maxAttempts < 1) {
            $maxAttempts = 5;
        }

        $result = UserRegisterExportQueueTable::getList([
            'select' => ['ID', 'USER_ID', 'ATTEMPTS'],
            'filter' => ['=STATUS' => UserRegisterExportQueueTable::STATUS_PENDING],
            'order' => ['ID' => 'ASC'],
            'limit' => $batch,
        ]);

        while ($row = $result->fetch()) {
            $id = (int)$row['ID'];
            $userId = (int)$row['USER_ID'];
            $attempts = (int)$row['ATTEMPTS'];

            $errorDetail = '';
            try {
                $ok = Utils::tryPostUserRegisterExportAndUpdateXmlId($userId, $errorDetail);
            } catch (\Throwable $e) {
                $ok = false;
                $errorDetail = $e->getMessage();
            }

            if ($ok) {
                UserRegisterExportQueueTable::delete($id);

                continue;
            }

            $attempts++;
            $exhausted = $attempts >= $maxAttempts;
            $lastError = $errorDetail !== '' ? $errorDetail : 'unknown';
            UserRegisterExportQueueTable::update($id, [
                'STATUS' => $exhausted
                    ? UserRegisterExportQueueTable::STATUS_ERROR
                    : UserRegisterExportQueueTable::STATUS_PENDING,
                'ATTEMPTS' => $attempts,
                'LAST_ERROR' => $lastError,
                'DATE_UPDATE' => new DateTime(),
            ]);

            Utils::logAgentEvent(
                $exhausted ? self::AUDIT_TYPE . '_EXHAUSTED' : self::AUDIT_TYPE . '_FAIL',
                $exhausted ? 'ERROR' : 'WARNING',
                $exhausted
                    ? 'User register export retries exhausted'
                    : 'User register export failure',
                (string)$userId,
                [
                    'queue_id' => $id,
                    'user_id' => $userId,
                    'attempts' => $attempts,
                    'error' => $lastError,
                ]
            );
        }
    }
}
