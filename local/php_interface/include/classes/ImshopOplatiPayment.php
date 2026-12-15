<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Type\DateTime;
use Bitrix\Main\Web\HttpClient;
use Bitrix\Main\Web\Json;
use Bitrix\Sale\Order;
use Bitrix\Sale\Payment;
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

    // shortcut: IMSHOP-only test cashbox, delete when the app uses prod
    private const TEST_API = 'https://oplati-cashboxapi.lwo-dev.by';

    private const TEST_REG_NUM = 'OPL000021536';

    private const TEST_PASSWORD = 'passwordTest123';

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
        if ($existingId !== '' && !$this->isDeclined($current)) {
            if ($this->isOplatiUrl($storedUrl)) {
                return $this->created($existingId, $storedUrl);
            }

            // Link was already issued; it does not fit in PS_STATUS_MESSAGE. A new invoice would orphan it.
            if (trim((string) $current->getField('PS_STATUS_CODE')) === '0') {
                return $this->failure('Платёжная система не вернула ссылку на оплату');
            }
        }

        $paidOrder = $current->getCollection()->getOrder();
        if (!$paidOrder instanceof Order) {
            return $this->failure('Платёж не найден');
        }

        $remote = $this->demandPayment($paidOrder, $current);
        if (isset($remote['error'])) {
            return $this->failure((string) $remote['error']);
        }

        $paymentId = trim((string) ($remote['paymentId'] ?? ''));
        if ($paymentId === '') {
            return $this->failure('Платёжная система не вернула идентификатор платежа');
        }

        $paymentUrl = trim((string) ($remote['redirectUrl'] ?? ''));
        if (!$this->isOplatiUrl($paymentUrl) || strlen($paymentUrl) > self::URL_FIELD_LIMIT) {
            return $this->failure('Платёжная система не вернула ссылку на оплату');
        }

        if (!$this->rememberInvoiceId($current, $paymentId)) {
            return $this->failure('Не удалось сохранить платёж');
        }

        $this->rememberPaymentUrl($current, $paymentUrl);

        return $this->created($paymentId, $paymentUrl);
    }

    /**
     * @return array<string, mixed>
     */
    public function capture(Payment $payment, string $paymentId): array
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
            return $this->applyPaid($payment, $paymentId, $remote['sum']);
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
        if ($paymentId === '') {
            return null;
        }

        $client = $this->apiClient();

        try {
            $raw = $client->get(self::TEST_API . '/ms-pay/pos/payments/' . rawurlencode($paymentId));
        } catch (\Throwable) {
            return null;
        }

        $decoded = $this->readJson(is_string($raw) ? $raw : '');
        $statusCode = (int) $client->getStatus();
        if (!is_array($decoded) || !is_numeric($decoded['status'] ?? null) || $statusCode < 200 || $statusCode >= 300) {
            return null;
        }

        $sum = $decoded['sum'] ?? null;

        return [
            'status' => (int) $decoded['status'],
            'sum' => is_numeric($sum) ? (float) $sum : 0.0,
        ];
    }

    /**
     * @return array{paymentId?: string, redirectUrl?: string, error?: string}
     */
    private function demandPayment(Order $order, Payment $payment): array
    {
        $siteUrl = $this->siteUrl();
        if ($siteUrl === '') {
            return ['error' => 'Не удалось создать платёж'];
        }

        $client = $this->apiClient();

        try {
            $raw = $client->post(
                self::TEST_API . '/ms-pay/pos/webPayments/v2',
                Json::encode($this->receipt($order, $payment, $siteUrl)),
            );
        } catch (\Throwable) {
            return ['error' => 'Не удалось создать платёж'];
        }

        $decoded = $this->readJson(is_string($raw) ? $raw : '');
        $statusCode = (int) $client->getStatus();
        if (!is_array($decoded) || $statusCode < 200 || $statusCode >= 300) {
            return ['error' => $this->apiMessage($decoded)];
        }

        return [
            'paymentId' => trim((string) ($decoded['paymentId'] ?? '')),
            'redirectUrl' => trim((string) ($decoded['redirectUrl'] ?? '')),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(Order $order, Payment $payment, string $siteUrl): array
    {
        $items = [];
        $basket = $order->getBasket();
        if ($basket) {
            foreach ($basket as $basketItem) {
                $quantity = (float) $basketItem->getQuantity();
                $price = round((float) $basketItem->getPrice(), 2);
                $items[] = [
                    'type' => 1,
                    'name' => (string) $basketItem->getField('NAME'),
                    'quantity' => $quantity,
                    'unit' => 'pc',
                    'price' => sprintf('%.2f', $price),
                    'cost' => sprintf('%.2f', round($quantity * $price, 2)),
                ];
            }
        }

        $shipmentPrice = $order->getShipmentCollection()->getPriceDelivery();
        if ($shipmentPrice) {
            $items[] = [
                'type' => 2,
                'name' => 'Доставка',
                'price' => $shipmentPrice,
                'cost' => $shipmentPrice,
            ];
        }

        $sum = sprintf('%.2f', round((float) $order->getPrice(), 2));
        $bitrixPaymentId = (string) $payment->getId();

        return [
            'shift' => date('dmY'),
            'sum' => $sum,
            'orderNumber' => (int) $order->getId(),
            'details' => [
                'receiptNumber' => $bitrixPaymentId,
                'regNum' => self::TEST_REG_NUM,
                'items' => $items,
                'amountTotal' => $sum,
            ],
            'successUrl' => $siteUrl . '/bitrix/tools/sale_ps_success.php',
            'failureUrl' => $siteUrl . '/bitrix/tools/sale_ps_fail.php',
            'notificationUrl' => $siteUrl
                . '/bitrix/tools/sale_ps_result.php?action=updateStatusNotification&BX_HANDLER=OPLATI&paymentId='
                . $bitrixPaymentId,
        ];
    }

    private function apiClient(): HttpClient
    {
        $client = new HttpClient([
            'socketTimeout' => 15,
            'streamTimeout' => 15,
            'disableSslVerification' => false,
        ]);
        $client->setHeader('regNum', self::TEST_REG_NUM);
        $client->setHeader('password', self::TEST_PASSWORD);
        $client->setHeader('Content-Type', 'application/json');

        return $client;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readJson(string $raw): ?array
    {
        if ($raw === '') {
            return null;
        }

        try {
            $decoded = Json::decode($raw);
        } catch (\Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param array<string, mixed>|null $decoded
     */
    private function apiMessage(?array $decoded): string
    {
        if ($decoded !== null) {
            foreach (['userMessage', 'devMessage', 'message'] as $key) {
                $value = $decoded[$key] ?? null;
                if (is_array($value)) {
                    $value = $value['lang_ru'] ?? $value['lang_en'] ?? '';
                }
                $text = trim((string) $value);
                if ($text !== '') {
                    return $text;
                }
            }
        }

        return 'Не удалось создать платёж';
    }

    private function rememberInvoiceId(Payment $payment, string $paymentId): bool
    {
        $updated = $payment->setField('PS_INVOICE_ID', $paymentId);
        if (!$updated->isSuccess()) {
            return false;
        }

        return $payment->getCollection()->getOrder()->save()->isSuccess();
    }

    private function siteUrl(): string
    {
        $host = preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''));
        if (!is_string($host) || $host === '') {
            return '';
        }

        $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';

        return ($https ? 'https' : 'http') . '://' . $host;
    }

    /**
     * @return array<string, mixed>
     */
    private function applyPaid(Payment $payment, string $paymentId, float $sum): array {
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

        $paid = $payment->setPaid('Y');
        if (!$paid->isSuccess()) {
            return $this->captureFailure($paymentId, 'Не удалось отметить оплату');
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

        return strtolower((string) ($parts['host'] ?? '')) !== '';
    }

    private function isSumCorrect(Payment $payment, float $sum): bool
    {
        $currency = (string) $payment->getField('CURRENCY');

        return PriceMaths::roundByFormatCurrency($sum, $currency)
            === PriceMaths::roundByFormatCurrency($payment->getSum(), $currency);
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
