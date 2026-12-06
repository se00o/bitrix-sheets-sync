<?php
declare(strict_types=1);

/**
 * Единая точка входа (Webhook) модуля bitrix-sheets-sync.
 * Путь на сайте: https://your-site.ru/local/api/sheets-sync/index.php
 */

@ini_set('display_errors', '0');
ob_start();

define('NO_KEEP_STATISTIC', true);
define('STOP_STATISTICS', true);
define('NO_AGENT_CHECK', true);
define('NOT_CHECK_PERMISSIONS', true);
define('BX_NO_ACCELERATOR_RESET', true);
define('PUBLIC_AJAX_MODE', true);
define('DisableEventsCheck', true);

require_once $_SERVER['DOCUMENT_ROOT'] . '/bitrix/modules/main/include/prolog_before.php';
require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Auth.php';
require_once __DIR__ . '/src/CatalogSyncService.php';

use Bitrix\Main\Loader;
use BitrixSheetsSync\Auth;
use BitrixSheetsSync\CatalogSyncService;
use BitrixSheetsSync\Config;

global $APPLICATION;
if (isset($APPLICATION) && is_object($APPLICATION) && method_exists($APPLICATION, 'RestartBuffer')) {
    $APPLICATION->RestartBuffer();
}

$sendJson = static function (int $httpCode, array $payload): void {
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code($httpCode);
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
};

try {
    $rawInput = file_get_contents('php://input');
    $jsonBody = ($rawInput !== false && $rawInput !== '') ? json_decode($rawInput, true) : [];
    if (!is_array($jsonBody)) {
        $jsonBody = [];
    }

    $config = Config::load(__DIR__ . '/config.php');
    $authCheck = Auth::verify($config, $jsonBody);
    if (!$authCheck['ok']) {
        $sendJson((int)$authCheck['http_code'], [
            'status' => 'error',
            'message' => $authCheck['message'],
        ]);
        return;
    }

    if (!Loader::includeModule('iblock')) {
        $sendJson(500, [
            'status' => 'error',
            'message' => 'Не удалось подключить модуль iblock 1С-Битрикс.',
        ]);
        return;
    }

    $inputData = !empty($jsonBody) ? $jsonBody : $_REQUEST;
    $action = trim((string)($inputData['action'] ?? 'ping'));

    $service = new CatalogSyncService($config);

    switch ($action) {
        case 'ping':
            $sendJson(200, $service->ping());
            break;

        case 'get_schema':
            $sendJson(200, $service->getSchema());
            break;

        case 'pull_catalog':
            $page = (int)($inputData['page'] ?? 1);
            $limit = (int)($inputData['limit'] ?? 200);
            $activeOnly = !empty($inputData['active_only']) && $inputData['active_only'] !== 'false' && $inputData['active_only'] !== 'N';
            $sendJson(200, $service->pullCatalog($page, $limit, $activeOnly));
            break;

        case 'create_item':
            $res = $service->createItem($inputData);
            $payload = [
                'status' => ($res['status'] ?? 'error') === 'ok' ? 'ok' : 'error',
                'timestamp' => date('d.m.Y H:i:s'),
                'count' => 1,
                'results' => [$res],
            ];
            if (!empty($res['message'])) {
                $payload['message'] = (string)$res['message'];
            }
            $sendJson(200, $payload);
            break;

        case 'update_item':
            $res = $service->updateItem($inputData);
            $payload = [
                'status' => ($res['status'] ?? 'error') === 'ok' ? 'ok' : 'error',
                'timestamp' => date('d.m.Y H:i:s'),
                'count' => 1,
                'results' => [$res],
            ];
            if (!empty($res['message'])) {
                $payload['message'] = (string)$res['message'];
            }
            $sendJson(200, $payload);
            break;

        case 'bulk_update':
            $items = is_array($inputData['items'] ?? null) ? $inputData['items'] : [];
            $results = $service->bulkUpdate($items);
            $sendJson(200, [
                'status' => 'ok',
                'timestamp' => date('d.m.Y H:i:s'),
                'count' => count($results),
                'results' => $results,
            ]);
            break;

        case 'toggle_active':
            $id = (int)($inputData['id'] ?? 0);
            $activeVal = $inputData['active'] ?? true;
            $isActive = !in_array(strtolower((string)$activeVal), ['n', 'нет', 'false', '0', 'no'], true);
            $res = $service->toggleActive($id, $isActive);
            $payload = [
                'status' => ($res['status'] ?? 'error') === 'ok' ? 'ok' : 'error',
                'timestamp' => date('d.m.Y H:i:s'),
                'results' => [$res],
            ];
            if (!empty($res['message'])) {
                $payload['message'] = (string)$res['message'];
            }
            $sendJson(200, $payload);
            break;

        case 'delete_item':
            $id = (int)($inputData['id'] ?? 0);
            $res = $service->deleteItem($id);
            $payload = [
                'status' => ($res['status'] ?? 'error') === 'ok' ? 'ok' : 'error',
                'timestamp' => date('d.m.Y H:i:s'),
                'results' => [$res],
            ];
            if (!empty($res['message'])) {
                $payload['message'] = (string)$res['message'];
            }
            $sendJson(200, $payload);
            break;

        default:
            $sendJson(400, [
                'status' => 'error',
                'message' => 'Неизвестное действие (action): ' . htmlspecialchars($action, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            ]);
            break;
    }
} catch (\Throwable $e) {
    $sendJson(500, [
        'status' => 'error',
        'message' => $e->getMessage(),
    ]);
}
