<?php
declare(strict_types=1);

namespace BitrixSheetsSync;

if (!defined('B_PROLOG_INCLUDED') || B_PROLOG_INCLUDED !== true) {
    die();
}

/**
 * Загрузчик и валидатор конфигурации модуля синхронизации.
 */
final class Config
{
    private const DEFAULT_PLACEHOLDER = 'CHANGE_ME_GENERATE_32_CHAR_SECRET_TOKEN';
    private const MIN_TOKEN_LENGTH = 16;

    /** @var array<string, mixed> */
    private array $data;

    /**
     * @param array<string, mixed> $data
     */
    private function __construct(array $data)
    {
        $this->data = $data;
    }

    /**
     * Загружает config.php и объединяет его со значениями по умолчанию.
     *
     * @throws \RuntimeException Если файл отсутствует или токен не задан
     */
    public static function load(string $configPath): self
    {
        if (!is_file($configPath)) {
            throw new \RuntimeException(
                'Файл config.php не найден. Скопируйте config.example.php в config.php и задайте auth_token.'
            );
        }

        $loaded = require $configPath;
        if (!is_array($loaded)) {
            throw new \RuntimeException('Файл config.php должен возвращать PHP-массив настроек.');
        }

        $defaults = [
            'auth_token' => '',
            'iblock_id' => 0,
            'site_url' => '',
            'price_mode' => 'auto',
            'currency' => 'RUB',
            'catalog_group_id' => 1,
            'default_stock_quantity' => 100,
            'field_map' => [
                'article' => 'ARTICLE',
                'price' => 'PRICE',
                'old_price' => 'OLD_PRICE',
                'in_stock' => 'IN_STOCK',
            ],
            'specs' => 'auto',
            'max_auto_specs' => 20,
            'auto_create_enum' => true,
            'auto_create_sections' => false,
            'default_section_id' => 0,
            'stock_values' => [
                'yes' => 'В наличии',
                'no' => 'Нет в наличии',
                'order' => 'Под заказ',
            ],
            'allowed_ips' => [],
            'rate_limit_max_attempts' => 10,
            'rate_limit_window_sec' => 300,
        ];

        $merged = array_replace_recursive($defaults, $loaded);
        // Для списка характеристик 'specs' не делаем recursive merge, сохраняем выбор пользователя
        if (array_key_exists('specs', $loaded)) {
            $merged['specs'] = $loaded['specs'];
        }
        if (array_key_exists('allowed_ips', $loaded)) {
            $merged['allowed_ips'] = is_array($loaded['allowed_ips']) ? $loaded['allowed_ips'] : [];
        }

        $token = trim((string)($merged['auth_token'] ?? ''));
        if ($token === '' || $token === self::DEFAULT_PLACEHOLDER) {
            throw new \RuntimeException(
                'В config.php не задан секретный ключ auth_token (оставлен шаблонный плейсхолдер).'
            );
        }
        if (strlen($token) < self::MIN_TOKEN_LENGTH) {
            throw new \RuntimeException(
                'Ключ auth_token слишком короткий. Используйте минимум ' . self::MIN_TOKEN_LENGTH . ' символов.'
            );
        }

        $merged['auth_token'] = $token;
        $merged['iblock_id'] = (int)($merged['iblock_id'] ?? 0);
        $merged['catalog_group_id'] = max(1, (int)($merged['catalog_group_id'] ?? 1));
        $merged['default_stock_quantity'] = max(1, (int)($merged['default_stock_quantity'] ?? 100));
        $merged['max_auto_specs'] = max(0, (int)($merged['max_auto_specs'] ?? 20));
        $merged['default_section_id'] = (int)($merged['default_section_id'] ?? 0);
        $merged['site_url'] = self::resolveSiteUrl((string)($merged['site_url'] ?? ''));

        return new self($merged);
    }

    public function get(string $key, $default = null)
    {
        return $this->data[$key] ?? $default;
    }

    public function getAuthToken(): string
    {
        return (string)$this->data['auth_token'];
    }

    public function getIblockId(): int
    {
        return (int)$this->data['iblock_id'];
    }

    public function getSiteUrl(): string
    {
        return (string)$this->data['site_url'];
    }

    /**
     * Возвращает карту системных свойств ['article' => '...', 'price' => '...', ...].
     *
     * @return array<string, string>
     */
    public function getFieldMap(): array
    {
        $map = $this->data['field_map'] ?? [];
        return is_array($map) ? $map : [];
    }

    /**
     * Определяет эффективный режим работы с ценами и остатками: 'catalog' или 'properties'.
     */
    public function resolveEffectivePriceMode(): string
    {
        $mode = strtolower(trim((string)($this->data['price_mode'] ?? 'auto')));
        if ($mode === 'catalog' || $mode === 'properties') {
            return $mode;
        }

        $iblockId = $this->getIblockId();
        if (
            $iblockId > 0
            && \Bitrix\Main\Loader::includeModule('catalog')
            && class_exists('\CCatalogSku')
        ) {
            $catalogInfo = \CCatalogSku::GetInfoByIBlock($iblockId);
            if (!empty($catalogInfo)) {
                return 'catalog';
            }
        }

        return 'properties';
    }

    private static function resolveSiteUrl(string $configuredUrl): string
    {
        $trimmed = rtrim(trim($configuredUrl), '/');
        if ($trimmed !== '') {
            return $trimmed;
        }

        $isHttps = (
            (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
            || (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https')
        );
        $scheme = $isHttps ? 'https' : 'http';
        $host = trim((string)($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? ''));

        return $host !== '' ? "{$scheme}://{$host}" : '';
    }
}
