<?php

/**
 * Ручной запуск YML-фида RocketData / Yandex / Google / 2GIS.
 * Запуск из корня сайта: php local/tools/run_rocketdata_feed.php [output.yml] [descriptionMaxLength]
 *
 * По умолчанию пишет bitrix/catalog_export/rocketdata.yml с лимитом описания 300.
 * На данный момент экспортёр включает только товары «Хиты» (HIT / XML_ID=HIT).
 */

declare(strict_types=1);

use Dnk\PhpInterface\RocketDataYmlFeedExporter;

if (PHP_SAPI !== 'cli' && PHP_SAPI !== 'phpdbg') {
    header('HTTP/1.1 403 Forbidden');
    echo "CLI only.\n";
    exit(1);
}

$_SERVER['DOCUMENT_ROOT'] = realpath(__DIR__ . '/../..');
if ($_SERVER['DOCUMENT_ROOT'] === false) {
    fwrite(STDERR, "Cannot resolve DOCUMENT_ROOT.\n");
    exit(1);
}

define('NO_KEEP_STATISTIC', true);
define('NOT_CHECK_PERMISSIONS', true);

require $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';

if (!defined('DNK_CATALOG_IBLOCK_ID')) {
    fwrite(STDERR, "DNK_CATALOG_IBLOCK_ID is not defined.\n");
    exit(1);
}

if (!defined('DNK_SITE_URL')) {
    fwrite(STDERR, "DNK_SITE_URL is not defined.\n");
    exit(1);
}

$relativeOutput = '/bitrix/catalog_export/rocketdata.yml';
if (isset($argv[1]) && is_string($argv[1]) && $argv[1] !== '') {
    $relativeOutput = '/' . ltrim(str_replace('\\', '/', $argv[1]), '/');
}

$descriptionMaxLength = 300;
if (isset($argv[2]) && is_numeric($argv[2])) {
    $descriptionMaxLength = max(1, (int) $argv[2]);
}

$documentRoot = rtrim(str_replace('\\', '/', (string) $_SERVER['DOCUMENT_ROOT']), '/');
$absolutePath = $documentRoot . $relativeOutput;
$shopName = defined('DNK_PRODUCT_FEED_CHANNEL_TITLE')
    ? (string) DNK_PRODUCT_FEED_CHANNEL_TITLE
    : 'DNK.BY';

$siteUrl = (string) preg_replace('#^http://#i', 'https://', rtrim((string) DNK_SITE_URL, '/'));
if (preg_match('#^https://#i', $siteUrl) !== 1) {
    $siteUrl = 'https://' . ltrim($siteUrl, '/');
}

try {
    $count = RocketDataYmlFeedExporter::export(
        [(int) DNK_CATALOG_IBLOCK_ID],
        $absolutePath,
        $siteUrl,
        $shopName,
        $descriptionMaxLength
    );
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$bytes = is_file($absolutePath) ? filesize($absolutePath) : 0;
fwrite(STDOUT, "Feed generated: {$absolutePath}\n");
fwrite(STDOUT, "Offers: {$count}\n");
fwrite(STDOUT, 'Size: ' . ($bytes !== false ? $bytes : 0) . " bytes\n");
foreach (RocketDataYmlFeedExporter::getLastExportWarnings() as $warning) {
    fwrite(STDERR, $warning . "\n");
}
