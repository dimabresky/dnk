<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Grid\Declension;

/**
 * IMSHOP user/profile hooks formerly inlined in bx.imshop.integration.
 */
final class ImshopUserEvents
{
    /** Сумма покупок для перехода: уровень 1 → 2 и 2 → 3. */
    private const LOYALTY_LEVEL_THRESHOLDS = [
        1 => 300.0,
        2 => 800.0,
    ];

    public static function onUserProfileBuild(Event $event): ?EventResult
    {
        $user = $event->getParameter('USER');
        if (!is_array($user)) {
            return null;
        }

        $userId = (int) $event->getParameter('USER_ID');
        $phone = preg_replace('/\D+/', '', (string) ($user['phone'] ?? '')) ?: '';
        if ($phone !== '') {
            $user['cardNumber'] = $phone;
        }

        $user['bonuses'] = self::number(Utils::getAsproBonusBalance($userId));
        $user['units'] = (new Declension('бонус', 'бонуса', 'бонусов'))
            ->get((int) $user['bonuses']);

        $keptProgram = self::asproLoyaltyProgram($userId);
        unset($user['loyaltyProgram']);

        $loyalty = Utils::getUserUfLoyaltyDisplayData($userId);
        if (is_array($loyalty)) {
            $program = [
                'currentLevelTitle' => (string) $loyalty['name'],
            ];
            $nextName = trim((string) ($loyalty['next_name'] ?? ''));
            $nextCost = $loyalty['next_level_cost'] ?? null;
            if ($nextName !== '' && is_numeric($nextCost) && (float) $nextCost > 0.0) {
                $program['nextLevelDescription'] = 'Ещё '
                    . number_format(Utils::roundMoney((float) $nextCost), 2, ',', ' ')
                    . ' BYN покупок до '
                    . $nextName;
            }
            $threshold = self::LOYALTY_LEVEL_THRESHOLDS[(int) $loyalty['level']] ?? null;
            if ($threshold !== null && is_numeric($nextCost) && (float) $nextCost > 0.0) {
                $program['progress'] = self::loyaltyProgress((float) $nextCost, $threshold);
            }
            $benefits = Utils::getLoyaltyBenefitLines((int) $loyalty['level']);
            if ($benefits !== []) {
                $program['benefits'] = $benefits;
            }
            $user['loyaltyProgram'] = $program;
        } elseif ($keptProgram !== []) {
            $user['loyaltyProgram'] = $keptProgram;
        }

        $user['agreements'] = [
            [
                'id' => '1',
                'title' => 'Согласие на обработку персональных данных',
                'purpose' => 'Стандартное соглашение на обработку персональных данных',
                'dataUsed' => [],
                'duration' => '',
                'requiredFields' => [],
                'checked' => UserConsentService::hasActiveConsent($userId, 1),
                'dependencies' => [],
                'fullTextUrl' => 'https://dnk.by/info/politika-konfidentsialnosti/',
                'needReconsent' => false,
            ],
        ];

        return new EventResult(EventResult::SUCCESS, [
            'USER' => $user,
        ]);
    }

    public static function onTechnicalEmailCheck(Event $event): EventResult
    {
        $email = (string) $event->getParameter('EMAIL');

        return new EventResult(EventResult::SUCCESS, [
            'TECHNICAL' => Utils::isTechnicalBuyerEmail($email),
        ]);
    }

    public static function onUserRegistered(Event $event): void
    {
        $userId = (int) $event->getParameter('USER_ID');
        if ($userId <= 0) {
            return;
        }

        $fields = [
            'USER_ID' => $userId,
            'ID' => $userId,
        ];
        UserAddEvents::onAfterUserRegister($fields);
    }

    public static function onOrderBuyerCreated(Event $event): void
    {
        $userId = (int) $event->getParameter('USER_ID');
        if ($userId <= 0) {
            return;
        }

        $fields = [
            'USER_ID' => $userId,
            'ID' => $userId,
        ];
        UserAddEvents::onAfterUserRegister($fields);
    }

    public static function onUserAuthorized(Event $event): void
    {
        $userId = (int) $event->getParameter('USER_ID');
        if ($userId <= 0) {
            return;
        }

        $user = ['ID' => $userId];
        UserAddEvents::onAfterUserAuthorize($user);
    }

    /**
     * Former module appendLoyalty fallback when UF loyalty is empty.
     *
     * @return array<string, mixed>
     */
    private static function asproLoyaltyProgram(int $userId): array
    {
        $level = Utils::getUserBonusClientLevelDisplayData($userId);
        $loyalty = [];
        $title = trim((string) ($level['name'] ?? ''));
        if ($title !== '') {
            $loyalty['currentLevelTitle'] = $title;
        }
        if (
            ($level['show_next_level'] ?? false) === true
            && isset($level['next_level_cost'])
            && is_numeric($level['next_level_cost'])
        ) {
            $loyalty['nextLevelDescription'] = 'Совершите покупку на '
                . self::number((float) $level['next_level_cost'])
                . ' рублей до следующего уровня';
        }

        return $loyalty;
    }

    /**
     * Процент уже пройденного порога. Целое, если десятых нет.
     */
    private static function loyaltyProgress(float $remaining, float $threshold): int|float
    {
        if ($threshold <= 0.0) {
            return 0;
        }

        $percent = ($threshold - $remaining) / $threshold * 100;
        $percent = max(0.0, min(100.0, $percent));
        $text = number_format(round($percent, 1), 1, '.', '');
        if (str_ends_with($text, '.0')) {
            return (int) $text;
        }

        return (float) $text;
    }

    private static function number(float $value): int|float
    {
        $rounded = round($value, 2);
        if (abs($rounded - round($rounded)) < 0.001) {
            return (int) round($rounded);
        }

        return $rounded;
    }
}
