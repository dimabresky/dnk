<?php

use Bitrix\Main\Loader;
use Dnk\PhpInterface\BasketBonusEvents;
use Dnk\PhpInterface\BasketBonusService;
use Dnk\PhpInterface\BonusAccrualEvents;
use Dnk\PhpInterface\BonusDisplayEvents;
use Dnk\PhpInterface\PhoneSmsAuth;
use Dnk\PhpInterface\RateLimiter;
use Dnk\PhpInterface\CheckoutOrderPropEvents;
use Dnk\PhpInterface\CheckoutPhoneConfirmEvents;
use Dnk\PhpInterface\CheckoutPickupEvents;
use Dnk\PhpInterface\CertificateRequestStatus;
use Dnk\PhpInterface\BonusBalanceQueueAgent;
use Dnk\PhpInterface\HeaderPromoEvents;
use Dnk\PhpInterface\IblockProductBrandEvents;
use Dnk\PhpInterface\IblockProductMarkerHitEvents;
use Dnk\PhpInterface\IblockProductMarkerIsNewEvents;
use Dnk\PhpInterface\BonusBalanceQueueTable;
use Dnk\PhpInterface\BonusFetchAgent;
use Dnk\PhpInterface\OrderExportEvents;
use Dnk\PhpInterface\OrderFioEvents;
use Dnk\PhpInterface\OrderExportQueueAgent;
use Dnk\PhpInterface\OrderExportQueueTable;
use Dnk\PhpInterface\FeedPictureAgent;
use Dnk\PhpInterface\FeedPictureEvents;
use Dnk\PhpInterface\FeedPictureQueueTable;
use Dnk\PhpInterface\FeedPictureComposer;
use Dnk\PhpInterface\FeedPictureService;
use Dnk\PhpInterface\ProductExtendedReviewsAgent;
use Dnk\PhpInterface\FacebookProductFeedAgent;
use Dnk\PhpInterface\ProductFeedAgent;
use Dnk\PhpInterface\ProfileBirthdayEvents;
use Dnk\PhpInterface\UserAddEvents;
use Dnk\PhpInterface\UserRegisterExportQueueAgent;
use Dnk\PhpInterface\BlogCommentConsentEvents;
use Dnk\PhpInterface\BlogCommentTextEvents;
use Dnk\PhpInterface\UserConsentEvents;
use Dnk\PhpInterface\UserConsentRevokeTable;
use Dnk\PhpInterface\UserConsentService;
use Dnk\PhpInterface\UserRegisterExportQueueTable;
use Dnk\PhpInterface\UserReauthorizeQueueTable;
use Dnk\PhpInterface\DigiLayerService;
use Dnk\PhpInterface\CatalogLinkRegionAgent;
use Dnk\PhpInterface\CatalogYmlFeedExporter;
use Dnk\PhpInterface\DigineticaGlobalFeedExporter;
use Dnk\PhpInterface\ImshopCatalogFeedExporter;
use Dnk\PhpInterface\RocketDataYmlFeedExporter;
use Dnk\PhpInterface\ImshopStoresAgent;
use Dnk\PhpInterface\ImshopBelpostPickup;
use Dnk\PhpInterface\ImshopEuropostPickup;
use Dnk\PhpInterface\ImshopAvailabilityEvents;
use Dnk\PhpInterface\ImshopBasketEvents;
use Dnk\PhpInterface\ImshopPickupEvents;
use Dnk\PhpInterface\ImshopOtpEvents;
use Dnk\PhpInterface\ImshopPaymentEvents;
use Dnk\PhpInterface\ImshopOplatiPayment;
use Dnk\PhpInterface\BePaidAcquiring;
use Dnk\PhpInterface\ImshopUserEvents;
use Dnk\PhpInterface\ImshopPostalPickup;
use Dnk\PhpInterface\ReviewBonusEvents;
use Dnk\PhpInterface\ReviewBonusQueueTable;
use Dnk\PhpInterface\ReviewBonusQueueAgent;
use Dnk\PhpInterface\Utils;

$includeDir = __DIR__;
$classesPath = '/local/php_interface/include/classes';

if (is_file($includeDir . '/constants.php')) {
    require_once $includeDir . '/constants.php';
}

Loader::registerAutoLoadClasses(null, [
    Utils::class => $classesPath . '/Utils.php',
    BasketBonusService::class => $classesPath . '/BasketBonusService.php',
    BasketBonusEvents::class => $classesPath . '/BasketBonusEvents.php',
    PhoneSmsAuth::class => $classesPath . '/PhoneSmsAuth.php',
    RateLimiter::class => $classesPath . '/RateLimiter.php',
    CheckoutOrderPropEvents::class => $classesPath . '/CheckoutOrderPropEvents.php',
    CheckoutPhoneConfirmEvents::class => $classesPath . '/CheckoutPhoneConfirmEvents.php',
    CheckoutPickupEvents::class => $classesPath . '/CheckoutPickupEvents.php',
    CertificateRequestStatus::class => $classesPath . '/CertificateRequestStatus.php',
    BonusAccrualEvents::class => $classesPath . '/BonusAccrualEvents.php',
    BonusDisplayEvents::class => $classesPath . '/BonusDisplayEvents.php',
    HeaderPromoEvents::class => $classesPath . '/HeaderPromoEvents.php',
    BonusFetchAgent::class => $classesPath . '/BonusFetchAgent.php',
    BonusBalanceQueueTable::class => $classesPath . '/BonusBalanceQueueTable.php',
    BonusBalanceQueueAgent::class => $classesPath . '/BonusBalanceQueueAgent.php',
    OrderExportQueueTable::class => $classesPath . '/OrderExportQueueTable.php',
    OrderExportQueueAgent::class => $classesPath . '/OrderExportQueueAgent.php',
    OrderExportEvents::class => $classesPath . '/OrderExportEvents.php',
    OrderFioEvents::class => $classesPath . '/OrderFioEvents.php',
    ProductExtendedReviewsAgent::class => $classesPath . '/ProductExtendedReviewsAgent.php',
    ProductFeedAgent::class => $classesPath . '/ProductFeedAgent.php',
    FacebookProductFeedAgent::class => $classesPath . '/FacebookProductFeedAgent.php',
    FeedPictureQueueTable::class => $classesPath . '/FeedPictureQueueTable.php',
    FeedPictureComposer::class => $classesPath . '/FeedPictureComposer.php',
    FeedPictureService::class => $classesPath . '/FeedPictureService.php',
    FeedPictureEvents::class => $classesPath . '/FeedPictureEvents.php',
    FeedPictureAgent::class => $classesPath . '/FeedPictureAgent.php',
    UserAddEvents::class => $classesPath . '/UserAddEvents.php',
    ProfileBirthdayEvents::class => $classesPath . '/ProfileBirthdayEvents.php',
    IblockProductBrandEvents::class => $classesPath . '/IblockProductBrandEvents.php',
    IblockProductMarkerHitEvents::class => $classesPath . '/IblockProductMarkerHitEvents.php',
    IblockProductMarkerIsNewEvents::class => $classesPath . '/IblockProductMarkerIsNewEvents.php',
    UserRegisterExportQueueTable::class => $classesPath . '/UserRegisterExportQueueTable.php',
    UserRegisterExportQueueAgent::class => $classesPath . '/UserRegisterExportQueueAgent.php',
    UserReauthorizeQueueTable::class => $classesPath . '/UserReauthorizeQueueTable.php',
    UserConsentRevokeTable::class => $classesPath . '/UserConsentRevokeTable.php',
    UserConsentService::class => $classesPath . '/UserConsentService.php',
    UserConsentEvents::class => $classesPath . '/UserConsentEvents.php',
    BlogCommentConsentEvents::class => $classesPath . '/BlogCommentConsentEvents.php',
    BlogCommentTextEvents::class => $classesPath . '/BlogCommentTextEvents.php',
    DigiLayerService::class => $classesPath . '/DigiLayerService.php',
    CatalogLinkRegionAgent::class => $classesPath . '/CatalogLinkRegionAgent.php',
    CatalogYmlFeedExporter::class => $classesPath . '/CatalogYmlFeedExporter.php',
    DigineticaGlobalFeedExporter::class => $classesPath . '/DigineticaGlobalFeedExporter.php',
    ImshopCatalogFeedExporter::class => $classesPath . '/ImshopCatalogFeedExporter.php',
    RocketDataYmlFeedExporter::class => $classesPath . '/RocketDataYmlFeedExporter.php',
    ImshopStoresAgent::class => $classesPath . '/ImshopStoresAgent.php',
    ImshopPostalPickup::class => $classesPath . '/ImshopPostalPickup.php',
    ImshopEuropostPickup::class => $classesPath . '/ImshopEuropostPickup.php',
    ImshopBelpostPickup::class => $classesPath . '/ImshopBelpostPickup.php',
    ImshopAvailabilityEvents::class => $classesPath . '/ImshopAvailabilityEvents.php',
    ImshopBasketEvents::class => $classesPath . '/ImshopBasketEvents.php',
    ImshopPickupEvents::class => $classesPath . '/ImshopPickupEvents.php',
    ImshopOtpEvents::class => $classesPath . '/ImshopOtpEvents.php',
    ImshopPaymentEvents::class => $classesPath . '/ImshopPaymentEvents.php',
    ImshopOplatiPayment::class => $classesPath . '/ImshopOplatiPayment.php',
    BePaidAcquiring::class => $classesPath . '/BePaidAcquiring.php',
    ImshopUserEvents::class => $classesPath . '/ImshopUserEvents.php',
    ReviewBonusEvents::class => $classesPath . '/ReviewBonusEvents.php',
    ReviewBonusQueueTable::class => $classesPath . '/ReviewBonusQueueTable.php',
    ReviewBonusQueueAgent::class => $classesPath . '/ReviewBonusQueueAgent.php',
]);


if (is_file($includeDir . '/events.php')) {
    require_once $includeDir . '/events.php';
}
