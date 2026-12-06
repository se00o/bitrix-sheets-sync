# 🔌 JSON API Reference

Эндпоинт принимает `GET` (для `ping`) и `POST` (`Content-Type: application/json; charset=utf-8`).  
Токен авторизации передаётся в HTTP-заголовке `X-Auth-Token` и/или в поле `_token` JSON-тела (или `token` в query-параметре).

Базовый URL: `https://your-site.ru/local/api/sheets-sync/index.php`

---

## 1. `ping` — Проверка связи и диагностика

```bash
curl -X POST https://your-site.ru/local/api/sheets-sync/index.php \
  -H "Content-Type: application/json" \
  -H "X-Auth-Token: YOUR_SECRET_TOKEN" \
  -d '{"action":"ping"}'
```

**Ответ (когда `iblock_id` настроен):**
```json
{
  "status": "ok",
  "module_version": "1.0.0",
  "server_time": "06.12.2026 14:00:00",
  "php_version": "8.2.36",
  "site_url": "https://your-site.ru",
  "iblock_id": 5,
  "price_mode": "catalog",
  "needs_iblock_setup": false,
  "iblock_name": "Каталог товаров",
  "sections_count": 18,
  "elements_count": 720,
  "message": "Подключено к «Каталог товаров» (ID: 5, режим: Торговый каталог)"
}
```

Если `iblock_id` равен `0`, возвращается `"needs_iblock_setup": true` и массив `"available_iblocks"` со всеми инфоблоками сайта.

---

## 2. `get_schema` — Схема разделов и характеристик

Возвращает дерево разделов (в формате `Категория / Подкатегория`), варианты наличия и список динамических колонок-характеристик.

```json
{"action": "get_schema"}
```

**Ответ:**
```json
{
  "status": "ok",
  "iblock_id": 5,
  "iblock_name": "Каталог товаров",
  "price_mode": "catalog",
  "currency": "RUB",
  "sections": [
    "Электроинструмент",
    "Электроинструмент / Перфораторы"
  ],
  "stock_options": ["В наличии", "Нет в наличии"],
  "spec_columns": [
    {
      "code": "BRAND",
      "name": "Бренд",
      "property_type": "L",
      "multiple": false,
      "enums": ["Bosch", "Makita", "DeWalt"]
    },
    {
      "code": "WEIGHT",
      "name": "Вес, кг",
      "property_type": "N",
      "multiple": false,
      "enums": []
    }
  ]
}
```

---

## 3. `pull_catalog` — Пагинированная выгрузка каталога

```json
{
  "action": "pull_catalog",
  "page": 1,
  "limit": 200,
  "active_only": false
}
```

Возвращает `total_items`, `total_pages` и массив `items` с полями `id`, `article`, `name`, `section`, `url`, `active`, `price`, `old_price`, `in_stock`, `specs`.

---

## 4. `create_item` — Создание нового товара

```json
{
  "action": "create_item",
  "article": "HR2470",
  "name": "Перфоратор Makita HR2470",
  "section": "Электроинструмент / Перфораторы",
  "active": "Да",
  "price": 14990,
  "old_price": 16500,
  "in_stock": 12,
  "specs": {
    "BRAND": "Makita",
    "WEIGHT": 2.9
  }
}
```

Генерирует уникальный символьный код (`CODE`) через `CUtil::translit()`, обновляет фасетный индекс и возвращает `id`, `code` и готовую `url` карточки.

---

## 5. `update_item` — Обновление существующего товара

```json
{
  "action": "update_item",
  "id": 105,
  "price": 15200,
  "in_stock": 8,
  "specs": {
    "WEIGHT": 3.0
  }
}
```

Обновляет только переданные поля. Если передать `id: 0` и непустое `name`, автоматически создаст новую карточку.

---

## 6. `bulk_update` — Пакетное обновление и создание

```json
{
  "action": "bulk_update",
  "items": [
    {"id": 105, "price": 15200, "in_stock": 8},
    {"id": 106, "price": 8900, "in_stock": 0}
  ]
}
```

Кеш инфоблока сбрасывается один раз по окончании пакета.

---

## 7. `toggle_active` — Безопасное скрытие / показ товара

```json
{
  "action": "toggle_active",
  "id": 105,
  "active": false
}
```

Устанавливает `ACTIVE = 'N'` (или `'Y'`) без удаления элемента.

---

## 8. `delete_item` — Полное удаление товара

```json
{
  "action": "delete_item",
  "id": 105
}
```

Вызывает `CIBlockElement::Delete(105)` и сбрасывает кеш каталога.
