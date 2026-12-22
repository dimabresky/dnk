<?php

/**
 * Aspro phone SMS-code check endpoint (AUTH login + registration confirm).
 *
 * AUTH=Y (login): verify SMS for an existing phone-auth user.
 * Otherwise (registration confirm): verify SMS only.
 *
 * Important: CUser::VerifyPhoneCode() may set CONFIRMED=Y as a side effect.
 * Never gate success on a pre-verify CONFIRMED snapshot — that rejects the
 * first valid code for newly registered inactive users.
 */

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\UserPhoneAuthTable;
use Bitrix\Main\UserTable;

$phoneNumber = (string) ($_REQUEST['USER_PHONE_NUMBER'] ?? '');
$smsCode = (string) ($_REQUEST['SMS_CODE'] ?? '');
$isAuth = (string) ($_REQUEST['AUTH'] ?? '') === 'Y';

if ($phoneNumber === '') {
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}

if ($isAuth) {
    $phoneAuthRow = UserPhoneAuthTable::getList([
        'filter' => [
            '=PHONE_NUMBER' => UserPhoneAuthTable::normalizePhoneNumber($phoneNumber),
        ],
        'limit' => 1,
    ])->fetch();

    $userRow = false;
    if (is_array($phoneAuthRow) && (int) ($phoneAuthRow['USER_ID'] ?? 0) > 0) {
        $userRow = UserTable::getList([
            'select' => ['ID', 'ACTIVE'],
            'filter' => ['=ID' => (int) $phoneAuthRow['USER_ID']],
            'limit' => 1,
        ])->fetch();
    }

    if (is_array($userRow)) {
        $userId = \CUser::VerifyPhoneCode($phoneNumber, $smsCode);
        // Success is VerifyPhoneCode only — do not require a stale CONFIRMED=Y
        // snapshot taken before verification (Bug: first valid code returned false).
        echo $userId ? 'true' : 'false';
    } else {
        echo 'false';
    }
} else {
    $userId = \CUser::VerifyPhoneCode($phoneNumber, $smsCode);
    echo $userId ? 'true' : 'false';
}

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
