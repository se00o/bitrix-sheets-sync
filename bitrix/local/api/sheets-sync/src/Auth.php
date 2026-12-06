<?php
declare(strict_types=1);

namespace BitrixSheetsSync;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

/**
 * Авторизация запросов от Google Apps Script по секретному токену с защитой от перебора.
 */
final class Auth
{
    /**
     * Проверяет IP (если задан белый список), rate-limit и совпадение токена.
     *
     * @param array<string, mixed> $jsonBody
     * @return array{ok: bool, http_code: int, message: string}
     */
    public static function verify(Config $config, array $jsonBody = []): array
    {
        $clientIp = self::getClientIp();

        $allowedIps = $config->get('allowed_ips', []);
        if (is_array($allowedIps) && count($allowedIps) > 0 && !in_array($clientIp, $allowedIps, true)) {
            return [
                'ok' => false,
                'http_code' => 403,
                'message' => 'Forbidden: IP address is not in allowed_ips list',
            ];
        }

        $maxAttempts = max(1, (int)$config->get('rate_limit_max_attempts', 10));
        $windowSec = max(10, (int)$config->get('rate_limit_window_sec', 300));

        if (self::isRateLimited($clientIp, $maxAttempts, $windowSec)) {
            return [
                'ok' => false,
                'http_code' => 429,
                'message' => 'Too Many Requests: Too many failed auth attempts, retry later',
            ];
        }

        $providedToken = self::extractToken($jsonBody);
        $expectedToken = $config->getAuthToken();

        if ($providedToken === '' || !hash_equals($expectedToken, $providedToken)) {
            self::recordFailedAttempt($clientIp, $windowSec);
            return [
                'ok' => false,
                'http_code' => 403,
                'message' => 'Forbidden: Invalid or missing authentication token',
            ];
        }

        self::clearAttempts($clientIp);
        return [
            'ok' => true,
            'http_code' => 200,
            'message' => 'Authorized',
        ];
    }

    /**
     * Извлекает токен из заголовков, JSON-тела или query/POST-параметров.
     * Дублирование каналов гарантирует работу на хостингах, где Apache/FastCGI режет кастомные заголовки.
     *
     * @param array<string, mixed> $jsonBody
     */
    public static function extractToken(array $jsonBody = []): string
    {
        if (class_exists('\Bitrix\Main\Context')) {
            $context = \Bitrix\Main\Context::getCurrent();
            if ($context !== null) {
                $headerToken = $context->getRequest()->getHeader('X-Auth-Token');
                if (is_string($headerToken) && trim($headerToken) !== '') {
                    return trim($headerToken);
                }
            }
        }

        foreach (['HTTP_X_AUTH_TOKEN', 'REDIRECT_HTTP_X_AUTH_TOKEN'] as $serverKey) {
            if (!empty($_SERVER[$serverKey])) {
                return trim((string)$_SERVER[$serverKey]);
            }
        }

        if (!empty($jsonBody['_token']) && is_string($jsonBody['_token'])) {
            return trim($jsonBody['_token']);
        }

        if (!empty($_REQUEST['token']) && is_string($_REQUEST['token'])) {
            return trim($_REQUEST['token']);
        }

        return '';
    }

    private static function getClientIp(): string
    {
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            return trim((string)$_SERVER['HTTP_X_REAL_IP']);
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $parts = explode(',', (string)$_SERVER['HTTP_X_FORWARDED_FOR']);
            return trim($parts[0]);
        }
        return trim((string)($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    }

    private static function getRateLimitFile(string $ip): string
    {
        $dir = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'bitrix_sheets_sync_rl';
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir . DIRECTORY_SEPARATOR . hash('sha256', $ip) . '.json';
    }

    private static function isRateLimited(string $ip, int $maxAttempts, int $windowSec): bool
    {
        $file = self::getRateLimitFile($ip);
        if (!is_file($file)) {
            return false;
        }
        $raw = @file_get_contents($file);
        $attempts = $raw ? json_decode($raw, true) : [];
        if (!is_array($attempts)) {
            return false;
        }
        $cutoff = time() - $windowSec;
        $recent = array_filter($attempts, static fn($ts) => is_int($ts) && $ts >= $cutoff);
        return count($recent) >= $maxAttempts;
    }

    private static function recordFailedAttempt(string $ip, int $windowSec): void
    {
        $file = self::getRateLimitFile($ip);
        $attempts = [];
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            $decoded = $raw ? json_decode($raw, true) : [];
            if (is_array($decoded)) {
                $cutoff = time() - $windowSec;
                $attempts = array_values(array_filter($decoded, static fn($ts) => is_int($ts) && $ts >= $cutoff));
            }
        }
        $attempts[] = time();
        @file_put_contents($file, json_encode($attempts), LOCK_EX);
    }

    private static function clearAttempts(string $ip): void
    {
        $file = self::getRateLimitFile($ip);
        if (is_file($file)) {
            @unlink($file);
        }
    }
}
