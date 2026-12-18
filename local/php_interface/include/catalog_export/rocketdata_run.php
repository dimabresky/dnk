<?php
//<title>RocketData / Yandex / Google / 2GIS YML</title>
/**
 * Профиль экспорта YML-фида для Яндекс Товары / Google / 2ГИС (RocketData).
 * Пишет статический UTF-8 XML (не PHP-обёртку).
 *
 * @global CUser $USER
 * @global CMain $APPLICATION
 * @global string $SETUP_FILE_NAME
 * @global string $SETUP_SERVER_NAME
 * @global string $USE_HTTPS
 * @global array $IBLOCK_EXPORT
 * @global string|int $DESCRIPTION_MAX_LENGTH
 * @global string $strExportErrorMessage
 */

use Dnk\PhpInterface\RocketDataYmlFeedExporter;

IncludeModuleLangFile($_SERVER['DOCUMENT_ROOT'].'/bitrix/modules/catalog/export_setup_templ.php');
set_time_limit(0);

global $USER, $APPLICATION;
$bTmpUserCreated = false;
if (!CCatalog::IsUserExists())
{
	$bTmpUserCreated = true;
	if (isset($USER))
		$USER_TMP = $USER;
	$USER = new CUser();
}

CCatalogDiscountSave::Disable();
/** @noinspection PhpDeprecationInspection */
CCatalogDiscountCoupon::ClearCoupon();
if ($USER->IsAuthorized())
{
	/** @noinspection PhpDeprecationInspection */
	CCatalogDiscountCoupon::ClearCouponsByManage($USER->GetID());
}

$strExportErrorMessage = '';

$usedProtocol = 'https://';
$USE_HTTPS = 'Y';
$SETUP_SERVER_NAME = isset($SETUP_SERVER_NAME) ? trim((string)$SETUP_SERVER_NAME) : '';
$DESCRIPTION_MAX_LENGTH = isset($DESCRIPTION_MAX_LENGTH) ? (int)$DESCRIPTION_MAX_LENGTH : 300;
if ($DESCRIPTION_MAX_LENGTH < 1)
{
	$DESCRIPTION_MAX_LENGTH = 300;
}

if (!isset($SETUP_FILE_NAME) || $SETUP_FILE_NAME == '')
{
	$strExportErrorMessage .= GetMessage("CET_ERROR_NO_FILENAME")."<br>";
}
elseif (preg_match(BX_CATALOG_FILENAME_REG, $SETUP_FILE_NAME))
{
	$strExportErrorMessage .= GetMessage("CES_ERROR_BAD_EXPORT_FILENAME")."<br>";
}

if ($strExportErrorMessage == '')
{
	$SETUP_FILE_NAME = Rel2Abs("/", $SETUP_FILE_NAME);
}

if ($strExportErrorMessage == '' && (empty($IBLOCK_EXPORT) || !is_array($IBLOCK_EXPORT)))
{
	$strExportErrorMessage .= GetMessage("CET_ERROR_NO_IBLOCKS")."<br>";
}

if ($strExportErrorMessage == '')
{
	$serverName = $SETUP_SERVER_NAME;
	if ($serverName === '')
	{
		if (defined('DNK_SITE_URL'))
		{
			$serverName = (string)preg_replace('#^https?://#i', '', (string)DNK_SITE_URL);
		}
		if ($serverName === '')
		{
			$serverName = (string)COption::GetOptionString('main', 'server_name', '');
		}
	}

	$siteUrl = defined('DNK_SITE_URL') && $SETUP_SERVER_NAME === ''
		? rtrim((string)DNK_SITE_URL, '/')
		: $usedProtocol.rtrim($serverName, '/');

	// Картинки и URL офферов в фиде всегда https.
	$siteUrl = (string)preg_replace('#^http://#i', 'https://', $siteUrl);
	if (preg_match('#^https://#i', $siteUrl) !== 1)
	{
		$siteUrl = 'https://'.ltrim($siteUrl, '/');
	}

	$shopName = defined('DNK_PRODUCT_FEED_CHANNEL_TITLE')
		? trim((string)DNK_PRODUCT_FEED_CHANNEL_TITLE)
		: '';
	if ($shopName === '')
	{
		$shopName = (string)COption::GetOptionString('main', 'site_name', '');
	}

	$absoluteFilePath = rtrim(str_replace('\\', '/', (string)$_SERVER['DOCUMENT_ROOT']), '/').$SETUP_FILE_NAME;

	try
	{
		RocketDataYmlFeedExporter::export(
			array_values($IBLOCK_EXPORT),
			$absoluteFilePath,
			$siteUrl,
			$shopName,
			$DESCRIPTION_MAX_LENGTH
		);
		foreach (RocketDataYmlFeedExporter::getLastExportWarnings() as $warning)
		{
			$strExportErrorMessage .= $warning."\n";
		}
	}
	catch (Throwable $e)
	{
		$strExportErrorMessage .= $e->getMessage()."\n";
	}
}

CCatalogDiscountSave::Enable();

if ($bTmpUserCreated)
{
	if (isset($USER_TMP))
	{
		$USER = $USER_TMP;
		unset($USER_TMP);
	}
}
