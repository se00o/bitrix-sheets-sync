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
  let multiCellSetValueUsed = false;
  let activeSheetName = 'Каталог товаров';
  let activeCellRow = 2;

  function makeSheet(name) {
    const grid = new Map(); // "r:c" -> value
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
        if (typeof r === 'string') {
          return {
            setDataValidation: () => {},
            getRow: () => 1,
            getColumn: () => 1,
            getNumRows: () => 1,
            getNumColumns: () => 1,
            getSheet: () => sheetObj
          };
        }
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
          setNumberFormat: () => rangeObj,
          setDataValidation: () => rangeObj
        };
        return rangeObj;
      }
    };
    sheetsMap.set(name, sheetObj);
    return sheetObj;
  }

  makeSheet('Каталог товаров');

  const spreadsheetObj = {
    getActiveSheet: () => sheetsMap.get(activeSheetName),
    getSheetByName: (n) => sheetsMap.get(n) || null,
    insertSheet: (n) => makeSheet(n),
    toast: (msg, title) => toasts.push({ msg, title })
  };

  let mockApiHandler = (action, payload) => ({ status: 'ok' });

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
      formatDate: () => '06.12.2026 14:00:00'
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
    setMockApi: (fn) => { mockApiHandler = fn; },
    setActiveSheet: (n, r = 2) => { activeSheetName = n; activeCellRow = r; },
    wasMultiCellSetValueUsed: () => multiCellSetValueUsed
  };
}

// --- RUN GAS TESTS ---
const h = createHarness();

// 1. onOpen builds menu with zero HTTP requests
h.sandbox.onOpen();
assert.equal(h.menus.length, 1);
assert.equal(h.menus[0].title, '⚡ Каталог Битрикс');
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
assert.equal(h.fetchLog.length, 1);
assert.equal(h.fetchLog[0].headers['X-Auth-Token'], 'secret_token_abcdef123456');

// 3. pullCatalogFromSite writes dynamic columns & rows via setValues (no setValue bug)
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
        { code: 'POWER', name: 'Мощность, Вт', property_type: 'N', enums: [] }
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
          article: 'M-100',
          name: 'Дрель Makita',
          section: 'Инструмент / Дрели',
          url: 'https://demo-site.example/shop/dreli/drel-makita/',
          active: 'Да',
          price: 8900,
          old_price: 9500,
          in_stock: 12,
          specs: { BRAND: 'Makita', POWER: 650 }
        }
      ]
    };
  }
  return { status: 'ok' };
});

h.sandbox.pullCatalogFromSite();
assert.equal(h.wasMultiCellSetValueUsed(), false, 'setValue must never be called on multi-cell ranges');

const mainSheet = h.sheetsMap.get('Каталог товаров');
const headerRow = mainSheet.getRange(1, 1, 1, 12).getValues()[0];
assert.equal(headerRow[0], 'ID');
assert.equal(headerRow[9], 'Бренд');
assert.equal(headerRow[10], 'Мощность, Вт');
assert.equal(headerRow[11], 'Статус синхронизации');

const dataRow = mainSheet.getRange(2, 1, 1, 12).getValues()[0];
assert.equal(dataRow[0], 200);
assert.equal(dataRow[2], 'Дрель Makita');
assert.equal(dataRow[6], 8900);
assert.equal(dataRow[9], 'Makita');
assert.equal(dataRow[10], 650);

const newSheet = h.sheetsMap.get('➕ Добавление товаров');
assert.ok(newSheet, 'New items sheet must be created');

// 4. publishNewItems creates product and appends it to mainSheet
newSheet.getRange(2, 1, 1, 9).setValues([
  ['B-200', 'Шуруповёрт Bosch', 'Инструмент / Дрели', 'Да', 11200, '', 7, 'Bosch', 500]
]);
h.setMockApi((action, payload) => {
  assert.equal(action, 'create_item');
  assert.equal(payload.name, 'Шуруповёрт Bosch');
  assert.equal(payload.specs.BRAND, 'Bosch');
  return {
    status: 'ok',
    results: [{ status: 'ok', action: 'created', id: 305, url: 'https://demo-site.example/shop/dreli/shurupovert-bosch/' }]
  };
});
h.sandbox.publishNewItems();
assert.equal(mainSheet.getLastRow(), 3, 'New row appended to mainSheet');
assert.equal(mainSheet.getRange(3, 1).getValue(), 305);
assert.equal(mainSheet.getRange(3, 5).getValue(), 'https://demo-site.example/shop/dreli/shurupovert-bosch/');

// 5. enableAutoSync & handleInstalledEdit (single edit vs bulk paste > 10 rows)
h.sandbox.enableAutoSync();
assert.equal(h.triggers.length, 1);

h.fetchLog.length = 0;
h.setMockApi((action, payload) => {
  assert.equal(action, 'update_item');
  assert.equal(payload.id, 200);
  return { status: 'ok', results: [{ status: 'ok', action: 'updated', id: 200 }] };
});
// Edit price cell in row 2
mainSheet.getRange(2, 7).setValue(9100);
h.sandbox.handleInstalledEdit({ range: mainSheet.getRange(2, 7, 1, 1) });
assert.equal(h.fetchLog.length, 1, 'Single cell edit fires 1 update_item call');
assert.equal(h.fetchLog[0].body.price, 9100);

// Bulk paste 15 rows -> must warn via toast instead of 15 HTTP calls
h.fetchLog.length = 0;
h.toasts.length = 0;
h.sandbox.handleInstalledEdit({ range: mainSheet.getRange(2, 7, 15, 1) });
assert.equal(h.fetchLog.length, 0, 'Bulk paste >10 rows must not spam single HTTP calls');
assert.equal(h.toasts.length, 1, 'Bulk paste shows helpful toast notification');

console.log('ALL GAS TESTS PASSED');
