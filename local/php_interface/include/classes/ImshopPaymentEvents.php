<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Sale\Order;
use Bitrix\Sale\Payment;
use Bitrix\Sale\PaySystem\Service as PaySystemService;

/**
 * Online IMSHOP payment. The branch is the pay system file, before any gateway call.
 */
final class ImshopPaymentEvents
{
    public static function onPaymentCreate(Event $event): ?EventResult
    {
        $loaded = self::loaded($event);
        if ($loaded === null) {
            return null;
        }

        [$order, $payment, $service, $action] = $loaded;
        if ($action === 'oplati') {
            return self::result((new ImshopOplatiPayment())->create($order, $payment, $service));
        }

        if ($action === 'bepaid' && (string) $service->getField('PS_MODE') === 'checkout') {
            return self::result((new BePaidAcquiring())->create($order, $payment, $service));
        }

        return null;
    }

    public static function onPaymentCapture(Event $event): ?EventResult
    {
        $loaded = self::loaded($event);
        if ($loaded === null) {
            return null;
        }

        [, $payment, $service, $action] = $loaded;
        $paymentId = trim((string) $event->getParameter('PAYMENT_ID'));
        if ($paymentId === '') {
            return null;
        }

        if ($action === 'oplati') {
            return self::result((new ImshopOplatiPayment())->capture($payment, $service, $paymentId));
        }

        if ($action === 'bepaid' && (string) $service->getField('PS_MODE') === 'checkout') {
            return self::result((new BePaidAcquiring())->capture($payment, $service, $paymentId));
        }

        return null;
    }

    /**
     * @param array<string, mixed> $result
     */
    private static function result(array $result): EventResult
    {
        return new EventResult(EventResult::SUCCESS, ['RESULT' => $result]);
    }

    /**
     * @return array{0: Order, 1: Payment, 2: PaySystemService, 3: string}|null
     */
    private static function loaded(Event $event): ?array
    {
        $order = $event->getParameter('ORDER');
        $payment = $event->getParameter('PAYMENT');
        $service = $event->getParameter('SERVICE');
        if (
            !$order instanceof Order
            || !$payment instanceof Payment
            || !$service instanceof PaySystemService
        ) {
            return null;
        }

        return [$order, $payment, $service, strtolower(trim((string) $event->getParameter('ACTION_FILE')))];
    }
}
