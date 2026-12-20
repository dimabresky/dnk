<?php

declare(strict_types=1);

namespace Dnk\PhpInterface;

use Bitrix\Main\Loader;
use Bitrix\Sale\Delivery\Services\Manager;

/**
 * Общая сборка точки IMSHOP из строки ПВЗ Европочты или Белпочты.
 */
abstract class ImshopPostalPickup
{
    /** @var array<int, string|null> Normalized CLASS_NAME (or null) per delivery id within the request. */
    private static array $deliveryClassNameCache = [];

    abstract public static function supports(int $deliveryId): bool;

    /**
     * @return list<array<string, mixed>>
     */
    abstract public static function locations(string $town): array;

    /**
     * Whether Bitrix delivery service $deliveryId uses the given profile CLASS_NAME.
     * Lookup is cached per delivery id for the current request (IMSHOP deliveries webhook).
     */
    protected static function matchesDeliveryClass(int $deliveryId, string $expectedClass): bool
    {
        if ($deliveryId <= 0) {
            return false;
        }

        $className = self::deliveryClassName($deliveryId);
        if ($className === null || $className === '') {
            return false;
        }

        $expected = self::normalizeClassName($expectedClass);
        if ($expected === '') {
            return false;
        }

        if (strcasecmp($className, $expected) === 0) {
            return true;
        }

        // Inheritance check only when both classes are already loaded (no autoload).
        if (class_exists($className, false) && class_exists($expected, false)) {
            return is_a($className, $expected, true);
        }

        return false;
    }

    private static function deliveryClassName(int $deliveryId): ?string
    {
        if (array_key_exists($deliveryId, self::$deliveryClassNameCache)) {
            return self::$deliveryClassNameCache[$deliveryId];
        }

        if (!Loader::includeModule('sale')) {
            return self::$deliveryClassNameCache[$deliveryId] = null;
        }

        $service = Manager::getById($deliveryId);
        if (!is_array($service) || $service === []) {
            return self::$deliveryClassNameCache[$deliveryId] = null;
        }

        $className = self::normalizeClassName((string) ($service['CLASS_NAME'] ?? ''));

        return self::$deliveryClassNameCache[$deliveryId] = ($className !== '' ? $className : null);
    }

    private static function normalizeClassName(string $className): string
    {
        return ltrim(trim($className), '\\');
    }

    /**
     * @param class-string $table
     * @param array<string, string> $filter
     * @return list<array<string, mixed>>
     */
    protected static function collect(string $table, array $filter, string $prefix): array
    {
        $locations = [];
        $rows = $table::getList([
            'select' => ['*'],
            'filter' => $filter,
        ]);
        while ($row = $rows->fetch()) {
            if (!is_array($row)) {
                continue;
            }
            $location = self::location($row, $prefix);
            if ($location !== null) {
                $locations[] = $location;
            }
        }

        return $locations;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>|null
     */
    private static function location(array $row, string $prefix): ?array
    {
        $prm = $row['PRM'] ?? null;
        if (!is_array($prm)) {
            return null;
        }

        $id = trim((string) ($row['PVZ_ID'] ?? ''));
        $title = self::plainText((string) ($prm['name'] ?? ''));
        $address = self::plainText((string) ($prm['full_address'] ?? ''));
        if ($address === '') {
            // Европочта пишет адрес в name, ключа full_address в PRM нет.
            $address = $title;
        }
        $city = self::plainText((string) ($row['TOWN'] ?? ''));
        $lat = trim((string) ($prm['latitude'] ?? ''));
        $lon = trim((string) ($prm['longitude'] ?? ''));
        if ($id === '' || $title === '' || $address === '' || $city === '' || !self::hasCoordinates($lat, $lon)) {
            return null;
        }

        $location = [
            'id' => $prefix . ':' . $id,
            'title' => $title,
            'address' => $address,
            'city' => $city,
            'lat' => $lat,
            'lon' => $lon,
        ];

        $time = self::plainText((string) ($prm['info'] ?? ''));
        if ($time !== '') {
            $location['time'] = $time;
        }

        return $location;
    }

    private static function hasCoordinates(string $lat, string $lon): bool
    {
        if ($lat === '' || $lon === '' || !is_numeric($lat) || !is_numeric($lon)) {
            return false;
        }

        return (float) $lat !== 0.0 || (float) $lon !== 0.0;
    }

    private static function plainText(string $value): string
    {
        $text = trim(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return preg_replace('/\s+/u', ' ', $text) ?? $text;
    }
}
