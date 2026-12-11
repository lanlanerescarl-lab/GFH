// The control panel: presets, cube, rows and columns, measures, filters (slicers) with member search, display options.
// It draws from the state and reports every change to the handlers; it keeps no state of its own.
import { h, uid } from './olap-dom.js';
import { cubeOf, dimensionOf, hasSemiAdditive } from './olap-state.js';

const MAX_MEASURES = 8;

function field(label, fid, options, value, onChange, { disabled = false, hint = null } = {}) {
  const id = uid('olap-f');
  const select = h('select', { id, class: 'olap-select', 'data-fid': fid, disabled }, options.map(([v, text]) => h('option', { value: v, selected: v === value }, text)));
  select.value = value ?? '';
  select.addEventListener('change', () => onChange(select.value));
  return h('div', { class: 'olap-field' }, h('label', { for: id }, label), select, hint ? h('p', { class: 'olap-hint' }, hint) : null);
}

function check(label, fid, checked, onChange, { disabled = false } = {}) {
  const id = uid('olap-c');
  const input = h('input', { type: 'checkbox', id, 'data-fid': fid, checked, disabled });
  input.addEventListener('change', () => onChange(input.checked));
  return h('div', { class: 'olap-check' }, input, h('label', { for: id }, label));
}

function section(title, ...children) {
  const id = uid('olap-s');
  return h('section', { class: 'olap-card', 'aria-labelledby': id }, h('h2', { id, class: 'olap-card-title' }, title), ...children);
}

export function renderControls(container, ctx) {
  const { state, handlers } = ctx;
  const catalog = state.catalog;
  const active = document.activeElement;
  const focusId = active && container.contains(active) ? active.dataset.fid || null : null;
  const caret = focusId && 'selectionStart' in active ? active.selectionStart : null;

  const parts = [];
  parts.push(section('Analysis',
    field('Preset analyses', 'preset', [['', 'Choose a preset\u2026'], ...catalog.presets.map((p) => [p.key, p.title])], state.preset || '', (v) => v && handlers.onPreset(v)),
    state.across
      ? h('div', { class: 'olap-notice' }, h('p', {}, 'This analysis puts two cubes side by side. Change the cube to build your own analysis.'),
        h('button', { type: 'button', class: 'olap-button', 'data-fid': 'back-to-cube', onclick: () => handlers.onCube(catalog.cubes[0].name) }, 'Back to one cube'))
      : field('Cube', 'cube', catalog.cubes.map((c) => [c.name, c.label]), state.cube, handlers.onCube, { hint: cubeOf(catalog, state.cube)?.grain })));
  if (state.across) {
    container.replaceChildren(...parts);
    return;
  }
  const cube = cubeOf(catalog, state.cube);
  if (!cube) {
    container.replaceChildren(...parts, h('p', { class: 'olap-note' }, 'No cube is available for you.'));
    return;
  }

  if (state.mode === 'group') {
    parts.push(section('Organizations', ...state.organizations.map((o) => check(o.name, `org-${o.slug}`, state.selectedOrgs.includes(o.slug), (on) => {
      handlers.onOrgs(on ? [...state.selectedOrgs, o.slug] : state.selectedOrgs.filter((s) => s !== o.slug));
    }))));
  }

  const axisBlock = (axis, title) => {
    const items = state[axis];
    const otherDims = new Set(state[axis === 'rows' ? 'columns' : 'rows'].map((i) => i.dimension));
    const dims = cube.dimensions.filter((d) => !otherDims.has(d.name));
    return h('div', { class: 'olap-axis' },
      h('h3', { class: 'olap-subtitle' }, title),
      items.length === 0 ? h('p', { class: 'olap-hint' }, 'None') : null,
      items.map((item, i) => {
        const dim = dimensionOf(cube, item.dimension);
        return h('div', { class: 'olap-axis-row' },
          field(`${title} ${i + 1}: dimension`, `${axis}-${i}-dimension`, dims.map((d) => [d.name, d.label]), item.dimension,
            (v) => handlers.onAxis(axis, i, { dimension: v, level: dimensionOf(cube, v).start_level })),
          field(`${title} ${i + 1}: level`, `${axis}-${i}-level`, dim.levels.map((l) => [l.name, l.label]), item.level, (v) => handlers.onAxis(axis, i, { level: v })),
          h('button', { type: 'button', class: 'olap-button olap-button-quiet', 'data-fid': `${axis}-${i}-remove`, 'aria-label': `Remove ${title.toLowerCase()} level ${i + 1}`,
            disabled: axis === 'rows' && items.length === 1, onclick: () => handlers.onRemoveLevel(axis, i) }, 'Remove'));
      }),
      h('button', { type: 'button', class: 'olap-button', 'data-fid': `${axis}-add`, disabled: items.length >= 3 || dims.length === 0, onclick: () => handlers.onAddLevel(axis) }, `Add ${title.toLowerCase()} level`));
  };
  parts.push(section('Rows and columns', axisBlock('rows', 'Rows'), axisBlock('columns', 'Columns'),
    h('button', { type: 'button', class: 'olap-button', 'data-fid': 'swap', disabled: state.columns.length === 0, onclick: handlers.onSwap }, 'Swap rows and columns')));

  const full = state.measures.length >= MAX_MEASURES;
  parts.push(section('Measures', h('div', { class: 'olap-checks', role: 'group', 'aria-label': 'Measures' },
    cube.measures.map((m) => check(m.label, `measure-${m.key}`, state.measures.includes(m.key),
      (on) => handlers.onMeasures(on ? [...state.measures, m.key] : state.measures.filter((k) => k !== m.key)),
      { disabled: (full && !state.measures.includes(m.key)) || (state.measures.length === 1 && state.measures.includes(m.key)) })))));

  parts.push(section('Filters', filterList(state, cube, handlers), filterAdder(state, cube, handlers)));

  const single = state.rows.length === 1;
  const display = [
    check('Grand totals', 'totals-grand', state.totals.grand, (on) => handlers.onTotals({ grand: on })),
    check('Subtotals', 'totals-subtotals', state.totals.subtotals, (on) => handlers.onTotals({ subtotals: on }), { disabled: state.rows.length < 2 && state.columns.length < 2 }),
    field('Order of rows', 'rank', [['label', 'Natural order'], ['measure', 'Highest first (first measure)']], state.rank, handlers.onRank, { disabled: !single, hint: single ? null : 'Needs exactly one row level.' }),
  ];
  const topId = uid('olap-top');
  const top = h('input', { type: 'number', id: topId, class: 'olap-input', min: '1', max: '1000', 'data-fid': 'top-n', value: state.topN ?? '', disabled: !single, placeholder: 'All' });
  top.addEventListener('change', () => handlers.onTop(top.value === '' ? null : Math.max(1, Math.min(1000, Number(top.value)))));
  display.push(h('div', { class: 'olap-field' }, h('label', { for: topId }, 'Show only the top N rows'), top));
  display.push(field('Compare with', 'compare', [['', 'Nothing'], ['previous_period', 'The previous period'], ['previous_year', 'The same time last year']], state.compare ?? '', (v) => handlers.onCompare(v || null)));
  if (hasSemiAdditive(cube)) {
    display.push(field('Stock over time', 'time-aggregation', [['end_of_period', 'End of each period'], ['average_daily', 'Average per day']], state.timeAggregation, handlers.onTimeAgg));
  }
  parts.push(section('Display', ...display));

  container.replaceChildren(...parts);
  if (focusId) {
    const next = [...container.querySelectorAll('[data-fid]')].find((el) => el.dataset.fid === focusId);
    if (next) {
      next.focus();
      if (caret !== null && 'setSelectionRange' in next) { try { next.setSelectionRange(caret, caret); } catch { /* not a text field */ } }
    }
  }
}

function filterList(state, cube, handlers) {
  if (state.filters.length === 0) return h('p', { class: 'olap-hint' }, 'No filters. The analysis covers everything you may see.');
  return h('ul', { class: 'olap-chips' }, state.filters.map((f, i) => {
    const dim = dimensionOf(cube, f.dimension);
    const level = dim?.levels.find((l) => l.name === f.level);
    const values = f.values.map((v) => (f.labels && f.labels[v]) || v).join(f.operator === 'between' ? ' to ' : ', ');
    const text = `${dim?.label ?? f.dimension} \u203A ${level?.label ?? f.level}: ${values}${f.origin === 'drill' ? ' (drill)' : ''}`;
    return h('li', { class: 'olap-chip' }, h('span', {}, text),
      h('button', { type: 'button', class: 'olap-chip-remove', 'data-fid': `filter-remove-${i}`, 'aria-label': `Remove filter ${text}`, onclick: () => handlers.onRemoveFilter(i) }, '\u00D7'));
  }));
}

function filterAdder(state, cube, handlers) {
  const a = state.adder;
  const details = h('details', { class: 'olap-adder', open: a.open });
  details.addEventListener('toggle', () => { if (details.open !== a.open) handlers.onAdder({ open: details.open }, true); });
  const dims = cube.dimensions;
  const dimension = a.dimension || dims[0].name;
  const dim = dimensionOf(cube, dimension);
  const level = a.level && dim.levels.some((l) => l.name === a.level) ? a.level : dim.start_level;
  const searchId = uid('olap-search');
  const search = h('input', { type: 'search', id: searchId, class: 'olap-input', 'data-fid': 'adder-search', value: a.search, autocomplete: 'off', placeholder: 'Type to find members' });
  search.addEventListener('input', () => handlers.onAdder({ search: search.value }, true));
  const checked = Object.keys(a.checked);
  details.append(
    h('summary', {}, 'Add a filter'),
    field('Dimension', 'adder-dimension', dims.map((d) => [d.name, d.label]), dimension, (v) => handlers.onAdder({ dimension: v, level: dimensionOf(cube, v).start_level, members: [], checked: {}, search: '' }, true)),
    field('Level', 'adder-level', dim.levels.map((l) => [l.name, l.label]), level, (v) => handlers.onAdder({ level: v, members: [], checked: {}, search: '' }, true)),
    h('div', { class: 'olap-field' }, h('label', { for: searchId }, 'Find members'), search),
    a.error ? h('p', { class: 'olap-error', role: 'alert' }, a.error) : null,
    a.loading ? h('p', { class: 'olap-note', role: 'status' }, 'Looking\u2026') : null,
    h('div', { class: 'olap-members', role: 'group', 'aria-label': 'Members' }, a.members.map((m, i) => check(m.label, `adder-member-${i}`, m.key in a.checked, (on) => {
      const next = { ...a.checked };
      if (on) next[m.key] = m.label; else delete next[m.key];
      handlers.onAdder({ checked: next }, false);
    }))),
    a.members.length > 0 && a.total > a.members.length ? h('p', { class: 'olap-hint' }, `Showing ${a.members.length} of ${a.total}. Type to narrow the list.`) : null,
    h('button', { type: 'button', class: 'olap-button olap-button-primary', 'data-fid': 'adder-apply', disabled: checked.length === 0,
      onclick: () => handlers.onAddFilter({ dimension, level, operator: 'in', values: checked, origin: 'user', labels: { ...a.checked } }) }, 'Apply filter'));
  return details;
}
