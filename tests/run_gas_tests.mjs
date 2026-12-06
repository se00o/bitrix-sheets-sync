import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const codePath = path.resolve(__dirname, '../google-apps-script/Code.gs');
const codeSource = fs.readFileSync(codePath, 'utf8');

function createHarness() {
  const docPropsStore = new Map();
  const sheetsMap = new Map();
  const triggers = [];
  const toasts = [];
  const alerts = [];
  const menus = [];
  const fetchLog = [];
  const opLog = [];
  let multiCellSetValueUsed = false;
  let activeSheetName = 'Лист1';
  let activeCellRow = 2;

  function makeSheet(name) {
    const grid = new Map();
    let maxRow = 0;
    let maxCol = 0;

    function getCell(r, c) {
      return grid.get(`${r}:${c}`) ?? '';
    }
    function setCell(r, c, val) {
      grid.set(`${r}:${c}`, val);
      if (val !== '' && r > maxRow) maxRow = r;
      if (val !== '' && c > maxCol) maxCol = c;
    }

    const sheetObj = {
      getName: () => name,
      getLastRow: () => maxRow,
      getLastColumn: () => maxCol,
      getMaxRows: () => Math.max(maxRow, 100),
      getMaxColumns: () => Math.max(maxCol, 20),
      clearContents: () => { grid.clear(); maxRow = 0; maxCol = 0; },
      clearFormats: () => {},
      setRowHeight: () => sheetObj,
      setFrozenRows: () => sheetObj,
      setColumnWidth: () => sheetObj,
      deleteRow: (r) => {
        const next = new Map();
        for (const [k, v] of grid.entries()) {
          const [rr, cc] = k.split(':').map(Number);
          if (rr < r) next.set(k, v);
          else if (rr > r) next.set(`${rr - 1}:${cc}`, v);
        }
        grid.clear();
        for (const [k, v] of next.entries()) grid.set(k, v);
        if (maxRow >= r) maxRow = Math.max(0, maxRow - 1);
      },
      getActiveCell: () => sheetObj.getRange(activeCellRow, 1),
      getRange(r, c, numRows = 1, numCols = 1) {
        const rangeObj = {
          getRow: () => r,
          getColumn: () => c,
          getNumRows: () => numRows,
          getNumColumns: () => numCols,
          getSheet: () => sheetObj,
          getValue: () => getCell(r, c),
          getValues: () => {
            const out = [];
            for (let i = 0; i < numRows; i++) {
              const rowArr = [];
              for (let j = 0; j < numCols; j++) {
                rowArr.push(getCell(r + i, c + j));
              }
              out.push(rowArr);
            }
            return out;
          },
          setValue: (val) => {
            if (numRows > 1 || numCols > 1) {
              multiCellSetValueUsed = true;
              throw new Error(`FORBIDDEN: setValue called on multi-cell range (${numRows}x${numCols})`);
            }
            setCell(r, c, val);
            return rangeObj;
          },
          setValues: (vals) => {
            opLog.push({ op: 'setValues', sheet: name, r, c, numRows, numCols });
            for (let i = 0; i < vals.length; i++) {
              for (let j = 0; j < vals[i].length; j++) {
                setCell(r + i, c + j, vals[i][j]);
              }
            }
            return rangeObj;
          },
          setBackground: () => rangeObj,
          setFontColor: () => rangeObj,
          setFontWeight: () => rangeObj,
          setHorizontalAlignment: () => rangeObj,
          setVerticalAlignment: () => rangeObj,
          setWrap: () => rangeObj,
          setNumberFormat: (fmt) => {
            opLog.push({ op: 'setNumberFormat', sheet: name, r, c, fmt });
            return rangeObj;
          },
          setDataValidation: () => rangeObj,
          clearDataValidations: () => {
            opLog.push({ op: 'clearDataValidations', sheet: name });
            return rangeObj;
          }
        };
        return rangeObj;
      }
    };
    sheetsMap.set(name, sheetObj);
    return sheetObj;
  }

  // Начинаем с пустого дефолтного листа Лист1 — как в новой Google Таблице
  makeSheet('Лист1');

  const spreadsheetObj = {
    getActiveSheet: () => sheetsMap.get(activeSheetName),
    setActiveSheet: (sh) => { activeSheetName = sh.getName(); },
    getSheetByName: (n) => sheetsMap.get(n) || null,
    getSheets: () => Array.from(sheetsMap.values()),
    deleteSheet: (sh) => { sheetsMap.delete(sh.getName()); },
    insertSheet: (n) => makeSheet(n),
    toast: (msg, title) => toasts.push({ msg, title })
  };

  let mockApiHandler = () => ({ status: 'ok' });

  const sandbox = {
    console,
    Date,
    Math,
    JSON,
    Object,
    Array,
    String,
    Number,
    Boolean,
    RegExp,
    Error,
    parseInt,
    isNaN,
    SpreadsheetApp: {
      getUi: () => ({
        ButtonSet: { YES_NO: 'YES_NO', OK: 'OK' },
        Button: { YES: 'YES', NO: 'NO', OK: 'OK' },
        createMenu: (title) => {
          const items = [];
          const menuBuilder = {
            addItem: (label, fn) => { items.push({ label, fn }); return menuBuilder; },
            addSeparator: () => { items.push({ sep: true }); return menuBuilder; },
            addToUi: () => { menus.push({ title, items }); }
          };
          return menuBuilder;
        },
        alert: (title, body) => {
          alerts.push({ title, body });
          return 'YES';
        },
        showModalDialog: () => {}
      }),
      getActiveSpreadsheet: () => spreadsheetObj,
      getActive: () => spreadsheetObj,
      newDataValidation: () => {
        const b = {
          requireValueInList: () => b,
          setAllowInvalid: () => b,
          build: () => ({})
        };
        return b;
      }
    },
    PropertiesService: {
      getDocumentProperties: () => ({
        getProperty: (k) => (docPropsStore.has(k) ? docPropsStore.get(k) : null),
        setProperty: (k, v) => { docPropsStore.set(k, String(v)); }
      })
    },
    UrlFetchApp: {
      fetch: (url, opts) => {
        const body = opts && opts.payload ? JSON.parse(opts.payload) : {};
        fetchLog.push({ url, headers: opts.headers || {}, body });
        const resp = mockApiHandler(body.action, body);
        return {
          getResponseCode: () => resp.httpCode || 200,
          getContentText: () => JSON.stringify(resp.json || resp)
        };
      }
    },
    HtmlService: {
      createHtmlOutput: (html) => {
        const out = { html, setWidth: () => out, setHeight: () => out };
        return out;
      }
    },
    ScriptApp: {
      getProjectTriggers: () => triggers,
      newTrigger: (fn) => ({
        forSpreadsheet: () => ({
          onEdit: () => ({
            create: () => { triggers.push({ getHandlerFunction: () => fn }); }
          })
        })
      })
    },
    Utilities: {
      formatDate: (d, tz, fmt) => (fmt === 'dd.MM.yyyy' ? '15.05.2026' : '06.12.2026 14:00:00')
    }
  };

  vm.runInNewContext(codeSource, sandbox);

  return {
    sandbox,
    sheetsMap,
    docPropsStore,
    triggers,
    toasts,
    alerts,
    menus,
    fetchLog,
    opLog,
    getActiveSheetName: () => activeSheetName,
    setMockApi: (fn) => { mockApiHandler = fn; },
    setActiveSheet: (n, r = 2) => { activeSheetName = n; activeCellRow = r; },
    wasMultiCellSetValueUsed: () => multiCellSetValueUsed
  };
}

// --- RUN GAS TESTS ---
const h = createHarness();

// 1. onOpen builds menu with zero HTTP calls
h.sandbox.onOpen();
assert.equal(h.menus.length, 1);
assert.equal(h.fetchLog.length, 0);

// 2. saveAndTestConnection normalizes URL & sends ping
h.setMockApi((action, payload) => {
  if (action === 'ping') {
    assert.equal(payload._token, 'secret_token_abcdef123456');
    return { status: 'ok', message: 'Connected', sections_count: 2, elements_count: 1 };
  }
  return { status: 'ok' };
});
const connRes = h.sandbox.saveAndTestConnection('https://demo-site.example', 'secret_token_abcdef123456');
assert.equal(connRes.ok, true);
assert.equal(h.docPropsStore.get('API_URL'), 'https://demo-site.example/local/api/sheets-sync/index.php');

// 3. pullCatalogFromSite:
//    - clears old validations
//    - sets '@' Plain Text format on Article col BEFORE writing rows via setValues
//    - activates 'Каталог товаров' and removes empty default 'Лист1'
h.setMockApi((action) => {
  if (action === 'get_schema') {
    return {
      status: 'ok',
      iblock_id: 5,
      iblock_name: 'Тестовый каталог',
      price_mode: 'catalog',
      sections: ['Инструмент', 'Инструмент / Дрели'],
      stock_options: ['В наличии', 'Нет в наличии'],
      spec_columns: [
        { code: 'BRAND', name: 'Бренд', property_type: 'L', enums: ['Makita', 'Bosch'] },
        { code: 'COUNTRY', name: 'Страна', property_type: 'S', enums: [] }
      ]
    };
  }
  if (action === 'pull_catalog') {
    return {
      status: 'ok',
      page: 1,
      total_pages: 1,
      total_items: 1,
      items: [
        {
          id: 200,
          article: '00125-A',
          name: 'Дрель "Профи" & Ко',
          section: 'Инструмент / Дрели',
          url: 'https://demo-site.example/shop/dreli/drel/',
          active: 'Да',
          price: 8900,
          old_price: 9500,
          in_stock: 12,
          specs: { BRAND: 'Makita', COUNTRY: 'Япония' }
        }
      ]
    };
  }
  return { status: 'ok' };
});

h.sandbox.pullCatalogFromSite();
assert.equal(h.wasMultiCellSetValueUsed(), false, 'setValue must never be called on multi-cell ranges');
assert.equal(h.sheetsMap.has('Лист1'), false, 'Empty default Лист1 must be deleted');
assert.equal(h.getActiveSheetName(), 'Каталог товаров', 'Active sheet must switch to Каталог товаров');

const fmtArtIdx = h.opLog.findIndex((o) => o.op === 'setNumberFormat' && o.sheet === 'Каталог товаров' && o.c === 2 && o.fmt === '@');
const dataWriteIdx = h.opLog.findIndex((o) => o.op === 'setValues' && o.sheet === 'Каталог товаров' && o.r === 2);
assert.ok(fmtArtIdx !== -1 && dataWriteIdx !== -1 && fmtArtIdx < dataWriteIdx, 'Plain text @ format must be applied BEFORE setValues');
assert.ok(h.opLog.some((o) => o.op === 'clearDataValidations' && o.sheet === 'Каталог товаров'), 'Old validations cleared');

const newSheet = h.sheetsMap.get('➕ Добавление товаров');
assert.equal(newSheet.getLastRow(), 1, 'New items sheet must not have 15 dummy pre-filled rows');

// 4. Error message fallback when server returns status=error with message inside results[0]
h.setMockApi(() => ({
  status: 'error',
  results: [{ status: 'error', message: 'Раздел «Ошибка» не найден' }]
}));
assert.throws(
  () => h.sandbox.apiRequest('create_item', { name: 'X' }),
  /Раздел «Ошибка» не найден/
);

// 5. Date object in cell is normalized cleanly instead of ISO UTC timestamp
const normDate = h.sandbox.normalizeCellValue(new Date('2026-05-15T00:00:00Z'), 'GMT+3');
assert.equal(normDate, '15.05.2026');

// 6. publishNewItems creates product with default Active='Да' & default Stock when cells left blank
newSheet.getRange(2, 1, 1, 9).setValues([
  ['00999', 'Шуруповёрт Bosch', 'Инструмент / Дрели', '', 11200, '', '', 'Bosch', 'Германия']
]);
h.setMockApi((action, payload) => {
  assert.equal(action, 'create_item');
  assert.equal(payload.active, 'Да');
  assert.equal(payload.in_stock, 'В наличии');
  assert.equal(payload.article, '00999');
  return {
    status: 'ok',
    results: [{ status: 'ok', action: 'created', id: 305, url: 'https://demo-site.example/shop/dreli/shurupovert-bosch/' }]
  };
});
h.sandbox.publishNewItems();
const mainSheet = h.sheetsMap.get('Каталог товаров');
assert.equal(mainSheet.getLastRow(), 3);
assert.equal(mainSheet.getRange(3, 1).getValue(), 305);

// 7. enableAutoSync & bulk paste protection (> 10 rows)
h.sandbox.enableAutoSync();
assert.equal(h.triggers.length, 1);
h.fetchLog.length = 0;
h.toasts.length = 0;
h.sandbox.handleInstalledEdit({ range: mainSheet.getRange(2, 7, 15, 1) });
assert.equal(h.fetchLog.length, 0);
assert.equal(h.toasts.length, 1);

console.log('ALL GAS TESTS PASSED');
