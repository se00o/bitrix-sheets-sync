<?php
declare(strict_types=1);

/**
 * Расширенные автотесты серверной части bitrix-sheets-sync (PHP 7.4 - 8.4):
 * - синтаксис php -l
 * - Config, Auth, rate-limit
 * - режим properties (Старт/Стандарт) с проверкой ~NAME/~VALUE, смешанного регистра CODE, очистки свойств
 * - режим catalog (Малый бизнес/Бизнес) с проверкой пустого in_stock на updateItem
 * - живой HTTP E2E-тест index.php через php -S с зашумлённым prolog_before.php
 *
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

function rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . DIRECTORY_SEPARATOR . $item;
        if (is_dir($path)) {
            rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

// 1. Синтаксис php -l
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

// 2. Config::load + Auth::verify + rate-limit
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

$rlFile = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'bitrix_sheets_sync_rl' . DIRECTORY_SEPARATOR . hash('sha256', '192.0.2.55') . '.json';
if (is_file($rlFile)) {
    @unlink($rlFile);
}

assertSame(403, Auth::verify($cfgAuth, [])['http_code'], 'Empty token returns 403');
$_SERVER['HTTP_X_AUTH_TOKEN'] = 'valid_secret_token_9876543210';
assertSame(true, Auth::verify($cfgAuth, [])['ok'], 'Valid X-Auth-Token header succeeds');
unset($_SERVER['HTTP_X_AUTH_TOKEN']);
assertSame(true, Auth::verify($cfgAuth, ['_token' => 'valid_secret_token_9876543210'])['ok'], 'Valid _token in JSON body succeeds');

for ($i = 0; $i < 3; $i++) {
    assertSame(403, Auth::verify($cfgAuth, ['_token' => 'wrong'])['http_code'], "Wrong attempt {$i}");
}
assertSame(429, Auth::verify($cfgAuth, ['_token' => 'valid_secret_token_9876543210'])['http_code'], '429 rate-limit triggered');
if (is_file($rlFile)) {
    @unlink($rlFile);
}

// 3. Проверка CHECK_PERMISSIONS => 'N' при iblock_id = 0
$svcZero = new CatalogSyncService($cfgAuth);
$pingZero = $svcZero->ping();
assertSame(true, $pingZero['needs_iblock_setup'], 'ping with iblock_id=0 sets needs_iblock_setup');
assertSame(2, count($pingZero['available_iblocks']), 'available_iblocks returns 2 iblocks despite anonymous user');
unlink($cfgPathAuth);
echo "[OK] Config, Auth, rate-limit, and CHECK_PERMISSIONS=N discovery passed\n";

// 4. Режим properties (ИБ 5): проверка ~NAME / ~VALUE (без &quot; / &amp;), смешанного регистра Brand, очистки OLD_PRICE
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
$svcProps = new CatalogSyncService($cfgProps);

$pull5 = $svcProps->pullCatalog(1, 200, false);
assertSame('Датчик "Люкс" & P-10', $pull5['items'][0]['name'], 'Raw unescaped NAME read (no &quot;/&amp;)');
assertSame('Omron & Co', $pull5['items'][0]['specs']['BRAND'], 'Raw unescaped Brand enum read despite mixed-case CODE');
assertSame('00100-A', $pull5['items'][0]['article'], 'Article with leading zeros preserved');
assertSame(4500.0, $pull5['items'][0]['price'], 'Numeric price read from ~VALUE without NumberFormat spaces');

// Обновляем товар 100: очищаем OLD_PRICE ('') и пишем новый бренд в смешанно-регистровое свойство Brand
$upd5 = $svcProps->updateItem([
    'id' => 100,
    'old_price' => '',
    'specs' => ['BRAND' => 'Siemens'],
]);
assertSame('ok', $upd5['status'], 'updateItem succeeded');
assertTrue(!isset(MockBitrixStore::$elementProps[100][103]), 'Empty old_price cleared property 103 in DB');
$pull5After = $svcProps->pullCatalog(1, 200, false);
assertSame('', $pull5After['items'][0]['old_price'], 'Cleared old_price reads back as empty');
assertSame('Siemens', $pull5After['items'][0]['specs']['BRAND'], 'Mixed-case Brand updated via numeric property ID');

// Создание дубликата по имени -> проверка суффикса -2
$created5 = $svcProps->createItem([
    'article' => '00200-B',
    'name' => 'Датчик "Люкс" & P-10',
    'section' => 'Электрооборудование / Датчики',
    'price' => '6 990 ₽',
    'in_stock' => 'Под заказ',
]);
assertSame('ok', $created5['status'], 'createItem succeeded');
assertSame('datchik-lyuks-p-10-2', $created5['code'], 'Unique CODE suffix -2 generated');
unlink($cfgPropsPath);
echo "[OK] Properties mode (~NAME/~VALUE, mixed-case CODE, property clearing) passed\n";

// 5. Режим catalog (ИБ 7): смешанный регистр artNumber + сохранение остатка при пустом in_stock на updateItem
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
        'article' => 'ARTNUMBER', // в БД свойство называется 'artNumber' (смешанный регистр!)
        'price' => '',
        'old_price' => 'OLD_PRICE',
        'in_stock' => '',
    ],
    'specs' => ['BRAND', 'POWER'],
]);
$cfgCat = Config::load($cfgCatPath);
$svcCat = new CatalogSyncService($cfgCat);

$pullCat = $svcCat->pullCatalog(1, 200, false);
assertSame('HR2470', $pullCat['items'][0]['article'], 'Mixed-case artNumber read cleanly');
assertSame(15, $pullCat['items'][0]['in_stock'], 'Initial catalog stock is 15');

// Обновляем ТОЛЬКО цену, передав пустой in_stock: '' -> остаток 15 НЕ должен перезаписаться на 50!
$svcCat->updateItem([
    'id' => 200,
    'article' => 'HR2470-NEW',
    'price' => 15500,
    'in_stock' => '',
]);
assertSame(15.0, (float)CCatalogProduct::GetByID(200)['QUANTITY'], 'Empty in_stock on updateItem preserves existing quantity 15');
assertSame('HR2470-NEW', MockBitrixStore::$elementProps[200][201], 'Mixed-case artNumber updated via numeric property ID');
assertSame(15500.0, (float)CPrice::GetBasePrice(200)['PRICE'], 'Base price updated to 15500');
unlink($cfgCatPath);
echo "[OK] Catalog mode (mixed-case artNumber, empty in_stock preservation) passed\n";

// 6. Живой HTTP E2E-тест index.php через встроенный php -S (проверка буфера вывода + ошибок + JSON)
$tmpRoot = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'bss_http_' . bin2hex(random_bytes(4));
$prologDir = $tmpRoot . '/bitrix/modules/main/include';
$endpointDir = $tmpRoot . '/local/api/sheets-sync';
mkdir($prologDir, 0777, true);
mkdir($endpointDir . '/src', 0777, true);

// Копируем реальный index.php и src/* во временный docroot
copy($apiRoot . '/index.php', $endpointDir . '/index.php');
copy($apiRoot . '/src/Config.php', $endpointDir . '/src/Config.php');
copy($apiRoot . '/src/Auth.php', $endpointDir . '/src/Auth.php');
copy($apiRoot . '/src/CatalogSyncService.php', $endpointDir . '/src/CatalogSyncService.php');

file_put_contents($endpointDir . '/config.php', "<?php\nreturn " . var_export([
    'auth_token' => 'http_e2e_secret_token_1234567890',
    'iblock_id' => 5,
    'price_mode' => 'auto',
    'field_map' => ['article' => 'ARTICLE', 'price' => 'PRICE', 'old_price' => 'OLD_PRICE', 'in_stock' => 'IN_STOCK'],
    'specs' => 'auto',
], true) . ";\n");

// Специально шумим в prolog_before.php, чтобы доказать, что index.php очищает буфер и отдаёт чистый JSON!
$mockPath = str_replace('\\', '/', __DIR__ . '/mock_bitrix.php');
file_put_contents($prologDir . '/prolog_before.php', "<?php\nrequire_once '{$mockPath}';\nMockBitrixStore::reset();\necho \"Deprecated: noisy init.php warning output\\n\";\n");

$port = random_int(18000, 19999);
$nullDev = (DIRECTORY_SEPARATOR === '\\') ? 'NUL' : '/dev/null';
$descriptors = [
    0 => ['file', $nullDev, 'r'],
    1 => ['file', $nullDev, 'w'],
    2 => ['file', $nullDev, 'w'],
];
$proc = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $tmpRoot], $descriptors, $pipes);
assertTrue(is_resource($proc), 'Failed to start php -S test server');

// Ждём готовности сокета (до 2 секунд)
$ready = false;
for ($w = 0; $w < 20; $w++) {
    $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
    if ($sock) {
        fclose($sock);
        $ready = true;
        break;
    }
    usleep(100000);
}
assertTrue($ready, 'Local php -S server did not open port in time');

$httpPost = static function (array $body, ?string $headerToken = null) use ($port): array {
    $headers = "Content-Type: application/json; charset=utf-8\r\n";
    if ($headerToken !== null) {
        $headers .= "X-Auth-Token: {$headerToken}\r\n";
    }
    $ctx = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => $headers,
            'content' => json_encode($body, JSON_UNESCAPED_UNICODE),
            'ignore_errors' => true,
            'timeout' => 5,
        ],
    ]);
    $raw = file_get_contents("http://127.0.0.1:{$port}/local/api/sheets-sync/index.php", false, $ctx);
    $statusLine = $http_response_header[0] ?? 'HTTP/1.1 000';
    preg_match('/\s(\d{3})\s/', $statusLine, $m);
    return [
        'code' => (int)($m[1] ?? 0),
        'raw' => (string)$raw,
        'json' => json_decode((string)$raw, true),
    ];
};

try {
    // 6.1 Неверный токен -> 403 + чистый JSON
    $r403 = $httpPost(['action' => 'ping'], 'bad_token');
    assertSame(403, $r403['code'], 'HTTP 403 on wrong token');
    assertSame('error', $r403['json']['status'] ?? null, 'Pure JSON returned on 403 despite noisy prolog');

    // 6.2 Валидный ping через _token в теле (имитация хостинга, режущего X-Auth-Token)
    $rPing = $httpPost(['action' => 'ping', '_token' => 'http_e2e_secret_token_1234567890']);
    assertSame(200, $rPing['code'], 'HTTP 200 on valid _token ping');
    assertSame('ok', $rPing['json']['status'] ?? null, 'Pure JSON on ping despite noisy prolog');
    assertSame('Каталог без ТК', $rPing['json']['iblock_name'] ?? null, 'Real iblock_name returned');

    // 6.3 Ошибка валидации create_item (несуществующий раздел) -> верхнеуровневый message обязан присутствовать!
    $rErrCreate = $httpPost([
        'action' => 'create_item',
        'name' => 'Тест',
        'section' => 'Несуществующий раздел',
    ], 'http_e2e_secret_token_1234567890');
    assertSame(200, $rErrCreate['code'], 'HTTP 200 for validation error');
    assertSame('error', $rErrCreate['json']['status'] ?? null, 'Top-level status is error');
    assertTrue(
        !empty($rErrCreate['json']['message']) && strpos($rErrCreate['json']['message'], 'Несуществующий раздел') !== false,
        'Top-level message contains human-readable validation error'
    );

    // 6.4 Успешный pull_catalog по HTTP -> кавычки и амперсанд не экранированы
    $rPull = $httpPost(['action' => 'pull_catalog', 'page' => 1, 'limit' => 50], 'http_e2e_secret_token_1234567890');
    assertSame(200, $rPull['code'], 'HTTP 200 on pull_catalog');
    assertSame('Датчик "Люкс" & P-10', $rPull['json']['items'][0]['name'] ?? null, 'HTTP pull_catalog preserves quotes & ampersands');
} finally {
    foreach ($pipes as $pipe) {
        if (is_resource($pipe)) {
            fclose($pipe);
        }
    }
    proc_terminate($proc);
    proc_close($proc);
    rrmdir($tmpRoot);
}

echo "[OK] Real HTTP E2E tests (php -S + noisy prolog + error envelope) passed\n";
echo "ALL PHP TESTS PASSED\n";
