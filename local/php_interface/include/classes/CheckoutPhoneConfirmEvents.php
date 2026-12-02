<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Application;
use Bitrix\Main\Context;
use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Main\Localization\Loc;
use Bitrix\Main\Security\Sign\BadSignatureException;
use Bitrix\Main\Security\Sign\Signer;
use Bitrix\Sale\Order;
use Bitrix\Sale\PropertyValue;
use Bitrix\Sale\ResultError;

/**
 * SMS-подтверждение телефона гостя на оформлении заказа.
 * Не даёт сохранить заказ и создать пользователя, пока код не проверен.
 */
final class CheckoutPhoneConfirmEvents
{
    public const SESSION_CONFIRMED = 'DNK_CHECKOUT_PHONE_CONFIRMED';

    public const SESSION_PENDING = 'DNK_CHECKOUT_SMS_PENDING';

    /**
     * Гостевое сохранение заказа с включённым подтверждением нельзя превращать в нового пользователя.
     */
    public static function shouldBlockUserAdd(bool $smsRequired, bool $isSaveRequest, bool $authorized): bool
    {
        return $smsRequired && $isSaveRequest && !$authorized;
    }

    /**
     * Заказ без авторизации или с другим телефоном, чем подтверждённый код, сохранять нельзя.
     * Уже авторизованный покупатель без метки SMS проходит как раньше.
     */
    public static function shouldRejectUnconfirmedOrder(
        bool $smsRequired,
        bool $authorized,
        string $confirmedPhone,
        string $orderPhone
    ): bool {
        if (!$smsRequired) {
            return false;
        }
        if (!$authorized) {
            return true;
        }
        if ($confirmedPhone === '') {
            return false;
        }

        return $confirmedPhone !== $orderPhone;
    }

    /**
     * Без подписи нельзя отличить выключенную галочку от вырезанного параметра.
     * Неподписанный saveOrderAjax при живой SMS-авторизации отклоняем.
     * Чужой заказ (не saveOrderAjax) без подписи не трогаем.
     */
    public static function smsRequired(
        bool $phoneAuthEnabled,
        bool $signedParamsPresent,
        bool $flagOn,
        bool $isSaveRequest
    ): bool {
        if (!$phoneAuthEnabled) {
            return false;
        }
        if (!$signedParamsPresent) {
            return $isSaveRequest;
        }

        return $flagOn;
    }

    /**
     * @param array<string, mixed> $fields
     */
    public static function onBeforeUserAdd(array &$fields): bool
    {
        if (!self::shouldBlockUserAdd(self::isSmsRequiredFromRequest(), self::isSaveOrderRequest(), self::isAuthorized())) {
            return true;
        }

        global $APPLICATION;
        Loc::loadMessages(__FILE__);
        if (is_object($APPLICATION)) {
            $APPLICATION->ThrowException((string)Loc::getMessage('DNK_CHECKOUT_SMS_REQUIRED'));
        }

        return false;
    }

    public static function onSaleOrderBeforeSaved(Event $event): ?EventResult
    {
        $order = $event->getParameter('ENTITY');
        if (!$order instanceof Order || !$order->isNew()) {
            return null;
        }

        $confirmedPhone = self::confirmedPhone();
        $orderPhone = self::orderPhone($order);
        if (!self::shouldRejectUnconfirmedOrder(
            self::isSmsRequiredFromRequest(),
            self::isAuthorized(),
            $confirmedPhone,
            $orderPhone
        )) {
            return null;
        }

        Loc::loadMessages(__FILE__);
        $code = $confirmedPhone !== '' && self::isAuthorized()
            ? 'DNK_CHECKOUT_SMS_MISMATCH'
            : 'DNK_CHECKOUT_SMS_REQUIRED';

        return new EventResult(
            EventResult::ERROR,
            new ResultError((string)Loc::getMessage($code), $code),
            'sale'
        );
    }

    public static function onSaleOrderSaved(Event $event): void
    {
        if ($event->getParameter('IS_NEW') !== true) {
            return;
        }

        $order = $event->getParameter('ENTITY');
        if (!$order instanceof Order) {
            return;
        }

        $confirmedPhone = self::confirmedPhone();
        if ($confirmedPhone === '' || self::orderPhone($order) !== $confirmedPhone) {
            return;
        }

        self::clearConfirmed();
    }

    public static function isSmsRequiredFromRequest(): bool
    {
        $params = self::componentParams();

        return self::smsRequired(
            PhoneSmsAuth::isEnabled(),
            is_array($params),
            is_array($params) && (string)($params['CONFIRM_PHONE_BY_SMS'] ?? 'N') === 'Y',
            self::isSaveOrderRequest()
        );
    }

    /**
     * Согласия, которые чекаут показывает гостю. Отдельного чекбокса регистрации на странице нет.
     */
    public static function shownConsentsAccepted(): bool
    {
        $context = Context::getCurrent();
        if ($context === null) {
            return false;
        }

        $request = $context->getRequest();
        foreach (self::shownAgreementIds() as $agreementId) {
            if (!self::agreementPosted($request, $agreementId)) {
                return false;
            }
        }

        return true;
    }

    public static function persistShownConsents(int $userId, bool $registration): void
    {
        if ($userId <= 0) {
            return;
        }

        $context = Context::getCurrent();
        if ($context === null) {
            return;
        }

        $request = $context->getRequest();
        foreach (self::shownAgreementIds() as $agreementId) {
            if (!self::agreementPosted($request, $agreementId)) {
                continue;
            }

            UserConsentService::acceptConsent($userId, $agreementId, UserConsentService::ORIGINATOR_ORDER);
        }

        if (!$registration) {
            return;
        }

        $registrationAgreementId = UserConsentService::resolveAgreementIdByOption('AGREEMENT_REGISTRATION');
        if ($registrationAgreementId === null || $registrationAgreementId <= 0) {
            return;
        }
        if (!self::agreementPosted($request, $registrationAgreementId)) {
            return;
        }

        UserConsentService::acceptConsent(
            $userId,
            $registrationAgreementId,
            UserConsentService::ORIGINATOR_ACCEPT
        );
    }

    public static function saveSession(): void
    {
        $session = self::session();
        $session->save();
    }

    public static function confirmedPhone(): string
    {
        $value = self::session()->get(self::SESSION_CONFIRMED);

        return is_string($value) ? $value : '';
    }

    public static function rememberConfirmed(string $phone): void
    {
        self::session()->set(self::SESSION_CONFIRMED, $phone);
    }

    public static function clearConfirmed(): void
    {
        self::session()->remove(self::SESSION_CONFIRMED);
    }

    /**
     * @param array{phone: string, scenario: string} $pending
     */
    public static function rememberPending(array $pending): void
    {
        self::session()->set(self::SESSION_PENDING, $pending);
    }

    /**
     * @return array{phone: string, scenario: string}|null
     */
    public static function pending(): ?array
    {
        $value = self::session()->get(self::SESSION_PENDING);
        if (!is_array($value)) {
            return null;
        }

        $phone = (string)($value['phone'] ?? '');
        $scenario = (string)($value['scenario'] ?? '');
        if ($phone === '' || $scenario === '') {
            return null;
        }

        return ['phone' => $phone, 'scenario' => $scenario];
    }

    public static function clearPending(): void
    {
        self::session()->remove(self::SESSION_PENDING);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function componentParams(): ?array
    {
        static $resolved = false;
        static $params = null;
        if ($resolved) {
            return $params;
        }
        $resolved = true;

        $request = Context::getCurrent();
        if ($request === null) {
            return null;
        }

        $signed = (string)$request->getRequest()->get('signedParamsString');
        if ($signed === '') {
            return null;
        }

        try {
            $raw = (new Signer())->unsign($signed, 'sale.order.ajax');
        } catch (BadSignatureException) {
            return null;
        }

        $decoded = base64_decode($raw, true);
        if ($decoded === false) {
            return null;
        }

        $unserialized = unserialize($decoded, ['allowed_classes' => false]);
        $params = is_array($unserialized) ? $unserialized : null;

        return $params;
    }

    private static function isSaveOrderRequest(): bool
    {
        $request = Context::getCurrent();
        if ($request === null) {
            return false;
        }

        $httpRequest = $request->getRequest();
        if ((string)$httpRequest->get('action') === 'saveOrderAjax') {
            return true;
        }

        $params = self::componentParams();
        $actionName = is_array($params) && (string)($params['ACTION_VARIABLE'] ?? '') !== ''
            ? (string)$params['ACTION_VARIABLE']
            : 'soa-action';

        return (string)$httpRequest->get($actionName) === 'saveOrderAjax';
    }

    private static function isAuthorized(): bool
    {
        global $USER;

        return is_object($USER) && method_exists($USER, 'IsAuthorized') && $USER->IsAuthorized();
    }

    /**
     * @return list<int>
     */
    private static function shownAgreementIds(): array
    {
        if (!class_exists(\TSolution::class)) {
            return [];
        }

        $ids = [];
        if (\TSolution::GetFrontParametrValue('SHOW_LICENCE') === 'Y') {
            $ids[] = (int)\TSolution::getAgreementIdByOption('AGREEMENT_ORDER');
        }
        if (\TSolution::GetFrontParametrValue('SHOW_OFFER') === 'Y') {
            $ids[] = (int)\TSolution::getFrontParametrValue('OFFER_AGREEMENT');
        }
        if (\TSolution::GetFrontParametrValue('SHOW_THIRD_PARTIES') === 'Y') {
            $ids[] = (int)\TSolution::getFrontParametrValue('THIRD_PARTIES_AGREEMENT');
        }

        $unique = [];
        foreach ($ids as $agreementId) {
            if ($agreementId > 0) {
                $unique[$agreementId] = $agreementId;
            }
        }

        return array_values($unique);
    }

    private static function agreementPosted(\Bitrix\Main\HttpRequest $request, int $agreementId): bool
    {
        if ($agreementId <= 0) {
            return true;
        }
        if (UserConsentService::isAgreementAcceptedInRequest($request, $agreementId)) {
            return true;
        }

        $offer = $request->getPost('offer_order');

        return !is_array($offer) && (int)$offer === $agreementId;
    }

    private static function orderPhone(Order $order): string
    {
        foreach ($order->getPropertyCollection() as $property) {
            if (!$property instanceof PropertyValue) {
                continue;
            }

            $fields = $property->getProperty();
            if (!is_array($fields) || (string)($fields['IS_PHONE'] ?? '') !== 'Y') {
                continue;
            }

            $value = $property->getValue();
            if (is_array($value)) {
                $value = reset($value);
            }
            $text = trim((string)$value);
            if ($text === '') {
                continue;
            }

            try {
                return PhoneSmsAuth::normalizePhone($text);
            } catch (\Throwable) {
                return '';
            }
        }

        return '';
    }

    private static function session(): \Bitrix\Main\Session\SessionInterface
    {
        $session = Application::getInstance()->getSession();
        if (!$session->isStarted()) {
            $session->start();
        }

        return $session;
    }
}

if (PHP_SAPI === 'cli' && isset($_SERVER['argv'][0]) && realpath((string)$_SERVER['argv'][0]) === __FILE__) {
    $fail = static function (string $message): void {
        fwrite(STDERR, $message . PHP_EOL);
        exit(1);
    };

    if (!CheckoutPhoneConfirmEvents::shouldBlockUserAdd(true, true, false)) {
        $fail('guest save must be blocked');
    }
    if (CheckoutPhoneConfirmEvents::shouldBlockUserAdd(true, false, false)) {
        $fail('sms send must not block user creation');
    }
    if (CheckoutPhoneConfirmEvents::shouldBlockUserAdd(false, true, false)) {
        $fail('disabled flag must not block user creation');
    }
    if (CheckoutPhoneConfirmEvents::shouldBlockUserAdd(true, true, true)) {
        $fail('authorized save must not block user creation');
    }
    if (!CheckoutPhoneConfirmEvents::shouldRejectUnconfirmedOrder(true, false, '', '+375291111111')) {
        $fail('guest order must be rejected');
    }
    if (CheckoutPhoneConfirmEvents::shouldRejectUnconfirmedOrder(true, true, '', '+375291111111')) {
        $fail('authorized order without sms mark must pass');
    }
    if (CheckoutPhoneConfirmEvents::shouldRejectUnconfirmedOrder(true, true, '+375291111111', '+375291111111')) {
        $fail('matching phone must pass');
    }
    if (!CheckoutPhoneConfirmEvents::shouldRejectUnconfirmedOrder(true, true, '+375291111111', '+375292222222')) {
        $fail('changed phone must be rejected');
    }
    if (CheckoutPhoneConfirmEvents::shouldRejectUnconfirmedOrder(false, false, '', '')) {
        $fail('disabled flag must not reject the order');
    }
    if (CheckoutPhoneConfirmEvents::smsRequired(false, false, false, true)) {
        $fail('disabled phone auth must not require sms');
    }
    if (!CheckoutPhoneConfirmEvents::smsRequired(true, false, false, true)) {
        $fail('unsigned save must require sms');
    }
    if (CheckoutPhoneConfirmEvents::smsRequired(true, false, false, false)) {
        $fail('unsigned non-save must not require sms');
    }
    if (CheckoutPhoneConfirmEvents::smsRequired(true, true, false, true)) {
        $fail('signed flag off must not require sms');
    }
    if (!CheckoutPhoneConfirmEvents::smsRequired(true, true, true, true)) {
        $fail('signed flag on must require sms');
    }

    fwrite(STDOUT, "ok\n");
}
