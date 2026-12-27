<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Loader;

/**
 * IMSHOP OTP hooks: registration data fields and Aspro phone-auth availability.
 */
final class ImshopOtpEvents
{
    public static function onOtpAvailabilityCheck(Event $event): ?EventResult
    {
        if (!Loader::includeModule('aspro.premier') || !class_exists(\Aspro\Premier\PhoneAuth::class)) {
            return null;
        }

        $options = \Aspro\Premier\PhoneAuth::getOptions();
        if (!is_array($options) || !array_key_exists(3, $options) || $options[3]) {
            return null;
        }

        return new EventResult(EventResult::SUCCESS, [
            'ERROR' => 'Авторизация по телефону недоступна',
        ]);
    }

    public static function onOtpRegistrationDataBuild(Event $event): ?EventResult
    {
        $response = $event->getParameter('RESPONSE');
        if (!is_array($response) || !is_array($response['dataRequired'] ?? null)) {
            return null;
        }

        foreach (['allowSms', 'allowEmail'] as $field) {
            if (!in_array($field, $response['dataRequired'], true)) {
                $response['dataRequired'][] = $field;
            }
        }

        $response['availableNotifications'] = [
            [
                'id' => 'email',
                'title' => 'Я согласен получать Email рассылку [см. текст](https://dnk.by/info/politika-konfidentsialnosti/)',
            ],
            [
                'id' => 'sms',
                'title' => 'Я согласен получать SMS [см. текст](https://dnk.by/info/politika-konfidentsialnosti/)',
            ],
        ];

        return new EventResult(EventResult::SUCCESS, [
            'RESPONSE' => $response,
        ]);
    }
}
