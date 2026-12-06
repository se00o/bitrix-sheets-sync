/**
 * ============================================================================
 * bitrix-sheets-sync — Двусторонняя синхронизация 1С-Битрикс <-> Google Таблицы
 * Версия: 1.0.1
 * Лицензия: MIT
 * ============================================================================
 *
 * ИНСТРУКЦИЯ:
 * 1. Вставьте весь этот код в Расширения -> Apps Script вашей Google Таблицы.
 * 2. Сохраните (Ctrl+S) и обновите страницу с таблицей.
 * 3. Появится меню «⚡ Каталог Битрикс» -> откройте «⚙️ Настройки подключения»
 *    и укажите адрес сайта и секретный токен из вашего config.php.
 */

const DEFAULT_CONFIG = {
  // Можно оставить пустым и задать через меню «⚙️ Настройки подключения»,
  // либо предзаполнить перед вставкой в таблицу:
  API_URL: '',
  AUTH_TOKEN: '',

  MAIN_SHEET: 'Каталог товаров',
  NEW_SHEET: '➕ Добавление товаров',
  TIMEZONE: 'GMT+3',
  BULK_PASTE_THRESHOLD: 10
};

const CORE_HEADERS = [
  'ID',
  'Артикул',
  'Название товара',
  'Раздел каталога',
  'Ссылка на сайте',
  'Активность',
  'Цена',
  'Старая цена',
  'Наличие / Остаток'
];

const NEW_SHEET_HEADERS_PREFIX = [
  'Артикул',
  'Название товара *',
  'Раздел каталога',
  'Активность',
  'Цена',
  'Старая цена',
  'Наличие / Остаток'
];

// ============================================================================
// МЕНЮ И КОНФИГУРАЦИЯ
// ============================================================================

/**
 * Простой триггер: создаёт меню при каждом открытии таблицы.
 * Не выполняет сетевых вызовов, поэтому работает мгновенно.
 */
function onOpen() {
  const ui = SpreadsheetApp.getUi();
  ui.createMenu('⚡ Каталог Битрикс')
    .addItem('⚙️ Настройки подключения и диагностика', 'openSettingsModal')
    .addItem('📥 Загрузить каталог с сайта (Выгрузка / Обновить схему)', 'pullCatalogFromSite')
    .addSeparator()
    .addItem('🚀 Опубликовать новые товары (с листа «➕ Добавление товаров»)', 'publishNewItems')
    .addItem('⚡ Синхронизировать текущую строку', 'syncCurrentRow')
    .addItem('🔄 Синхронизировать весь каталог на сайт (пакетно)', 'syncFullCatalog')
    .addSeparator()
    .addItem('🟢 Включить автосинхронизацию (при правке ячейки)', 'enableAutoSync')
    .addItem('🔴 Поставить автосинхронизацию на паузу', 'disableAutoSync')
    .addSeparator()
    .addItem('🙈 Скрыть / Показать товар на сайте (Активность)', 'toggleSelectedProductActive')
    .addItem('🗑️ Удалить выбранный товар с сайта навсегда', 'deleteSelectedProduct')
    .addSeparator()
    .addItem('📖 Справка по работе с таблицей', 'showHelpModal')
    .addToUi();
}

/**
 * Возвращает эффективную конфигурацию (DocumentProperties перекрывают DEFAULT_CONFIG).
 */
function getRuntimeConfig() {
  const props = PropertiesService.getDocumentProperties();
  const savedUrl = props.getProperty('API_URL');
  const savedToken = props.getProperty('AUTH_TOKEN');

  return {
    API_URL: normalizeApiUrl(savedUrl !== null && savedUrl !== '' ? savedUrl : DEFAULT_CONFIG.API_URL),
    AUTH_TOKEN: String(savedToken !== null && savedToken !== '' ? savedToken : DEFAULT_CONFIG.AUTH_TOKEN).trim(),
    MAIN_SHEET: DEFAULT_CONFIG.MAIN_SHEET,
    NEW_SHEET: DEFAULT_CONFIG.NEW_SHEET,
    TIMEZONE: DEFAULT_CONFIG.TIMEZONE
  };
}

/**
 * Превращает адрес вида https://site.ru в https://site.ru/local/api/sheets-sync/index.php.
 */
function normalizeApiUrl(rawUrl) {
  let url = String(rawUrl || '').trim();
  if (!url) return '';
  if (!/^https?:\/\//i.test(url)) {
    url = 'https://' + url;
  }
  url = url.replace(/\/+$/, '');
  if (!/\.php(\?.*)?$/i.test(url) && url.indexOf('/local/api/sheets-sync') === -1) {
    url += '/local/api/sheets-sync/index.php';
  } else if (/\/local\/api\/sheets-sync$/i.test(url)) {
    url += '/index.php';
  }
  return url;
}

function saveSchema(schema) {
  PropertiesService.getDocumentProperties().setProperty('SCHEMA_JSON', JSON.stringify(schema));
}

function getSavedSchema() {
  const raw = PropertiesService.getDocumentProperties().getProperty('SCHEMA_JSON');
  if (!raw) {
    return {
      sections: [],
      stock_options: ['В наличии', 'Нет в наличии', 'Под заказ'],
      spec_columns: []
    };
  }
  try {
    return JSON.parse(raw);
  } catch (e) {
    return {
      sections: [],
      stock_options: ['В наличии', 'Нет в наличии', 'Под заказ'],
      spec_columns: []
    };
  }
}

/**
 * Единый HTTP-клиент к вебхуку 1С-Битрикс.
 * Передаёт токен в заголовке X-Auth-Token и в JSON-теле (_token) для совместимости с CGI/FastCGI.
 */
function apiRequest(action, payloadObj) {
  const cfg = getRuntimeConfig();
  if (!cfg.API_URL || !cfg.AUTH_TOKEN) {
    throw new Error('Не заданы адрес сайта или секретный токен. Откройте «⚡ Каталог Битрикс → ⚙️ Настройки подключения».');
  }

  const body = Object.assign({}, payloadObj || {}, {
    action: action,
    _token: cfg.AUTH_TOKEN
  });

  const options = {
    method: 'post',
    contentType: 'application/json; charset=utf-8',
    headers: {
      'X-Auth-Token': cfg.AUTH_TOKEN
    },
    payload: JSON.stringify(body),
    muteHttpExceptions: true
  };

  const response = UrlFetchApp.fetch(cfg.API_URL, options);
  const httpCode = response.getResponseCode();
  const rawText = response.getContentText();

  let json;
  try {
    json = JSON.parse(rawText);
  } catch (e) {
    throw new Error('Сервер вернул не JSON (HTTP ' + httpCode + '). Проверьте адрес скрипта и настройки WAF/кеша.');
  }

  if (httpCode >= 400 || json.status === 'error') {
    const errMsg = (json && json.message)
      || (json && json.results && json.results[0] && json.results[0].message)
      || ('Ошибка HTTP ' + httpCode);
    throw new Error(errMsg);
  }

  return json;
}

/**
 * Безопасно нормализует значение ячейки перед отправкой в JSON (защищает от Date -> ISO UTC).
 */
function normalizeCellValue(val, timezone) {
  if (val === undefined || val === null) return '';
  if (Object.prototype.toString.call(val) === '[object Date]') {
    return Utilities.formatDate(val, timezone || DEFAULT_CONFIG.TIMEZONE, 'dd.MM.yyyy');
  }
  return val;
}

// ============================================================================
// МОДАЛЬНОЕ ОКНО НАСТРОЕК И ДИАГНОСТИКИ
// ============================================================================

function openSettingsModal() {
  const cfg = getRuntimeConfig();
  const isAuto = PropertiesService.getDocumentProperties().getProperty('AUTOSYNC') !== 'DISABLED';

  const html = HtmlService.createHtmlOutput(`
    <style>
      body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; padding: 16px; color: #0f172a; font-size: 13px; margin: 0; }
      h3 { margin: 0 0 12px; font-size: 16px; color: #1e3a8a; }
      label { display: block; font-weight: 600; margin-bottom: 4px; margin-top: 10px; color: #334155; }
      input { width: 100%; box-sizing: border-box; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 6px; font-size: 13px; }
      input:focus { outline: none; border-color: #2563eb; box-shadow: 0 0 0 2px rgba(37,99,235,0.15); }
      .hint { font-size: 11px; color: #64748b; margin-top: 3px; }
      .actions { margin-top: 16px; display: flex; gap: 8px; }
      button { background: #1e40af; color: #fff; border: none; padding: 9px 16px; border-radius: 6px; font-weight: 600; cursor: pointer; font-size: 13px; }
      button:hover { background: #1d4ed8; }
      button:disabled { opacity: 0.6; cursor: not-allowed; }
      .status { margin-top: 14px; padding: 10px 12px; border-radius: 6px; font-size: 12px; line-height: 1.45; display: none; }
      .status.ok { display: block; background: #ecfdf5; border: 1px solid #a7f3d0; color: #065f46; }
      .status.warn { display: block; background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
      .status.err { display: block; background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; }
      table { width: 100%; border-collapse: collapse; margin-top: 8px; font-size: 11px; }
      th, td { border: 1px solid #fde68a; padding: 4px 6px; text-align: left; }
      th { background: #fef3c7; }
    </style>
    <h3>⚙️ Настройки подключения к 1С-Битрикс</h3>
    <div>Автосинхронизация: <b>${isAuto ? '🟢 Включена' : '🔴 На паузе'}</b></div>

    <label for="apiUrl">Адрес сайта или путь к index.php</label>
    <input id="apiUrl" type="text" placeholder="https://your-site.ru" value="${escapeHtml(cfg.API_URL)}">
    <div class="hint">Можно ввести просто <code>https://your-site.ru</code> — путь <code>/local/api/sheets-sync/index.php</code> подставится сам.</div>

    <label for="authToken">Секретный токен (auth_token из config.php)</label>
    <input id="authToken" type="text" placeholder="Минимум 16 символов" value="${escapeHtml(cfg.AUTH_TOKEN)}">

    <div class="actions">
      <button id="btnSave" onclick="submitSettings()">Сохранить и проверить связь</button>
    </div>

    <div id="resultBox" class="status"></div>

    <script>
      function escHtml(s) {
        return String(s || '')
          .replace(/&/g, '&amp;')
          .replace(/</g, '&lt;')
          .replace(/>/g, '&gt;')
          .replace(/"/g, '&quot;');
      }
      function submitSettings() {
        var btn = document.getElementById('btnSave');
        var box = document.getElementById('resultBox');
        btn.disabled = true;
        btn.textContent = 'Проверка связи...';
        box.className = 'status';
        box.style.display = 'none';

        google.script.run
          .withSuccessHandler(function(res) {
            btn.disabled = false;
            btn.textContent = 'Сохранить и проверить связь';
            if (!res.ok) {
              box.className = 'status err';
              box.innerHTML = '<b>Ошибка:</b> ' + escHtml(res.message);
              return;
            }
            if (res.needs_iblock_setup) {
              box.className = 'status warn';
              var rows = (res.available_iblocks || []).map(function(ib) {
                return '<tr><td><b>' + escHtml(ib.id) + '</b></td><td>' + escHtml(ib.name) + '</td><td>' + escHtml(ib.code || '') + '</td><td>' + escHtml(ib.elements_count) + '</td></tr>';
              }).join('');
              box.innerHTML = '<b>Связь есть!</b> ' + escHtml(res.message) +
                (rows ? '<table><tr><th>ID</th><th>Название ИБ</th><th>Код</th><th>Элементов</th></tr>' + rows + '</table>' : '');
              return;
            }
            box.className = 'status ok';
            box.innerHTML = '<b>✓ Успешно!</b> ' + escHtml(res.message) +
              '<br>Разделов: ' + escHtml(res.sections_count) + ' | Товаров: ' + escHtml(res.elements_count) +
              '<br><br>Теперь закройте окно и нажмите <b>«📥 Загрузить каталог с сайта»</b>.';
          })
          .withFailureHandler(function(err) {
            btn.disabled = false;
            btn.textContent = 'Сохранить и проверить связь';
            box.className = 'status err';
            box.innerHTML = '<b>Сбой:</b> ' + escHtml(err.message);
          })
          .saveAndTestConnection(
            document.getElementById('apiUrl').value,
            document.getElementById('authToken').value
          );
      }
    </script>
  `).setWidth(520).setHeight(430);

  SpreadsheetApp.getUi().showModalDialog(html, 'Подключение к 1С-Битрикс');
}

function escapeHtml(text) {
  return String(text || '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

/**
 * Вызывается из HTML-модалки: сохраняет настройки в DocumentProperties и делает ping.
 */
function saveAndTestConnection(rawUrl, rawToken) {
  const url = normalizeApiUrl(rawUrl);
  const token = String(rawToken || '').trim();

  if (!url) {
    return { ok: false, message: 'Укажите адрес сайта.' };
  }
  if (token.length < 16) {
    return { ok: false, message: 'Токен должен содержать минимум 16 символов.' };
  }

  const props = PropertiesService.getDocumentProperties();
  props.setProperty('API_URL', url);
  props.setProperty('AUTH_TOKEN', token);

  try {
    const res = apiRequest('ping', {});
    return {
      ok: true,
      message: res.message || 'Подключение установлено',
      needs_iblock_setup: Boolean(res.needs_iblock_setup),
      available_iblocks: res.available_iblocks || [],
      sections_count: res.sections_count || 0,
      elements_count: res.elements_count || 0
    };
  } catch (e) {
    return { ok: false, message: e.message };
  }
}

// ============================================================================
// ПЕРВИЧНАЯ ЗАГРУЗКА КАТАЛОГА И НАСТРОЙКА СТРУКТУРЫ ЛИСТОВ
// ============================================================================

/**
 * Загружает схему разделов/свойств и весь каталог с сайта в Google Таблицу.
 */
function pullCatalogFromSite() {
  const ss = SpreadsheetApp.getActiveSpreadsheet();
  const cfg = getRuntimeConfig();

  ss.toast('Запрашиваем схему каталога и характеристики...', '⚡ Каталог Битрикс', 10);
  const schema = apiRequest('get_schema', {});
  saveSchema(schema);

  let mainSheet = ss.getSheetByName(cfg.MAIN_SHEET);
  if (!mainSheet) {
    mainSheet = ss.insertSheet(cfg.MAIN_SHEET);
  }

  const specCols = schema.spec_columns || [];
  const headers = CORE_HEADERS.concat(specCols.map(function(s) { return s.name; })).concat(['Статус синхронизации']);
  const totalCols = headers.length;
  const statusCol = totalCols;

  // Загружаем товары постранично
  let allItems = [];
  let page = 1;
  let totalPages = 1;
  do {
    ss.toast('Загрузка товаров: страница ' + page + ' из ' + totalPages + '...', '⚡ Каталог Битрикс', 10);
    const res = apiRequest('pull_catalog', { page: page, limit: 200 });
    totalPages = res.total_pages || 1;
    if (res.items && res.items.length) {
      allItems = allItems.concat(res.items);
    }
    page++;
  } while (page <= totalPages);

  // Очищаем лист, старые форматы и старые выпадающие списки
  mainSheet.clearContents();
  mainSheet.clearFormats();
  const maxR = Math.max(mainSheet.getMaxRows ? mainSheet.getMaxRows() : 100, 2);
  const maxC = Math.max(mainSheet.getMaxColumns ? mainSheet.getMaxColumns() : totalCols, totalCols);
  mainSheet.getRange(1, 1, maxR, maxC).clearDataValidations();

  mainSheet.getRange(1, 1, 1, totalCols).setValues([headers]);

  const targetDataRows = Math.max(allItems.length + 50, 100);
  // Задаём текстовый формат '@' ДО записи значений, чтобы Google Sheets не съедал
  // ведущие нули артикулов ('00125' -> 125) и не превращал '10-05' в дату
  mainSheet.getRange(2, 2, targetDataRows, 1).setNumberFormat('@');
  for (let i = 0; i < specCols.length; i++) {
    if (specCols[i].property_type === 'S') {
      mainSheet.getRange(2, 10 + i, targetDataRows, 1).setNumberFormat('@');
    }
  }

  const nowStr = Utilities.formatDate(new Date(), cfg.TIMEZONE, 'dd.MM.yyyy HH:mm:ss');
  const rows = allItems.map(function(item) {
    const row = [
      item.id,
      item.article || '',
      item.name || '',
      item.section || '',
      item.url || '',
      item.active || 'Да',
      item.price === '' ? '' : item.price,
      item.old_price === '' ? '' : item.old_price,
      item.in_stock === undefined || item.in_stock === null ? '' : item.in_stock
    ];
    for (let i = 0; i < specCols.length; i++) {
      const code = specCols[i].code;
      row.push((item.specs && item.specs[code] !== undefined) ? item.specs[code] : '');
    }
    row.push('✓ Загружен (' + nowStr + ')');
    return row;
  });

  if (rows.length > 0) {
    const chunkSize = 200;
    for (let start = 0; start < rows.length; start += chunkSize) {
      const chunk = rows.slice(start, start + chunkSize);
      mainSheet.getRange(2 + start, 1, chunk.length, totalCols).setValues(chunk);
    }
  }

  formatMainSheet(mainSheet, schema, targetDataRows);
  setupNewItemsSheetInternal(ss, schema);

  // Активируем основной лист и удаляем пустой дефолтный Лист1 / Sheet1
  ss.setActiveSheet(mainSheet);
  removeEmptyDefaultSheet(ss, [cfg.MAIN_SHEET, cfg.NEW_SHEET]);

  ss.toast('Загружено товаров: ' + rows.length + ' шт.', '✓ Готово', 5);
  SpreadsheetApp.getUi().alert(
    'Каталог загружен!',
    'Инфоблок: «' + schema.iblock_name + '»\n' +
    'Режим цен: ' + (schema.price_mode === 'catalog' ? 'Торговый каталог' : 'Свойства инфоблока') + '\n' +
    'Выгружено товаров: ' + rows.length + ' шт.\n' +
    'Подключено характеристик: ' + specCols.length + ' шт.\n\n' +
    'Также подготовлен лист «' + cfg.NEW_SHEET + '» для удобного добавления новых карточек.',
    SpreadsheetApp.getUi().ButtonSet.OK
  );
}

function removeEmptyDefaultSheet(ss, keepNames) {
  if (!ss.getSheets || !ss.deleteSheet) return;
  const allSheets = ss.getSheets();
  if (allSheets.length <= 1) return;
  const defaultNames = ['Лист1', 'Sheet1'];
  for (let i = 0; i < allSheets.length; i++) {
    const sh = allSheets[i];
    const name = sh.getName();
    if (defaultNames.indexOf(name) !== -1 && keepNames.indexOf(name) === -1 && sh.getLastRow() === 0) {
      ss.deleteSheet(sh);
      break;
    }
  }
}

function formatMainSheet(sheet, schema, validationRows) {
  const specCols = schema.spec_columns || [];
  const totalCols = CORE_HEADERS.length + specCols.length + 1;
  const statusCol = totalCols;

  // Пакетное оформление шапки (4 RPC-вызова вместо поколоночного цикла)
  sheet.getRange(1, 1, 1, totalCols)
    .setBackground('#1E40AF')
    .setFontColor('#FFFFFF')
    .setFontWeight('bold')
    .setHorizontalAlignment('center')
    .setVerticalAlignment('middle')
    .setWrap(true);
  // Системные колонки (ID, Ссылка, Статус) — серый сланец
  sheet.getRange(1, 1).setBackground('#334155');
  sheet.getRange(1, 5).setBackground('#334155');
  sheet.getRange(1, statusCol).setBackground('#334155');

  sheet.setRowHeight(1, 34);
  sheet.setFrozenRows(1);

  // Ширина колонок
  sheet.setColumnWidth(1, 75);   // ID
  sheet.setColumnWidth(2, 140);  // Артикул
  sheet.setColumnWidth(3, 320);  // Название
  sheet.setColumnWidth(4, 240);  // Раздел
  sheet.setColumnWidth(5, 220);  // Ссылка
  sheet.setColumnWidth(6, 100);  // Активность
  sheet.setColumnWidth(7, 110);  // Цена
  sheet.setColumnWidth(8, 120);  // Старая цена
  sheet.setColumnWidth(9, 140);  // Наличие / Остаток
  for (let i = 0; i < specCols.length; i++) {
    sheet.setColumnWidth(10 + i, 170);
  }
  sheet.setColumnWidth(statusCol, 220);

  // Формат цен
  sheet.getRange(2, 7, validationRows, 2).setNumberFormat('#,##0.##');

  // Выпадающие списки
  applyCatalogValidations(sheet, schema, 2, validationRows, {
    sectionCol: 4,
    activeCol: 6,
    stockCol: 9,
    specStartCol: 10
  });
}

function setupNewItemsSheetInternal(ss, schema) {
  const cfg = getRuntimeConfig();
  let sheet = ss.getSheetByName(cfg.NEW_SHEET);
  if (!sheet) {
    sheet = ss.insertSheet(cfg.NEW_SHEET);
  }

  const specCols = schema.spec_columns || [];
  const headers = NEW_SHEET_HEADERS_PREFIX
    .concat(specCols.map(function(s) { return s.name; }))
    .concat(['Статус публикации']);
  const totalCols = headers.length;

  const maxR = Math.max(sheet.getMaxRows ? sheet.getMaxRows() : 100, 2);
  const maxC = Math.max(sheet.getMaxColumns ? sheet.getMaxColumns() : totalCols, totalCols);
  sheet.getRange(1, 1, maxR, maxC).clearDataValidations();

  sheet.getRange(1, 1, 1, totalCols).setValues([headers]);
  sheet.getRange(1, 1, 1, totalCols)
    .setBackground('#1E40AF')
    .setFontColor('#FFFFFF')
    .setFontWeight('bold')
    .setHorizontalAlignment('center')
    .setVerticalAlignment('middle')
    .setWrap(true);
  sheet.getRange(1, totalCols).setBackground('#334155');

  sheet.setRowHeight(1, 34);
  sheet.setFrozenRows(1);

  sheet.setColumnWidth(1, 140);
  sheet.setColumnWidth(2, 320);
  sheet.setColumnWidth(3, 240);
  sheet.setColumnWidth(4, 100);
  sheet.setColumnWidth(5, 110);
  sheet.setColumnWidth(6, 120);
  sheet.setColumnWidth(7, 140);
  sheet.setColumnWidth(totalCols, 240);

  // Текстовый формат '@' для артикула и строковых характеристик, формат чисел для цен
  sheet.getRange(2, 1, 100, 1).setNumberFormat('@');
  sheet.getRange(2, 5, 100, 2).setNumberFormat('#,##0.##');
  for (let i = 0; i < specCols.length; i++) {
    if (specCols[i].property_type === 'S') {
      sheet.getRange(2, 8 + i, 100, 1).setNumberFormat('@');
    }
  }

  applyCatalogValidations(sheet, schema, 2, 100, {
    sectionCol: 3,
    activeCol: 4,
    stockCol: 7,
    specStartCol: 8
  });
}

function applyCatalogValidations(sheet, schema, startRow, numRows, cols) {
  if (schema.sections && schema.sections.length > 0 && schema.sections.length <= 500) {
    const ruleSec = SpreadsheetApp.newDataValidation()
      .requireValueInList(schema.sections, true)
      .setAllowInvalid(true)
      .build();
    sheet.getRange(startRow, cols.sectionCol, numRows, 1).setDataValidation(ruleSec);
  }

  const ruleActive = SpreadsheetApp.newDataValidation()
    .requireValueInList(['Да', 'Нет'], true)
    .setAllowInvalid(false)
    .build();
  sheet.getRange(startRow, cols.activeCol, numRows, 1).setDataValidation(ruleActive);

  const stockOpts = (schema.stock_options && schema.stock_options.length)
    ? schema.stock_options
    : ['В наличии', 'Нет в наличии'];
  const ruleStock = SpreadsheetApp.newDataValidation()
    .requireValueInList(stockOpts, true)
    .setAllowInvalid(true) // Разрешает ввод точного числа остатка (например, 15) в режиме Торгового каталога
    .build();
  sheet.getRange(startRow, cols.stockCol, numRows, 1).setDataValidation(ruleStock);

  const specCols = schema.spec_columns || [];
  for (let i = 0; i < specCols.length; i++) {
    const spec = specCols[i];
    if (spec.property_type === 'L' && spec.enums && spec.enums.length > 0 && spec.enums.length <= 500) {
      const ruleEnum = SpreadsheetApp.newDataValidation()
        .requireValueInList(spec.enums, true)
        .setAllowInvalid(true)
        .build();
      sheet.getRange(startRow, cols.specStartCol + i, numRows, 1).setDataValidation(ruleEnum);
    }
  }
}

// ============================================================================
// СИНХРОНИЗАЦИЯ СТРОК И ПУБЛИКАЦИЯ НОВЫХ ТОВАРОВ
// ============================================================================

function buildItemPayloadFromMainRow(rowValues, schema) {
  const cfg = getRuntimeConfig();
  const specCols = schema.spec_columns || [];
  const id = parseInt(rowValues[0], 10);
  const specs = {};

  for (let i = 0; i < specCols.length; i++) {
    const colIdx = 9 + i;
    specs[specCols[i].code] = normalizeCellValue(rowValues[colIdx], cfg.TIMEZONE);
  }

  return {
    id: (!id || isNaN(id)) ? 0 : id,
    article: normalizeCellValue(rowValues[1], cfg.TIMEZONE),
    name: String(normalizeCellValue(rowValues[2], cfg.TIMEZONE)).trim(),
    section: String(normalizeCellValue(rowValues[3], cfg.TIMEZONE)).trim(),
    active: String(normalizeCellValue(rowValues[5], cfg.TIMEZONE) || 'Да').trim(),
    price: normalizeCellValue(rowValues[6], cfg.TIMEZONE),
    old_price: normalizeCellValue(rowValues[7], cfg.TIMEZONE),
    in_stock: normalizeCellValue(rowValues[8], cfg.TIMEZONE),
    specs: specs
  };
}

function syncSingleRow(sheet, row) {
  const cfg = getRuntimeConfig();
  const schema = getSavedSchema();
  const specCols = schema.spec_columns || [];
  const totalCols = CORE_HEADERS.length + specCols.length + 1;
  const statusCol = totalCols;

  const rowValues = sheet.getRange(row, 1, 1, totalCols).getValues()[0];
  const item = buildItemPayloadFromMainRow(rowValues, schema);
  if (item.id <= 0 && !item.name) return;

  const statusCell = sheet.getRange(row, statusCol);
  statusCell.setValue('⏳ Отправка...').setFontColor('#d97706');

  try {
    const action = item.id > 0 ? 'update_item' : 'create_item';
    const res = apiRequest(action, item);
    const itemRes = (res.results && res.results[0]) ? res.results[0] : res;
    const nowStr = Utilities.formatDate(new Date(), cfg.TIMEZONE, 'dd.MM.yyyy HH:mm:ss');

    if (itemRes.status === 'ok') {
      if (itemRes.action === 'created' && itemRes.id) {
        sheet.getRange(row, 1).setValue(itemRes.id);
        if (itemRes.url) sheet.getRange(row, 5).setValue(itemRes.url);
        statusCell.setValue('✓ Создан (' + nowStr + ')').setFontColor('#059669');
      } else {
        statusCell.setValue('✓ Обновлён (' + nowStr + ')').setFontColor('#15803d');
      }
    } else {
      statusCell.setValue('⚠️ ' + (itemRes.message || 'Ошибка')).setFontColor('#dc2626');
    }
  } catch (err) {
    statusCell.setValue('⚠️ ' + err.message).setFontColor('#dc2626');
  }
}

function syncCurrentRow() {
  const cfg = getRuntimeConfig();
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getActiveSheet();
  const row = sheet.getActiveCell().getRow();
  if (row < 2) {
    SpreadsheetApp.getUi().alert('Выделите строку с товаром (начиная со 2-й строки).');
    return;
  }

  if (sheet.getName() === cfg.NEW_SHEET) {
    publishNewItems();
  } else {
    syncSingleRow(sheet, row);
  }
}

function syncFullCatalog() {
  const ss = SpreadsheetApp.getActiveSpreadsheet();
  const cfg = getRuntimeConfig();
  const sheet = ss.getSheetByName(cfg.MAIN_SHEET);
  if (!sheet) {
    SpreadsheetApp.getUi().alert('Лист «' + cfg.MAIN_SHEET + '» не найден. Сначала выполните загрузку каталога.');
    return;
  }

  const lastRow = sheet.getLastRow();
  if (lastRow < 2) return;

  const confirm = SpreadsheetApp.getUi().alert(
    'Массовая синхронизация',
    'Отправить все строки с листа «' + cfg.MAIN_SHEET + '» (' + (lastRow - 1) + ' шт.) на сайт?',
    SpreadsheetApp.getUi().ButtonSet.YES_NO
  );
  if (confirm !== SpreadsheetApp.getUi().Button.YES) return;

  const schema = getSavedSchema();
  const specCols = schema.spec_columns || [];
  const totalCols = CORE_HEADERS.length + specCols.length + 1;
  const statusCol = totalCols;

  const data = sheet.getRange(2, 1, lastRow - 1, totalCols).getValues();
  const batchSize = 50;
  let updatedCount = 0;
  let errorCount = 0;
  const nowStr = Utilities.formatDate(new Date(), cfg.TIMEZONE, 'dd.MM.yyyy HH:mm:ss');
  const statusUpdates = data.map(function(r) { return [r[statusCol - 1]]; });

  for (let start = 0; start < data.length; start += batchSize) {
    const chunkRows = data.slice(start, start + batchSize);
    const batchItems = [];
    const rowMap = [];

    for (let j = 0; j < chunkRows.length; j++) {
      const item = buildItemPayloadFromMainRow(chunkRows[j], schema);
      if (item.id <= 0 && !item.name) continue;
      batchItems.push(item);
      rowMap.push(start + j);
    }

    if (batchItems.length === 0) continue;

    ss.toast('Отправка пакета ' + (start + 1) + '–' + Math.min(start + batchSize, data.length) + '...', '⚡ Каталог Битрикс', 10);
    const res = apiRequest('bulk_update', { items: batchItems });
    const results = res.results || [];

    for (let k = 0; k < results.length; k++) {
      const rItem = results[k];
      const idx = rowMap[k];
      if (rItem.status === 'ok') {
        if (rItem.action === 'created' && rItem.id) {
          sheet.getRange(2 + idx, 1).setValue(rItem.id);
          if (rItem.url) sheet.getRange(2 + idx, 5).setValue(rItem.url);
        }
        statusUpdates[idx] = ['✓ Обновлён (' + nowStr + ')'];
        updatedCount++;
      } else {
        statusUpdates[idx] = ['⚠️ ' + (rItem.message || 'Ошибка')];
        errorCount++;
      }
    }
  }

  sheet.getRange(2, statusCol, statusUpdates.length, 1).setValues(statusUpdates);
  SpreadsheetApp.getUi().alert(
    'Синхронизация завершена',
    'Успешно обновлено/создано: ' + updatedCount + '\nОшибок: ' + errorCount,
    SpreadsheetApp.getUi().ButtonSet.OK
  );
}

function publishNewItems() {
  const ss = SpreadsheetApp.getActiveSpreadsheet();
  const cfg = getRuntimeConfig();
  const newSheet = ss.getSheetByName(cfg.NEW_SHEET);
  const mainSheet = ss.getSheetByName(cfg.MAIN_SHEET);

  if (!newSheet || !mainSheet) {
    SpreadsheetApp.getUi().alert('Сначала выполните «📥 Загрузить каталог с сайта», чтобы инициализировать листы.');
    return;
  }

  const lastRow = newSheet.getLastRow();
  if (lastRow < 2) {
    SpreadsheetApp.getUi().alert('На листе «' + cfg.NEW_SHEET + '» нет заполненных строк.');
    return;
  }

  const schema = getSavedSchema();
  const specCols = schema.spec_columns || [];
  const newTotalCols = NEW_SHEET_HEADERS_PREFIX.length + specCols.length + 1;
  const newStatusCol = newTotalCols;
  const mainTotalCols = CORE_HEADERS.length + specCols.length + 1;

  const rowsData = newSheet.getRange(2, 1, lastRow - 1, newTotalCols).getValues();
  const nowStr = Utilities.formatDate(new Date(), cfg.TIMEZONE, 'dd.MM.yyyy HH:mm:ss');
  let createdCount = 0;

  const defStock = (schema.stock_options && schema.stock_options[0]) ? schema.stock_options[0] : 'В наличии';
  for (let i = 0; i < rowsData.length; i++) {
    const row = rowsData[i];
    const name = String(normalizeCellValue(row[1], cfg.TIMEZONE)).trim();
    const status = String(row[newStatusCol - 1] || '');
    const targetRow = i + 2;

    if (!name || status.indexOf('✓ Создан') !== -1) continue;

    const specs = {};
    for (let s = 0; s < specCols.length; s++) {
      specs[specCols[s].code] = normalizeCellValue(row[7 + s], cfg.TIMEZONE);
    }

    const rawStock = normalizeCellValue(row[6], cfg.TIMEZONE);
    const payload = {
      article: normalizeCellValue(row[0], cfg.TIMEZONE),
      name: name,
      section: String(normalizeCellValue(row[2], cfg.TIMEZONE)).trim(),
      active: String(normalizeCellValue(row[3], cfg.TIMEZONE) || 'Да').trim(),
      price: normalizeCellValue(row[4], cfg.TIMEZONE),
      old_price: normalizeCellValue(row[5], cfg.TIMEZONE),
      in_stock: (rawStock === '' ? defStock : rawStock),
      specs: specs
    };

    try {
      const res = apiRequest('create_item', payload);
      const itemRes = (res.results && res.results[0]) ? res.results[0] : res;

      if (itemRes.status === 'ok' && itemRes.id) {
        newSheet.getRange(targetRow, newStatusCol)
          .setValue('✓ Создан (ID: ' + itemRes.id + ')')
          .setFontColor('#059669')
          .setFontWeight('bold');

        const mainRow = [
          itemRes.id,
          payload.article,
          payload.name,
          payload.section,
          itemRes.url || '',
          payload.active,
          payload.price,
          payload.old_price,
          payload.in_stock
        ];
        for (let s = 0; s < specCols.length; s++) {
          mainRow.push(specs[specCols[s].code]);
        }
        mainRow.push('✓ Создан (' + nowStr + ')');

        const appendRow = mainSheet.getLastRow() + 1;
        mainSheet.getRange(appendRow, 2).setNumberFormat('@');
        mainSheet.getRange(appendRow, 1, 1, mainTotalCols).setValues([mainRow]);
        createdCount++;
      } else {
        newSheet.getRange(targetRow, newStatusCol)
          .setValue('⚠️ ' + (itemRes.message || 'Ошибка'))
          .setFontColor('#dc2626');
      }
    } catch (e) {
      newSheet.getRange(targetRow, newStatusCol)
        .setValue('⚠️ ' + e.message)
        .setFontColor('#dc2626');
    }
  }

  SpreadsheetApp.getUi().alert(
    'Публикация завершена',
    'Создано новых товаров на сайте: ' + createdCount + ' шт.\nНовые карточки перенесены на основной лист с присвоенными ID и ЧПУ-ссылками.',
    SpreadsheetApp.getUi().ButtonSet.OK
  );
}

// ============================================================================
// АВТОСИНХРОНИЗАЦИЯ (УСТАНАВЛИВАЕМЫЙ ТРИГГЕР)
// ============================================================================

function enableAutoSync() {
  PropertiesService.getDocumentProperties().setProperty('AUTOSYNC', 'ENABLED');

  const triggers = ScriptApp.getProjectTriggers();
  let exists = false;
  for (let i = 0; i < triggers.length; i++) {
    if (triggers[i].getHandlerFunction() === 'handleInstalledEdit') {
      exists = true;
      break;
    }
  }

  if (!exists) {
    ScriptApp.newTrigger('handleInstalledEdit')
      .forSpreadsheet(SpreadsheetApp.getActive())
      .onEdit()
      .create();
  }

  SpreadsheetApp.getUi().alert(
    '🟢 Автосинхронизация ВКЛЮЧЕНА',
    'Теперь любая правка цены, остатка, названия или характеристик на основном листе автоматически отправляется на сайт.',
    SpreadsheetApp.getUi().ButtonSet.OK
  );
}

function disableAutoSync() {
  PropertiesService.getDocumentProperties().setProperty('AUTOSYNC', 'DISABLED');
  SpreadsheetApp.getUi().alert(
    '🔴 Автосинхронизация на ПАУЗЕ',
    'Правки больше не улетают на сайт автоматически. Для отправки используйте пункты ручной или массовой синхронизации в меню.',
    SpreadsheetApp.getUi().ButtonSet.OK
  );
}

function handleInstalledEdit(e) {
  if (!e || !e.range) return;
  if (PropertiesService.getDocumentProperties().getProperty('AUTOSYNC') === 'DISABLED') return;

  const cfg = getRuntimeConfig();
  const sheet = e.range.getSheet();
  if (sheet.getName() !== cfg.MAIN_SHEET) return;

  const row = e.range.getRow();
  if (row < 2) return;

  const schema = getSavedSchema();
  const totalCols = CORE_HEADERS.length + (schema.spec_columns ? schema.spec_columns.length : 0) + 1;
  const statusCol = totalCols;

  // Игнорируем редактирование системных колонок ID, Ссылка и Статус
  const col = e.range.getColumn();
  if (e.range.getNumColumns() === 1 && (col === 1 || col === 5 || col === statusCol)) return;

  // Защита от массовой вставки из Excel/прайса поставщика
  if (e.range.getNumRows() > DEFAULT_CONFIG.BULK_PASTE_THRESHOLD) {
    SpreadsheetApp.getActiveSpreadsheet().toast(
      'Изменено более ' + DEFAULT_CONFIG.BULK_PASTE_THRESHOLD + ' строк разом. Нажмите «🔄 Синхронизировать весь каталог» в меню.',
      'Массовая вставка',
      8
    );
    return;
  }

  const numRows = e.range.getNumRows();
  for (let r = row; r < row + numRows; r++) {
    syncSingleRow(sheet, r);
  }
}

// ============================================================================
// УПРАВЛЕНИЕ АКТИВНОСТЬЮ И УДАЛЕНИЕ ТОВАРОВ
// ============================================================================

function toggleSelectedProductActive() {
  const cfg = getRuntimeConfig();
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getActiveSheet();
  if (sheet.getName() !== cfg.MAIN_SHEET) {
    SpreadsheetApp.getUi().alert('Перейдите на лист «' + cfg.MAIN_SHEET + '» и выделите нужный товар.');
    return;
  }

  const row = sheet.getActiveCell().getRow();
  if (row < 2) return;

  const id = parseInt(sheet.getRange(row, 1).getValue(), 10);
  const name = sheet.getRange(row, 3).getValue();
  const currentActive = String(sheet.getRange(row, 6).getValue()).trim();

  if (!id || isNaN(id)) {
    SpreadsheetApp.getUi().alert('У этой строки ещё нет ID сайта.');
    return;
  }

  const nextActive = (currentActive.toLowerCase() === 'нет' || currentActive.toLowerCase() === 'n') ? true : false;
  const schema = getSavedSchema();
  const statusCol = CORE_HEADERS.length + (schema.spec_columns ? schema.spec_columns.length : 0) + 1;

  try {
    const res = apiRequest('toggle_active', { id: id, active: nextActive });
    const itemRes = (res.results && res.results[0]) ? res.results[0] : res;
    if (itemRes.status === 'ok') {
      sheet.getRange(row, 6).setValue(nextActive ? 'Да' : 'Нет');
      sheet.getRange(row, statusCol)
        .setValue(nextActive ? '✓ Включён на сайте' : '🙈 Скрыт на сайте')
        .setFontColor(nextActive ? '#15803d' : '#64748b');
      SpreadsheetApp.getActiveSpreadsheet().toast('«' + name + '» — ' + (nextActive ? 'показан' : 'скрыт'), 'Статус обновлён', 4);
    }
  } catch (e) {
    SpreadsheetApp.getUi().alert('Ошибка: ' + e.message);
  }
}

function deleteSelectedProduct() {
  const cfg = getRuntimeConfig();
  const sheet = SpreadsheetApp.getActiveSpreadsheet().getActiveSheet();
  const row = sheet.getActiveCell().getRow();
  if (row < 2) {
    SpreadsheetApp.getUi().alert('Выделите строку с товаром, который хотите удалить.');
    return;
  }

  const schema = getSavedSchema();
  const specCount = schema.spec_columns ? schema.spec_columns.length : 0;
  let id = 0;
  let name = '';
  let statusCol = 0;

  if (sheet.getName() === cfg.MAIN_SHEET) {
    id = parseInt(sheet.getRange(row, 1).getValue(), 10);
    name = sheet.getRange(row, 3).getValue();
    statusCol = CORE_HEADERS.length + specCount + 1;
  } else if (sheet.getName() === cfg.NEW_SHEET) {
    name = sheet.getRange(row, 2).getValue();
    statusCol = NEW_SHEET_HEADERS_PREFIX.length + specCount + 1;
    const match = String(sheet.getRange(row, statusCol).getValue()).match(/ID:\s*(\d+)/);
    if (match) id = parseInt(match[1], 10);
  }

  if (!id || isNaN(id)) {
    SpreadsheetApp.getUi().alert('У этой строки нет ID на сайте. Можете просто удалить строку в таблице.');
    return;
  }

  const confirm = SpreadsheetApp.getUi().alert(
    'Подтверждение удаления',
    'НАВСЕГДА удалить с сайта товар «' + name + '» (ID: ' + id + ')?\n\nЕсли нужно временно убрать товар с витрины, лучше используйте «🙈 Скрыть / Показать товар».',
    SpreadsheetApp.getUi().ButtonSet.YES_NO
  );
  if (confirm !== SpreadsheetApp.getUi().Button.YES) return;

  try {
    const res = apiRequest('delete_item', { id: id });
    const itemRes = (res.results && res.results[0]) ? res.results[0] : res;
    if (itemRes.status === 'ok') {
      sheet.getRange(row, statusCol).setValue('🗑️ Удалён с сайта').setFontColor('#dc2626');
      const delRow = SpreadsheetApp.getUi().alert(
        'Удалено с сайта!',
        'Удалить эту строку также и из Google Таблицы?',
        SpreadsheetApp.getUi().ButtonSet.YES_NO
      );
      if (delRow === SpreadsheetApp.getUi().Button.YES) {
        sheet.deleteRow(row);
      }
    }
  } catch (e) {
    SpreadsheetApp.getUi().alert('Ошибка удаления: ' + e.message);
  }
}

// ============================================================================
// СПРАВКА
// ============================================================================

function showHelpModal() {
  const html = HtmlService.createHtmlOutput(`
    <div style="font-family: -apple-system, sans-serif; font-size: 13px; line-height: 1.55; padding: 14px; color: #1e293b;">
      <h3 style="margin-top: 0; color: #1e40af;">⚡ Памятка по работе с каталогом</h3>
      <ul style="padding-left: 18px;">
        <li><b>Первичная выгрузка:</b> нажмите <i>«📥 Загрузить каталог с сайта»</i> — таблица сама создаст колонки под все характеристики и загрузит товары.</li>
        <li><b>Обновление цен и остатков:</b> при включённой автосинхронизации (🟢) изменения улетают на сайт сразу при нажатии Enter. При вставке 10+ строк из прайса используйте <i>«🔄 Синхронизировать весь каталог»</i>.</li>
        <li><b>Новые товары:</b> добавляйте их на листе <i>«➕ Добавление товаров»</i>, затем жмите <i>«🚀 Опубликовать новые товары»</i>. Сайт сам создаст ЧПУ-ссылку и присвоит ID.</li>
        <li><b>Защита от случайностей:</b> столбцы <b>ID</b> и <b>Ссылка</b> менять не нужно. Для скрытия товара без удаления используйте <i>«🙈 Скрыть / Показать»</i> или статус Активность = <i>Нет</i>.</li>
      </ul>
    </div>
  `).setWidth(500).setHeight(320);
  SpreadsheetApp.getUi().showModalDialog(html, 'Справка: bitrix-sheets-sync');
}
