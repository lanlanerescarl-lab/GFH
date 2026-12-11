// The pivot table (with heat shading) and the plain table view of the same result.
import { h } from './olap-dom.js';
import { formatValue, formatDelta, heatLevel, memberText } from './olap-format.js';

const isDelta = (m) => m.key.endsWith('@delta_pct');
const show = (value, measure) => (isDelta(measure) ? formatDelta(value) : formatValue(value, measure));

function scrollBox(table, label) {
  return h('div', { class: 'olap-scroll', role: 'region', 'aria-label': label, tabindex: '0' }, table);
}

/**
 * @param {HTMLElement} container
 * @param {object} result the data part of a query or drill-across response
 * @param {{heat?: boolean, caption?: string, onMember?: Function, onCell?: Function}} options
 */
export function renderPivot(container, result, { heat = true, caption = 'Results', onMember = null, onCell = null } = {}) {
  const { measures, cells } = result;
  const rowLevels = result.axes.rows.levels;
  const colMembers = result.axes.columns.members;
  const rowMembers = result.axes.rows.members;
  const hasColumns = result.axes.columns.levels.length > 0;
  const M = measures.length;
  const lead = Math.max(1, rowLevels.length);

  const byCell = new Map();
  const range = measures.map(() => ({ min: Infinity, max: -Infinity }));
  cells.forEach((cell) => {
    byCell.set(`${cell.r}|${cell.c}`, cell.v);
    const detail = rowMembers[cell.r].kind !== 'total' && rowMembers[cell.r].kind !== 'subtotal' && colMembers[cell.c].kind !== 'total';
    if (!detail) return;
    cell.v.forEach((value, i) => {
      if (value !== null && !isDelta(measures[i])) {
        range[i].min = Math.min(range[i].min, value);
        range[i].max = Math.max(range[i].max, value);
      }
    });
  });

  const thead = h('thead');
  if (hasColumns) {
    thead.append(h('tr', {},
      h('th', { scope: 'col', colspan: lead, rowspan: M > 1 ? 2 : 1, class: 'olap-corner' }, rowLevels.map((l) => l.label).join(' / ')),
      colMembers.map((m, c) => h('th', { scope: 'colgroup', colspan: M, class: `olap-colhead olap-${m.kind}` },
        m.kind === 'member' && onMember
          ? h('button', { type: 'button', class: 'olap-member', dataset: { axis: 'columns', index: c }, 'aria-haspopup': 'menu' }, memberText(m))
          : memberText(m)))));
    if (M > 1) {
      thead.append(h('tr', {}, colMembers.map(() => measures.map((m) => h('th', { scope: 'col', class: 'olap-measurehead' }, m.label)))));
    }
  } else {
    thead.append(h('tr', {},
      rowLevels.length === 0 ? h('th', { scope: 'col' }, 'Total') : rowLevels.map((l) => h('th', { scope: 'col' }, l.label)),
      measures.map((m) => h('th', { scope: 'col', class: 'olap-measurehead' }, m.label))));
  }

  const tbody = h('tbody');
  let previous = [];
  rowMembers.forEach((m, r) => {
    const labels = m.kind === 'all' ? [] : m.labels;
    const heads = [];
    for (let i = 0; i < lead; i += 1) {
      const text = labels[i] ?? '';
      const repeat = m.kind === 'member' && previous[i] === text && i < lead - 1;
      const isLast = i === lead - 1;
      heads.push(h('th', { scope: 'row', class: `olap-rowhead${repeat ? ' olap-repeat' : ''}` },
        m.kind === 'member' && isLast && onMember
          ? h('button', { type: 'button', class: 'olap-member', dataset: { axis: 'rows', index: r }, 'aria-haspopup': 'menu' }, text)
          : text));
    }
    previous = m.kind === 'member' ? labels : [];
    const tds = [];
    colMembers.forEach((cm, c) => {
      const v = byCell.get(`${r}|${c}`);
      measures.forEach((measure, i) => {
        const value = v ? v[i] : null;
        const detail = m.kind === 'member' && cm.kind !== 'total' && !isDelta(measure);
        const level = heat && detail ? heatLevel(value, range[i].min, range[i].max) : 0;
        const classes = ['olap-cell'];
        if (value === null) classes.push('olap-nodata');
        if (heat && detail && value !== null) classes.push('olap-heat', level > 0.6 ? 'olap-heat-high' : 'olap-heat-low');
        if (isDelta(measure) && value !== null) classes.push(value > 0 ? 'olap-up' : value < 0 ? 'olap-down' : 'olap-flat');
        tds.push(h('td', {
          class: classes.join(' '), style: heat && detail && value !== null ? `--heat:${level.toFixed(3)}` : false,
          'aria-label': value === null ? 'No data' : false, dataset: { r, c, m: i },
        }, show(value, measure)));
      });
    });
    tbody.append(h('tr', { class: `olap-row olap-${m.kind}` }, heads, tds));
  });

  const table = h('table', { class: 'olap-pivot' }, h('caption', { class: 'olap-sr-only' }, caption), thead, tbody);
  if (onMember) {
    table.addEventListener('click', (event) => {
      const button = event.target.closest('button.olap-member');
      if (button) {
        const axis = button.dataset.axis;
        const index = Number(button.dataset.index);
        onMember({ axis, index, member: (axis === 'rows' ? rowMembers : colMembers)[index], anchor: button });
        return;
      }
      const td = event.target.closest('td.olap-cell');
      if (td && onCell) {
        const r = Number(td.dataset.r);
        const c = Number(td.dataset.c);
        onCell({ rowMember: rowMembers[r], colMember: colMembers[c], measureIndex: Number(td.dataset.m), anchor: td });
      }
    });
  }
  container.replaceChildren(scrollBox(table, `${caption}, scrollable`));
  return table;
}

/** The same data as a plain list: one line for every cell. Always available as a text alternative to a chart. */
export function renderFlat(container, result, { caption = 'Results as a plain table' } = {}) {
  const { measures, cells } = result;
  const rowLevels = result.axes.rows.levels;
  const colLevels = result.axes.columns.levels;
  const rows = result.axes.rows.members;
  const cols = result.axes.columns.members;
  const head = h('tr', {},
    rowLevels.length === 0 ? h('th', { scope: 'col' }, 'Group') : rowLevels.map((l) => h('th', { scope: 'col' }, l.label)),
    colLevels.map((l) => h('th', { scope: 'col' }, l.label)),
    measures.map((m) => h('th', { scope: 'col', class: 'olap-measurehead' }, m.label)));
  const body = h('tbody');
  [...cells].sort((a, b) => a.r - b.r || a.c - b.c).forEach((cell) => {
    const rm = rows[cell.r];
    const cm = cols[cell.c];
    const rowCells = Math.max(1, rowLevels.length);
    const rowLabels = rm.kind === 'all' ? ['All'] : rm.labels;
    body.append(h('tr', { class: `olap-row olap-${rm.kind}` },
      Array.from({ length: rowCells }, (_, i) => h('th', { scope: 'row' }, rowLabels[i] ?? '')),
      colLevels.map((_, i) => h('td', {}, cm.kind === 'all' ? '' : (cm.labels[i] ?? ''))),
      cell.v.map((value, i) => h('td', { class: `olap-cell${value === null ? ' olap-nodata' : ''}` }, show(value, measures[i])))));
  });
  const table = h('table', { class: 'olap-pivot olap-flat' }, h('caption', { class: 'olap-sr-only' }, caption), h('thead', {}, head), body);
  container.replaceChildren(scrollBox(table, `${caption}, scrollable`));
  return table;
}
