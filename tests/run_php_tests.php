<?php
declare(strict_types=1);

/**
 * Автотесты серверной части bitrix-sheets-sync (PHP 7.4 - 8.4).
 * Запуск: php tests/run_php_tests.php
 */

require_once __DIR__ . '/mock_bitrix.php';

$apiRoot = dirname(__DIR__) . '/bitrix/local/api/sheets-sync';
require_once $apiRoot . '/src/Config.php';
require_once $apiRoot . '/src/Auth.php';
require_once $apiRoot . '/src/CatalogSyncService.php';

use BitrixSheetsSync\Auth;
use BitrixSheetsSync\CatalogSyncService;
use BitrixSheetsSync\Config;

function assertTrue(bool $cond, string $msg): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

function assertSame($expected, $actual, string $msg): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$msg}\n  Expected: " . var_export($expected, true) . "\n  Actual:   " . var_export($actual, true) . "\n");
        exit(1);
    }
}

function makeTempConfig(array $arr): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'bss_cfg_');
    file_put_contents($tmp, "<?php\nreturn " . var_export($arr, true) . ";\n");
    return $tmp;
}

// 1. Тест синтаксиса php -l на всех файлах PHP
$phpFiles = [
    $apiRoot . '/index.php',
    $apiRoot . '/config.example.php',
    $apiRoot . '/src/Config.php',
    $apiRoot . '/src/Auth.php',
    $apiRoot . '/src/CatalogSyncService.php',
    __DIR__ . '/mock_bitrix.php',
    __FILE__,
];
foreach ($phpFiles as $file) {
    $cmd = escapeshellarg(PHP_BINARY) . ' -l ' . escapeshellarg($file);
    $out = [];
    $code = 0;
    exec($cmd, $out, $code);
    assertSame(0, $code, "Syntax check failed for {$file}: " . implode("\n", $out));
}
echo "[OK] PHP syntax checks passed (" . count($phpFiles) . " files)\n";

// 2. Тест Config::load валидации
$thrown = false;
try {
    Config::load(__DIR__ . '/non_existent_config.php');
} catch (\RuntimeException $e) {
    $thrown = true;
}
assertTrue($thrown, 'Missing config should throw RuntimeException');

$cfgBad = makeTempConfig(['auth_token' => 'short']);
$thrownShort = false;
try {
    Config::load($cfgBad);
} catch (\RuntimeException $e) {
    $thrownShort = true;
}
unlink($cfgBad);
assertTrue($thrownShort, 'Short token must be rejected');

// 3. Тест Auth::verify + rate limiting
MockBitrixStore::reset();
$_SERVER['HTTP_HOST'] = 'example-shop.test';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REMOTE_ADDR'] = '192.0.2.55';
unset($_SERVER['HTTP_X_AUTH_TOKEN'], $_REQUEST['token']);

$cfgPathAuth = makeTempConfig([
    'auth_token' => 'valid_secret_token_9876543210',
    'iblock_id' => 0,
    'rate_limit_max_attempts' => 3,
    'rate_limit_window_sec' => 60,
]);
$cfgAuth = Config::load($cfgPathAuth);

// Очищаем возможный старый rate-limit файл для 192.0.2.55
$rlFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'bitrix_sheets_sync_rl' . DIRECTORY_SEPARATOR . hash('sha256', '192.0.2.55') . '.json';
if (is_file($rlFile)) {
    @unlink($rlFile);
}

$fail1 = Auth::verify($cfgAuth, []);
assertSame(403, $fail1['http_code'], 'Empty token must return 403');

$_SERVER['HTTP_X_AUTH_TOKEN'] = 'valid_secret_token_9876543210';
$okHeader = Auth::verify($cfgAuth, []);
assertSame(true, $okHeader['ok'], 'Valid X-Auth-Token header must succeed');

unset($_SERVER['HTTP_X_AUTH_TOKEN']);
$okBody = Auth::verify($cfgAuth, ['_token' => 'valid_secret_token_9876543210']);
assertSame(true, $okBody['ok'], 'Valid _token in JSON body must succeed');

// Проверяем rate limit после 3 неверных попыток
for ($i = 0; $i < 3; $i++) {
    $r = Auth::verify($cfgAuth, ['_token' => 'wrong_token']);
    assertSame(403, $r['http_code'], "Wrong attempt {$i} returns 403");
}
$blocked = Auth::verify($cfgAuth, ['_token' => 'valid_secret_token_9876543210']);
assertSame(429, $blocked['http_code'], '4th request after 3 failures must return 429 rate limit');
if (is_file($rlFile)) {
    @unlink($rlFile);
}

// 4. Тест ping при iblock_id = 0 (подсказка доступных ИБ)
$svcZero = new CatalogSyncService($cfgAuth);
$pingZero = $svcZero->ping();
assertSame(true, $pingZero['needs_iblock_setup'], 'ping with iblock_id=0 sets needs_iblock_setup=true');
assertSame(2, count($pingZero['available_iblocks']), 'ping returns both available iblocks');
unlink($cfgPathAuth);
echo "[OK] Config, Auth, rate-limit, and iblock auto-discovery passed\n";

// 5. Тесты режима 'properties' (ИБ 5 — Старт/Стандарт)
MockBitrixStore::reset();
$cfgPropsPath = makeTempConfig([
    'auth_token' => 'valid_secret_token_9876543210',
    'iblock_id' => 5,
    'price_mode' => 'auto',
    'site_url' => 'https://example-shop.test',
    'field_map' => [
        'article' => 'ARTICLE',
        'price' => 'PRICE',
        'old_price' => 'OLD_PRICE',
        'in_stock' => 'IN_STOCK',
    ],
    'specs' => 'auto',
]);
$cfgProps = Config::load($cfgPropsPath);
assertSame('properties', $cfgProps->resolveEffectivePriceMode(), 'IBlock 5 resolves to properties mode');

$svcProps = new CatalogSyncService($cfgProps);
$ping5 = $svcProps->ping();
assertSame(false, $ping5['needs_iblock_setup'], 'IBlock 5 ping ready');
assertSame(2, $ping5['sections_count'], 'IBlock 5 has 2 sections');

$schema5 = $svcProps->getSchema();
assertSame(['Электрооборудование', 'Электрооборудование / Датчики'], $schema5['sections'], 'Hierarchical sections match');
$specCodes5 = array_column($schema5['spec_columns'], 'code');
assertTrue(in_array('BRAND', $specCodes5, true) && in_array('WEIGHT', $specCodes5, true), 'Auto specs include BRAND and WEIGHT');
assertTrue(!in_array('MORE_PHOTO', $specCodes5, true), 'File property MORE_PHOTO excluded from specs');

$pull5 = $svcProps->pullCatalog(1, 200, false);
assertSame(1, $pull5['total_items'], 'Initial catalog count is 1');
assertSame('https://example-shop.test/catalog/datchiki/datchik-davleniya-p-10/', $pull5['items'][0]['url'], 'URL generated cleanly');
assertSame('Omron', $pull5['items'][0]['specs']['BRAND'], 'Enum value returned as human text');

// Создание нового товара (с новым брендом Siemens -> должен автосоздаться в списке BRAND!)
$created5 = $svcProps->createItem([
    'article' => 'S-500',
    'name' => 'Датчик давления P-10', // дубликат названия -> проверим коллизию CODE!
    'section' => 'Электрооборудование / Датчики',
    'price' => '6 990 ₽',
    'old_price' => '7500',
    'in_stock' => 'Под заказ',
    'specs' => [
        'BRAND' => 'Siemens',
        'WEIGHT' => '0,45',
    ],
]);
assertSame('ok', $created5['status'], 'createItem succeeded');
assertSame('datchik-davleniya-p-10-2', $created5['code'], 'Unique CODE collision suffix added');
assertTrue(strpos($created5['url'], 'datchik-davleniya-p-10-2') !== false, 'Created URL has unique slug');

// Проверяем что новый вариант списка Siemens добавился и товар выгружается корректно
$pull5After = $svcProps->pullCatalog(1, 200, false);
assertSame(2, $pull5After['total_items'], '2 items after create');
$secondItem = $pull5After['items'][1];
assertSame('Siemens', $secondItem['specs']['BRAND'], 'New enum Siemens auto-created and read back');
assertSame('Под заказ', $secondItem['in_stock'], 'Stock Под заказ persisted');
assertSame(6990.0, $secondItem['price'], 'Sanitized price persisted');

// bulkUpdate + toggleActive + deleteItem
$bulkRes = $svcProps->bulkUpdate([
    ['id' => 100, 'price' => '4 800', 'in_stock' => 'Нет в наличии'],
]);
assertSame('updated', $bulkRes[0]['action'], 'bulkUpdate updated item 100');
assertSame(4800.0, MockBitrixStore::$elementProps[100]['PRICE'], 'Price updated via bulkUpdate');

$toggled = $svcProps->toggleActive((int)$created5['id'], false);
assertSame('N', $toggled['active'], 'toggleActive deactivated item');
assertSame('N', MockBitrixStore::$elements[(int)$created5['id']]['ACTIVE'], 'Store ACTIVE updated to N');

$deleted = $svcProps->deleteItem((int)$created5['id']);
assertSame('deleted', $deleted['action'], 'deleteItem deleted item');
assertTrue(!isset(MockBitrixStore::$elements[(int)$created5['id']]), 'Element removed from store');
unlink($cfgPropsPath);
echo "[OK] Properties mode (Start/Standard) full lifecycle passed\n";

// 6. Тесты режима 'catalog' (ИБ 7 — Малый бизнес/Бизнес с Торговым каталогом)
MockBitrixStore::reset();
$cfgCatPath = makeTempConfig([
    'auth_token' => 'valid_secret_token_9876543210',
    'iblock_id' => 7,
    'price_mode' => 'auto',
    'site_url' => 'https://example-shop.test',
    'currency' => 'RUB',
    'catalog_group_id' => 1,
    'default_stock_quantity' => 50,
    'field_map' => [
        'article' => 'ARTNUMBER',
        'price' => '',
        'old_price' => 'OLD_PRICE',
        'in_stock' => '',
    ],
    'specs' => ['BRAND', 'POWER'],
]);
$cfgCat = Config::load($cfgCatPath);
assertSame('catalog', $cfgCat->resolveEffectivePriceMode(), 'IBlock 7 auto-resolves to catalog mode');

$svcCat = new CatalogSyncService($cfgCat);
$pullCat = $svcCat->pullCatalog(1, 200, false);
assertSame(14990.0, $pullCat['items'][0]['price'], 'Catalog base price read');
assertSame(15, $pullCat['items'][0]['in_stock'], 'Catalog numeric stock read');

$createdCat = $svcCat->createItem([
    'article' => 'GBH226',
    'name' => 'Перфоратор Bosch GBH 2-26',
    'section' => 'Электроинструмент / Перфораторы',
    'price' => 18500,
    'in_stock' => 25,
    'specs' => ['BRAND' => 'Bosch', 'POWER' => 800],
]);
assertSame('ok', $createdCat['status'], 'Catalog createItem succeeded');
$catProd = CCatalogProduct::GetByID((int)$createdCat['id']);
assertSame(25.0, (float)$catProd['QUANTITY'], 'Exact numeric quantity written to CCatalogProduct');
assertSame('Y', $catProd['AVAILABLE'], 'AVAILABLE=Y when quantity > 0');
$basePrice = CPrice::GetBasePrice((int)$createdCat['id']);
assertSame(18500.0, (float)$basePrice['PRICE'], 'Base price written via CPrice::SetBasePrice');

// Обновление остатка в 0 -> AVAILABLE должен стать N
$svcCat->updateItem([
    'id' => (int)$createdCat['id'],
    'in_stock' => 'Нет в наличии',
]);
$catProdAfter = CCatalogProduct::GetByID((int)$createdCat['id']);
assertSame(0.0, (float)$catProdAfter['QUANTITY'], 'Stock set to 0 on Нет в наличии');
assertSame('N', $catProdAfter['AVAILABLE'], 'AVAILABLE=N when stock=0');

// Проверяем что фасетный индекс и сброс тегированного кеша вызывались
assertTrue(in_array('iblock_id_7', MockBitrixStore::$clearedTags, true), 'Tagged cache iblock_id_7 invalidated');
assertTrue(count(MockBitrixStore::$facetUpdated) > 0, 'Facet index updated');

unlink($cfgCatPath);
echo "[OK] Catalog mode (Small Business / Business) full lifecycle passed\n";
echo "ALL PHP TESTS PASSED\n";
