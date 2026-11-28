import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

import {
  initPermissionsMatrix,
  reconcileModuleFlags,
} from '../../templates/superadmin/assets/js/permissions-matrix.js';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

function makeCheckbox(action, checked = false) {
  return {
    checked,
    _row: null,
    getAttribute(name) {
      return name === 'data-sa-perm-action' ? action : null;
    },
    closest(selector) {
      return selector === '[data-sa-perm-row]' ? this._row : null;
    },
  };
}

function makeRow(initial = { view: false, edit: false, delete: false }) {
  const view = makeCheckbox('view', initial.view);
  const edit = makeCheckbox('edit', initial.edit);
  const del = makeCheckbox('delete', initial.delete);
  const row = {
    view,
    edit,
    delete: del,
    querySelectorAll(selector) {
      if (selector === 'input[type="checkbox"][data-sa-perm-action]') {
        return [view, edit, del];
      }
      return [];
    },
  };
  view._row = row;
  edit._row = row;
  del._row = row;
  return row;
}

test('reconcileModuleFlags enforces view <- edit <- delete consistency in both directions', () => {
  // Checking edit ticks view.
  assert.deepEqual(
    reconcileModuleFlags({ view: false, edit: true, delete: false }, 'edit'),
    { view: true, edit: true, delete: false },
  );

  // Checking delete ticks both edit and view.
  assert.deepEqual(
    reconcileModuleFlags({ view: false, edit: false, delete: true }, 'delete'),
    { view: true, edit: true, delete: true },
  );

  // Unchecking view clears both edit and delete.
  assert.deepEqual(
    reconcileModuleFlags({ view: false, edit: true, delete: true }, 'view'),
    { view: false, edit: false, delete: false },
  );

  // Unchecking edit clears delete while preserving view.
  assert.deepEqual(
    reconcileModuleFlags({ view: true, edit: false, delete: true }, 'edit'),
    { view: true, edit: false, delete: false },
  );

  // Unchecking delete preserves view and edit.
  assert.deepEqual(
    reconcileModuleFlags({ view: true, edit: true, delete: false }, 'delete'),
    { view: true, edit: true, delete: false },
  );

  // Checking view leaves edit and delete unchanged.
  assert.deepEqual(
    reconcileModuleFlags({ view: true, edit: false, delete: false }, 'view'),
    { view: true, edit: false, delete: false },
  );
});

test('initPermissionsMatrix keeps row checkboxes synchronized on change events', () => {
  const listeners = new Map();
  const doc = {
    addEventListener(type, fn) {
      listeners.set(type, fn);
    },
  };

  initPermissionsMatrix(doc);
  const onChange = listeners.get('change');
  assert.equal(typeof onChange, 'function');

  const row = makeRow({ view: false, edit: false, delete: false });

  // Tick Delete -> View and Edit become checked.
  row.delete.checked = true;
  onChange({ target: row.delete });
  assert.equal(row.view.checked, true);
  assert.equal(row.edit.checked, true);
  assert.equal(row.delete.checked, true);

  // Untick Edit -> Delete becomes unchecked, View stays checked.
  row.edit.checked = false;
  onChange({ target: row.edit });
  assert.equal(row.view.checked, true);
  assert.equal(row.edit.checked, false);
  assert.equal(row.delete.checked, false);

  // Tick Edit -> View stays checked; then untick View -> Edit clears.
  row.edit.checked = true;
  onChange({ target: row.edit });
  assert.equal(row.view.checked, true);
  row.view.checked = false;
  onChange({ target: row.view });
  assert.equal(row.view.checked, false);
  assert.equal(row.edit.checked, false);
  assert.equal(row.delete.checked, false);
});

test('permissions-matrix.js uses no raw HTML sinks', () => {
  const source = readFileSync(
    resolve(root, 'templates/superadmin/assets/js/permissions-matrix.js'),
    'utf8',
  );
  assert.equal(source.includes('innerHTML'), false);
  assert.equal(source.includes('outerHTML'), false);
  assert.equal(source.includes('insertAdjacentHTML'), false);
});
