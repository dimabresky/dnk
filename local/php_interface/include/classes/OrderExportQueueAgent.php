<?php

namespace Dnk\PhpInterface;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\HttpClient;

/**
 * Агент крона: выборка очереди и отправка JSON на endpoint.
 */
final class OrderExportQueueAgent
{
    private const AUDIT_TYPE = 'DNK_ORDER_EXPORT_QUEUE';

    public static function runQueueAgent(): string
    {
        $return = "\\Dnk\\PhpInterface\\OrderExportQueueAgent::runQueueAgent();";

        $endpoint = defined('DNK_ORDER_EXPORT_ENDPOINT') ? (string)DNK_ORDER_EXPORT_ENDPOINT : '';
        if ($endpoint === '') {
            return $return;
        }

        $lock = Utils::acquireAgentLock('order_export_queue');
        if ($lock['handle'] === null) {
            if ($lock['reason'] !== 'busy') {
                Utils::logAgentEvent(
                    self::AUDIT_TYPE . '_LOCK',
                    'WARNING',
                    'OrderExportQueueAgent lock unavailable',
                    '',
                    ['reason' => $lock['reason']]
                );
            }

            return $return;
        }

        try {
            self::processQueue($endpoint);
        } catch (\Throwable $e) {
            Utils::logAgentEvent(
                self::AUDIT_TYPE . '_EXCEPTION',
                'ERROR',
                'OrderExportQueueAgent uncaught exception: ' . $e->getMessage()
            );
        } finally {
            Utils::releaseAgentLock($lock['handle']);
        }

        return $return;
    }

    private static function processQueue(string $endpoint): void
    {
        $batch = defined('DNK_ORDER_EXPORT_QUEUE_BATCH') ? (int)DNK_ORDER_EXPORT_QUEUE_BATCH : 10;
        if ($batch < 1) {
            $batch = 10;
        }
        $maxAttempts = defined('DNK_ORDER_EXPORT_MAX_ATTEMPTS') ? (int)DNK_ORDER_EXPORT_MAX_ATTEMPTS : 5;
        if ($maxAttempts < 1) {
            $maxAttempts = 5;
        }

        $result = OrderExportQueueTable::getList([
            'select' => ['ID', 'ORDER_ID', 'PAYLOAD', 'ATTEMPTS'],
            'filter' => ['=STATUS' => OrderExportQueueTable::STATUS_PENDING],
            'order' => ['ID' => 'ASC'],
            'limit' => $batch,
        ]);

        while ($row = $result->fetch()) {
            $id = (int)$row['ID'];
            $orderId = (int)$row['ORDER_ID'];
            $payload = (string)$row['PAYLOAD'];
            $attempts = (int)$row['ATTEMPTS'];

            $sendResult = self::sendPayload($endpoint, $payload);
            if ($sendResult['ok']) {
                OrderExportQueueTable::delete($id);
                continue;
            }

            $attempts++;
            $exhausted = $attempts >= $maxAttempts;
            OrderExportQueueTable::update($id, [
                'STATUS' => $exhausted
                    ? OrderExportQueueTable::STATUS_ERROR
                    : OrderExportQueueTable::STATUS_PENDING,
                'ATTEMPTS' => $attempts,
                'LAST_ERROR' => $sendResult['error'],
                'DATE_UPDATE' => new DateTime(),
            ]);

            Utils::logAgentEvent(
                $exhausted ? self::AUDIT_TYPE . '_EXHAUSTED' : self::AUDIT_TYPE . '_FAIL',
                $exhausted ? 'ERROR' : 'WARNING',
                $exhausted
                    ? 'Order export retries exhausted'
                    : 'Order export HTTP/API failure',
                (string)$orderId,
                [
                    'queue_id' => $id,
                    'order_id' => $orderId,
                    'attempts' => $attempts,
                    'http_status' => $sendResult['http_status'],
                    'error' => $sendResult['error'],
                ]
            );
        }
    }

    /**
     * @return array{ok: bool, error: string, http_status: int|null}
     */
    private static function sendPayload(string $url, string $body): array
    {
        $http = new HttpClient([
            'socketTimeout' => 15,
            'streamTimeout' => 15,
        ]);
        $http->setHeader('Content-Type', 'application/json; charset=UTF-8');

        if (defined('DNK_ORDER_EXPORT_LOGIN') && defined('DNK_ORDER_EXPORT_PASSWORD')) {
            $http->setAuthorization((string)DNK_ORDER_EXPORT_LOGIN, (string)DNK_ORDER_EXPORT_PASSWORD);
        }

        try {
            $response = $http->post($url, $body);
        } catch (\Throwable $e) {
            return [
                'ok' => false,
                'error' => $e->getMessage(),
                'http_status' => null,
            ];
        }

        $status = $http->getStatus();
        if ($status >= 200 && $status < 300) {
            return ['ok' => true, 'error' => '', 'http_status' => $status];
        }

        $err = 'HTTP ' . $status;
        if (is_string($response) && $response !== '') {
            $err .= ': ' . mb_substr($response, 0, 500);
        }

        return [
            'ok' => false,
            'error' => $err,
            'http_status' => $status,
        ];
    }
}
