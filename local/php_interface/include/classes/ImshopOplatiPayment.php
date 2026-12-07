<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Config\Option;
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
 * Oplati checkout for an IMSHOP payment the module has already loaded.
 * Status is read with GET. processRequest is not used: status 0 sets MONEY_LEAVING.
 */
final class ImshopOplatiPayment
{
    private const URL_FIELD = 'PS_STATUS_MESSAGE';

    private const URL_FIELD_LIMIT = 250;

    /** @var array<int, string> */
    private const STATUS_TEXT = [
        0 => 'Платеж ожидает подтверждения',
        1 => 'Платеж совершен',
        2 => 'Отказ от платежа',
        3 => 'Недостаточно средств',
        4 => 'Клиент не подтвердил платеж',
        5 => 'Операция была отменена системой',
    ];

    /**
     * @return array<string, mixed>
     */
    public function create(Order $order, Payment $payment, PaySystemService $service): array
    {
        if ((int) $payment->getOrderId() !== (int) $order->getId()) {
            return $this->failure('Платёж не найден');
        }

        $current = $this->reload($payment);
        if (!$current instanceof Payment) {
            return $this->failure('Платёж не найден');
        }

        if ($current->isPaid() || (string) $current->getField('PS_STATUS') === 'Y') {
            return $this->failure('Заказ уже оплачен');
        }

        $existingId = trim((string) $current->getField('PS_INVOICE_ID'));
        $storedUrl = trim((string) $current->getField(self::URL_FIELD));
        if ($existingId !== '' && !$this->isDeclined($current) && $this->isOplatiUrl($storedUrl)) {
            return $this->created($existingId, $storedUrl);
        }

        $initResult = $service->initiatePay($current, null, BaseServiceHandler::STRING);
        if (!$initResult->isSuccess()) {
            return $this->failure($this->resultError($initResult->getErrorMessages(), 'Не удалось создать платёж'));
        }

        $paymentUrl = trim($initResult->getPaymentUrl());
        if (!$this->isOplatiUrl($paymentUrl)) {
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
     * @return array<string, mixed>
     */
    public function capture(Payment $payment, PaySystemService $service, string $paymentId): array
    {
        $remote = $this->fetchStatus($paymentId);
        if ($remote === null) {
            return $this->captureFailure($paymentId, 'Не удалось проверить оплату');
        }

        $status = $remote['status'];
        if ($status === 0) {
            return $this->pending($paymentId);
        }

        if ($status === 1) {
            return $this->applyPaid($payment, $service, $paymentId, $remote['sum']);
        }

        if ($status >= 2 && $status <= 5) {
            $this->rememberDecline($payment, $status);

            return $this->captureFailure($paymentId, self::STATUS_TEXT[$status]);
        }

        return $this->captureFailure($paymentId, 'Не удалось проверить оплату');
    }

    /**
     * @return array{status: int, sum: float}|null
     */
    private function fetchStatus(string $paymentId): ?array
    {
        $base = rtrim((string) Option::get('oplati.paysystem', 'requestUrl'), '/');
        if ($base === '' || $paymentId === '') {
            return null;
        }

        $client = new HttpClient([
            'socketTimeout' => 15,
            'streamTimeout' => 15,
            'disableSslVerification' => false,
        ]);
        $client->setHeader('regNum', (string) Option::get('oplati.paysystem', 'regnum'));
        $client->setHeader('password', (string) Option::get('oplati.paysystem', 'password'));
        $client->setHeader('Content-Type', 'application/json');

        try {
            $raw = $client->get($base . '/ms-pay/pos/payments/' . rawurlencode($paymentId));
        } catch (\Throwable) {
            return null;
        }

        $statusCode = (int) $client->getStatus();
        if (!is_string($raw) || $raw === '' || $statusCode < 200 || $statusCode >= 300) {
            return null;
        }

        try {
            $decoded = Json::decode($raw);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($decoded) || !is_numeric($decoded['status'] ?? null)) {
            return null;
        }

        $sum = $decoded['sum'] ?? null;

        return [
            'status' => (int) $decoded['status'],
            'sum' => is_numeric($sum) ? (float) $sum : 0.0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function applyPaid(
        Payment $payment,
        PaySystemService $service,
        string $paymentId,
        float $sum,
    ): array {
        if (!$this->isSumCorrect($payment, $sum)) {
            return $this->captureFailure($paymentId, 'Сумма платежа не совпадает с суммой оплаты');
        }

        $fields = $payment->setFields([
            'PS_STATUS_CODE' => '1',
            'PS_STATUS_DESCRIPTION' => self::STATUS_TEXT[1],
            'PS_SUM' => $sum,
            'PS_STATUS' => 'Y',
            'PS_CURRENCY' => (string) $payment->getField('CURRENCY') !== ''
                ? (string) $payment->getField('CURRENCY')
                : 'BYN',
            'PS_RESPONSE_DATE' => new DateTime(),
            'PS_INVOICE_ID' => $paymentId,
        ]);
        if (!$fields->isSuccess()) {
            return $this->captureFailure($paymentId, 'Не удалось сохранить статус оплаты');
        }

        $changeStatus = BusinessValue::get('PS_CHANGE_STATUS_PAY', $service->getConsumerName(), $payment);
        if ($changeStatus === 'Y') {
            $paid = $payment->setPaid('Y');
            if (!$paid->isSuccess()) {
                return $this->captureFailure($paymentId, 'Не удалось отметить оплату');
            }
        }

        $saved = $payment->getCollection()->getOrder()->save();
        if (!$saved->isSuccess()) {
            return $this->captureFailure($paymentId, 'Не удалось сохранить заказ');
        }

        return $this->captured($paymentId);
    }

    private function rememberDecline(Payment $payment, int $status): void
    {
        $updated = $payment->setFields([
            'PS_STATUS' => 'N',
            'PS_STATUS_CODE' => (string) $status,
            'PS_STATUS_DESCRIPTION' => self::STATUS_TEXT[$status],
            'PS_RESPONSE_DATE' => new DateTime(),
        ]);
        if (!$updated->isSuccess()) {
            return;
        }

        $payment->getCollection()->getOrder()->save();
    }

    private function rememberPaymentUrl(Payment $payment, string $paymentUrl): void
    {
        $stored = strlen($paymentUrl) <= self::URL_FIELD_LIMIT ? $paymentUrl : '';
        if ($stored === (string) $payment->getField(self::URL_FIELD) && !$this->isDeclined($payment)) {
            return;
        }

        $updated = $payment->setFields([
            self::URL_FIELD => $stored,
            'PS_STATUS' => 'N',
            'PS_STATUS_CODE' => '0',
        ]);
        if (!$updated->isSuccess()) {
            return;
        }

        $payment->getCollection()->getOrder()->save();
    }

    private function reload(Payment $payment): ?Payment
    {
        $order = Order::load((int) $payment->getOrderId());
        if (!$order instanceof Order) {
            return null;
        }

        $current = $order->getPaymentCollection()->getItemById((int) $payment->getId());

        return $current instanceof Payment ? $current : null;
    }

    private function isDeclined(Payment $payment): bool
    {
        $code = trim((string) $payment->getField('PS_STATUS_CODE'));

        return in_array($code, ['2', '3', '4', '5'], true);
    }

    private function isOplatiUrl(string $url): bool
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($scheme === 'o-plati') {
            return true;
        }

        if ($scheme !== 'https') {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host !== '' && (str_contains($host, 'oplati') || str_contains($host, 'o-plati'));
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
    private function created(string $paymentId, string $paymentUrl): array
    {
        return [
            'success' => true,
            'paymentId' => $paymentId,
            'paymentUrl' => $paymentUrl,
            'successRegex' => BePaidAcquiring::SUCCESS_REGEX,
            'failureRegex' => BePaidAcquiring::FAILURE_REGEX,
        ];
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
}
