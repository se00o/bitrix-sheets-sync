<?php
declare(strict_types=1);

/**
 * Офлайн-мок ядра 1С-Битрикс (D7 + legacy API), воспроизводящий реальные особенности:
 * - обязательность CHECK_PERMISSIONS => 'N' при анонимном вебхуке;
 * - HTML-экранирование NAME / VALUE (сырые значения в ~NAME / ~VALUE);
 * - регистрозависимость CODE в SetPropertyValuesEx (запись по числовому ID работает всегда);
 * - очистка свойств при пустой строке / false.
 */

namespace {
    if (!defined('B_PROLOG_INCLUDED')) {
        define('B_PROLOG_INCLUDED', true);
    }

    final class MockBitrixStore
    {
        public static array $activeModules = ['iblock' => true, 'catalog' => true];
        public static array $iblocks = [];
        public static array $catalogIblocks = [];
        public static array $sections = [];
        public static array $properties = [];
        public static array $enums = [];
        public static array $elements = [];
        public static array $elementProps = [];
        public static array $catalogProducts = [];
        public static array $prices = [];
        public static array $clearedTags = [];
        public static array $clearedDirs = [];
        public static array $facetUpdated = [];
        public static int $nextId = 1000;

        public static function reset(): void
        {
            self::$activeModules = ['iblock' => true, 'catalog' => true];
            self::$nextId = 1000;
            self::$clearedTags = [];
            self::$clearedDirs = [];
            self::$facetUpdated = [];

            self::$iblocks = [
                5 => ['ID' => 5, 'NAME' => 'Каталог без ТК', 'CODE' => 'catalog_props', 'IBLOCK_TYPE_ID' => 'catalog'],
                7 => ['ID' => 7, 'NAME' => 'Каталог с Торговым каталогом', 'CODE' => 'catalog_shop', 'IBLOCK_TYPE_ID' => 'catalog'],
            ];

            self::$catalogIblocks = [
                7 => ['IBLOCK_ID' => 7, 'PRODUCT_IBLOCK_ID' => 0],
            ];

            self::$sections = [
                10 => ['ID' => 10, 'IBLOCK_ID' => 5, 'IBLOCK_SECTION_ID' => 0, 'NAME' => 'Электрооборудование', 'CODE' => 'elektrooborudovanie', 'DEPTH_LEVEL' => 1, 'LEFT_MARGIN' => 1],
                11 => ['ID' => 11, 'IBLOCK_ID' => 5, 'IBLOCK_SECTION_ID' => 10, 'NAME' => 'Датчики', 'CODE' => 'datchiki', 'DEPTH_LEVEL' => 2, 'LEFT_MARGIN' => 2],
                20 => ['ID' => 20, 'IBLOCK_ID' => 7, 'IBLOCK_SECTION_ID' => 0, 'NAME' => 'Электроинструмент', 'CODE' => 'elektroinstrument', 'DEPTH_LEVEL' => 1, 'LEFT_MARGIN' => 1],
                21 => ['ID' => 21, 'IBLOCK_ID' => 7, 'IBLOCK_SECTION_ID' => 20, 'NAME' => 'Перфораторы', 'CODE' => 'perforatory', 'DEPTH_LEVEL' => 2, 'LEFT_MARGIN' => 2],
            ];

            self::$properties = [
                101 => ['ID' => 101, 'IBLOCK_ID' => 5, 'CODE' => 'ARTICLE', 'NAME' => 'Артикул', 'PROPERTY_TYPE' => 'S', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                102 => ['ID' => 102, 'IBLOCK_ID' => 5, 'CODE' => 'PRICE', 'NAME' => 'Цена', 'PROPERTY_TYPE' => 'N', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                103 => ['ID' => 103, 'IBLOCK_ID' => 5, 'CODE' => 'OLD_PRICE', 'NAME' => 'Старая цена', 'PROPERTY_TYPE' => 'N', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                104 => ['ID' => 104, 'IBLOCK_ID' => 5, 'CODE' => 'IN_STOCK', 'NAME' => 'Наличие', 'PROPERTY_TYPE' => 'L', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                105 => ['ID' => 105, 'IBLOCK_ID' => 5, 'CODE' => 'Brand', 'NAME' => 'Производитель', 'PROPERTY_TYPE' => 'L', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                106 => ['ID' => 106, 'IBLOCK_ID' => 5, 'CODE' => 'WEIGHT', 'NAME' => 'Вес, кг', 'PROPERTY_TYPE' => 'N', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                107 => ['ID' => 107, 'IBLOCK_ID' => 5, 'CODE' => 'MORE_PHOTO', 'NAME' => 'Фото', 'PROPERTY_TYPE' => 'F', 'MULTIPLE' => 'Y', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],

                // Смешанный регистр кодов свойств (artNumber, Brand) — проверка реальной регистрозависимости Битрикса
                201 => ['ID' => 201, 'IBLOCK_ID' => 7, 'CODE' => 'artNumber', 'NAME' => 'Артикул', 'PROPERTY_TYPE' => 'S', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                202 => ['ID' => 202, 'IBLOCK_ID' => 7, 'CODE' => 'OLD_PRICE', 'NAME' => 'Старая цена', 'PROPERTY_TYPE' => 'N', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                203 => ['ID' => 203, 'IBLOCK_ID' => 7, 'CODE' => 'Brand', 'NAME' => 'Бренд', 'PROPERTY_TYPE' => 'L', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
                204 => ['ID' => 204, 'IBLOCK_ID' => 7, 'CODE' => 'POWER', 'NAME' => 'Мощность, Вт', 'PROPERTY_TYPE' => 'N', 'MULTIPLE' => 'N', 'ACTIVE' => 'Y', 'USER_TYPE' => ''],
            ];

            self::$enums = [
                1 => ['ID' => 1, 'PROPERTY_ID' => 104, 'VALUE' => 'В наличии', 'XML_ID' => 'Y'],
                2 => ['ID' => 2, 'PROPERTY_ID' => 104, 'VALUE' => 'Нет в наличии', 'XML_ID' => 'N'],
                3 => ['ID' => 3, 'PROPERTY_ID' => 104, 'VALUE' => 'Под заказ', 'XML_ID' => 'O'],
                4 => ['ID' => 4, 'PROPERTY_ID' => 105, 'VALUE' => 'Omron & Co', 'XML_ID' => 'omron'],
                5 => ['ID' => 5, 'PROPERTY_ID' => 203, 'VALUE' => 'Makita', 'XML_ID' => 'makita'],
                6 => ['ID' => 6, 'PROPERTY_ID' => 203, 'VALUE' => 'Bosch', 'XML_ID' => 'bosch'],
            ];

            self::$elements = [
                100 => [
                    'ID' => 100,
                    'IBLOCK_ID' => 5,
                    'IBLOCK_SECTION_ID' => 11,
                    'NAME' => 'Датчик "Люкс" & P-10',
                    'CODE' => 'datchik-lyuks-p-10',
                    'ACTIVE' => 'Y',
                    'DETAIL_PAGE_URL' => '/catalog/#SECTION_CODE#/#ELEMENT_CODE#/',
                ],
                200 => [
                    'ID' => 200,
                    'IBLOCK_ID' => 7,
                    'IBLOCK_SECTION_ID' => 21,
                    'NAME' => 'Перфоратор Makita HR2470',
                    'CODE' => 'perforator-makita-hr2470',
                    'ACTIVE' => 'Y',
                    'DETAIL_PAGE_URL' => '/shop/#SECTION_CODE#/#ELEMENT_CODE#/',
                ],
            ];

            // Храним значения свойств по числовому PROPERTY_ID (как в БД b_iblock_element_property)
            self::$elementProps = [
                100 => [
                    101 => '00100-A',
                    102 => 4500,
                    103 => 5200,
                    104 => 1,
                    105 => 4,
                    106 => 0.35,
                ],
                200 => [
                    201 => 'HR2470',
                    202 => 16900,
                    203 => 5,
                    204 => 780,
                ],
            ];

            self::$catalogProducts = [
                200 => ['ID' => 200, 'QUANTITY' => 15, 'AVAILABLE' => 'Y'],
            ];

            self::$prices = [
                1 => ['ID' => 1, 'PRODUCT_ID' => 200, 'CATALOG_GROUP_ID' => 1, 'PRICE' => 14990, 'CURRENCY' => 'RUB'],
            ];
        }
    }

    final class MockDBResult
    {
        private array $rows;
        private int $idx = 0;

        public function __construct(array $rows)
        {
            $this->rows = array_values($rows);
        }

        public function Fetch()
        {
            if ($this->idx >= count($this->rows)) {
                return false;
            }
            return $this->rows[$this->idx++];
        }

        public function GetNext()
        {
            $row = $this->Fetch();
            if ($row === false) {
                return false;
            }
            // Воспроизводим поведение реального CIBlockResult::GetNext(): ~поля сырые, обычные — экранированы
            $out = [];
            foreach ($row as $k => $v) {
                $out['~' . $k] = $v;
                $out[$k] = is_string($v) ? htmlspecialchars($v, ENT_QUOTES, 'UTF-8') : $v;
            }
            return $out;
        }

        public function GetNextElement()
        {
            $row = $this->GetNext();
            if ($row === false) {
                return false;
            }
            return new MockElementObject($row);
        }
    }

    final class MockElementObject
    {
        private array $fields;

        public function __construct(array $fields)
        {
            $this->fields = $fields;
        }

        public function GetFields(): array
        {
            return $this->fields;
        }

        public function GetProperties(): array
        {
            $iblockId = (int)$this->fields['IBLOCK_ID'];
            $elemId = (int)$this->fields['ID'];
            $rawProps = MockBitrixStore::$elementProps[$elemId] ?? [];
            $out = [];

            foreach (MockBitrixStore::$properties as $propId => $prop) {
                if ((int)$prop['IBLOCK_ID'] !== $iblockId) {
                    continue;
                }
                $exactCode = $prop['CODE'];
                $rawVal = $rawProps[$propId] ?? '';

                if ($prop['PROPERTY_TYPE'] === 'L' && $rawVal !== '' && is_numeric($rawVal)) {
                    $enumId = (int)$rawVal;
                    $rawVal = MockBitrixStore::$enums[$enumId]['VALUE'] ?? '';
                }

                $displayVal = is_string($rawVal) ? htmlspecialchars($rawVal, ENT_QUOTES, 'UTF-8') : $rawVal;
                if ($prop['PROPERTY_TYPE'] === 'N' && is_numeric($rawVal)) {
                    // В реальном Bitrix NumberFormat может форматировать число с пробелом
                    $displayVal = number_format((float)$rawVal, 0, '.', ' ');
                }

                $out[$exactCode] = [
                    'ID' => $propId,
                    'CODE' => $exactCode,
                    'PROPERTY_TYPE' => $prop['PROPERTY_TYPE'],
                    '~VALUE' => $rawVal,
                    'VALUE' => $displayVal,
                ];
            }
            return $out;
        }
    }

    class CIBlock
    {
        public static function GetList(array $order = [], array $filter = []): MockDBResult
        {
            // В реальном Bitrix при анонимном запросе без CHECK_PERMISSIONS => 'N' закрытые ИБ не возвращаются
            if (($filter['CHECK_PERMISSIONS'] ?? 'Y') !== 'N') {
                return new MockDBResult([]);
            }
            $rows = [];
            foreach (MockBitrixStore::$iblocks as $ib) {
                if (isset($filter['ID']) && (int)$ib['ID'] !== (int)$filter['ID']) {
                    continue;
                }
                $rows[] = $ib;
            }
            return new MockDBResult($rows);
        }

        public static function ReplaceDetailUrl(string $url, array $fields, bool $server = false, string $type = 'E'): string
        {
            $secId = (int)($fields['IBLOCK_SECTION_ID'] ?? 0);
            $secCode = MockBitrixStore::$sections[$secId]['CODE'] ?? 'root';
            $elCode = (string)($fields['~CODE'] ?? $fields['CODE'] ?? '');
            return str_replace(['#SECTION_CODE#', '#ELEMENT_CODE#'], [$secCode, $elCode], $url);
        }
    }

    class CIBlockSection
    {
        public string $LAST_ERROR = '';

        public static function GetList(array $order = [], array $filter = [], $inc = false, array $select = []): MockDBResult
        {
            if (($filter['CHECK_PERMISSIONS'] ?? 'Y') !== 'N') {
                return new MockDBResult([]);
            }
            $rows = [];
            foreach (MockBitrixStore::$sections as $sec) {
                if (isset($filter['IBLOCK_ID']) && (int)$sec['IBLOCK_ID'] !== (int)$filter['IBLOCK_ID']) {
                    continue;
                }
                $rows[] = $sec;
            }
            usort($rows, static fn($a, $b) => ($a['DEPTH_LEVEL'] <=> $b['DEPTH_LEVEL']) ?: ($a['ID'] <=> $b['ID']));
            return new MockDBResult($rows);
        }

        public static function GetCount(array $filter = []): int
        {
            if (($filter['CHECK_PERMISSIONS'] ?? 'Y') !== 'N') {
                return 0;
            }
            $count = 0;
            foreach (MockBitrixStore::$sections as $sec) {
                if (isset($filter['IBLOCK_ID']) && (int)$sec['IBLOCK_ID'] !== (int)$filter['IBLOCK_ID']) {
                    continue;
                }
                $count++;
            }
            return $count;
        }

        public function Add(array $fields): int
        {
            $id = ++MockBitrixStore::$nextId;
            $parentId = !empty($fields['IBLOCK_SECTION_ID']) ? (int)$fields['IBLOCK_SECTION_ID'] : 0;
            MockBitrixStore::$sections[$id] = [
                'ID' => $id,
                'IBLOCK_ID' => (int)$fields['IBLOCK_ID'],
                'IBLOCK_SECTION_ID' => $parentId,
                'NAME' => (string)$fields['NAME'],
                'CODE' => (string)($fields['CODE'] ?? 'sec-' . $id),
                'DEPTH_LEVEL' => $parentId > 0 ? 2 : 1,
                'LEFT_MARGIN' => $id,
            ];
            return $id;
        }
    }

    class CIBlockProperty
    {
        public static function GetList(array $order = [], array $filter = []): MockDBResult
        {
            $rows = [];
            foreach (MockBitrixStore::$properties as $prop) {
                if (isset($filter['IBLOCK_ID']) && (int)$prop['IBLOCK_ID'] !== (int)$filter['IBLOCK_ID']) {
                    continue;
                }
                if (isset($filter['ACTIVE']) && $prop['ACTIVE'] !== $filter['ACTIVE']) {
                    continue;
                }
                $rows[] = $prop;
            }
            return new MockDBResult($rows);
        }
    }

    class CIBlockPropertyEnum
    {
        public static function GetList(array $order = [], array $filter = []): MockDBResult
        {
            $rows = [];
            foreach (MockBitrixStore::$enums as $enum) {
                if (isset($filter['PROPERTY_ID']) && (int)$enum['PROPERTY_ID'] !== (int)$filter['PROPERTY_ID']) {
                    continue;
                }
                $rows[] = $enum;
            }
            return new MockDBResult($rows);
        }

        public function Add(array $fields): int
        {
            $id = ++MockBitrixStore::$nextId;
            MockBitrixStore::$enums[$id] = [
                'ID' => $id,
                'PROPERTY_ID' => (int)$fields['PROPERTY_ID'],
                'VALUE' => (string)$fields['VALUE'],
                'XML_ID' => (string)($fields['XML_ID'] ?? ''),
            ];
            return $id;
        }
    }

    class CIBlockElement
    {
        public string $LAST_ERROR = '';

        public static function GetList(array $order = [], array $filter = [], $group = false, $nav = false, array $select = [])
        {
            $rows = [];
            foreach (MockBitrixStore::$elements as $el) {
                if (isset($filter['IBLOCK_ID']) && (int)$el['IBLOCK_ID'] !== (int)$filter['IBLOCK_ID']) {
                    continue;
                }
                if (isset($filter['ID']) && (int)$el['ID'] !== (int)$filter['ID']) {
                    continue;
                }
                if (isset($filter['ACTIVE']) && $el['ACTIVE'] !== $filter['ACTIVE']) {
                    continue;
                }
                if (isset($filter['=CODE']) && $el['CODE'] !== $filter['=CODE']) {
                    continue;
                }
                $elCopy = $el;
                $secCode = MockBitrixStore::$sections[(int)($el['IBLOCK_SECTION_ID'] ?? 0)]['CODE'] ?? 'root';
                $elCopy['DETAIL_PAGE_URL'] = str_replace(['#SECTION_CODE#', '#ELEMENT_CODE#'], [$secCode, $el['CODE']], $el['DETAIL_PAGE_URL']);
                $rows[] = $elCopy;
            }

            if ($group === []) {
                return count($rows);
            }

            if (is_array($nav) && isset($nav['nPageSize'], $nav['iNumPage'])) {
                $limit = (int)$nav['nPageSize'];
                $offset = ((int)$nav['iNumPage'] - 1) * $limit;
                $rows = array_slice($rows, $offset, $limit);
            }

            return new MockDBResult($rows);
        }

        public function Add(array $fields): int
        {
            if (trim((string)($fields['NAME'] ?? '')) === '') {
                $this->LAST_ERROR = 'Не введено название.<br>';
                return 0;
            }
            $id = ++MockBitrixStore::$nextId;
            $ibId = (int)$fields['IBLOCK_ID'];
            $urlTpl = $ibId === 7 ? '/shop/#SECTION_CODE#/#ELEMENT_CODE#/' : '/catalog/#SECTION_CODE#/#ELEMENT_CODE#/';
            MockBitrixStore::$elements[$id] = [
                'ID' => $id,
                'IBLOCK_ID' => $ibId,
                'IBLOCK_SECTION_ID' => (int)($fields['IBLOCK_SECTION_ID'] ?? 0),
                'NAME' => (string)$fields['NAME'],
                'CODE' => (string)$fields['CODE'],
                'ACTIVE' => (string)($fields['ACTIVE'] ?? 'Y'),
                'DETAIL_PAGE_URL' => $urlTpl,
            ];
            return $id;
        }

        public function Update(int $id, array $fields): bool
        {
            if (!isset(MockBitrixStore::$elements[$id])) {
                $this->LAST_ERROR = 'Element not found<br>';
                return false;
            }
            MockBitrixStore::$elements[$id] = array_merge(MockBitrixStore::$elements[$id], $fields);
            return true;
        }

        public static function Delete(int $id): bool
        {
            if (!isset(MockBitrixStore::$elements[$id])) {
                return false;
            }
            unset(MockBitrixStore::$elements[$id], MockBitrixStore::$elementProps[$id], MockBitrixStore::$catalogProducts[$id]);
            return true;
        }

        public static function SetPropertyValuesEx(int $elementId, int $iblockId, array $props): void
        {
            if (!isset(MockBitrixStore::$elementProps[$elementId])) {
                MockBitrixStore::$elementProps[$elementId] = [];
            }

            // Строим регистрозависимую карту CODE -> ID как в реальном Bitrix iblockelement.php!
            $codeToId = [];
            foreach (MockBitrixStore::$properties as $pid => $p) {
                if ((int)$p['IBLOCK_ID'] === $iblockId) {
                    $codeToId[$p['CODE']] = $pid;
                }
            }

            foreach ($props as $key => $val) {
                $propId = 0;
                if (is_string($key) && array_key_exists($key, $codeToId)) {
                    $propId = $codeToId[$key];
                } elseif (is_numeric($key) && isset(MockBitrixStore::$properties[(int)$key])) {
                    $propId = (int)$key;
                }
                if ($propId <= 0) {
                    continue; // В реальном Bitrix неверный регистр CODE молча пропускается!
                }

                if ($val === '' || $val === false) {
                    unset(MockBitrixStore::$elementProps[$elementId][$propId]);
                } else {
                    MockBitrixStore::$elementProps[$elementId][$propId] = $val;
                }
            }
        }
    }

    class CCatalogSku
    {
        public static function GetInfoByIBlock(int $iblockId)
        {
            return MockBitrixStore::$catalogIblocks[$iblockId] ?? false;
        }
    }

    class CCatalogProduct
    {
        public static function GetByID(int $id)
        {
            return MockBitrixStore::$catalogProducts[$id] ?? false;
        }

        public static function Add(array $fields): bool
        {
            MockBitrixStore::$catalogProducts[(int)$fields['ID']] = $fields;
            return true;
        }

        public static function Update(int $id, array $fields): bool
        {
            $existing = MockBitrixStore::$catalogProducts[$id] ?? ['ID' => $id];
            MockBitrixStore::$catalogProducts[$id] = array_merge($existing, $fields);
            return true;
        }
    }

    class CPrice
    {
        public static function GetBasePrice(int $productId)
        {
            foreach (MockBitrixStore::$prices as $row) {
                if ((int)$row['PRODUCT_ID'] === $productId && (int)$row['CATALOG_GROUP_ID'] === 1) {
                    return $row;
                }
            }
            return false;
        }

        public static function SetBasePrice(int $productId, float $price, string $currency): bool
        {
            foreach (MockBitrixStore::$prices as $id => $row) {
                if ((int)$row['PRODUCT_ID'] === $productId && (int)$row['CATALOG_GROUP_ID'] === 1) {
                    MockBitrixStore::$prices[$id]['PRICE'] = $price;
                    MockBitrixStore::$prices[$id]['CURRENCY'] = $currency;
                    return true;
                }
            }
            $id = ++MockBitrixStore::$nextId;
            MockBitrixStore::$prices[$id] = [
                'ID' => $id,
                'PRODUCT_ID' => $productId,
                'CATALOG_GROUP_ID' => 1,
                'PRICE' => $price,
                'CURRENCY' => $currency,
            ];
            return true;
        }

        public static function GetList(array $order = [], array $filter = []): MockDBResult
        {
            $rows = [];
            foreach (MockBitrixStore::$prices as $row) {
                if (isset($filter['PRODUCT_ID']) && (int)$row['PRODUCT_ID'] !== (int)$filter['PRODUCT_ID']) {
                    continue;
                }
                if (isset($filter['CATALOG_GROUP_ID']) && (int)$row['CATALOG_GROUP_ID'] !== (int)$filter['CATALOG_GROUP_ID']) {
                    continue;
                }
                $rows[] = $row;
            }
            return new MockDBResult($rows);
        }

        public static function Add(array $fields): int
        {
            $id = ++MockBitrixStore::$nextId;
            $fields['ID'] = $id;
            MockBitrixStore::$prices[$id] = $fields;
            return $id;
        }

        public static function Update(int $id, array $fields): bool
        {
            MockBitrixStore::$prices[$id] = array_merge(MockBitrixStore::$prices[$id] ?? [], $fields);
            return true;
        }

        public static function Delete(int $id): bool
        {
            unset(MockBitrixStore::$prices[$id]);
            return true;
        }
    }

    class CUtil
    {
        public static function translit(string $str, string $lang, array $params = []): string
        {
            $map = [
                'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'yo',
                'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
                'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
                'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch',
                'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
                'А' => 'a', 'Б' => 'b', 'В' => 'v', 'Г' => 'g', 'Д' => 'd', 'Е' => 'e', 'Ё' => 'yo',
                'Ж' => 'zh', 'З' => 'z', 'И' => 'i', 'Й' => 'y', 'К' => 'k', 'Л' => 'l', 'М' => 'm',
                'Н' => 'n', 'О' => 'o', 'П' => 'p', 'Р' => 'r', 'С' => 's', 'Т' => 't', 'У' => 'u',
                'Ф' => 'f', 'Х' => 'kh', 'Ц' => 'ts', 'Ч' => 'ch', 'Ш' => 'sh', 'Щ' => 'shch',
                'Ъ' => '', 'Ы' => 'y', 'Ь' => '', 'Э' => 'e', 'Ю' => 'yu', 'Я' => 'ya',
            ];
            $latin = strtolower(strtr($str, $map));
            return trim((string)preg_replace('/[^a-z0-9]+/', '-', $latin), '-');
        }
    }

    function BXClearCache(bool $all, string $dir): void
    {
        MockBitrixStore::$clearedDirs[] = $dir;
    }

    $GLOBALS['CACHE_MANAGER'] = new class {
        public function ClearByTag(string $tag): void
        {
            MockBitrixStore::$clearedTags[] = $tag;
        }
    };
}

namespace Bitrix\Main {
    class Loader
    {
        public static function includeModule(string $name): bool
        {
            return !empty(\MockBitrixStore::$activeModules[$name]);
        }
    }

    class Request
    {
        public function getHeader(string $name): ?string
        {
            $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
            return $_SERVER[$key] ?? null;
        }
    }

    class Context
    {
        private static ?self $instance = null;

        public static function getCurrent(): self
        {
            if (self::$instance === null) {
                self::$instance = new self();
            }
            return self::$instance;
        }

        public function getRequest(): Request
        {
            return new Request();
        }
    }
}

namespace Bitrix\Main\Data {
    class Cache
    {
        public static function createInstance(): self
        {
            return new self();
        }

        public function cleanDir(string $dir): void
        {
            \MockBitrixStore::$clearedDirs[] = $dir;
        }
    }
}

namespace Bitrix\Iblock\PropertyIndex {
    class Manager
    {
        public static function updateElementIndex(int $iblockId, int $elementId): void
        {
            \MockBitrixStore::$facetUpdated[] = [$iblockId, $elementId];
        }
    }
}
