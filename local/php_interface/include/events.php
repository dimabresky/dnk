<?php

use Bitrix\Main\EventManager;
use Dnk\PhpInterface\BasketBonusEvents;
use Dnk\PhpInterface\CheckoutOrderPropEvents;
use Dnk\PhpInterface\CheckoutPhoneConfirmEvents;
use Dnk\PhpInterface\CheckoutPickupEvents;
use Dnk\PhpInterface\BonusAccrualEvents;
use Dnk\PhpInterface\BonusDisplayEvents;
use Dnk\PhpInterface\HeaderPromoEvents;
use Dnk\PhpInterface\FeedPictureEvents;
use Dnk\PhpInterface\IblockProductBrandEvents;
use Dnk\PhpInterface\IblockProductMarkerHitEvents;
use Dnk\PhpInterface\IblockProductMarkerIsNewEvents;
use Dnk\PhpInterface\OrderExportEvents;
use Dnk\PhpInterface\OrderFioEvents;
use Dnk\PhpInterface\UserAddEvents;
use Dnk\PhpInterface\BlogCommentConsentEvents;
use Dnk\PhpInterface\BlogCommentTextEvents;
use Dnk\PhpInterface\ImshopAvailabilityEvents;
use Dnk\PhpInterface\ImshopBasketEvents;
use Dnk\PhpInterface\ImshopPickupEvents;
use Dnk\PhpInterface\ImshopOtpEvents;
use Dnk\PhpInterface\ImshopPaymentEvents;
use Dnk\PhpInterface\ImshopUserEvents;
use Dnk\PhpInterface\ReviewBonusEvents;
use Dnk\PhpInterface\UserConsentEvents;
use Dnk\PhpInterface\ProfileBirthdayEvents;
use Bitrix\Main\UserConsent\Internals\ConsentTable;

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleOrderBeforeSaved',
    [OrderFioEvents::class, 'onSaleOrderBeforeSaved']
);

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleOrderBeforeSaved',
    [CheckoutPhoneConfirmEvents::class, 'onSaleOrderBeforeSaved']
);

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleOrderSaved',
    [CheckoutPhoneConfirmEvents::class, 'onSaleOrderSaved']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnBeforeUserAdd',
    [CheckoutPhoneConfirmEvents::class, 'onBeforeUserAdd']
);

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleOrderSaved',
    [OrderExportEvents::class, 'onSaleOrderSaved']
);

BasketBonusEvents::register();

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleComponentOrderResultPrepared',
    [CheckoutOrderPropEvents::class, 'onSaleComponentOrderResultPrepared']
);

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleComponentOrderCreated',
    [CheckoutPickupEvents::class, 'onSaleComponentOrderCreated']
);

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleComponentOrderJsData',
    [CheckoutPickupEvents::class, 'onSaleComponentOrderJsData'],
    false,
    500
);

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleComponentOrderResultPrepared',
    [CheckoutPickupEvents::class, 'onSaleComponentOrderResultPrepared'],
    false,
    500
);

EventManager::getInstance()->addEventHandler(
    'aspro.bonus',
    'beforeCreateAddByOrder',
    [BonusAccrualEvents::class, 'onBeforeCreateAddByOrder']
);

BonusDisplayEvents::register();

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnBeforeUserAdd',
    [UserAddEvents::class, 'onBeforeUserSave']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnBeforeUserUpdate',
    [UserAddEvents::class, 'onBeforeUserSave']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnBeforeUserUpdate',
    [ProfileBirthdayEvents::class, 'onBeforeUserUpdate']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnAfterUserAdd',
    [UserAddEvents::class, 'onAfterUserAdd']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnAfterUserUpdate',
    [UserAddEvents::class, 'onAfterUserUpdate']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnAfterUserAuthorize',
    [UserAddEvents::class, 'onAfterUserAuthorize']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnAfterUserLogin',
    [UserAddEvents::class, 'onAfterUserAuthorize']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnAfterUserRegister',
    [UserAddEvents::class, 'onAfterUserRegister']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'main',
    'OnEndBufferContent',
    [HeaderPromoEvents::class, 'onEndBufferContent']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnAfterIBlockElementAdd',
    [IblockProductBrandEvents::class, 'onAfterIBlockElementAdd']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnAfterIBlockElementUpdate',
    [IblockProductBrandEvents::class, 'onAfterIBlockElementUpdate']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnAfterIBlockElementAdd',
    [IblockProductMarkerHitEvents::class, 'onAfterIBlockElementAdd']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnAfterIBlockElementUpdate',
    [IblockProductMarkerHitEvents::class, 'onAfterIBlockElementUpdate']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnAfterIBlockElementAdd',
    [IblockProductMarkerIsNewEvents::class, 'onAfterIBlockElementAdd']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnAfterIBlockElementUpdate',
    [IblockProductMarkerIsNewEvents::class, 'onAfterIBlockElementUpdate']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnAfterIBlockElementAdd',
    [FeedPictureEvents::class, 'onAfterIBlockElementAdd']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'iblock',
    'OnAfterIBlockElementUpdate',
    [FeedPictureEvents::class, 'onAfterIBlockElementUpdate']
);

EventManager::getInstance()->addEventHandler(
    'main',
    'OnUserConsentProviderList',
    [UserConsentEvents::class, 'onUserConsentProviderList']
);

EventManager::getInstance()->addEventHandler(
    '',
    ConsentTable::class,
    'OnAfterAdd',
    [UserConsentEvents::class, 'onConsentAfterAdd']
);

EventManager::getInstance()->addEventHandler(
    'sale',
    'OnSaleOrderSaved',
    [UserConsentEvents::class, 'onSaleOrderSaved']
);

EventManager::getInstance()->addEventHandlerCompatible(
    'blog',
    'OnBeforeCommentAdd',
    [BlogCommentConsentEvents::class, 'onBeforeCommentAdd'],
    false,
    50
);

EventManager::getInstance()->addEventHandlerCompatible(
    'blog',
    'OnBeforeCommentAdd',
    [BlogCommentTextEvents::class, 'onBeforeCommentAdd'],
    false,
    80
);

EventManager::getInstance()->addEventHandlerCompatible(
    'blog',
    'OnBeforeCommentUpdate',
    [BlogCommentTextEvents::class, 'onBeforeCommentUpdate'],
    false,
    80
);

EventManager::getInstance()->addEventHandlerCompatible(
    'blog',
    'OnCommentUpdate',
    [BlogCommentTextEvents::class, 'onCommentUpdate'],
    false,
    50
);

EventManager::getInstance()->addEventHandlerCompatible(
    'blog',
    'OnCommentAdd',
    [ReviewBonusEvents::class, 'onCommentAdd'],
    false,
    100
);

EventManager::getInstance()->addEventHandlerCompatible(
    'blog',
    'OnCommentUpdate',
    [ReviewBonusEvents::class, 'onCommentUpdate'],
    false,
    100
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onBasketCalculated',
    [ImshopBasketEvents::class, 'onBasketCalculated']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onAvailabilityWarehousesBuild',
    [ImshopAvailabilityEvents::class, 'onAvailabilityWarehousesBuild']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onPickupLocationsBuild',
    [ImshopPickupEvents::class, 'onPickupLocationsBuild']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onOrderBeforeSave',
    [ImshopPickupEvents::class, 'onOrderBeforeSave']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onUserProfileBuild',
    [ImshopUserEvents::class, 'onUserProfileBuild']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onTechnicalEmailCheck',
    [ImshopUserEvents::class, 'onTechnicalEmailCheck']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onUserRegistered',
    [ImshopUserEvents::class, 'onUserRegistered']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onOrderBuyerCreated',
    [ImshopUserEvents::class, 'onOrderBuyerCreated']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onUserAuthorized',
    [ImshopUserEvents::class, 'onUserAuthorized']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onOtpAvailabilityCheck',
    [ImshopOtpEvents::class, 'onOtpAvailabilityCheck']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onOtpRegistrationDataBuild',
    [ImshopOtpEvents::class, 'onOtpRegistrationDataBuild']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onPaymentCreate',
    [ImshopPaymentEvents::class, 'onPaymentCreate']
);

EventManager::getInstance()->addEventHandler(
    'bx.imshop.integration',
    'onPaymentCapture',
    [ImshopPaymentEvents::class, 'onPaymentCapture']
);

if (
    \Bitrix\Main\Config\Option::get('bx.imshop.integration', 'status_handler', 'N') !== 'Y'
    && \Bitrix\Main\Loader::includeModule('bx.imshop.integration')
) {
    \Bx\Imshop\Integration\Sale\OrderStatusSync::installHandler();
}

if (\Bitrix\Main\Loader::includeModule('awz.dlvronestore')) {
    EventManager::getInstance()->addEventHandler(
        'sale',
        'OnSaleOrderBeforeSaved',
        [\Awz\Dlvronestore\Handlers::class, 'onSaleOrderBeforeSaved']
    );
}
