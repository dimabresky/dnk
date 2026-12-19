<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Data\Cache;

/**
 * Sliding-window rate limiter backed by Bitrix Data\Cache (TTL = window).
 *
 * Buckets are independent; callers typically combine IP + session (or user) keys.
 */
final class RateLimiter
{
    private const CACHE_DIR = '/dnk/rate_limit';

    public const SMS_SHORT_MAX = 5;
    public const SMS_SHORT_WINDOW = 900; // 15 minutes
    public const SMS_HOUR_MAX = 10;
    public const SMS_HOUR_WINDOW = 3600;

    public const BIRTHDAY_SHORT_MAX = 1;
    public const BIRTHDAY_SHORT_WINDOW = 600; // 10 minutes
    public const BIRTHDAY_DAY_MAX = 3;
    public const BIRTHDAY_DAY_WINDOW = 86400;

    /**
     * @return array{allowed: bool, retryAfter: int, message: string}
     */
    public static function assertSmsSendAllowed(): array
    {
        $ip = self::clientIp();
        $session = self::sessionBucket();

        return self::attemptAll(
            [
                [
                    'key' => 'sms:ip:short:' . $ip,
                    'max' => self::SMS_SHORT_MAX,
                    'window' => self::SMS_SHORT_WINDOW,
                ],
                [
                    'key' => 'sms:ip:hour:' . $ip,
                    'max' => self::SMS_HOUR_MAX,
                    'window' => self::SMS_HOUR_WINDOW,
                ],
                [
                    'key' => 'sms:session:short:' . $session,
                    'max' => self::SMS_SHORT_MAX,
                    'window' => self::SMS_SHORT_WINDOW,
                ],
                [
                    'key' => 'sms:session:hour:' . $session,
                    'max' => self::SMS_HOUR_MAX,
                    'window' => self::SMS_HOUR_WINDOW,
                ],
            ],
            'Слишком много попыток отправки SMS. Подождите и попробуйте позже.'
        );
    }

    /**
     * @return array{allowed: bool, retryAfter: int, message: string}
     */
    public static function assertBirthdayChangeAllowed(int $userId): array
    {
        $ip = self::clientIp();
        $userKey = $userId > 0 ? (string)$userId : '0';

        return self::attemptAll(
            [
                [
                    'key' => 'birthday:user:short:' . $userKey,
                    'max' => self::BIRTHDAY_SHORT_MAX,
                    'window' => self::BIRTHDAY_SHORT_WINDOW,
                ],
                [
                    'key' => 'birthday:user:day:' . $userKey,
                    'max' => self::BIRTHDAY_DAY_MAX,
                    'window' => self::BIRTHDAY_DAY_WINDOW,
                ],
                [
                    'key' => 'birthday:ip:short:' . $ip,
                    'max' => self::BIRTHDAY_SHORT_MAX,
                    'window' => self::BIRTHDAY_SHORT_WINDOW,
                ],
                [
                    'key' => 'birthday:ip:day:' . $ip,
                    'max' => self::BIRTHDAY_DAY_MAX,
                    'window' => self::BIRTHDAY_DAY_WINDOW,
                ],
            ],
            'Слишком много заявок на смену даты рождения. Попробуйте позже.'
        );
    }

    /**
     * Client IP from Bitrix request (REMOTE_ADDR; X-Forwarded-For only when trusted proxies are configured).
     */
    public static function clientIp(): string
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return self::sanitizeIp((string)($_SERVER['REMOTE_ADDR'] ?? ''));
        }

        $remote = (string)$context->getRequest()->getRemoteAddress();

        return self::sanitizeIp($remote !== '' ? $remote : (string)($_SERVER['REMOTE_ADDR'] ?? ''));
    }

    public static function sessionBucket(): string
    {
        $sessionId = '';
        try {
            $session = Application::getInstance()->getSession();
            if ($session->isStarted()) {
                $sessionId = (string)$session->getId();
            }
        } catch (\Throwable) {
            $sessionId = '';
        }

        if ($sessionId === '' && session_status() === PHP_SESSION_ACTIVE) {
            $sessionId = (string)session_id();
        }

        if ($sessionId === '') {
            // Stable fallback for the current hit when session is unavailable.
            $sessionId = 'nosession:' . self::clientIp();
        }

        return $sessionId;
    }

    /**
     * @param list<array{key: string, max: int, window: int}> $limits
     * @return array{allowed: bool, retryAfter: int, message: string}
     */
    public static function attemptAll(array $limits, string $denyMessage): array
    {
        $now = time();
        $maxRetryAfter = 0;

        foreach ($limits as $limit) {
            $key = (string)($limit['key'] ?? '');
            $max = (int)($limit['max'] ?? 0);
            $window = (int)($limit['window'] ?? 0);
            if ($key === '' || $max <= 0 || $window <= 0) {
                continue;
            }

            $timestamps = self::readTimestamps($key, $window, $now);
            if (count($timestamps) >= $max) {
                $oldest = (int)($timestamps[0] ?? $now);
                $retryAfter = max(1, $oldest + $window - $now);
                $maxRetryAfter = max($maxRetryAfter, $retryAfter);
            }
        }

        if ($maxRetryAfter > 0) {
            return [
                'allowed' => false,
                'retryAfter' => $maxRetryAfter,
                'message' => $denyMessage,
            ];
        }

        foreach ($limits as $limit) {
            $key = (string)($limit['key'] ?? '');
            $max = (int)($limit['max'] ?? 0);
            $window = (int)($limit['window'] ?? 0);
            if ($key === '' || $max <= 0 || $window <= 0) {
                continue;
            }

            $timestamps = self::readTimestamps($key, $window, $now);
            $timestamps[] = $now;
            self::writeTimestamps($key, $window, $timestamps);
        }

        return [
            'allowed' => true,
            'retryAfter' => 0,
            'message' => '',
        ];
    }

    /**
     * @return list<int>
     */
    private static function readTimestamps(string $bucketKey, int $windowSeconds, int $now): array
    {
        $cache = Cache::createInstance();
        $cacheId = self::cacheId($bucketKey);
        $timestamps = [];

        if ($cache->initCache($windowSeconds, $cacheId, self::CACHE_DIR)) {
            $vars = $cache->getVars();
            if (is_array($vars)) {
                foreach ($vars as $ts) {
                    $timestamps[] = (int)$ts;
                }
            }
        }

        $cutoff = $now - $windowSeconds;

        return array_values(array_filter(
            $timestamps,
            static fn(int $ts): bool => $ts >= $cutoff
        ));
    }

    /**
     * @param list<int> $timestamps
     */
    private static function writeTimestamps(string $bucketKey, int $windowSeconds, array $timestamps): void
    {
        $cache = Cache::createInstance();
        $cacheId = self::cacheId($bucketKey);
        $cache->forceRewriting(true);

        if ($cache->startDataCache($windowSeconds, $cacheId, self::CACHE_DIR)) {
            $cache->endDataCache(array_values($timestamps));
        }
    }

    private static function cacheId(string $bucketKey): string
    {
        return 'dnk_rl_' . md5($bucketKey);
    }

    private static function sanitizeIp(string $ip): string
    {
        $ip = trim($ip);
        if ($ip === '') {
            return 'unknown';
        }

        // Strip port from IPv4 "a.b.c.d:port" (non-standard but seen behind some proxies).
        if (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d+$/', $ip, $m) === 1) {
            $ip = $m[1];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return 'invalid';
        }

        return $ip;
    }
}
