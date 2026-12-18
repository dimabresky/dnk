<?php

namespace Dnk\PhpInterface;

use Bitrix\Currency\CurrencyManager;
use Bitrix\Main\Loader;
use CFile;

/**
 * YML-фид для одновременной загрузки каталога в Яндекс Товары / Google / 2ГИС (RocketData).
 *
 * @see https://yandex.ru/support/merchants/ru/connect/form-feed
 * @see https://go.rocketdata.io/static/prices/products_sample_yml_ru.xml
 */
final class RocketDataYmlFeedExporter extends CatalogYmlFeedExporter
{
    private const DEFAULT_CURRENCY = 'BYN';

    private const DEFAULT_DESCRIPTION_MAX_LENGTH = 300;

    /** Полный файл фида ≤ 15 МБ; запас под header/categories/хвост. */
    private const MAX_FEED_BYTES = 15 * 1024 * 1024;

    private const OFFERS_BUDGET_RESERVE_BYTES = 512 * 1024;

    private const PICTURE_MAX_FILE_BYTES = 10 * 1024 * 1024;

    private const PICTURE_MIN_SIDE = 250;

    private const PICTURE_MAX_SIDE = 3500;

    private const ALLOWED_PICTURE_EXTENSIONS = ['jpg', 'jpeg', 'png'];

    private string $currency = self::DEFAULT_CURRENCY;

    private int $descriptionMaxLength = self::DEFAULT_DESCRIPTION_MAX_LENGTH;

    /** @var array<string, true> */
    private array $usedNames = [];

    /** @var array<string, true> */
    private array $usedDescriptions = [];

    /**
     * Пишет статический UTF-8 YML и возвращает число офферов.
     *
     * @param list<int> $iblockIds
     */
    public static function export(
        array $iblockIds,
        string $absoluteFilePath,
        string $siteUrl,
        string $shopName,
        int $descriptionMaxLength = self::DEFAULT_DESCRIPTION_MAX_LENGTH
    ): int {
        $exporter = new self();
        $exporter->descriptionMaxLength = max(1, $descriptionMaxLength);

        return $exporter->run($iblockIds, $absoluteFilePath, $siteUrl, $shopName);
    }

    protected function prepareContext(): void
    {
        $this->currency = $this->resolveBaseCurrency();
        $this->usedNames = [];
        $this->usedDescriptions = [];
    }

    protected function getMaxOffersBytes(): ?int
    {
        return self::MAX_FEED_BYTES - self::OFFERS_BUDGET_RESERVE_BYTES;
    }

    /**
     * @return list<string>
     */
    protected function extraElementSelectFields(): array
    {
        return [
            'DETAIL_TEXT',
            'PREVIEW_TEXT',
            'DETAIL_TEXT_TYPE',
            'PREVIEW_TEXT_TYPE',
            'PREVIEW_PICTURE',
        ];
    }

    /**
     * @param resource $fp
     */
    protected function writeFeedHeaderExtras($fp): void
    {
        fwrite($fp, "    <currencies>\n");
        fwrite($fp, '      <currency id="' . self::escapeXml($this->currency) . '" rate="1"/>' . "\n");
        fwrite($fp, "    </currencies>\n");
    }

    /**
     * Категории без url-атрибутов — как в примере RocketData / Яндекса.
     *
     * @param resource $fp
     * @param array<int, true> $usedSectionIds
     */
    protected function writeCategories($fp, array $usedSectionIds, string $siteUrl): void
    {
        fwrite($fp, "    <categories>\n");

        $ids = array_keys($usedSectionIds);
        if ($ids === []) {
            fwrite($fp, "    </categories>\n");

            return;
        }

        $sections = [];
        $res = \CIBlockSection::GetList(
            ['LEFT_MARGIN' => 'ASC'],
            [
                'ID' => $ids,
                'ACTIVE' => 'Y',
                'GLOBAL_ACTIVE' => 'Y',
            ],
            false,
            ['ID', 'IBLOCK_SECTION_ID', 'NAME']
        );
        while ($section = $res->GetNext()) {
            $id = (int) ($section['ID'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $sections[$id] = $section;
        }

        foreach ($sections as $id => $section) {
            $parentId = (int) ($section['IBLOCK_SECTION_ID'] ?? 0);
            $name = trim((string) ($section['~NAME'] ?? $section['NAME'] ?? ''));
            if ($name === '') {
                continue;
            }

            $attrs = 'id="' . $id . '"';
            if ($parentId > 0 && isset($sections[$parentId])) {
                $attrs .= ' parentId="' . $parentId . '"';
            }

            fwrite(
                $fp,
                '      <category ' . $attrs . '>' . self::escapeXml($name) . "</category>\n"
            );
        }

        fwrite($fp, "    </categories>\n");
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $props
     * @param array{base: float, discount: float} $priceData
     * @param list<int> $categoryIds
     */
    protected function buildOfferXml(
        array $fields,
        array $props,
        string $siteUrl,
        array $priceData,
        array $categoryIds
    ): string {
        $productId = (int) ($fields['ID'] ?? 0);
        if ($productId <= 0) {
            return '';
        }

        $url = $this->resolveProductUrl($fields, $siteUrl);
        if ($url === '' || preg_match('#^https://#i', $url) !== 1) {
            // Площадкам нужны абсолютные https-ссылки на карточки.
            if ($url !== '' && preg_match('#^http://#i', $url) === 1) {
                $url = 'https://' . substr($url, 7);
            } else {
                return '';
            }
        }

        $pictureUrl = $this->resolveFeedPictureUrl($fields, $props, $siteUrl);
        if ($pictureUrl === '') {
            // Без подходящего JPG/PNG оффер не включаем (Google / 2ГИС требуют фото).
            return '';
        }

        $rawName = trim((string) ($fields['~NAME'] ?? $fields['NAME'] ?? ''));
        if ($rawName === '') {
            return '';
        }

        $article = $this->firstPropertyValue($props['CML2_ARTICLE'] ?? null);
        $name = $this->ensureUniqueName($rawName, $productId, $article);
        $description = $this->ensureUniqueDescription(
            $this->buildPlainDescription($fields),
            $productId,
            $name
        );
        if ($description === '') {
            return '';
        }

        $available = (($fields['CATALOG_AVAILABLE'] ?? 'N') === 'Y') ? 'true' : 'false';
        $groupId = $this->resolveGroupId($props[self::GROUPING_PROPERTY_CODE] ?? null);

        $lines = [];
        $open = '      <offer id="' . self::escapeXml((string) $productId) . '" available="' . $available . '"';
        if ($groupId !== '') {
            $open .= ' group_id="' . self::escapeXml($groupId) . '"';
        }
        $open .= '>';
        $lines[] = $open;
        $lines[] = '        <name><![CDATA[' . self::sanitizeCdata($name) . ']]></name>';
        $lines[] = '        <url>' . self::escapeXml($url) . '</url>';
        $lines[] = '        <price>' . self::formatPrice($priceData['discount']) . '</price>';
        if ($priceData['base'] > $priceData['discount']) {
            $lines[] = '        <oldprice>' . self::formatPrice($priceData['base']) . '</oldprice>';
        }
        $lines[] = '        <currencyId>' . self::escapeXml($this->currency) . '</currencyId>';

        // Яндекс/RocketData: один categoryId; берём основной (первый) раздел.
        $primaryCategoryId = (int) ($categoryIds[0] ?? 0);
        if ($primaryCategoryId > 0) {
            $lines[] = '        <categoryId>' . $primaryCategoryId . '</categoryId>';
        }

        $lines[] = '        <picture>' . self::escapeXml($pictureUrl) . '</picture>';
        $this->appendVendorTags($lines, $props);

        $barcode = $this->resolveBarcode($props);
        if ($barcode !== '') {
            $lines[] = '        <barcode>' . self::escapeXml($barcode) . '</barcode>';
        }

        $lines[] = '        <description><![CDATA[' . self::sanitizeCdata($description) . ']]></description>';
        $lines[] = '      </offer>';

        return implode("\n", $lines) . "\n";
    }

    /**
     * FEED_PICTURE (JPG) → иначе DETAIL/PREVIEW только если уже JPG/PNG.
     * WebP и прочие форматы не отдаём. Неподходящий размер — ресайз или исключение оффера.
     *
     * @param array<string, mixed> $fields
     * @param array<string, mixed> $props
     */
    private function resolveFeedPictureUrl(array $fields, array $props, string $siteUrl): string
    {
        $candidates = [];

        $feedFileId = $this->propertyFileIds($props['FEED_PICTURE'] ?? null)[0] ?? 0;
        if ($feedFileId > 0) {
            $candidates[] = $feedFileId;
        }

        $detailId = (int) ($fields['DETAIL_PICTURE'] ?? 0);
        if ($detailId > 0) {
            $candidates[] = $detailId;
        }

        $previewId = (int) ($fields['PREVIEW_PICTURE'] ?? 0);
        if ($previewId > 0) {
            $candidates[] = $previewId;
        }

        $seen = [];
        foreach ($candidates as $fileId) {
            if (isset($seen[$fileId])) {
                continue;
            }
            $seen[$fileId] = true;

            $url = $this->normalizePictureFileToHttpsUrl($fileId, $siteUrl);
            if ($url !== '') {
                return $url;
            }
        }

        return '';
    }

    private function normalizePictureFileToHttpsUrl(int $fileId, string $siteUrl): string
    {
        if ($fileId <= 0) {
            return '';
        }

        $file = CFile::GetFileArray($fileId);
        if (!is_array($file) || ($file['SRC'] ?? '') === '') {
            return '';
        }

        $extension = strtolower(pathinfo((string) ($file['FILE_NAME'] ?? $file['SRC']), PATHINFO_EXTENSION));
        if (!in_array($extension, self::ALLOWED_PICTURE_EXTENSIONS, true)) {
            return '';
        }

        $fileSize = (int) ($file['FILE_SIZE'] ?? 0);
        if ($fileSize > self::PICTURE_MAX_FILE_BYTES) {
            return '';
        }

        $width = (int) ($file['WIDTH'] ?? 0);
        $height = (int) ($file['HEIGHT'] ?? 0);
        if ($width <= 0 || $height <= 0) {
            return '';
        }

        if ($width < self::PICTURE_MIN_SIDE || $height < self::PICTURE_MIN_SIDE) {
            return '';
        }

        $srcPath = (string) $file['SRC'];
        $maxSide = max($width, $height);
        if ($maxSide > self::PICTURE_MAX_SIDE || $fileSize > (self::PICTURE_MAX_FILE_BYTES / 2)) {
            $resized = CFile::ResizeImageGet(
                $file,
                [
                    'width' => self::PICTURE_MAX_SIDE,
                    'height' => self::PICTURE_MAX_SIDE,
                ],
                BX_RESIZE_IMAGE_PROPORTIONAL,
                true
            );
            if (!is_array($resized) || empty($resized['src'])) {
                return '';
            }

            $resizedWidth = (int) ($resized['width'] ?? 0);
            $resizedHeight = (int) ($resized['height'] ?? 0);
            if (
                $resizedWidth < self::PICTURE_MIN_SIDE
                || $resizedHeight < self::PICTURE_MIN_SIDE
                || max($resizedWidth, $resizedHeight) > self::PICTURE_MAX_SIDE
            ) {
                return '';
            }

            $srcPath = (string) $resized['src'];
            $resizedExt = strtolower(pathinfo($srcPath, PATHINFO_EXTENSION));
            if (!in_array($resizedExt, self::ALLOWED_PICTURE_EXTENSIONS, true)) {
                return '';
            }
        }

        return $this->toHttpsAbsoluteUrl($srcPath, $siteUrl);
    }

    private function toHttpsAbsoluteUrl(string $path, string $siteUrl): string
    {
        $path = trim($path);
        if ($path === '') {
            return '';
        }

        if (preg_match('#^https://#i', $path) === 1) {
            return $path;
        }

        if (preg_match('#^http://#i', $path) === 1) {
            return 'https://' . substr($path, 7);
        }

        $siteUrl = preg_replace('#^http://#i', 'https://', rtrim($siteUrl, '/')) ?? rtrim($siteUrl, '/');
        if (preg_match('#^https://#i', $siteUrl) !== 1) {
            $siteUrl = 'https://' . ltrim($siteUrl, '/');
        }

        return $siteUrl . '/' . ltrim($path, '/');
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function buildPlainDescription(array $fields): string
    {
        $raw = trim((string) ($fields['~DETAIL_TEXT'] ?? $fields['DETAIL_TEXT'] ?? ''));
        if ($raw === '') {
            $raw = trim((string) ($fields['~PREVIEW_TEXT'] ?? $fields['PREVIEW_TEXT'] ?? ''));
        }
        if ($raw === '') {
            return '';
        }

        $plain = html_entity_decode(strip_tags($raw), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $plain = str_replace("\u{00A0}", ' ', $plain);
        $plain = preg_replace('/\s+/u', ' ', $plain) ?? $plain;
        $plain = trim($plain);

        return $this->truncateAtWordBoundary($plain, $this->descriptionMaxLength);
    }

    private function ensureUniqueName(string $name, int $productId, string $article): string
    {
        $candidate = $name;
        $key = $this->normalizeUniqueKey($candidate);
        if (!isset($this->usedNames[$key])) {
            $this->usedNames[$key] = true;

            return $candidate;
        }

        $suffix = $article !== '' ? ' [' . $article . ']' : ' [#' . $productId . ']';
        $candidate = $name . $suffix;
        $key = $this->normalizeUniqueKey($candidate);
        if (!isset($this->usedNames[$key])) {
            $this->usedNames[$key] = true;

            return $candidate;
        }

        $candidate = $name . ' [#' . $productId . ']';
        $this->usedNames[$this->normalizeUniqueKey($candidate)] = true;

        return $candidate;
    }

    private function ensureUniqueDescription(string $description, int $productId, string $name): string
    {
        if ($description === '') {
            // Fallback: имя без HTML, усечённое — Google запрещает пустые description.
            $description = $this->truncateAtWordBoundary($name, $this->descriptionMaxLength);
        }
        if ($description === '') {
            return '';
        }

        $candidate = $description;
        $key = $this->normalizeUniqueKey($candidate);
        if (!isset($this->usedDescriptions[$key])) {
            $this->usedDescriptions[$key] = true;

            return $candidate;
        }

        $suffix = ' #' . $productId;
        $baseMax = max(1, $this->descriptionMaxLength - mb_strlen($suffix, 'UTF-8'));
        $candidate = $this->truncateAtWordBoundary($description, $baseMax) . $suffix;
        $this->usedDescriptions[$this->normalizeUniqueKey($candidate)] = true;

        return $candidate;
    }

    private function normalizeUniqueKey(string $value): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $value) ?? $value), 'UTF-8');
    }

    /**
     * Обрезка по границе слова в UTF-8 (без «обрубленных» слов и без HTML).
     */
    private function truncateAtWordBoundary(string $value, int $maxLength): string
    {
        if ($value === '' || $maxLength <= 0) {
            return '';
        }

        if (mb_strlen($value, 'UTF-8') <= $maxLength) {
            return $value;
        }

        $slice = mb_substr($value, 0, $maxLength, 'UTF-8');
        if (preg_match('/^(.*)\s+\S*$/u', $slice, $matches) === 1 && trim($matches[1]) !== '') {
            $slice = rtrim($matches[1]);
        } else {
            $slice = rtrim($slice);
        }

        // Не оставляем висящую пунктуацию в конце обрезанного текста.
        $slice = preg_replace('/[\s,.;:!\-–—]+$/u', '', $slice) ?? $slice;

        return $slice;
    }

    private function resolveBaseCurrency(): string
    {
        if (Loader::includeModule('currency')) {
            $base = (string) CurrencyManager::getBaseCurrency();
            if ($base !== '') {
                return $base;
            }
        }

        $option = (string) \COption::GetOptionString('sale', 'default_currency', '');
        if ($option !== '') {
            return $option;
        }

        return self::DEFAULT_CURRENCY;
    }
}
