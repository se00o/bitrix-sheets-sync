<?php
declare(strict_types=1);

namespace BitrixSheetsSync;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

/**
 * Основной сервис двусторонней синхронизации каталога 1С-Битрикс <-> Google Таблицы.
 * Поддерживает редакции с Торговым каталогом ('catalog') и со свойствами ИБ ('properties').
 */
final class CatalogSyncService
{
    private const MODULE_VERSION = '1.0.1';

    private Config $config;
    private int $iblockId;
    private string $priceMode;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $iblockPropsCache = null;

    /** @var array<string, array<string, mixed>>|null */
    private ?array $sectionsIndexCache = null;

    public function __construct(Config $config)
    {
        $this->config = $config;
        $this->iblockId = $config->getIblockId();
        $this->priceMode = $config->resolveEffectivePriceMode();

        if ($this->priceMode === 'catalog') {
            \Bitrix\Main\Loader::includeModule('catalog');
        }
    }

    /**
     * Диагностика подключения, определение режима и список доступных ИБ при iblock_id = 0.
     *
     * @return array<string, mixed>
     */
    public function ping(): array
    {
        $result = [
            'status' => 'ok',
            'module_version' => self::MODULE_VERSION,
            'server_time' => date('d.m.Y H:i:s'),
            'php_version' => PHP_VERSION,
            'site_url' => $this->config->getSiteUrl(),
            'iblock_id' => $this->iblockId,
            'price_mode' => $this->priceMode,
        ];

        $iblock = $this->findIblockById($this->iblockId);
        if ($this->iblockId <= 0 || $iblock === null) {
            $result['needs_iblock_setup'] = true;
            $result['message'] = $this->iblockId <= 0
                ? 'Подключение успешно! Укажите iblock_id вашего каталога в файле config.php.'
                : "Подключение есть, но инфоблок с ID={$this->iblockId} не найден. Проверьте config.php.";
            $result['available_iblocks'] = $this->listAvailableIblocks();
            return $result;
        }

        $result['needs_iblock_setup'] = false;
        $result['iblock_name'] = (string)$iblock['NAME'];
        $result['sections_count'] = $this->countSections();
        $result['elements_count'] = $this->countElements();
        $result['message'] = sprintf(
            'Подключено к «%s» (ID: %d, режим: %s)',
            $iblock['NAME'],
            $this->iblockId,
            $this->priceMode === 'catalog' ? 'Торговый каталог' : 'Свойства инфоблока'
        );

        return $result;
    }

    /**
     * Возвращает структуру разделов, системных колонок и динамических характеристик ИБ.
     *
     * @return array<string, mixed>
     */
    public function getSchema(): array
    {
        $iblock = $this->assertValidIblock();
        $sections = $this->getSectionsIndex();
        $specColumns = $this->resolveSpecColumns();

        $stockOptions = $this->priceMode === 'catalog'
            ? ['В наличии', 'Нет в наличии']
            : array_values(array_filter([
                (string)$this->getStockConfigValue('yes', 'В наличии'),
                (string)$this->getStockConfigValue('no', 'Нет в наличии'),
                (string)$this->getStockConfigValue('order', 'Под заказ'),
            ]));

        return [
            'status' => 'ok',
            'iblock_id' => $this->iblockId,
            'iblock_name' => (string)$iblock['NAME'],
            'price_mode' => $this->priceMode,
            'currency' => (string)$this->config->get('currency', 'RUB'),
            'sections' => array_values(array_map(
                static fn(array $sec): string => (string)$sec['path'],
                $sections['by_id']
            )),
            'stock_options' => $stockOptions,
            'spec_columns' => $specColumns,
        ];
    }

    /**
     * Пагинированная выгрузка товаров из Битрикса для первичного заполнения Google Таблицы.
     *
     * @return array<string, mixed>
     */
    public function pullCatalog(int $page = 1, int $limit = 200, bool $activeOnly = false): array
    {
        $this->assertValidIblock();
        $page = max(1, $page);
        $limit = max(1, min(500, $limit));

        $filter = [
            'IBLOCK_ID' => $this->iblockId,
            'CHECK_PERMISSIONS' => 'N',
        ];
        if ($activeOnly) {
            $filter['ACTIVE'] = 'Y';
        }

        $totalItems = $this->countElements($activeOnly);
        $totalPages = max(1, (int)ceil($totalItems / $limit));

        $sectionsIndex = $this->getSectionsIndex();
        $fieldMap = $this->config->getFieldMap();
        $specColumns = $this->resolveSpecColumns();
        $siteUrl = $this->config->getSiteUrl();

        $dbRes = \CIBlockElement::GetList(
            ['IBLOCK_SECTION_ID' => 'ASC', 'ID' => 'ASC'],
            $filter,
            false,
            ['nPageSize' => $limit, 'iNumPage' => $page],
            ['ID', 'IBLOCK_ID', 'IBLOCK_TYPE_ID', 'IBLOCK_CODE', 'EXTERNAL_ID', 'LANG_DIR', 'NAME', 'CODE', 'ACTIVE', 'IBLOCK_SECTION_ID', 'DETAIL_PAGE_URL']
        );

        $items = [];
        while ($ob = $dbRes->GetNextElement()) {
            $fields = $ob->GetFields();
            $props = array_change_key_case($ob->GetProperties(), CASE_UPPER);
            $id = (int)$fields['ID'];

            $sectionId = (int)($fields['IBLOCK_SECTION_ID'] ?? 0);
            $sectionPath = '';
            if ($sectionId > 0 && isset($sectionsIndex['by_id'][$sectionId])) {
                $sectionPath = (string)$sectionsIndex['by_id'][$sectionId]['path'];
            }

            $detailUrl = (string)($fields['~DETAIL_PAGE_URL'] ?? $fields['DETAIL_PAGE_URL'] ?? '');
            if ($detailUrl !== '' && strpos($detailUrl, '#') !== false && class_exists('\CIBlock')) {
                $detailUrl = (string)\CIBlock::ReplaceDetailUrl($detailUrl, $fields, true, 'E');
            }
            if ($detailUrl !== '' && strpos($detailUrl, 'http') !== 0 && $siteUrl !== '') {
                $detailUrl = $siteUrl . '/' . ltrim($detailUrl, '/');
            }

            $articleCode = strtoupper(trim((string)($fieldMap['article'] ?? 'ARTICLE')));
            $priceCode = strtoupper(trim((string)($fieldMap['price'] ?? 'PRICE')));
            $oldPriceCode = strtoupper(trim((string)($fieldMap['old_price'] ?? 'OLD_PRICE')));
            $stockCode = strtoupper(trim((string)($fieldMap['in_stock'] ?? 'IN_STOCK')));

            $article = $this->readPropAsString($props, $articleCode);
            $oldPrice = $this->readPropAsNumberOrString($props, $oldPriceCode);

            if ($this->priceMode === 'catalog') {
                $price = $this->readCatalogBasePrice($id);
                if ($price === '' && $priceCode !== '') {
                    $price = $this->readPropAsNumberOrString($props, $priceCode);
                }
                $inStock = $this->readCatalogStock($id);
            } else {
                $price = $this->readPropAsNumberOrString($props, $priceCode);
                $inStock = $this->normalizeStockForSheet($this->readPropAsString($props, $stockCode));
            }

            $specs = [];
            foreach ($specColumns as $spec) {
                $code = strtoupper((string)$spec['code']);
                $specs[$code] = $this->readPropAsString($props, $code);
            }

            $items[] = [
                'id' => $id,
                'article' => $article,
                'name' => (string)($fields['~NAME'] ?? $fields['NAME'] ?? ''),
                'section' => $sectionPath,
                'url' => $detailUrl,
                'active' => ((string)$fields['ACTIVE'] === 'Y') ? 'Да' : 'Нет',
                'price' => $price,
                'old_price' => $oldPrice,
                'in_stock' => $inStock,
                'specs' => $specs,
            ];
        }

        return [
            'status' => 'ok',
            'page' => $page,
            'limit' => $limit,
            'total_items' => $totalItems,
            'total_pages' => $totalPages,
            'items' => $items,
        ];
    }

    /**
     * Обновляет существующий товар по ID (или создаёт новый, если ID не указан, а имя передано).
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function updateItem(array $item, bool $flushCache = true): array
    {
        $this->assertValidIblock();

        $elementId = (int)($item['id'] ?? 0);
        if ($elementId <= 0) {
            if (!empty($item['name'])) {
                return $this->createItem($item, $flushCache);
            }
            return [
                'id' => 0,
                'status' => 'error',
                'message' => 'Не указан ID товара и отсутствует название для создания карточки.',
            ];
        }

        $dbEl = \CIBlockElement::GetList(
            [],
            ['IBLOCK_ID' => $this->iblockId, 'ID' => $elementId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            false,
            ['ID', 'NAME', 'ACTIVE', 'IBLOCK_SECTION_ID', 'CODE', 'DETAIL_PAGE_URL']
        );
        $arEl = $dbEl->Fetch();
        if (!$arEl) {
            return [
                'id' => $elementId,
                'status' => 'error',
                'message' => "Товар с ID={$elementId} не найден в инфоблоке {$this->iblockId}.",
            ];
        }

        $updateFields = [];
        if (isset($item['name'])) {
            $newName = trim((string)$item['name']);
            if ($newName !== '' && $newName !== (string)$arEl['NAME']) {
                $updateFields['NAME'] = $newName;
            }
        }

        if (array_key_exists('active', $item) && $item['active'] !== '') {
            $newActive = $this->parseActiveFlag($item['active']);
            if ($newActive !== (string)$arEl['ACTIVE']) {
                $updateFields['ACTIVE'] = $newActive;
            }
        }

        if (isset($item['section']) && trim((string)$item['section']) !== '') {
            $resolvedSection = $this->resolveOrCreateSection((string)$item['section']);
            if ($resolvedSection['id'] > 0 && $resolvedSection['id'] !== (int)$arEl['IBLOCK_SECTION_ID']) {
                $updateFields['IBLOCK_SECTION_ID'] = $resolvedSection['id'];
            }
        }

        if (!empty($updateFields)) {
            $el = new \CIBlockElement();
            if (!$el->Update($elementId, $updateFields)) {
                return [
                    'id' => $elementId,
                    'status' => 'error',
                    'message' => 'Ошибка обновления элемента: ' . $this->cleanBitrixError((string)$el->LAST_ERROR),
                ];
            }
        }

        $updatedProps = $this->applyPropertiesAndCatalog($elementId, $item, false);

        if ($flushCache) {
            $this->invalidateCache($elementId);
        }

        return [
            'id' => $elementId,
            'name' => $updateFields['NAME'] ?? (string)$arEl['NAME'],
            'status' => 'ok',
            'action' => 'updated',
            'updated_props' => $updatedProps,
        ];
    }

    /**
     * Создаёт новую карточку товара в 1С-Битрикс с генерацией уникального ЧПУ (CODE).
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function createItem(array $item, bool $flushCache = true): array
    {
        $this->assertValidIblock();

        $name = trim((string)($item['name'] ?? ''));
        if ($name === '') {
            return [
                'status' => 'error',
                'message' => 'Для создания нового товара укажите «Название товара».',
            ];
        }

        $sectionInput = trim((string)($item['section'] ?? ''));
        $section = $this->resolveOrCreateSection($sectionInput);
        if ($section['id'] <= 0 && $sectionInput !== '') {
            return [
                'status' => 'error',
                'message' => "Раздел «{$sectionInput}» не найден. Выберите раздел из выпадающего списка или включите auto_create_sections.",
            ];
        }

        $code = $this->generateUniqueCode($name);
        $active = array_key_exists('active', $item) && $item['active'] !== ''
            ? $this->parseActiveFlag($item['active'])
            : 'Y';

        $arFields = [
            'IBLOCK_ID' => $this->iblockId,
            'NAME' => $name,
            'CODE' => $code,
            'ACTIVE' => $active,
        ];
        if ($section['id'] > 0) {
            $arFields['IBLOCK_SECTION_ID'] = $section['id'];
        }

        $el = new \CIBlockElement();
        $newId = (int)$el->Add($arFields);
        if ($newId <= 0) {
            return [
                'status' => 'error',
                'message' => 'Ошибка создания карточки в Битрикс: ' . $this->cleanBitrixError((string)$el->LAST_ERROR),
            ];
        }

        $this->applyPropertiesAndCatalog($newId, $item, true);

        if ($flushCache) {
            $this->invalidateCache($newId);
        }

        $url = $this->resolveElementUrl($newId);

        return [
            'id' => $newId,
            'name' => $name,
            'status' => 'ok',
            'action' => 'created',
            'code' => $code,
            'url' => $url,
        ];
    }

    /**
     * Пакетное обновление / создание товаров за один HTTP-запрос.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    public function bulkUpdate(array $items): array
    {
        $this->assertValidIblock();

        $results = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $id = (int)($item['id'] ?? 0);
            if ($id > 0) {
                $results[] = $this->updateItem($item, false);
            } elseif (!empty($item['name'])) {
                $results[] = $this->createItem($item, false);
            }
        }

        if (!empty($results)) {
            $this->invalidateCache();
        }

        return $results;
    }

    /**
     * Безопасное скрытие или публикация товара (переключение ACTIVE = Y/N).
     *
     * @return array<string, mixed>
     */
    public function toggleActive(int $elementId, bool $active): array
    {
        $this->assertValidIblock();
        if ($elementId <= 0) {
            return ['status' => 'error', 'message' => 'Не указан ID товара.'];
        }

        $dbEl = \CIBlockElement::GetList(
            [],
            ['IBLOCK_ID' => $this->iblockId, 'ID' => $elementId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            false,
            ['ID', 'NAME', 'ACTIVE']
        );
        $arEl = $dbEl->Fetch();
        if (!$arEl) {
            return ['id' => $elementId, 'status' => 'error', 'message' => 'Товар не найден в каталоге.'];
        }

        $flag = $active ? 'Y' : 'N';
        $el = new \CIBlockElement();
        if (!$el->Update($elementId, ['ACTIVE' => $flag])) {
            return [
                'id' => $elementId,
                'status' => 'error',
                'message' => 'Ошибка изменения активности: ' . $this->cleanBitrixError((string)$el->LAST_ERROR),
            ];
        }

        $this->invalidateCache($elementId);

        return [
            'id' => $elementId,
            'name' => (string)$arEl['NAME'],
            'active' => $flag,
            'status' => 'ok',
            'action' => $active ? 'activated' : 'deactivated',
        ];
    }

    /**
     * Полное удаление товара по ID.
     *
     * @return array<string, mixed>
     */
    public function deleteItem(int $elementId): array
    {
        $this->assertValidIblock();
        if ($elementId <= 0) {
            return ['status' => 'error', 'message' => 'Не указан ID товара для удаления.'];
        }

        $dbEl = \CIBlockElement::GetList(
            [],
            ['IBLOCK_ID' => $this->iblockId, 'ID' => $elementId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            false,
            ['ID', 'NAME']
        );
        $arEl = $dbEl->Fetch();
        if (!$arEl) {
            return ['id' => $elementId, 'status' => 'error', 'message' => 'Товар не найден в каталоге.'];
        }

        if (\CIBlockElement::Delete($elementId)) {
            $this->invalidateCache();
            return [
                'id' => $elementId,
                'name' => (string)$arEl['NAME'],
                'status' => 'ok',
                'action' => 'deleted',
            ];
        }

        return [
            'id' => $elementId,
            'status' => 'error',
            'message' => 'Ошибка при удалении элемента в 1С-Битрикс.',
        ];
    }

    /**
     * Применяет цены, остатки и характеристики (свойства ИБ + Торговый каталог).
     *
     * @param array<string, mixed> $item
     * @return array<int, string> Список обновлённых полей/свойств
     */
    private function applyPropertiesAndCatalog(int $elementId, array $item, bool $isCreate = false): array
    {
        $propsMeta = $this->getIblockPropertiesByCode();
        $fieldMap = $this->config->getFieldMap();
        // Ключ массива — числовой ID свойства: в реальном Bitrix SetPropertyValuesEx поиск по CODE регистрозависим,
        // а по числовому ID работает всегда для любых кодов (price / Price / PRICE).
        $propValuesById = [];
        $updatedKeys = [];

        $articleCode = strtoupper(trim((string)($fieldMap['article'] ?? 'ARTICLE')));
        $priceCode = strtoupper(trim((string)($fieldMap['price'] ?? 'PRICE')));
        $oldPriceCode = strtoupper(trim((string)($fieldMap['old_price'] ?? 'OLD_PRICE')));
        $stockCode = strtoupper(trim((string)($fieldMap['in_stock'] ?? 'IN_STOCK')));

        if (array_key_exists('article', $item) && $articleCode !== '' && isset($propsMeta[$articleCode])) {
            $meta = $propsMeta[$articleCode];
            $propValuesById[(int)$meta['ID']] = $this->preparePropertyValue($meta, trim((string)$item['article']));
            $updatedKeys[] = $articleCode;
        }

        if (array_key_exists('old_price', $item) && $oldPriceCode !== '' && isset($propsMeta[$oldPriceCode])) {
            $meta = $propsMeta[$oldPriceCode];
            $propValuesById[(int)$meta['ID']] = $this->sanitizePrice($item['old_price']);
            $updatedKeys[] = $oldPriceCode;
        }

        $hasNonEmptyStock = array_key_exists('in_stock', $item) && trim((string)$item['in_stock']) !== '';

        if ($this->priceMode === 'catalog') {
            if (array_key_exists('price', $item)) {
                $cleanPrice = $this->sanitizePrice($item['price']);
                $this->writeCatalogPrice($elementId, $cleanPrice);
                $updatedKeys[] = 'CATALOG_PRICE';

                // Если в ИБ дополнительно заведено свойство цены для сортировок — синхронизируем и его
                if ($priceCode !== '' && isset($propsMeta[$priceCode])) {
                    $propValuesById[(int)$propsMeta[$priceCode]['ID']] = $cleanPrice;
                    $updatedKeys[] = $priceCode;
                }
            }

            if ($hasNonEmptyStock || $isCreate) {
                $stockInput = $hasNonEmptyStock ? $item['in_stock'] : 'В наличии';
                $this->writeCatalogStock($elementId, $stockInput);
                $updatedKeys[] = 'CATALOG_QUANTITY';

                if ($stockCode !== '' && isset($propsMeta[$stockCode])) {
                    $meta = $propsMeta[$stockCode];
                    $propValuesById[(int)$meta['ID']] = $this->preparePropertyValue(
                        $meta,
                        $this->mapStockForProperty($meta, $stockInput)
                    );
                    $updatedKeys[] = $stockCode;
                }
            } else {
                $this->ensureCatalogProductExists($elementId);
            }
        } else {
            if (array_key_exists('price', $item) && $priceCode !== '' && isset($propsMeta[$priceCode])) {
                $propValuesById[(int)$propsMeta[$priceCode]['ID']] = $this->sanitizePrice($item['price']);
                $updatedKeys[] = $priceCode;
            }
            if (($hasNonEmptyStock || $isCreate) && $stockCode !== '' && isset($propsMeta[$stockCode])) {
                $meta = $propsMeta[$stockCode];
                $stockInput = $hasNonEmptyStock ? $item['in_stock'] : 'В наличии';
                $propValuesById[(int)$meta['ID']] = $this->preparePropertyValue(
                    $meta,
                    $this->mapStockForProperty($meta, $stockInput)
                );
                $updatedKeys[] = $stockCode;
            }
        }

        // Характеристики из specs
        if (!empty($item['specs']) && is_array($item['specs'])) {
            $allowedSpecs = [];
            foreach ($this->resolveSpecColumns() as $spec) {
                $allowedSpecs[strtoupper((string)$spec['code'])] = true;
            }

            foreach ($item['specs'] as $rawCode => $rawVal) {
                $code = strtoupper(trim((string)$rawCode));
                if (!isset($allowedSpecs[$code]) || !isset($propsMeta[$code])) {
                    continue;
                }
                $meta = $propsMeta[$code];
                $propValuesById[(int)$meta['ID']] = $this->preparePropertyValue($meta, $rawVal);
                $updatedKeys[] = $code;
            }
        }

        if (!empty($propValuesById)) {
            \CIBlockElement::SetPropertyValuesEx($elementId, $this->iblockId, $propValuesById);
        }

        return array_values(array_unique($updatedKeys));
    }

    /**
     * Запись базовой цены в модуль Торгового каталога.
     *
     * @param float|string $price
     */
    private function writeCatalogPrice(int $elementId, $price): void
    {
        $this->ensureCatalogProductExists($elementId);
        $currency = (string)$this->config->get('currency', 'RUB');
        $groupId = max(1, (int)$this->config->get('catalog_group_id', 1));

        if ($price === '' || (float)$price <= 0) {
            if (class_exists('\CPrice')) {
                $dbPrice = \CPrice::GetList([], ['PRODUCT_ID' => $elementId, 'CATALOG_GROUP_ID' => $groupId]);
                while ($arPrice = $dbPrice->Fetch()) {
                    \CPrice::Delete((int)$arPrice['ID']);
                }
            }
            return;
        }

        if ($groupId === 1 && class_exists('\CPrice') && method_exists('\CPrice', 'SetBasePrice')) {
            \CPrice::SetBasePrice($elementId, (float)$price, $currency);
            return;
        }

        if (class_exists('\CPrice')) {
            $dbPrice = \CPrice::GetList([], ['PRODUCT_ID' => $elementId, 'CATALOG_GROUP_ID' => $groupId]);
            $fields = [
                'PRODUCT_ID' => $elementId,
                'CATALOG_GROUP_ID' => $groupId,
                'PRICE' => (float)$price,
                'CURRENCY' => $currency,
            ];
            if ($arPrice = $dbPrice->Fetch()) {
                \CPrice::Update((int)$arPrice['ID'], $fields);
            } else {
                \CPrice::Add($fields);
            }
        }
    }

    /**
     * Запись количества и доступности в модуль Торгового каталога.
     *
     * @param mixed $rawStock
     */
    private function writeCatalogStock(int $elementId, $rawStock): void
    {
        if (!class_exists('\CCatalogProduct')) {
            return;
        }

        $quantity = $this->parseStockQuantity($rawStock);
        $fields = [
            'ID' => $elementId,
            'QUANTITY' => $quantity,
            'AVAILABLE' => $quantity > 0 ? 'Y' : 'N',
        ];

        $existing = \CCatalogProduct::GetByID($elementId);
        if ($existing) {
            \CCatalogProduct::Update($elementId, $fields);
        } else {
            \CCatalogProduct::Add($fields);
        }
    }

    private function ensureCatalogProductExists(int $elementId): void
    {
        if (!class_exists('\CCatalogProduct')) {
            return;
        }
        $existing = \CCatalogProduct::GetByID($elementId);
        if (!$existing) {
            \CCatalogProduct::Add([
                'ID' => $elementId,
                'QUANTITY' => (int)$this->config->get('default_stock_quantity', 100),
                'AVAILABLE' => 'Y',
            ]);
        }
    }

    /**
     * @return float|string
     */
    private function readCatalogBasePrice(int $elementId)
    {
        $groupId = max(1, (int)$this->config->get('catalog_group_id', 1));
        if (class_exists('\CPrice')) {
            if ($groupId === 1 && method_exists('\CPrice', 'GetBasePrice')) {
                $row = \CPrice::GetBasePrice($elementId);
                if (is_array($row) && isset($row['PRICE'])) {
                    return (float)$row['PRICE'];
                }
            } else {
                $dbPrice = \CPrice::GetList([], ['PRODUCT_ID' => $elementId, 'CATALOG_GROUP_ID' => $groupId]);
                if ($row = $dbPrice->Fetch()) {
                    return (float)$row['PRICE'];
                }
            }
        }
        return '';
    }

    /**
     * @return float|string
     */
    private function readCatalogStock(int $elementId)
    {
        if (class_exists('\CCatalogProduct')) {
            $prod = \CCatalogProduct::GetByID($elementId);
            if (is_array($prod) && array_key_exists('QUANTITY', $prod)) {
                $qty = (float)$prod['QUANTITY'];
                return (floor($qty) === $qty) ? (int)$qty : $qty;
            }
        }
        return '';
    }

    /**
     * @param mixed $rawStock
     */
    private function parseStockQuantity($rawStock): float
    {
        $str = trim((string)$rawStock);
        $cleanNum = str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], $str);
        if ($cleanNum !== '' && is_numeric($cleanNum)) {
            return max(0.0, (float)$cleanNum);
        }

        $lower = $this->toLower($str);
        if (in_array($lower, ['нет', 'н', 'нет в наличии', 'отсутствует', 'n', 'no', 'false', '0'], true)) {
            return 0.0;
        }
        if (in_array($lower, ['под заказ', 'заказ', 'ожидается', 'o'], true)) {
            return 0.0;
        }

        return (float)$this->config->get('default_stock_quantity', 100);
    }

    /**
     * @param array<string, mixed> $propMeta
     * @param mixed $rawStock
     */
    private function mapStockForProperty(array $propMeta, $rawStock): string
    {
        $str = trim((string)$rawStock);
        $lower = $this->toLower($str);

        $yesCfg = (string)$this->getStockConfigValue('yes', 'В наличии');
        $noCfg = (string)$this->getStockConfigValue('no', 'Нет в наличии');
        $orderCfg = (string)$this->getStockConfigValue('order', 'Под заказ');

        $bucket = 'yes';
        if (is_numeric($str)) {
            $bucket = ((float)$str > 0) ? 'yes' : 'no';
        } elseif (in_array($lower, ['нет', 'н', 'нет в наличии', 'отсутствует', 'n', 'no', 'false', '0'], true)) {
            $bucket = 'no';
        } elseif (in_array($lower, ['под заказ', 'заказ', 'ожидается', 'o'], true)) {
            $bucket = 'order';
        }

        // Если свойство типа Список (L) и в нём уже есть enum-варианты с XML_ID Y/N/O или русским текстом
        if (($propMeta['PROPERTY_TYPE'] ?? 'S') === 'L' && !empty($propMeta['ENUMS'])) {
            $candidates = [
                'yes' => [$str, $yesCfg, 'да', 'в наличии', 'y', 'yes'],
                'no' => [$str, $noCfg, 'нет', 'нет в наличии', 'n', 'no'],
                'order' => [$str, $orderCfg, 'под заказ', 'ожидается', 'o'],
            ][$bucket];

            foreach ($candidates as $cand) {
                if ($cand === '') {
                    continue;
                }
                $candLower = $this->toLower($cand);
                foreach ($propMeta['ENUMS'] as $enum) {
                    if (
                        $this->toLower((string)$enum['VALUE']) === $candLower
                        || $this->toLower((string)($enum['XML_ID'] ?? '')) === $candLower
                    ) {
                        return (string)$enum['VALUE'];
                    }
                }
            }
        }

        if ($bucket === 'no') {
            return $noCfg;
        }
        if ($bucket === 'order') {
            return $orderCfg;
        }
        return $yesCfg;
    }

    private function normalizeStockForSheet(string $rawVal): string
    {
        if ($rawVal === '') {
            return (string)$this->getStockConfigValue('yes', 'В наличии');
        }
        $lower = $this->toLower(trim($rawVal));
        if (in_array($lower, ['y', 'да', 'yes', '1', 'true', 'в наличии'], true)) {
            return (string)$this->getStockConfigValue('yes', 'В наличии');
        }
        if (in_array($lower, ['n', 'нет', 'no', '0', 'false', 'нет в наличии'], true)) {
            return (string)$this->getStockConfigValue('no', 'Нет в наличии');
        }
        if (in_array($lower, ['o', 'под заказ', 'заказ', 'ожидается'], true)) {
            return (string)$this->getStockConfigValue('order', 'Под заказ');
        }
        return $rawVal;
    }

    private function getStockConfigValue(string $key, string $fallback): string
    {
        $stockValues = $this->config->get('stock_values', []);
        if (is_array($stockValues) && !empty($stockValues[$key])) {
            return (string)$stockValues[$key];
        }
        return $fallback;
    }

    /**
     * Подготавливает значение свойства под тип (S, N, L, множественное/одиночное).
     *
     * @param array<string, mixed> $propMeta
     * @param mixed $rawVal
     * @return mixed
     */
    private function preparePropertyValue(array $propMeta, $rawVal)
    {
        $type = (string)($propMeta['PROPERTY_TYPE'] ?? 'S');
        $isMultiple = ((string)($propMeta['MULTIPLE'] ?? 'N') === 'Y');

        if ($isMultiple && is_string($rawVal)) {
            $parts = array_values(array_filter(
                array_map('trim', explode(';', $rawVal)),
                static fn(string $s): bool => $s !== ''
            ));
            if (empty($parts)) {
                return false;
            }
            $result = [];
            foreach ($parts as $part) {
                $prepared = $this->prepareSinglePropertyValue($propMeta, $type, $part);
                if ($prepared !== '' && $prepared !== false) {
                    $result[] = $prepared;
                }
            }
            return !empty($result) ? $result : false;
        }

        return $this->prepareSinglePropertyValue($propMeta, $type, $rawVal);
    }

    /**
     * @param array<string, mixed> $propMeta
     * @param mixed $rawVal
     * @return mixed
     */
    private function prepareSinglePropertyValue(array $propMeta, string $type, $rawVal)
    {
        $str = trim((string)$rawVal);
        if ($str === '') {
            return ($type === 'L') ? false : '';
        }

        if ($type === 'N') {
            $numStr = str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], $str);
            return is_numeric($numStr) ? (float)$numStr : $str;
        }

        if ($type === 'L') {
            return $this->resolveOrCreateEnumId($propMeta, $str);
        }

        return $str;
    }

    /**
     * Ищет ID значения списка по тексту/XML_ID, либо создаёт новый вариант, если auto_create_enum = true.
     *
     * @param array<string, mixed> $propMeta
     * @return int|false
     */
    private function resolveOrCreateEnumId(array $propMeta, string $valueText)
    {
        $targetLower = $this->toLower($valueText);
        $enums = $propMeta['ENUMS'] ?? [];

        foreach ($enums as $enum) {
            if (
                $this->toLower((string)$enum['VALUE']) === $targetLower
                || $this->toLower((string)($enum['XML_ID'] ?? '')) === $targetLower
            ) {
                return (int)$enum['ID'];
            }
        }

        if (!(bool)$this->config->get('auto_create_enum', true)) {
            return false;
        }

        $propId = (int)$propMeta['ID'];
        $enumObj = new \CIBlockPropertyEnum();
        $newEnumId = (int)$enumObj->Add([
            'PROPERTY_ID' => $propId,
            'VALUE' => $valueText,
            'SORT' => 500,
        ]);

        if ($newEnumId > 0) {
            $code = strtoupper((string)$propMeta['CODE']);
            $this->iblockPropsCache[$code]['ENUMS'][] = [
                'ID' => $newEnumId,
                'VALUE' => $valueText,
                'XML_ID' => '',
            ];
            return $newEnumId;
        }

        return false;
    }

    /**
     * @return array{id: int, code: string}
     */
    private function resolveOrCreateSection(string $sectionInput): array
    {
        $trimmed = trim($sectionInput);
        if ($trimmed === '') {
            $defaultId = (int)$this->config->get('default_section_id', 0);
            return ['id' => $defaultId, 'code' => ''];
        }

        $index = $this->getSectionsIndex();

        // 1. Поиск по числовому ID
        if (ctype_digit($trimmed) && isset($index['by_id'][(int)$trimmed])) {
            $sec = $index['by_id'][(int)$trimmed];
            return ['id' => (int)$sec['ID'], 'code' => (string)$sec['CODE']];
        }

        $lower = $this->toLower($trimmed);

        // 2. Поиск по точному иерархическому пути ("Категория / Подкатегория")
        if (isset($index['by_path_lower'][$lower])) {
            $sec = $index['by_path_lower'][$lower];
            return ['id' => (int)$sec['ID'], 'code' => (string)$sec['CODE']];
        }

        // 3. Поиск по имени раздела (если пользователь ввёл только конечное имя)
        if (isset($index['by_name_lower'][$lower])) {
            $sec = $index['by_name_lower'][$lower];
            return ['id' => (int)$sec['ID'], 'code' => (string)$sec['CODE']];
        }

        // 4. Автосоздание нового раздела верхнего уровня, если разрешено в config.php
        if ((bool)$this->config->get('auto_create_sections', false)) {
            $parts = array_values(array_filter(array_map('trim', explode('/', $trimmed))));
            $parentId = 0;
            $lastId = 0;
            $lastCode = '';

            foreach ($parts as $partName) {
                $partPathLower = $parentId === 0
                    ? $this->toLower($partName)
                    : $this->toLower($index['by_id'][$parentId]['path'] . ' / ' . $partName);

                if (isset($index['by_path_lower'][$partPathLower])) {
                    $parentId = (int)$index['by_path_lower'][$partPathLower]['ID'];
                    $lastId = $parentId;
                    $lastCode = (string)$index['by_path_lower'][$partPathLower]['CODE'];
                    continue;
                }

                $secObj = new \CIBlockSection();
                $secCode = $this->transliterate($partName);
                $createdId = (int)$secObj->Add([
                    'IBLOCK_ID' => $this->iblockId,
                    'IBLOCK_SECTION_ID' => $parentId > 0 ? $parentId : false,
                    'NAME' => $partName,
                    'CODE' => $secCode,
                    'ACTIVE' => 'Y',
                ]);
                if ($createdId > 0) {
                    $parentId = $createdId;
                    $lastId = $createdId;
                    $lastCode = $secCode;
                    $this->sectionsIndexCache = null;
                    $index = $this->getSectionsIndex();
                }
            }

            if ($lastId > 0) {
                return ['id' => $lastId, 'code' => $lastCode];
            }
        }

        $defaultId = (int)$this->config->get('default_section_id', 0);
        return ['id' => $defaultId, 'code' => ''];
    }

    /**
     * Загружает и кеширует дерево разделов инфоблока с иерархическими путями.
     *
     * @return array<string, array<int|string, array<string, mixed>>>
     */
    private function getSectionsIndex(): array
    {
        if ($this->sectionsIndexCache !== null) {
            return $this->sectionsIndexCache;
        }

        $byId = [];
        $byPathLower = [];
        $byNameLower = [];

        $dbSec = \CIBlockSection::GetList(
            ['LEFT_MARGIN' => 'ASC', 'SORT' => 'ASC', 'ID' => 'ASC'],
            ['IBLOCK_ID' => $this->iblockId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            ['ID', 'NAME', 'CODE', 'DEPTH_LEVEL', 'IBLOCK_SECTION_ID']
        );

        while ($sec = $dbSec->Fetch()) {
            $id = (int)$sec['ID'];
            $parentId = (int)($sec['IBLOCK_SECTION_ID'] ?? 0);
            $name = trim((string)$sec['NAME']);
            $path = ($parentId > 0 && isset($byId[$parentId]))
                ? $byId[$parentId]['path'] . ' / ' . $name
                : $name;

            $entry = [
                'ID' => $id,
                'NAME' => $name,
                'CODE' => (string)($sec['CODE'] ?? ''),
                'IBLOCK_SECTION_ID' => $parentId,
                'path' => $path,
            ];

            $byId[$id] = $entry;
            $byPathLower[$this->toLower($path)] = $entry;
            $nameLower = $this->toLower($name);
            if (!isset($byNameLower[$nameLower])) {
                $byNameLower[$nameLower] = $entry;
            }
        }

        $this->sectionsIndexCache = [
            'by_id' => $byId,
            'by_path_lower' => $byPathLower,
            'by_name_lower' => $byNameLower,
        ];

        return $this->sectionsIndexCache;
    }

    /**
     * Определяет список дополнительных колонок-характеристик для таблицы.
     *
     * @return array<int, array<string, mixed>>
     */
    private function resolveSpecColumns(): array
    {
        $propsMeta = $this->getIblockPropertiesByCode();
        $fieldMap = $this->config->getFieldMap();
        $reservedCodes = array_flip(array_map(
            static fn($c): string => strtoupper(trim((string)$c)),
            array_values($fieldMap)
        ));

        $configuredSpecs = $this->config->get('specs', 'auto');
        $result = [];

        if (is_array($configuredSpecs)) {
            foreach ($configuredSpecs as $rawCode) {
                $code = strtoupper(trim((string)$rawCode));
                if ($code === '' || !isset($propsMeta[$code]) || isset($reservedCodes[$code])) {
                    continue;
                }
                $result[] = $this->formatSpecColumn($propsMeta[$code]);
            }
            return $result;
        }

        $maxSpecs = (int)$this->config->get('max_auto_specs', 20);
        if ($maxSpecs <= 0) {
            return [];
        }

        // Исключаем служебные системные свойства выгрузки 1С/Битрикс из автовыбора
        $skipSystem = ['MORE_PHOTO', 'FILES', 'CML2_TRAITS', 'CML2_BASE_UNIT', 'CML2_TAXES', 'CML2_ATTRIBUTES', 'BLOG_POST_ID', 'BLOG_COMMENTS_CNT', 'FORUM_TOPIC_ID', 'FORUM_MESSAGE_CNT'];

        foreach ($propsMeta as $code => $meta) {
            if (isset($reservedCodes[$code]) || in_array($code, $skipSystem, true)) {
                continue;
            }
            $type = (string)$meta['PROPERTY_TYPE'];
            if (!in_array($type, ['S', 'N', 'L'], true)) {
                continue;
            }
            if (!empty($meta['USER_TYPE']) && in_array((string)$meta['USER_TYPE'], ['HTML', 'video', 'directory'], true)) {
                continue;
            }
            $result[] = $this->formatSpecColumn($meta);
            if (count($result) >= $maxSpecs) {
                break;
            }
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function formatSpecColumn(array $meta): array
    {
        $enums = [];
        if (($meta['PROPERTY_TYPE'] ?? 'S') === 'L' && !empty($meta['ENUMS'])) {
            foreach ($meta['ENUMS'] as $enum) {
                $enums[] = (string)$enum['VALUE'];
            }
        }

        return [
            'code' => strtoupper((string)$meta['CODE']),
            'name' => (string)$meta['NAME'],
            'property_type' => (string)$meta['PROPERTY_TYPE'],
            'multiple' => ((string)$meta['MULTIPLE'] === 'Y'),
            'enums' => $enums,
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function getIblockPropertiesByCode(): array
    {
        if ($this->iblockPropsCache !== null) {
            return $this->iblockPropsCache;
        }

        $props = [];
        $dbProps = \CIBlockProperty::GetList(
            ['SORT' => 'ASC', 'ID' => 'ASC'],
            ['IBLOCK_ID' => $this->iblockId, 'ACTIVE' => 'Y', 'CHECK_PERMISSIONS' => 'N']
        );

        while ($prop = $dbProps->Fetch()) {
            $code = strtoupper(trim((string)$prop['CODE']));
            if ($code === '') {
                continue;
            }
            $prop['ENUMS'] = [];
            if ((string)$prop['PROPERTY_TYPE'] === 'L') {
                $dbEnums = \CIBlockPropertyEnum::GetList(
                    ['SORT' => 'ASC', 'ID' => 'ASC'],
                    ['PROPERTY_ID' => (int)$prop['ID']]
                );
                while ($enum = $dbEnums->Fetch()) {
                    $prop['ENUMS'][] = $enum;
                }
            }
            $props[$code] = $prop;
        }

        $this->iblockPropsCache = $props;
        return $this->iblockPropsCache;
    }

    /**
     * @param array<string, array<string, mixed>> $props
     */
    private function readPropAsString(array $props, string $code): string
    {
        $key = strtoupper(trim($code));
        if ($key === '' || !isset($props[$key])) {
            return '';
        }
        // Используем сырое ~VALUE (без htmlspecialcharsEx и без NumberFormat с пробелами)
        $val = array_key_exists('~VALUE', $props[$key]) ? $props[$key]['~VALUE'] : ($props[$key]['VALUE'] ?? '');
        if ($val === false || $val === null) {
            return '';
        }
        if (is_array($val)) {
            $flat = array_filter(array_map('strval', $val), static fn(string $v): bool => trim($v) !== '');
            return implode('; ', $flat);
        }
        return trim((string)$val);
    }

    /**
     * @param array<string, array<string, mixed>> $props
     * @return float|string
     */
    private function readPropAsNumberOrString(array $props, string $code)
    {
        $str = $this->readPropAsString($props, $code);
        if ($str === '') {
            return '';
        }
        $clean = str_replace([' ', "\xc2\xa0", ','], ['', '', '.'], $str);
        return is_numeric($clean) ? (float)$clean : $str;
    }

    /**
     * @param mixed $val
     * @return float|string
     */
    private function sanitizePrice($val)
    {
        if ($val === null || $val === '') {
            return '';
        }
        $clean = str_replace([' ', "\xc2\xa0", '₽', 'руб.', 'руб', 'р.', ','], ['', '', '', '', '', '', '.'], (string)$val);
        $clean = trim($clean);
        if ($clean === '' || !is_numeric($clean)) {
            return '';
        }
        $num = (float)$clean;
        return $num > 0 ? $num : '';
    }

    /**
     * @param mixed $val
     */
    private function parseActiveFlag($val): string
    {
        $lower = $this->toLower(trim((string)$val));
        if (in_array($lower, ['n', 'нет', 'no', '0', 'false', 'скрыт'], true)) {
            return 'N';
        }
        return 'Y';
    }

    private function generateUniqueCode(string $name): string
    {
        $code = $this->transliterate($name);
        if ($code === '') {
            $code = 'item-' . time();
        }

        $base = $code;
        $suffix = 1;
        while (true) {
            $dbCheck = \CIBlockElement::GetList(
                [],
                ['IBLOCK_ID' => $this->iblockId, '=CODE' => $code, 'CHECK_PERMISSIONS' => 'N'],
                false,
                false,
                ['ID']
            );
            if (!$dbCheck->Fetch()) {
                return $code;
            }
            $code = $base . '-' . (++$suffix);
        }
    }

    private function transliterate(string $text): string
    {
        if (class_exists('\CUtil')) {
            $res = (string)\CUtil::translit($text, 'ru', [
                'max_len' => 100,
                'change_case' => 'L',
                'replace_space' => '-',
                'replace_other' => '-',
                'delete_repeat_replace' => true,
                'use_google' => false,
            ]);
            if ($res !== '') {
                return trim($res, '-');
            }
        }

        $map = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd', 'е' => 'e', 'ё' => 'yo',
            'ж' => 'zh', 'з' => 'z', 'и' => 'i', 'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm',
            'н' => 'n', 'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't', 'у' => 'u',
            'ф' => 'f', 'х' => 'kh', 'ц' => 'ts', 'ч' => 'ch', 'ш' => 'sh', 'щ' => 'shch',
            'ъ' => '', 'ы' => 'y', 'ь' => '', 'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        ];
        $lower = $this->toLower($text);
        $latin = strtr($lower, $map);
        $slug = (string)preg_replace('/[^a-z0-9]+/', '-', $latin);
        return trim($slug, '-');
    }

    private function resolveElementUrl(int $elementId): string
    {
        $dbEl = \CIBlockElement::GetList(
            [],
            ['IBLOCK_ID' => $this->iblockId, 'ID' => $elementId, 'CHECK_PERMISSIONS' => 'N'],
            false,
            false,
            ['ID', 'IBLOCK_ID', 'IBLOCK_TYPE_ID', 'IBLOCK_CODE', 'EXTERNAL_ID', 'LANG_DIR', 'CODE', 'IBLOCK_SECTION_ID', 'DETAIL_PAGE_URL']
        );
        $fields = $dbEl->GetNext();
        if (!$fields) {
            return '';
        }

        $url = (string)($fields['~DETAIL_PAGE_URL'] ?? $fields['DETAIL_PAGE_URL'] ?? '');
        if ($url !== '' && strpos($url, '#') !== false && class_exists('\CIBlock')) {
            $url = (string)\CIBlock::ReplaceDetailUrl($url, $fields, true, 'E');
        }
        $siteUrl = $this->config->getSiteUrl();
        if ($url !== '' && strpos($url, 'http') !== 0 && $siteUrl !== '') {
            $url = $siteUrl . '/' . ltrim($url, '/');
        }
        return $url;
    }

    private function invalidateCache(?int $elementId = null): void
    {
        if (
            $elementId !== null
            && $elementId > 0
            && class_exists('\Bitrix\Iblock\PropertyIndex\Manager')
        ) {
            \Bitrix\Iblock\PropertyIndex\Manager::updateElementIndex($this->iblockId, $elementId);
        }

        if (function_exists('BXClearCache')) {
            BXClearCache(true, '/iblock/catalog/');
        }

        if (class_exists('\Bitrix\Main\Data\Cache')) {
            \Bitrix\Main\Data\Cache::createInstance()->cleanDir('/iblock/catalog');
        }

        if (!empty($GLOBALS['CACHE_MANAGER']) && method_exists($GLOBALS['CACHE_MANAGER'], 'ClearByTag')) {
            $GLOBALS['CACHE_MANAGER']->ClearByTag('iblock_id_' . $this->iblockId);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findIblockById(int $iblockId): ?array
    {
        if ($iblockId <= 0) {
            return null;
        }
        $dbRes = \CIBlock::GetList([], ['ID' => $iblockId, 'CHECK_PERMISSIONS' => 'N']);
        $row = $dbRes->Fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function assertValidIblock(): array
    {
        $iblock = $this->findIblockById($this->iblockId);
        if ($this->iblockId <= 0 || $iblock === null) {
            throw new \RuntimeException(
                $this->iblockId <= 0
                    ? 'В config.php не указан iblock_id каталога (сейчас 0). Нажмите «Настройки подключения», чтобы увидеть список инфоблоков.'
                    : "Инфоблок с ID={$this->iblockId} не найден на сайте."
            );
        }
        return $iblock;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listAvailableIblocks(): array
    {
        $list = [];
        $dbRes = \CIBlock::GetList(['ID' => 'ASC'], ['CHECK_PERMISSIONS' => 'N']);
        while ($row = $dbRes->Fetch()) {
            $id = (int)$row['ID'];
            $count = (int)\CIBlockElement::GetList([], ['IBLOCK_ID' => $id, 'CHECK_PERMISSIONS' => 'N'], [], false);
            $list[] = [
                'id' => $id,
                'name' => (string)$row['NAME'],
                'code' => (string)($row['CODE'] ?? ''),
                'type' => (string)($row['IBLOCK_TYPE_ID'] ?? ''),
                'elements_count' => $count,
            ];
        }
        return $list;
    }

    private function countSections(): int
    {
        return (int)\CIBlockSection::GetCount(['IBLOCK_ID' => $this->iblockId, 'CHECK_PERMISSIONS' => 'N']);
    }

    private function countElements(bool $activeOnly = false): int
    {
        $filter = ['IBLOCK_ID' => $this->iblockId, 'CHECK_PERMISSIONS' => 'N'];
        if ($activeOnly) {
            $filter['ACTIVE'] = 'Y';
        }
        return (int)\CIBlockElement::GetList([], $filter, [], false);
    }

    private function cleanBitrixError(string $err): string
    {
        $replaced = str_replace(['<br>', '<br/>', '<br />', '<BR>', '<BR/>'], '; ', $err);
        $plain = strip_tags($replaced);
        return trim($plain, "; \t\n\r");
    }

    private function toLower(string $value): string
    {
        if (function_exists('mb_strtolower')) {
            return mb_strtolower($value, 'UTF-8');
        }
        $cyrUpper = ['А','Б','В','Г','Д','Е','Ё','Ж','З','И','Й','К','Л','М','Н','О','П','Р','С','Т','У','Ф','Х','Ц','Ч','Ш','Щ','Ъ','Ы','Ь','Э','Ю','Я'];
        $cyrLower = ['а','б','в','г','д','е','ё','ж','з','и','й','к','л','м','н','о','п','р','с','т','у','ф','х','ц','ч','ш','щ','ъ','ы','ь','э','ю','я'];
        return strtolower(str_replace($cyrUpper, $cyrLower, $value));
    }
}
