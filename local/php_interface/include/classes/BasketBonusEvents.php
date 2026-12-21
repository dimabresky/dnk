<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Sale\BasketBase;
use Bitrix\Sale\BasketItemBase;
use Bitrix\Sale\Order;

/**
 * События Sale для бонусов корзины и checkout.
 */
final class BasketBonusEvents
{
    public static function register(): void
    {
        $em = EventManager::getInstance();

        $em->addEventHandler('sale', 'OnSaleBasketSaved', [self::class, 'onSaleBasketSaved']);
        $em->addEventHandler('sale', 'OnSaleOrderBeforeSaved', [self::class, 'onSaleOrderBeforeSavedEarly'], false, 1);
        $em->addEventHandler('sale', 'OnSaleOrderBeforeSaved', [self::class, 'onSaleOrderBeforeSavedLate'], false, 200);
        $em->addEventHandler('sale', 'OnSaleComponentOrderResultPrepared', [self::class, 'onSaleComponentOrderResultPreparedEarly'], false, 1);
        $em->addEventHandler('sale', 'OnSaleComponentOrderResultPrepared', [self::class, 'onSaleComponentOrderResultPreparedLate'], false, 200);
        $em->addEventHandler('sale', 'OnSaleOrderSaved', [self::class, 'onSaleOrderSaved']);
        $em->addEventHandler('main', 'OnPageStart', [self::class, 'onPageStart']);
        $em->addEventHandler('main', 'OnEndBufferContent', [self::class, 'onEndBufferContent']);
    }

    public static function onPageStart(): void
    {
        if (!self::isBasketContext()) {
            return;
        }

        BasketBonusService::reconcileOrphanedBonusDiscounts();

        if (self::isBasketAjax()) {
            BasketBonusService::clearFuserBasketReserves();
        } else {
            BasketBonusService::reconcileFuserBasketReserves();
        }
    }

    private static function isBasketPage(): bool
    {
        global $APPLICATION;

        if (!is_object($APPLICATION)) {
            return false;
        }

        $curPage = (string)$APPLICATION->GetCurPage(false);

        return stripos($curPage, '/basket') !== false;
    }

    /**
     * Страница корзины или штатный AJAX sale.basket.basket.
     */
    private static function isBasketContext(): bool
    {
        if (self::isBasketPage()) {
            return true;
        }

        global $APPLICATION;

        if (!is_object($APPLICATION)) {
            return false;
        }

        $curPage = (string)$APPLICATION->GetCurPage(false);

        return self::isBasketAjax();
    }

    private static function isBasketAjax(): bool
    {
        global $APPLICATION;

        if (!is_object($APPLICATION)) {
            return false;
        }

        $curPage = (string)$APPLICATION->GetCurPage(false);

        return stripos($curPage, 'sale.basket.basket/ajax.php') !== false;
    }

    /**
     * Подключает блок бонусов на корзине, если шаблон сайта (в т.ч. mobile) ещё без IncludeComponent.
     *
     * @param string $content
     */
    public static function onEndBufferContent(&$content): void
    {
        if (!self::isBasketPage() || !is_string($content)) {
            return;
        }

        if (strpos($content, 'dnk-basket-bonus-apply') !== false
            || strpos($content, 'id="basket-root"') === false
            || strpos($content, 'data-entity="basket-total-block"') === false
        ) {
            return;
        }

        $bonusHtml = self::captureBonusBlockHtml();
        if ($bonusHtml === '') {
            return;
        }

        $replaced = preg_replace(
            '/(<div class="basket-total-block" data-entity="basket-total-block">)/',
            $bonusHtml . '$1',
            $content,
            1,
            $count
        );

        if ($count > 0 && is_string($replaced)) {
            $content = $replaced;
        }
    }

    private static function captureBonusBlockHtml(): string
    {
        global $APPLICATION, $USER;

        if (!is_object($APPLICATION) || !is_object($USER) || !$USER->IsAuthorized()) {
            return '';
        }

        ob_start();
        $APPLICATION->IncludeComponent(
            'dnk:basket.bonus.apply',
            '.default',
            [],
            false,
            ['HIDE_ICONS' => 'Y']
        );

        return (string)ob_get_clean();
    }

  /** @param \Bitrix\Main\Event $event */
    public static function onSaleOrderSaved($event): void
    {
        if (!BasketBonusService::isApplied()) {
            return;
        }

        $isNew = (bool)$event->getParameter('IS_NEW');
        if (!$isNew) {
            return;
        }

        BasketBonusService::clearStateAfterOrder();
    }

  /** @param mixed $basket */
    public static function onSaleBasketSaved($basket): void
    {
        BasketBonusService::reconcileOrphanedBonusDiscounts();
        BasketBonusService::reconcileFuserBasketReserves();

        if (!BasketBonusService::isApplied()) {
            return;
        }

        BasketBonusService::syncAfterBasketChange();
    }

  /** @param mixed $event */
    public static function onSaleOrderBeforeSavedEarly($event): void
    {
        $order = self::extractOrderFromEvent($event);
        if ($order === null || !$order->isNew()) {
            return;
        }

        BasketBonusService::suppressAsproBeforeSavePriceApply($order);
    }

  /** @param mixed $event */
    public static function onSaleOrderBeforeSavedLate($event): void
    {
        $order = self::extractOrderFromEvent($event);
        if ($order === null) {
            return;
        }

        // aspro:bonus.calculate → BasketBase::getOrderableItems() rebinds each BasketItem
        // onto a detached clone; Order::save() then reads FUSER_ID from that clone.
        // Restore the original basket collection on every save path (runs after aspro.bonus).
        self::restoreBasketItemCollections($order);

        if (!$order->isNew()) {
            return;
        }

        BasketBonusService::restoreOrderBonusPropertyAfterAspro($order);
    }

    /**
     * Reattach basket items that aspro:bonus.calculate detached via getOrderableItems().
     */
    private static function restoreBasketItemCollections(Order $order): void
    {
        $basket = $order->getBasket();
        if (!$basket instanceof BasketBase) {
            return;
        }

        /** @var BasketItemBase $item */
        foreach ($basket as $item) {
            if (!$item instanceof BasketItemBase) {
                continue;
            }

            if ($item->getCollection() !== $basket) {
                $item->setCollection($basket);
            }
        }
    }

  /** @param mixed $event */
    private static function extractOrderFromEvent($event): ?Order
    {
        if ($event instanceof Event) {
            $entity = $event->getParameter('ENTITY');

            return $entity instanceof Order ? $entity : null;
        }

        return $event instanceof Order ? $event : null;
    }

  /**
   * @param mixed $order
   * @param mixed $arUserResult
   * @param mixed $request
   * @param mixed $arParams
   * @param mixed $arResult
   */
    public static function onSaleComponentOrderResultPreparedEarly($order, &$arUserResult, $request, &$arParams, &$arResult): void
    {
        BasketBonusService::reconcileOrphanedBonusDiscounts();

        if ($order instanceof Order) {
            BasketBonusService::syncCheckoutOrderBasketFromFuser($order);
        }

        if (!$order instanceof Order || !BasketBonusService::isApplied()) {
            return;
        }

        BasketBonusService::syncOrderBonusProperty($order);

        if (is_array($arUserResult)) {
            $props = \Aspro\Bonus\History\Order::getGruppedPropsByCode($order->getPropertyCollection());
            $propId = (int)($props[\Aspro\Bonus\History\Order::PROPERTY_BONUS_PAYMENT]['ORDER_PROPS_ID'] ?? 0);
            if ($propId > 0) {
                $arUserResult['ORDER_PROP_' . $propId] = BasketBonusService::getAppliedAmount();
            }
        }
    }

  /**
   * @param mixed $order
   * @param mixed $arUserResult
   * @param mixed $request
   * @param mixed $arParams
   * @param mixed $arResult
   */
    public static function onSaleComponentOrderResultPreparedLate($order, &$arUserResult, $request, &$arParams, &$arResult): void
    {
        if (!$order instanceof Order || !BasketBonusService::isApplied() || !is_array($arResult)) {
            return;
        }

        if (!isset($arResult['JS_DATA']['ASPRO_BONUS']) || !is_array($arResult['JS_DATA']['ASPRO_BONUS'])) {
            $arResult['JS_DATA']['ASPRO_BONUS'] = [];
        }

        $arResult['JS_DATA']['ASPRO_BONUS']['USES'] = [
            'PAYED' => BasketBonusService::getAppliedAmount(),
            'PAYED_FORMATTED' => (string)BasketBonusService::getAppliedAmount(),
            'NOT_SHOW_USED' => 'Y',
            'TEMPLATE' => '',
        ];

        $currency = $order->getCurrency();
        $cartSum = $order->getPrice() - $order->getDeliveryPrice();

        if (!empty($arResult['JS_DATA']['TOTAL'])) {
            $arResult['JS_DATA']['TOTAL']['ORDER_PRICE'] = $cartSum;
            $arResult['JS_DATA']['TOTAL']['ORDER_PRICE_FORMATED'] = \SaleFormatCurrency($cartSum, $currency);
            $arResult['JS_DATA']['TOTAL']['ORDER_TOTAL_PRICE'] = $order->getPrice();
            $arResult['JS_DATA']['TOTAL']['ORDER_TOTAL_PRICE_FORMATED'] = \SaleFormatCurrency($order->getPrice(), $currency);
        }
    }
}
