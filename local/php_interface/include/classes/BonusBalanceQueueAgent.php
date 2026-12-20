<?php

namespace Dnk\PhpInterface;

use Bitrix\Main\Type\DateTime;

/**
 * Агент: обработка очереди запроса бонусного баланса по телефону.
 * Зарегистрировать в админке: агенты — PHP-строка:
 * \Dnk\PhpInterface\BonusBalanceQueueAgent::runBonusBalanceQueueAgent();
 * Интервал — DNK_BONUS_BALANCE_AGENT_INTERVAL (сек), периодический.
 */
final class BonusBalanceQueueAgent
{
    private const AUDIT_TYPE = 'DNK_BONUS_BALANCE_QUEUE';

    public static function runBonusBalanceQueueAgent(): string
    {
        $return = "\\Dnk\\PhpInterface\\BonusBalanceQueueAgent::runBonusBalanceQueueAgent();";

        $endpoint = defined('DNK_BONUS_ENDPOINT') ? trim((string)DNK_BONUS_ENDPOINT) : '';
        if ($endpoint === '') {
            return $return;
        }

        $lock = Utils::acquireAgentLock('bonus_balance_queue');
        if ($lock['handle'] === null) {
            if ($lock['reason'] !== 'busy') {
                Utils::logAgentEvent(
                    self::AUDIT_TYPE . '_LOCK',
                    'WARNING',
                    'BonusBalanceQueueAgent lock unavailable',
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
                'BonusBalanceQueueAgent uncaught exception: ' . $e->getMessage()
            );
        } finally {
            Utils::releaseAgentLock($lock['handle']);
        }

        return $return;
    }

    private static function processQueue(): void
    {
        $batch = defined('DNK_BONUS_BALANCE_QUEUE_BATCH') ? (int)DNK_BONUS_BALANCE_QUEUE_BATCH : 10;
        if ($batch < 1) {
            $batch = 10;
        }
        $maxAttempts = defined('DNK_BONUS_BALANCE_QUEUE_MAX_ATTEMPTS') ? (int)DNK_BONUS_BALANCE_QUEUE_MAX_ATTEMPTS : 5;
        if ($maxAttempts < 1) {
            $maxAttempts = 5;
        }

        $result = BonusBalanceQueueTable::getList([
            'select' => ['ID', 'USER_ID', 'ATTEMPTS'],
            'filter' => ['=STATUS' => BonusBalanceQueueTable::STATUS_PENDING],
            'order' => ['ID' => 'ASC'],
            'limit' => $batch,
        ]);

        while ($row = $result->fetch()) {
            $id = (int)$row['ID'];
            $userId = (int)$row['USER_ID'];
            $attempts = (int)$row['ATTEMPTS'];

            $errorDetail = '';
            try {
                $ok = Utils::trySyncDnkImportBonusesForUserByPhone($userId, $errorDetail);
            } catch (\Throwable $e) {
                $ok = false;
                $errorDetail = $e->getMessage();
            }

            if ($ok) {
                BonusBalanceQueueTable::delete($id);

                continue;
            }

            $attempts++;
            $exhausted = $attempts >= $maxAttempts;
            $lastError = $errorDetail !== '' ? $errorDetail : 'unknown';
            BonusBalanceQueueTable::update($id, [
                'STATUS' => $exhausted
                    ? BonusBalanceQueueTable::STATUS_ERROR
                    : BonusBalanceQueueTable::STATUS_PENDING,
                'ATTEMPTS' => $attempts,
                'LAST_ERROR' => $lastError,
                'DATE_UPDATE' => new DateTime(),
            ]);

            Utils::logAgentEvent(
                $exhausted ? self::AUDIT_TYPE . '_EXHAUSTED' : self::AUDIT_TYPE . '_FAIL',
                $exhausted ? 'ERROR' : 'WARNING',
                $exhausted
                    ? 'Bonus balance sync retries exhausted'
                    : 'Bonus balance sync failure',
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
