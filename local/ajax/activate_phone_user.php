<?php

define('STOP_STATISTICS', true);
define('NOT_CHECK_PERMISSIONS', true);
define('PUBLIC_AJAX_MODE', true);
define('NO_KEEP_STATISTIC', 'Y');
define('NO_AGENT_STATISTIC', 'Y');
define('NO_AGENT_CHECK', true);
define('DisableEventsCheck', true);

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\UserPhoneAuthTable;
use Bitrix\Main\UserTable;

header('Content-Type: application/json; charset=UTF-8');

/**
 * Neutral error for all auth failures so responses do not leak whether a phone is registered.
 */
$neutralError = 'Activation failed';

$response = [
    'success' => false,
    'activated' => false,
    'error' => '',
];

if (!check_bitrix_sessid()) {
    $response['error'] = 'Invalid sessid';
    echo json_encode($response);
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}

$phoneNumber = UserPhoneAuthTable::normalizePhoneNumber((string) ($_POST['USER_PHONE_NUMBER'] ?? ''));
$smsCode = trim((string) ($_POST['SMS_CODE'] ?? ''));

if ($phoneNumber === '' || $smsCode === '') {
    $response['error'] = 'Invalid params';
    echo json_encode($response);
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}

$phoneAuthRow = UserPhoneAuthTable::getList([
    'select' => ['USER_ID'],
    'filter' => ['=PHONE_NUMBER' => $phoneNumber],
    'limit' => 1,
])->fetch();

if (!is_array($phoneAuthRow) || (int) ($phoneAuthRow['USER_ID'] ?? 0) <= 0) {
    $response['error'] = $neutralError;
    echo json_encode($response);
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}

$userIdFromPhone = (int) $phoneAuthRow['USER_ID'];

$userRow = UserTable::getRow([
    'select' => ['ID', 'ACTIVE', 'LAST_LOGIN'],
    'filter' => ['=ID' => $userIdFromPhone],
]);

if (!is_array($userRow)) {
    $response['error'] = $neutralError;
    echo json_encode($response);
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}

$userIdVerified = (int) \CUser::VerifyPhoneCode($phoneNumber, $smsCode);

if ($userIdVerified <= 0 || $userIdVerified !== $userIdFromPhone) {
    $response['error'] = $neutralError;
    echo json_encode($response);
    require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
    return;
}

$activated = false;
$isActive = (string) ($userRow['ACTIVE'] ?? 'N') === 'Y';

if (!$isActive) {
    // Pending phone registration: inactive and never logged in.
    // Admin-blocked accounts typically have LAST_LOGIN set — refuse those.
    // Do not require CONFIRMED=N: /ajax/check-phonecode.php may already have
    // confirmed the phone via VerifyPhoneCode before this endpoint runs
    // (including stuck users with ACTIVE=N, CONFIRMED=Y, LAST_LOGIN IS NULL).
    $lastLogin = $userRow['LAST_LOGIN'] ?? null;
    $hasLastLogin = $lastLogin !== null && (string) $lastLogin !== '' && (string) $lastLogin !== '0000-00-00 00:00:00';

    if ($hasLastLogin) {
        $response['error'] = $neutralError;
        echo json_encode($response);
        require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
        return;
    }

    $cUser = new \CUser();
    if ($cUser->Update($userIdVerified, ['ACTIVE' => 'Y'])) {
        $activated = true;
    } else {
        $response['error'] = $neutralError;
        echo json_encode($response);
        require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
        return;
    }
}

$response = [
    'success' => true,
    'activated' => $activated,
    'error' => '',
];

echo json_encode($response);
require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/epilog_after.php';
