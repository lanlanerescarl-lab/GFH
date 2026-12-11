// The small member menu (drill down, slice, drill through) and the drill-through drawer.
import { h, uid, trapFocus } from './olap-dom.js';
import { formatValue } from './olap-format.js';

/**
 * A small menu next to a button. Arrow keys move, Enter chooses, Escape closes and gives the focus back.
 * @param {{anchor: HTMLElement, items: Array<{label: string, disabled?: boolean, hint?: string, onSelect: Function}>}} options
 */
export function openMenu({ anchor, items }) {
  const menu = h('div', { class: 'olap-menu', role: 'menu', 'aria-label': 'Actions for this member' });
  const buttons = items.map((item) => h('button', {
    type: 'button', role: 'menuitem', class: 'olap-menuitem', disabled: item.disabled === true, title: item.hint || false,
    onclick: () => { close(); item.onSelect(); },
  }, item.label));
  menu.append(...buttons);
  document.body.append(menu);
  const box = anchor.getBoundingClientRect();
  const maxLeft = Math.max(8, window.scrollX + window.innerWidth - menu.offsetWidth - 8);
  menu.style.left = `${Math.min(Math.max(8, box.left + window.scrollX), maxLeft)}px`;
  menu.style.top = `${box.bottom + window.scrollY + 4}px`;

  const enabled = () => buttons.filter((b) => !b.disabled);
  const move = (step) => {
    const list = enabled();
    if (list.length === 0) return;
    const i = list.indexOf(document.activeElement);
    list[(i + step + list.length) % list.length].focus();
  };
  const onKey = (event) => {
    if (event.key === 'ArrowDown') { event.preventDefault(); move(1); }
    else if (event.key === 'ArrowUp') { event.preventDefault(); move(-1); }
    else if (event.key === 'Home') { event.preventDefault(); enabled()[0]?.focus(); }
    else if (event.key === 'End') { event.preventDefault(); enabled().at(-1)?.focus(); }
    else if (event.key === 'Escape' || event.key === 'Tab') { event.preventDefault(); close(true); }
  };
  const onOutside = (event) => { if (!menu.contains(event.target) && event.target !== anchor) close(false); };
  let closed = false;
  function close(restore = true) {
    if (closed) return;
    closed = true;
    document.removeEventListener('pointerdown', onOutside, true);
    menu.remove();
    if (restore && anchor.isConnected) anchor.focus();
  }
  menu.addEventListener('keydown', onKey);
  document.addEventListener('pointerdown', onOutside, true);
  enabled()[0]?.focus();
  return { close, element: menu };
}

const typeText = (value, type) => {
  if (value === null || value === undefined) return '\u2014';
  if (type === 'currency') return formatValue(value, { format: 'currency', decimals: 2 });
  if (type === 'number') return formatValue(value, { format: 'quantity', decimals: 3 });
  return String(value);
};

/**
 * The drawer of rows behind one cell. fetchPage(page) returns the data of a drill-through response.
 * @param {{title: string, measure: {format: string, decimals: number, label: string}, fetchPage: (page: number) => Promise<object>, opener?: HTMLElement}} options
 */
export function openDrawer({ title, measure, fetchPage, opener = null }) {
  const titleId = uid('olap-drawer-title');
  const body = h('div', { class: 'olap-drawer-body' });
  const footer = h('div', { class: 'olap-drawer-footer' });
  const reconciliation = h('p', { class: 'olap-reconciliation', 'aria-live': 'polite' });
  const closeButton = h('button', { type: 'button', class: 'olap-button olap-button-quiet', 'aria-label': 'Close the list of rows' }, 'Close');
  const panel = h('div', { class: 'olap-drawer', role: 'dialog', 'aria-modal': 'true', 'aria-labelledby': titleId },
    h('div', { class: 'olap-drawer-head' }, h('h2', { id: titleId }, title), closeButton), reconciliation, body, footer);
  const backdrop = h('div', { class: 'olap-backdrop' });
  document.body.append(backdrop, panel);
  const release = trapFocus(panel, close);
  backdrop.addEventListener('click', close);
  closeButton.addEventListener('click', close);
  let page = 1;
  let dead = false;

  function close() {
    if (dead) return;
    dead = true;
    release();
    panel.remove();
    backdrop.remove();
    if (opener && opener.isConnected) opener.focus();
  }

  async function load(n) {
    page = n;
    body.replaceChildren(h('p', { class: 'olap-note', role: 'status' }, 'Loading rows\u2026'));
    footer.replaceChildren();
    try {
      const data = await fetchPage(n);
      if (dead) return;
      const rec = data.reconciliation;
      const total = formatValue(rec.rows_total, measure);
      const cell = formatValue(rec.cell_value, measure);
      reconciliation.className = `olap-reconciliation ${rec.matches ? 'olap-match' : 'olap-mismatch'}`;
      reconciliation.replaceChildren(
        h('span', { class: 'olap-badge', 'aria-hidden': 'true' }, rec.matches ? '\u2713' : '\u26A0'),
        ` ${data.pagination.total_rows.toLocaleString('en-PH')} rows add up to ${total}. The cell shows ${cell}. `,
        h('strong', {}, rec.matches ? 'They match.' : 'They differ.'));
      if (data.rows.length === 0) {
        body.replaceChildren(h('p', { class: 'olap-note' }, 'There are no rows behind this cell.'));
      } else {
        const table = h('table', { class: 'olap-pivot olap-flat' },
          h('caption', { class: 'olap-sr-only' }, `Rows behind ${title}`),
          h('thead', {}, h('tr', {}, data.columns.map((c) => h('th', { scope: 'col' }, c.label)))),
          h('tbody', {}, data.rows.map((row) => h('tr', {}, row.map((value, i) => h('td', { class: value === null ? 'olap-nodata' : '' }, typeText(value, data.columns[i].type)))))));
        body.replaceChildren(h('div', { class: 'olap-scroll', role: 'region', 'aria-label': 'Rows, scrollable', tabindex: '0' }, table));
      }
      const p = data.pagination;
      footer.append(
        h('button', { type: 'button', class: 'olap-button', disabled: p.page <= 1, onclick: () => load(p.page - 1) }, 'Previous'),
        h('span', { class: 'olap-note' }, `Page ${p.page} of ${p.total_pages}`),
        h('button', { type: 'button', class: 'olap-button', disabled: p.page >= p.total_pages, onclick: () => load(p.page + 1) }, 'Next'));
    } catch (error) {
      if (dead) return;
      body.replaceChildren(h('p', { class: 'olap-error', role: 'alert' }, error.message || 'The rows could not be loaded.'),
        h('button', { type: 'button', class: 'olap-button', onclick: () => load(page) }, 'Try again'));
    }
  }
  closeButton.focus();
  load(1);
  return { close, element: panel };
}
