<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Bitrix\Sale\BasketItem;
use Bitrix\Sale\Order;
use Bitrix\Sale\PriceMaths;

/**
 * IMSHOP basket recalculation hooks.
 *
 * - GIFTS: a gift priced at 0.01 stays a regular basket line; a duplicate zero gift row is dropped.
 * - BONUS_QUOTE: spend limit via BasketBonusService::quote (basket endpoint only).
 *
 * Order create also fires onBasketCalculated. quote() assigns temporary basket ids and
 * must not run on a persist-bound order (XML_ID / uuid already set).
 */
final class ImshopBasketEvents
{
    public static function onBasketCalculated(Event $event): ?EventResult
    {
        $parameters = [];

        $giftsResult = self::adjustGifts($event);
        if (is_array($giftsResult)) {
            $parameters['GIFTS'] = $giftsResult;
        }

        $bonusQuote = self::bonusQuote($event);
        if (is_array($bonusQuote)) {
            $parameters['BONUS_QUOTE'] = $bonusQuote;
        }

        if ($parameters === []) {
            return null;
        }

        return new EventResult(EventResult::SUCCESS, $parameters);
    }

    /**
     * @return array{groups: mixed, lines: mixed}|null
     */
    private static function adjustGifts(Event $event): ?array
    {
        $order = $event->getParameter('ORDER');
        $gifts = $event->getParameter('GIFTS');
        if (!$order instanceof Order || !is_array($gifts)) {
            return null;
        }

        $lines = $gifts['lines'] ?? null;
        $groups = $gifts['groups'] ?? null;
        if (!is_array($lines) || !is_array($groups) || $lines === []) {
            return null;
        }

        $giftIds = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            $productId = (int) ($line['id'] ?? 0);
            if ($productId > 0) {
                $giftIds[$productId] = true;
            }
        }
        if ($giftIds === []) {
            return null;
        }

        $basket = $order->getBasket();
        if ($basket === null) {
            return null;
        }

        $kopeck = [];
        $zeroRows = [];
        foreach ($basket as $item) {
            if (!$item instanceof BasketItem || $item->isBundleChild()) {
                continue;
            }
            $productId = (int) $item->getProductId();
            if (!isset($giftIds[$productId])) {
                continue;
            }
            $price = PriceMaths::roundPrecision((float) $item->getPrice());
            if ($price == 0.01) {
                $kopeck[$productId] = true;
                continue;
            }
            if ($price == 0.0) {
                $zeroRows[$productId][] = $item;
            }
        }

        $kept = false;
        foreach (array_keys($giftIds) as $productId) {
            if (!isset($kopeck[$productId])) {
                continue;
            }
            $kept = true;
            foreach ($zeroRows[$productId] ?? [] as $row) {
                $row->delete();
            }
        }
        if (!$kept) {
            return null;
        }

        $gifts['lines'] = [];

        return $gifts;
    }

    /**
     * @return array{canSpend: float, lines: array<int, float>}|null
     */
    private static function bonusQuote(Event $event): ?array
    {
        $order = $event->getParameter('ORDER');
        if (!$order instanceof Order) {
            return null;
        }

        // Order create sets XML_ID (uuid) before onBasketCalculated; quote() must not run there.
        if (trim((string) $order->getField('XML_ID')) !== '') {
            return null;
        }

        $payload = $event->getParameter('PAYLOAD');
        if (!is_array($payload)) {
            $payload = [];
        }
        if (trim((string) ($payload['uuid'] ?? '')) !== '') {
            return null;
        }

        $raw = $payload['authorizedBonuses'] ?? 0;
        $requested = is_numeric($raw) ? (float) $raw : 0.0;
        if ($requested < 0) {
            $requested = 0.0;
        }

        $quote = BasketBonusService::quote($order, $requested);

        return is_array($quote) ? $quote : null;
    }
}
