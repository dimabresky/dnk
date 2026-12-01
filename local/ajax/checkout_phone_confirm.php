<?php

declare(strict_types=1);

define('STOP_STATISTICS', true);
define('NOT_CHECK_PERMISSIONS', true);
define('PUBLIC_AJAX_MODE', true);
define('NO_KEEP_STATISTIC', 'Y');
define('NO_AGENT_STATISTIC', 'Y');
define('NO_AGENT_CHECK', true);
define('DisableEventsCheck', true);

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

use Bitrix\Main\Context;
use Bitrix\Main\Localization\Loc;
use Dnk\PhpInterface\CertificateBuyPhoneAuth;
use Dnk\PhpInterface\CheckoutPhoneConfirmEvents;
use Dnk\PhpInterface\UserAddEvents;

header('Content-Type: application/json; charset=UTF-8');

/**
 * @param array<string, mixed> $payload
 */
$respond = static function (array $payload): void {
    CheckoutPhoneConfirmEvents::saveSession();
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
};

$consentError = static function () use ($respond): void {
    Loc::loadMessages(dirname(__DIR__) . '/php_interface/include/classes/CheckoutPhoneConfirmEvents.php');
    $respond(['success' => false, 'error' => (string)Loc::getMessage('DNK_CHECKOUT_SMS_CONSENT')]);
};

if (!check_bitrix_sessid()) {
    $respond(['success' => false, 'error' => 'Сессия истекла. Обновите страницу.']);
    return;
}

if (!CheckoutPhoneConfirmEvents::isSmsRequiredFromRequest()) {
    $respond(['success' => false, 'error' => 'Подтверждение телефона выключено.']);
    return;
}

$request = Context::getCurrent()->getRequest();
$action = (string)$request->getPost('action');
$phone = trim((string)$request->getPost('phone'));
try {
    $normalized = CertificateBuyPhoneAuth::normalizePhone($phone);
} catch (\Throwable) {
    $normalized = '';
}
if ($normalized === '') {
    $respond(['success' => false, 'error' => 'Укажите номер телефона.']);
    return;
}

global $USER;
if (is_object($USER) && $USER->IsAuthorized()) {
    $confirmedPhone = CheckoutPhoneConfirmEvents::confirmedPhone();
    if ($confirmedPhone !== '' && $confirmedPhone !== $normalized) {
        $respond(['success' => false, 'error' => 'Номер телефона в заказе не совпадает с подтверждённым.']);
        return;
    }

    $respond(['success' => true, 'alreadyAuthorized' => true]);
    return;
}

if (!CertificateBuyPhoneAuth::isEnabled()) {
    $respond(['success' => false, 'error' => 'Подтверждение по SMS сейчас недоступно.']);
    return;
}

if ($action === 'send') {
    if (!CheckoutPhoneConfirmEvents::shownConsentsAccepted()) {
        $consentError();
        return;
    }

    $lookup = CertificateBuyPhoneAuth::resolveUserIdByPhone($phone);
    if (!($lookup['ok'] ?? false)) {
        $respond([
            'success' => false,
            'error' => !empty($lookup['ambiguous'])
                ? 'Этот номер указан у нескольких покупателей. Обратитесь в магазин.'
                : 'Не удалось проверить номер телефона.',
        ]);
        return;
    }

    $userId = (int)($lookup['userId'] ?? 0);
    if ($userId > 0) {
        $scenario = CertificateBuyPhoneAuth::isUserActive($userId)
            ? CertificateBuyPhoneAuth::SCENARIO_LOGIN
            : CertificateBuyPhoneAuth::SCENARIO_REGISTER;
        $smsResult = $scenario === CertificateBuyPhoneAuth::SCENARIO_LOGIN
            ? CertificateBuyPhoneAuth::sendLoginCode($userId)
            : CertificateBuyPhoneAuth::sendRegistrationCode($userId);
    } else {
        $scenario = CertificateBuyPhoneAuth::SCENARIO_REGISTER;
        $smsResult = CertificateBuyPhoneAuth::registerAndSendCode(
            $phone,
            trim(strip_tags((string)$request->getPost('name'))),
            false
        );
    }

    if (!($smsResult['ok'] ?? false)) {
        $error = 'Не удалось отправить SMS. Попробуйте ещё раз.';
        if (!empty($smsResult['registerMessage'])) {
            $error = (string)$smsResult['registerMessage'];
        } elseif (!empty($smsResult['smsErrors'][0])) {
            $error = (string)$smsResult['smsErrors'][0];
        }
        $respond(['success' => false, 'error' => $error]);
        return;
    }

    CheckoutPhoneConfirmEvents::rememberPending([
        'phone' => $normalized,
        'scenario' => $scenario,
    ]);

    $respond([
        'success' => true,
        'phoneMasked' => (string)($smsResult['phoneMasked'] ?? ''),
        'resendInterval' => (int)($smsResult['resendInterval'] ?? \CUser::PHONE_CODE_RESEND_INTERVAL),
        'alreadySent' => !empty($smsResult['alreadySent']),
    ]);
    return;
}

if ($action === 'confirm') {
    if (!CheckoutPhoneConfirmEvents::shownConsentsAccepted()) {
        $consentError();
        return;
    }

    $pending = CheckoutPhoneConfirmEvents::pending();
    if ($pending === null || $pending['phone'] !== $normalized) {
        $respond(['success' => false, 'error' => 'Сначала запросите код для этого номера.']);
        return;
    }

    $code = trim((string)$request->getPost('code'));
    if ($code === '') {
        $respond(['success' => false, 'error' => 'Введите код из SMS.']);
        return;
    }

    $authResult = CertificateBuyPhoneAuth::verifyAndAuthorize($normalized, $code, $pending['scenario']);
    if (!($authResult['ok'] ?? false)) {
        $respond(['success' => false, 'error' => 'Неверный или просроченный код.']);
        return;
    }

    $userId = (int)($authResult['userId'] ?? 0);
    $registration = $pending['scenario'] === CertificateBuyPhoneAuth::SCENARIO_REGISTER;
    CheckoutPhoneConfirmEvents::persistShownConsents($userId, $registration);
    if ($registration && $userId > 0) {
        UserAddEvents::onAfterUserRegister(['USER_ID' => $userId, 'ID' => $userId]);
    }

    CheckoutPhoneConfirmEvents::rememberConfirmed($normalized);
    CheckoutPhoneConfirmEvents::clearPending();

    $respond(['success' => true, 'userId' => $userId, 'sessid' => bitrix_sessid()]);
    return;
}

$respond(['success' => false, 'error' => 'Неизвестное действие.']);
