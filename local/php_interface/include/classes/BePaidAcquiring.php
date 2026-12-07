<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Bitrix\Sale\BusinessValue;
use Bitrix\Sale\Order;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem\BaseServiceHandler;
use Bitrix\Sale\PaySystem\Service as PaySystemService;
use Bitrix\Sale\PriceMaths;

/**
 * Card checkout through the stock bePaid pay system handler.
 * The order and payment are already loaded by the IMSHOP module.
 */
final class BePaidAcquiring
{
    private const CHECKOUT_STATUS_URL = 'https://checkout.bepaid.by/ctp/api/checkouts/';

    private const STATUS_SUCCESSFUL = 'successful';

    public const SUCCESS_REGEX = '^https://dnk\\.by/auth/?(?:[?#]|$)';

    public const FAILURE_REGEX = '[?&]payment_result=(?:fail|cancel)(?:[&#]|$)';

    /** @var list<string> */
    private const FINAL_FAILURE_STATUSES = ['error', 'failed', 'expired', 'deleted', 'declined'];

    /**
     * @return array<string, mixed>
     */
    public function create(Order $order, Payment $payment, PaySystemService $service): array
    {
        return $this->issueCheckout($order, $payment, $service);
    }

    /**
     * @return array<string, mixed>
     */
    private function issueCheckout(
        Order $order,
        Payment $payment,
        PaySystemService $service,
    ): array {
        $reloaded = Order::load((int) $order->getId());
        if (!$reloaded instanceof Order) {
            return $this->failure('Заказ не найден');
        }

        $current = $reloaded->getPaymentCollection()->getItemById((int) $payment->getId());
        if (!$current instanceof Payment) {
            return $this->failure('Платёж не найден');
        }

        if ($current->isPaid() || (string) $current->getField('PS_STATUS') === 'Y') {
            return $this->failure('Заказ уже оплачен');
        }

        $existingId = trim((string) $current->getField('PS_INVOICE_ID'));
        if ($existingId !== '') {
            $reused = $this->reuseOpenCheckout($service, $current, $existingId);
            if ($reused !== null) {
                return $reused;
            }

            $current = $this->replaceUnpaidPayment($reloaded, $current, $service);
            if (!$current instanceof Payment) {
                return $this->failure('Не удалось создать платёж');
            }
        }

        $initResult = $service->initiatePay($current, null, BaseServiceHandler::STRING);
        if (!$initResult->isSuccess()) {
            return $this->failure($this->resultError($initResult->getErrorMessages(), 'Не удалось создать платёж'));
        }

        $paymentUrl = trim($initResult->getPaymentUrl());
        if (!$this->isBePaidUrl($paymentUrl)) {
            return $this->failure('Платёжная система не вернула ссылку на оплату');
        }

        $paymentId = trim((string) $current->getField('PS_INVOICE_ID'));
        if ($paymentId === '') {
            return $this->failure('Платёжная система не вернула идентификатор платежа');
        }

        $this->rememberPaymentUrl($current, $paymentUrl);

        return $this->created($paymentId, $paymentUrl);
    }

    /**
     * The stock bePaid handler sends tracking_id as the Bitrix payment id.
     * A declined checkout can be retried only on a new payment, without changing that handler.
     */
    private function replaceUnpaidPayment(Order $order, Payment $payment, PaySystemService $service): ?Payment
    {
        if ($payment->isPaid() || (string) $payment->getField('PS_STATUS') === 'Y') {
            return null;
        }

        $sum = (float) $payment->getSum();
        $currency = (string) $payment->getField('CURRENCY');
        $deleted = $payment->delete();
        if (!$deleted->isSuccess()) {
            return null;
        }

        $fresh = $order->getPaymentCollection()->createItem($service);
        $fields = $fresh->setFields([
            'SUM' => $sum > 0 ? $sum : 0,
            'CURRENCY' => $currency,
        ]);
        if (!$fields->isSuccess()) {
            return null;
        }

        $saved = $order->save();
        if (!$saved->isSuccess()) {
            return null;
        }

        $freshId = (int) $fresh->getId();
        if ($freshId <= 0) {
            return null;
        }

        $reloaded = Order::load((int) $order->getId());
        if (!$reloaded instanceof Order) {
            return $fresh;
        }

        $created = $reloaded->getPaymentCollection()->getItemById($freshId);

        return $created instanceof Payment ? $created : $fresh;
    }

    /**
     * A second create must keep the checkout IMSHOP is already polling.
     * A new token is issued only after the previous checkout has failed.
     *
     * @return array<string, mixed>|null
     */
    private function reuseOpenCheckout(
        PaySystemService $service,
        Payment $payment,
        string $paymentId,
    ): ?array {
        $shopId = $this->businessValue($service, $payment, 'BEPAID_ID');
        $secret = $this->businessValue($service, $payment, 'BEPAID_SECRET_KEY');
        if ($shopId === '' || $secret === '') {
            return $this->failure('Не удалось создать платёж');
        }

        $fetched = $this->fetchCheckout($shopId, $secret, $paymentId);
        if ($fetched['state'] === 'pending') {
            return $this->reusedCheckout($payment, $paymentId);
        }

        if ($fetched['state'] === 'error') {
            return $this->failure('Не удалось создать платёж');
        }

        if ($fetched['state'] === 'missing') {
            return null;
        }

        $checkout = $fetched['checkout'];
        if (!is_array($checkout)) {
            return $this->reusedCheckout($payment, $paymentId);
        }

        $status = strtolower($this->text($checkout['status'] ?? null));
        if ($status === self::STATUS_SUCCESSFUL) {
            $gatewayPayment = $checkout['gateway_response']['payment'] ?? null;
            if (!is_array($gatewayPayment)) {
                return $this->reusedCheckout($payment, $paymentId);
            }

            $synced = $this->applySuccessfulCheckout(
                $payment->getCollection()->getOrder(),
                $payment,
                $service,
                $paymentId,
                $gatewayPayment
            );
            if (($synced['success'] ?? false) !== true) {
                $error = $this->text($synced['error'] ?? null);

                return $this->failure($error !== '' ? $error : 'Не удалось создать платёж');
            }

            return $this->failure('Заказ уже оплачен');
        }

        if ($this->isFinalFailure($checkout, $status)) {
            return null;
        }

        $paymentUrl = $this->text($checkout['redirect_url'] ?? null);
        if ($this->isBePaidUrl($paymentUrl)) {
            $this->rememberPaymentUrl($payment, $paymentUrl);

            return $this->created($paymentId, $paymentUrl);
        }

        return $this->reusedCheckout($payment, $paymentId);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function reusedCheckout(
        Payment $payment,
        string $paymentId,
    ): ?array {
        $paymentUrl = $this->text($payment->getField('PS_STATUS_DESCRIPTION'));
        if (!$this->isBePaidUrl($paymentUrl)) {
            return $this->failure('Не удалось создать платёж');
        }

        return $this->created($paymentId, $paymentUrl);
    }

    /**
     * @return array<string, mixed>
     */
    private function created(
        string $paymentId,
        string $paymentUrl,
    ): array {
        return [
            'success' => true,
            'paymentId' => $paymentId,
            'paymentUrl' => $paymentUrl,
            'successRegex' => self::SUCCESS_REGEX,
            'failureRegex' => self::FAILURE_REGEX,
        ];
    }

    private function rememberPaymentUrl(Payment $payment, string $paymentUrl): void
    {
        if (!$this->isBePaidUrl($paymentUrl)) {
            return;
        }

        if ((string) $payment->getField('PS_STATUS_DESCRIPTION') === $paymentUrl) {
            return;
        }

        $updated = $payment->setField('PS_STATUS_DESCRIPTION', $paymentUrl);
        if (!$updated->isSuccess()) {
            return;
        }

        $order = $payment->getCollection()->getOrder();
        $order->save();
    }

    /**
     * @return array<string, mixed>
     */
    public function capture(Payment $payment, PaySystemService $service, string $paymentId): array
    {
        $shopId = $this->businessValue($service, $payment, 'BEPAID_ID');
        $secret = $this->businessValue($service, $payment, 'BEPAID_SECRET_KEY');
        if ($shopId === '' || $secret === '') {
            return $this->captureFailure($paymentId, 'Не удалось проверить оплату');
        }

        $fetched = $this->fetchCheckout($shopId, $secret, $paymentId);
        if ($fetched['state'] === 'pending') {
            return $this->pending($paymentId);
        }

        if ($fetched['state'] === 'error' || $fetched['state'] === 'missing') {
            return $this->captureFailure($paymentId, 'Не удалось проверить оплату');
        }

        $checkout = $fetched['checkout'];
        if (!is_array($checkout)) {
            return $this->pending($paymentId);
        }

        $status = strtolower($this->text($checkout['status'] ?? null));
        if ($status === self::STATUS_SUCCESSFUL) {
            $gatewayPayment = $checkout['gateway_response']['payment'] ?? null;
            if (!is_array($gatewayPayment)) {
                return $this->pending($paymentId);
            }

            return $this->applySuccessfulCheckout(
                $payment->getCollection()->getOrder(),
                $payment,
                $service,
                $paymentId,
                $gatewayPayment
            );
        }

        if ($this->isFinalFailure($checkout, $status)) {
            return $this->captureFailure(
                $paymentId,
                $this->checkoutError($checkout, 'Оплата не прошла')
            );
        }

        return $this->pending($paymentId);
    }

    private function isBePaidUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        return $scheme === 'https' && ($host === 'bepaid.by' || str_ends_with($host, '.bepaid.by'));
    }

    private function businessValue(PaySystemService $service, Payment $payment, string $code): string
    {
        $value = BusinessValue::get($code, $service->getConsumerName(), $payment);

        return is_string($value) ? trim($value) : '';
    }

    /**
     * @return array{state: 'checkout', checkout: array<string, mixed>}|array{state: 'pending'}|array{state: 'error'}|array{state: 'missing'}
     */
    private function fetchCheckout(string $shopId, string $secret, string $paymentId): array
    {
        $client = new HttpClient([
            'socketTimeout' => 15,
            'streamTimeout' => 15,
            'disableSslVerification' => false,
        ]);
        $client->setHeader('Accept', 'application/json');
        $client->setHeader('Authorization', 'Basic ' . base64_encode($shopId . ':' . $secret));

        try {
            $raw = $client->get(self::CHECKOUT_STATUS_URL . rawurlencode($paymentId));
        } catch (\Throwable) {
            return ['state' => 'pending'];
        }

        $statusCode = (int) $client->getStatus();
        if ($statusCode === 408 || $statusCode === 429 || $statusCode >= 500 || $statusCode === 0) {
            return ['state' => 'pending'];
        }

        if ($statusCode === 404) {
            return ['state' => 'missing'];
        }

        if ($statusCode >= 400 && $statusCode < 500) {
            return ['state' => 'error'];
        }

        if (!is_string($raw) || $raw === '' || $statusCode < 200 || $statusCode >= 300) {
            return ['state' => 'pending'];
        }

        try {
            $decoded = Json::decode($raw);
        } catch (\Throwable) {
            return ['state' => 'pending'];
        }

        $checkout = is_array($decoded) ? ($decoded['checkout'] ?? null) : null;
        if (!is_array($checkout)) {
            return ['state' => 'pending'];
        }

        return [
            'state' => 'checkout',
            'checkout' => $checkout,
        ];
    }

    /**
     * @param array<string, mixed> $transaction
     * @return array<string, mixed>
     */
    private function applySuccessfulCheckout(
        Order $order,
        Payment $payment,
        PaySystemService $service,
        string $paymentId,
        array $transaction,
    ): array {
        $amountMinor = $transaction['amount'] ?? null;
        if (!is_numeric($amountMinor)) {
            return $this->captureFailure($paymentId, 'Сумма платежа не совпадает с суммой оплаты');
        }

        $sum = ((float) $amountMinor) / 100;
        if (!$this->isSumCorrect($payment, $sum)) {
            return $this->captureFailure($paymentId, 'Сумма платежа не совпадает с суммой оплаты');
        }

        $uid = $this->text($transaction['uid'] ?? null);
        $fields = [
            'PS_STATUS_CODE' => $this->text($transaction['status'] ?? null) !== ''
                ? $this->text($transaction['status'] ?? null)
                : self::STATUS_SUCCESSFUL,
            'PS_STATUS_DESCRIPTION' => $uid !== '' ? 'Транзакция ' . $uid : 'Оплата подтверждена',
            'PS_SUM' => $sum,
            'PS_STATUS' => 'Y',
            'PS_CURRENCY' => $this->text($transaction['currency'] ?? null) !== ''
                ? $this->text($transaction['currency'] ?? null)
                : (string) $payment->getField('CURRENCY'),
            'PS_RESPONSE_DATE' => new DateTime(),
        ];

        $fieldsResult = $payment->setFields($fields);
        if (!$fieldsResult->isSuccess()) {
            return $this->captureFailure($paymentId, 'Не удалось сохранить статус оплаты');
        }

        if ($this->businessValue($service, $payment, 'PS_CHANGE_STATUS_PAY') === 'Y') {
            $paidResult = $payment->setPaid('Y');
            if (!$paidResult->isSuccess()) {
                return $this->captureFailure($paymentId, 'Не удалось отметить оплату');
            }
        }

        $saveResult = $order->save();
        if (!$saveResult->isSuccess()) {
            return $this->captureFailure($paymentId, 'Не удалось сохранить заказ');
        }

        return $this->captured($paymentId);
    }

    /**
     * @param array<string, mixed> $checkout
     */
    private function isFinalFailure(array $checkout, string $status): bool
    {
        if (in_array($status, self::FINAL_FAILURE_STATUSES, true)) {
            return true;
        }

        return ($checkout['expired'] ?? false) === true;
    }

    /**
     * @param array<string, mixed> $checkout
     */
    private function checkoutError(array $checkout, string $fallback): string
    {
        $message = $this->text($checkout['message'] ?? null);
        if ($message !== '') {
            return $message;
        }

        $paymentNode = $checkout['gateway_response']['payment'] ?? null;
        if (is_array($paymentNode)) {
            $paymentMessage = $this->text($paymentNode['message'] ?? null);
            if ($paymentMessage !== '') {
                return $paymentMessage;
            }
        }

        return $fallback;
    }

    private function isSumCorrect(Payment $payment, float $sum): bool
    {
        $currency = (string) $payment->getField('CURRENCY');

        return PriceMaths::roundByFormatCurrency($sum, $currency)
            === PriceMaths::roundByFormatCurrency($payment->getSum(), $currency);
    }

    /**
     * @param list<string> $messages
     */
    private function resultError(array $messages, string $fallback): string
    {
        foreach ($messages as $message) {
            $text = trim($message);
            if ($text !== '') {
                return $text;
            }
        }

        return $fallback;
    }

    /**
     * @return array<string, mixed>
     */
    private function failure(string $error): array
    {
        return [
            'success' => false,
            'error' => $error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function captureFailure(string $paymentId, string $error): array
    {
        return [
            'success' => false,
            'paymentId' => $paymentId,
            'paymentCaptured' => false,
            'error' => $error,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function pending(string $paymentId): array
    {
        return [
            'success' => true,
            'paymentId' => $paymentId,
            'paymentCaptured' => false,
            'pending' => true,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function captured(string $paymentId): array
    {
        return [
            'success' => true,
            'paymentId' => $paymentId,
            'paymentCaptured' => true,
        ];
    }

    private function text(mixed $raw): string
    {
        if (!is_string($raw) && !is_numeric($raw)) {
            return '';
        }

        return trim((string) $raw);
    }
}
