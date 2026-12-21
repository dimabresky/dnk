<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Config\Option;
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
    private const URL_FIELD = 'PS_STATUS_DESCRIPTION';

    private const URL_FIELD_LIMIT = 512;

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
        if (!$this->isOplatiUrl($storedUrl)) {
            $storedUrl = trim((string) $current->getField('PS_STATUS_MESSAGE'));
        }
        if ($existingId !== '' && !$this->isDeclined($current) && $this->isOplatiUrl($storedUrl)) {
            return $this->created($existingId, $storedUrl);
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
        if (!$this->isOplatiUrl($paymentUrl)) {
            return $this->failure('Платёжная система не вернула ссылку на оплату');
        }

        if (!$this->rememberIssued($current, $paymentId, $paymentUrl)) {
            return $this->failure('Не удалось сохранить платёж');
        }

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

        $config = $this->cashboxConfig();
        if ($config === null) {
            return null;
        }

        $client = $this->apiClient($config);

        try {
            $raw = $client->get($config['apiUrl'] . '/ms-pay/pos/payments/' . rawurlencode($paymentId));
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
        $config = $this->cashboxConfig();
        if ($config === null) {
            return ['error' => 'Не заданы параметры кассы Оплати: задайте все три DNK_IMSHOP_OPLATI_* в .env либо заполните requestUrl/regnum/password в настройках модуля oplati.paysystem'];
        }

        $siteUrl = $this->siteUrl();
        if ($siteUrl === '') {
            return ['error' => 'Не удалось создать платёж: не задан DNK_SITE_URL'];
        }

        $client = $this->apiClient($config);

        try {
            $raw = $client->post(
                $config['apiUrl'] . '/ms-pay/pos/webPayments/v2',
                Json::encode($this->receipt($order, $payment, $siteUrl, $config['regNum'])),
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
     * Resolve cashbox credentials from .env overrides or oplati.paysystem module options.
     * Sources are never mixed: either all three from .env, or (when all .env are empty) all three from module options.
     *
     * @return array{apiUrl: string, regNum: string, password: string}|null
     */
    private function cashboxConfig(): ?array
    {
        $apiUrl = defined('DNK_IMSHOP_OPLATI_API_URL')
            ? rtrim(trim((string) DNK_IMSHOP_OPLATI_API_URL), '/')
            : '';
        $regNum = defined('DNK_IMSHOP_OPLATI_REG_NUM')
            ? trim((string) DNK_IMSHOP_OPLATI_REG_NUM)
            : '';
        $password = defined('DNK_IMSHOP_OPLATI_PASSWORD')
            ? trim((string) DNK_IMSHOP_OPLATI_PASSWORD)
            : '';

        if ($apiUrl === '' && $regNum === '' && $password === '') {
            $apiUrl = rtrim(trim((string) Option::get('oplati.paysystem', 'requestUrl')), '/');
            $regNum = trim((string) Option::get('oplati.paysystem', 'regnum'));
            $password = trim((string) Option::get('oplati.paysystem', 'password'));
        } elseif ($apiUrl === '' || $regNum === '' || $password === '') {
            return null;
        }

        if ($apiUrl === '' || $regNum === '' || $password === '') {
            return null;
        }

        return [
            'apiUrl' => $apiUrl,
            'regNum' => $regNum,
            'password' => $password,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function receipt(Order $order, Payment $payment, string $siteUrl, string $regNum): array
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
                'regNum' => $regNum,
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

    /**
     * @param array{apiUrl: string, regNum: string, password: string} $config
     */
    private function apiClient(array $config): HttpClient
    {
        $client = new HttpClient([
            'socketTimeout' => 15,
            'streamTimeout' => 15,
            'disableSslVerification' => false,
        ]);
        $client->setHeader('regNum', $config['regNum']);
        $client->setHeader('password', $config['password']);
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

    private function rememberIssued(Payment $payment, string $paymentId, string $paymentUrl): bool
    {
        // shortcut: links longer than 512 are not stored, keep the full link if Oplati returns one
        if (strlen($paymentUrl) > self::URL_FIELD_LIMIT) {
            return false;
        }

        $updated = $payment->setFields([
            'PS_INVOICE_ID' => $paymentId,
            self::URL_FIELD => $paymentUrl,
            'PS_STATUS' => 'N',
            'PS_STATUS_CODE' => '0',
        ]);
        if (!$updated->isSuccess()) {
            return false;
        }

        return $payment->getCollection()->getOrder()->save()->isSuccess();
    }

    private function siteUrl(): string
    {
        if (defined('DNK_SITE_URL')) {
            $siteUrl = rtrim((string) DNK_SITE_URL, '/');
            if ($siteUrl !== '') {
                return $siteUrl;
            }
        }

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
            'fasterPaymentSystem' => true,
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
