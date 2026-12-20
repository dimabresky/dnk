<?php

/**
 * Ручной запуск генерации upload/dnk_facebook_products_feed.xml.
 * Запуск из корня сайта: php local/tools/run_facebook_product_feed_agent.php
 */

declare(strict_types=1);

use Dnk\PhpInterface\FacebookProductFeedAgent;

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

$count = FacebookProductFeedAgent::generateFeed();
$outputPath = rtrim(str_replace('\\', '/', $_SERVER['DOCUMENT_ROOT']), '/') . '/upload/dnk_facebook_products_feed.xml';

fwrite(STDOUT, "Facebook feed generated: {$outputPath}\n");
fwrite(STDOUT, "Items: {$count}\n");
