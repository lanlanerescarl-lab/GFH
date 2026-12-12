// The Analysis page. The host mounts it with OlapPage.mount(element, {apiBase, mode, organizations, csrfToken}).
// It depends on nothing from the host app: only the address of the API handler and the CSRF token.
import { ApiError, createApi } from './olap-api.js';
import { CHART_VIEWS, destroyChart, suggestChartType } from './olap-chart.js';
import { renderControls } from './olap-controls.js';
import { openDrawer, openMenu } from './olap-drill.js';
import { h, uid } from './olap-dom.js';
import { formatAsOf, formatValue } from './olap-format.js';
import { renderFlat, renderPivot } from './olap-pivot.js';
import {
  createStore, cubeOf, cubePatch, dimensionOf, emptyAdder, initialState, presetPatch, swapPatch, toAcross, toQuery,
} from './olap-state.js';

/** The ways to look at a result. */
export const VIEWS = [
  { key: 'pivot', label: 'Pivot (heat)', render: (el, result, o) => renderPivot(el, result, { heat: true, ...o }) },
  { key: 'table', label: 'Table', render: (el, result, o) => renderFlat(el, result, o) },
  ...CHART_VIEWS,
];

function nextLevel(dimension, level) {
  for (const levels of Object.values(dimension.hierarchies)) {
    const i = levels.indexOf(level);
    if (i >= 0 && i < levels.length - 1) return levels[i + 1];
  }
  return null;
}

const isEmptyResult = (result) => !result.cells.some((cell) => cell.v.some((value) => value !== null));

async function mount(element, options = {}) {
  const { apiBase, csrfToken, mode = 'org', organizations = [], fetchImpl, defaultPreset = 'sales_trend_month' } = options;
  if (!(element instanceof Element)) throw new TypeError('OlapPage.mount needs an element to draw in.');
  if (typeof apiBase !== 'string' || apiBase === '') throw new TypeError('OlapPage.mount needs the apiBase.');
  if (typeof csrfToken !== 'string' || csrfToken === '') throw new TypeError('OlapPage.mount needs the csrfToken.');
  if (mode !== 'org' && mode !== 'group') throw new TypeError("mode must be 'org' or 'group'.");

  const api = createApi({ apiBase, csrfToken, fetchImpl });
  element.classList.add('olap');
  element.replaceChildren(h('p', { class: 'olap-note', role: 'status' }, 'Loading the analysis\u2026'));

  const catalogKey = `olap:catalog:${mode}:${apiBase}`;
  let catalog;
  try {
    const raw = sessionStorage.getItem(catalogKey);
    if (raw) {
      const parsed = JSON.parse(raw);
      if (parsed && (Date.now() - parsed.ts) < 300000 && parsed.catalog) catalog = parsed.catalog;
    }
  } catch { /* ignore storage errors */ }
  try {
    if (!catalog) {
      catalog = await api.call({ action: 'catalog' });
      try { sessionStorage.setItem(catalogKey, JSON.stringify({ ts: Date.now(), catalog })); } catch { /* ignore */ }
    }
  } catch (error) {
    element.replaceChildren(h('div', { class: 'olap-card olap-error', role: 'alert' },
      h('h1', {}, 'The analysis could not be opened'), h('p', {}, error.message),
      h('button', { type: 'button', class: 'olap-button', onclick: () => mount(element, options) }, 'Try again')));
    throw error;
  }
  const orgs = organizations.length > 0 ? organizations : (catalog.organizations || []);
  const store = createStore(initialState({ catalog, mode, organizations: orgs }));
  const views = VIEWS;

  // ---------------------------------------------------------------- layout
  const asOf = h('p', { class: 'olap-asof' });
  const actions = h('div', { class: 'olap-actions' });
  const strip = h('div', { class: 'olap-strip', role: 'status', 'aria-live': 'polite' });
  const controls = h('aside', { class: 'olap-controls', 'aria-label': 'Analysis controls' });
  const toolbar = h('div', { class: 'olap-toolbar' });
  const crumbs = h('div', { class: 'olap-crumbs-host' });
  const content = h('div', { class: 'olap-content', 'aria-busy': 'false' });
  const resultsId = uid('olap-results');
  const results = h('div', { class: 'olap-results', id: resultsId, role: 'region', 'aria-label': 'Results', tabindex: '-1' }, toolbar, crumbs, content);
  element.replaceChildren(
    h('a', { class: 'olap-skip', href: `#${resultsId}` }, 'Skip to the results'),
    h('header', { class: 'olap-header' }, h('h1', { class: 'olap-title' }, mode === 'group' ? 'Analysis across organizations' : 'Analysis'), asOf, actions),
    strip,
    h('div', { class: 'olap-layout' }, controls, results));

  let busy = null;
  let searchTimer = null;
  let runTimer = null;
  let disposed = false;
  const queryCache = new Map();

  // ---------------------------------------------------------------- running a query
  async function run() {
    const s = store.get();
    if (s.mode === 'group' && s.selectedOrgs.length === 0) {
      store.set({ status: 'error', result: null, error: new ApiError({ code: 'validation_failed', message: 'Choose at least one organization.' }, 422) });
      return;
    }
    const payload = s.across ? toAcross(s) : toQuery(s);
    const cacheKey = JSON.stringify(payload);
    if (queryCache.has(cacheKey)) {
      const cached = queryCache.get(cacheKey);
      store.set({ status: isEmptyResult(cached) ? 'empty' : 'ok', result: cached, error: null, notice: null });
      return;
    }
    store.set({ status: 'loading', error: null, notice: null });
    try {
      const data = await api.call(payload, 'query');
      if (disposed) return;
      if (queryCache.size >= 50) queryCache.delete(queryCache.keys().next().value);
      queryCache.set(cacheKey, data);
      store.set({ status: isEmptyResult(data) ? 'empty' : 'ok', result: data, error: null });
    } catch (error) {
      if (error.name === 'AbortError' || disposed) return;
      store.set({ status: 'error', result: null, error });
    }
  }

  async function navigate(op, target) {
    const s = store.get();
    try {
      const res = await api.call({ action: 'navigate', op, request: toQuery(s), target });
      const req = res.request;
      const filters = req.filters.map((f) => {
        const before = s.filters.find((x) => x.dimension === f.dimension && x.level === f.level);
        const labels = { ...(before ? before.labels : {}) };
        if (target.label && f.values.includes(String(target.key ?? target.values?.[0]))) labels[String(target.key ?? target.values[0])] = target.label;
        return { ...f, labels };
      });
      store.set({
        rows: req.rows, columns: req.columns, filters, breadcrumb: res.breadcrumb,
        crumbFocus: { axis: target.axis || 'rows', index: target.index || 0 }, rank: req.order_by ? s.rank : 'label', topN: req.limit ?? null,
      });
      await run();
    } catch (error) {
      store.set({ status: 'error', error, result: null });
    }
  }

  // ---------------------------------------------------------------- handlers for the controls
  const debouncedRun = () => { clearTimeout(runTimer); runTimer = setTimeout(() => { if (!disposed) run(); }, 280); };
  const change = (patch, { keepPreset = false, debounce = false } = {}) => { clearTimeout(runTimer); store.set({ breadcrumb: [], ...(keepPreset ? {} : { preset: null }), ...patch }); return debounce ? debouncedRun() : run(); };
  const handlers = {
    onPreset(key) {
      const preset = catalog.presets.find((p) => p.key === key);
      if (preset) { store.set(presetPatch(store.get(), preset)); run(); }
    },
    onCube(name) { store.set(cubePatch(store.get(), name)); run(); },
    onAxis(axis, i, patch) {
      const items = store.get()[axis].map((it, k) => (k === i ? { ...it, ...patch } : it));
      change({ [axis]: items });
    },
    onAddLevel(axis) {
      const s = store.get();
      const cube = cubeOf(catalog, s.cube);
      const other = new Set(s[axis === 'rows' ? 'columns' : 'rows'].map((i) => i.dimension));
      const used = new Set(s[axis].map((i) => i.dimension));
      const free = cube.dimensions.find((d) => !other.has(d.name) && !used.has(d.name));
      let item = free ? { dimension: free.name, level: free.start_level } : null;
      if (!item) {
        const last = s[axis][s[axis].length - 1];
        const next = last && nextLevel(dimensionOf(cube, last.dimension), last.level);
        item = next ? { dimension: last.dimension, level: next } : null;
      }
      if (item) change({ [axis]: [...s[axis], item], rank: 'label', topN: null });
    },
    onRemoveLevel(axis, i) { change({ [axis]: store.get()[axis].filter((_, k) => k !== i), rank: 'label', topN: null }); },
    onMeasures(list) { change({ measures: list }, { debounce: true }); },
    onTotals(patch) { change({ totals: { ...store.get().totals, ...patch } }); },
    onRank(v) { change({ rank: v }); },
    onTop(n) { change({ topN: n }); },
    onCompare(v) { change({ compare: v }); },
    onTimeAgg(v) { change({ timeAggregation: v }); },
    onOrgs(list) { change({ selectedOrgs: list }, { keepPreset: true, debounce: true }); },
    onSwap() { const patch = swapPatch(store.get()); if (patch) change(patch); },
    onRemoveFilter(i) { change({ filters: store.get().filters.filter((_, k) => k !== i) }); },
    onAddFilter(filter) {
      const s = store.get();
      const filters = s.filters.filter((f) => !(f.dimension === filter.dimension && f.level === filter.level));
      store.set({ adder: emptyAdder() });
      change({ filters: [...filters, filter] });
    },
    onAdder(patch, fetchMembers) {
      store.set({ adder: { ...store.get().adder, ...patch } });
      if (fetchMembers) {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(loadMembers, 200);
      }
    },
  };

  async function loadMembers() {
    const s = store.get();
    const cube = cubeOf(catalog, s.cube);
    if (!cube || !s.adder.open) return;
    const dimension = s.adder.dimension || cube.dimensions[0].name;
    const level = s.adder.level || dimensionOf(cube, dimension).start_level;
    store.set({ adder: { ...s.adder, dimension, level, loading: true, error: null } });
    try {
      const req = { action: 'members', cube: s.cube, dimension, level, search: s.adder.search, limit: 50 };
      if (s.mode === 'group') req.scope = { organizations: s.selectedOrgs };
      const data = await api.call(req, 'members');
      if (disposed) return;
      store.set({ adder: { ...store.get().adder, members: data.members, total: data.total, loading: false } });
    } catch (error) {
      if (error.name === 'AbortError' || disposed) return;
      store.set({ adder: { ...store.get().adder, loading: false, error: error.message } });
    }
  }

  // ---------------------------------------------------------------- members, cells and the drawer
  function drill(coords, anchor, title, measureKey) {
    const s = store.get();
    let cubeName = s.cube;
    let measure = measureKey.replace(/@.*$/, '');
    if (measure.includes('.')) [cubeName, measure] = measure.split('.');
    const cube = cubeOf(catalog, cubeName);
    const def = cube.measures.find((m) => m.key === measure) || cube.measures[0];
    openDrawer({
      title, measure: def, opener: anchor,
      fetchPage: (page) => api.call({
        action: 'drill_through', cube: cubeName, measure: def.key, cell: coords,
        filters: (s.across ? s.across.filters : s.filters).map(({ dimension, level, operator, values, origin }) => ({ dimension, level, operator, values, origin })),
        page, page_size: 25, options: { time_aggregation: s.across ? (s.across.options?.time_aggregation || 'end_of_period') : s.timeAggregation },
      }),
    });
  }

  function coordinates(axisName, member) {
    const items = store.get().across ? store.get().across[axisName] : store.get()[axisName];
    return member.keys.map((key, i) => ({ dimension: items[i].dimension, level: items[i].level, key }));
  }

  function onMember({ axis, index, member, anchor }) {
    const s = store.get();
    const result = s.result;
    const n = member.keys.length;
    const item = (s.across ? s.across[axis] : s[axis])[n - 1];
    const cube = cubeOf(catalog, s.cube);
    const dim = cube ? dimensionOf(cube, item.dimension) : null;
    const label = member.labels[n - 1];
    const text = member.labels.join(' / ');
    const other = axis === 'rows' ? { rows: coordinates('rows', member), columns: [] } : { rows: [], columns: coordinates('columns', member) };
    const drillAllowed = s.mode !== 'group' && (!cube || cube.drill_through !== null);
    const items = [];
    if (!s.across && dim) {
      const below = nextLevel(dim, item.level);
      items.push({ label: 'Drill down', disabled: below === null, hint: below === null ? 'This is already the lowest level.' : false,
        onSelect: () => navigate('drill_down', { axis, index: n - 1, key: member.keys[n - 1], label }) });
      items.push({ label: 'Slice on this member', onSelect: () => navigate('slice', { dimension: item.dimension, level: item.level, values: [member.keys[n - 1]], label, key: member.keys[n - 1] }) });
    }
    items.push({ label: 'Drill through', disabled: !drillAllowed, hint: drillAllowed ? false : 'Rows can only be listed inside one organization.',
      onSelect: () => drill(other, anchor, `Rows behind ${text}`, result.measures[0].key) });
    openMenu({ anchor, items });
  }

  function onCell({ rowMember, colMember, measureIndex, anchor }) {
    const s = store.get();
    if (s.mode === 'group' || rowMember.kind === 'total' && colMember.kind === 'total') return;
    const text = [rowMember, colMember].filter((m) => m.kind !== 'all').map((m) => m.labels.filter(Boolean).join(' / ')).join(', ');
    const coords = {
      rows: rowMember.kind === 'all' ? [] : coordinates('rows', rowMember),
      columns: colMember.kind === 'all' ? [] : coordinates('columns', colMember),
    };
    openMenu({ anchor, items: [{ label: 'Drill through this cell', onSelect: () => drill(coords, anchor, `Rows behind ${text || 'all rows'}`, s.result.measures[measureIndex].key) }] });
  }

  // ---------------------------------------------------------------- header actions
  async function refreshData() {
    busy = 'refresh';
    queryCache.clear();
    try { sessionStorage.removeItem(catalogKey); } catch { /* ignore */ }
    renderHeader();
    try {
      if (store.get().mode === 'group') await api.call({ action: 'status' });
      else await api.call({ action: 'refresh' });
      busy = null;
      await run();
    } catch (error) {
      busy = null;
      store.set({ notice: `The data could not be refreshed: ${error.message}` });
    }
    renderHeader();
  }

  async function exportCsv() {
    busy = 'export';
    renderHeader();
    try {
      const { filename, blob } = await api.exportCsv(toQuery(store.get()));
      if (typeof URL.createObjectURL === 'function') {
        const link = h('a', { href: URL.createObjectURL(blob), download: filename });
        document.body.append(link);
        link.click();
        link.remove();
      }
    } catch (error) {
      store.set({ notice: `The export could not be made: ${error.message}` });
    }
    busy = null;
    renderHeader();
  }

  // ---------------------------------------------------------------- drawing
  function renderHeader() {
    const s = store.get();
    const when = s.result?.meta?.as_of;
    asOf.textContent = s.result ? `Data as of ${formatAsOf(when)}` : '';
    actions.replaceChildren(
      h('button', { type: 'button', class: 'olap-button', disabled: busy !== null, onclick: refreshData },
        busy === 'refresh' ? 'Working\u2026' : s.mode === 'group' ? 'Check data status' : 'Refresh data'),
      h('button', { type: 'button', class: 'olap-button', disabled: busy !== null || s.across !== null || s.status !== 'ok', onclick: exportCsv },
        busy === 'export' ? 'Preparing\u2026' : 'Export CSV'));
  }

  const CHIP = { available: ['\u2713', 'Available'], stale: ['\u23F1', 'Stale'], unavailable: ['\u2715', 'Unavailable'] };

  function renderStrip() {
    const s = store.get();
    const meta = s.result?.meta;
    const metrics = [];
    const orgsRow = [];
    if (s.status === 'loading') metrics.push(h('span', { class: 'olap-strip-item' }, 'Loading\u2026'));
    if (s.notice) metrics.push(h('span', { class: 'olap-strip-item olap-bad', role: 'alert' }, h('span', { 'aria-hidden': 'true' }, '\u2715 '), s.notice));
    if (meta) {
      metrics.push(h('span', { class: 'olap-strip-item' }, `As of ${formatAsOf(meta.as_of)}`));
      metrics.push(h('span', { class: 'olap-strip-item' }, `${meta.row_count.toLocaleString('en-PH')} rows read, ${meta.cell_count.toLocaleString('en-PH')} cells shown`));
      if (meta.cost_complete_pct !== null && meta.cost_complete_pct !== undefined) {
        const low = meta.cost_complete_pct < 95;
        metrics.push(h('span', { class: `olap-strip-item ${low ? 'olap-warn' : 'olap-good'}` },
          h('span', { 'aria-hidden': 'true' }, low ? '\u26A0 ' : '\u2713 '), `Cost data ${formatValue(meta.cost_complete_pct, { format: 'percent', decimals: 2 })} complete`,
          low ? ' (profit and margin cover costed sales only)' : ''));
      }
      if (meta.truncated) {
        metrics.push(h('span', { class: 'olap-strip-item olap-warn' }, h('span', { 'aria-hidden': 'true' }, '\u26A0 '), 'Truncated: only the first cells are shown. Add a filter or use fewer levels.'));
      }
      (meta.sources || []).forEach((src) => {
        const [icon, word] = CHIP[src.status] || ['?', src.status];
        orgsRow.push(h('span', { class: `olap-chip-org olap-org-${src.status}`, title: src.message || false }, h('span', { 'aria-hidden': 'true' }, `${icon} `), `${src.name}: ${word}`,
          src.status === 'stale' ? `, from ${formatAsOf(src.as_of)}` : ''));
      });
      meta.warnings.filter((w) => !['truncated', 'cost_incomplete'].includes(w.code)).forEach((w) => orgsRow.push(h('span', { class: 'olap-strip-item olap-warn' }, h('span', { 'aria-hidden': 'true' }, '\u26A0 '), w.message)));
    }
    const rows = [];
    if (metrics.length > 0) rows.push(h('div', { class: 'olap-strip-row' }, ...metrics));
    if (orgsRow.length > 0) rows.push(h('div', { class: 'olap-strip-row olap-strip-orgs' }, ...orgsRow));
    strip.replaceChildren(...rows);
  }

  function renderResults() {
    const s = store.get();
    content.setAttribute('aria-busy', s.status === 'loading' ? 'true' : 'false');
    const suggested = s.status === 'ok' && s.result ? suggestChartType(s.result, s) : null;

    // View selector.
    const viewGroup = h('div', { class: 'olap-segmented', role: 'radiogroup', 'aria-label': 'View' }, views.map((v) => {
      const id = uid('olap-view');
      const isSuggested = suggested === v.key;
      const input = h('input', {
        type: 'radio', name: 'olap-view', id, value: v.key, checked: s.view === v.key,
        'data-fid': `view-${v.key}`, 'data-suggested': isSuggested ? 'true' : false,
      });
      input.addEventListener('change', () => store.set({ view: v.key }));
      return h('span', { class: `olap-segment${isSuggested ? ' olap-view-suggested' : ''}` },
        input,
        h('label', { for: id, title: isSuggested ? 'Suggested chart for this data' : false },
          v.label,
          isSuggested ? h('span', { class: 'olap-view-badge' }, 'Suggested') : null));
    }));
    toolbar.replaceChildren(viewGroup);

    // Breadcrumb: each crumb is a roll-up.
    const focusItem = s.across ? null : s[s.crumbFocus.axis][s.crumbFocus.index];
    if (s.breadcrumb.length > 0 && focusItem) {
      const cube = cubeOf(catalog, s.cube);
      const dim = dimensionOf(cube, focusItem.dimension);
      const levelLabel = dim.levels.find((l) => l.name === focusItem.level)?.label;
      crumbs.replaceChildren(h('nav', { class: 'olap-crumbs', 'aria-label': 'Drill path' }, h('ol', {},
        s.breadcrumb.map((c) => h('li', {}, h('button', { type: 'button', class: 'olap-crumb', 'data-fid': `crumb-${c.level}`, 'aria-label': `Roll up to ${dim.levels.find((l) => l.name === c.level)?.label}, leaving ${c.label}`,
          onclick: () => navigate('roll_up', { axis: s.crumbFocus.axis, index: s.crumbFocus.index, to_level: c.level }) }, c.label))),
        h('li', { 'aria-current': 'page' }, `by ${levelLabel}`))));
    } else {
      crumbs.replaceChildren();
    }

    // The result, or its state.
    if (s.status === 'loading' && !s.result) {
      destroyChart(content);
      content.replaceChildren(h('p', { class: 'olap-note', role: 'status' }, 'Loading\u2026'));
    } else if (s.status === 'error') {
      destroyChart(content);
      const fields = Object.entries(s.error?.fields || {});
      content.replaceChildren(h('div', { class: 'olap-error', role: 'alert' },
        h('h2', {}, 'This analysis could not be shown'), h('p', {}, s.error?.message || 'Something went wrong.'),
        fields.length ? h('ul', {}, fields.map(([k, v]) => h('li', {}, `${k}: ${v}`))) : null,
        h('button', { type: 'button', class: 'olap-button', onclick: run }, 'Try again')));
    } else if (s.status === 'empty') {
      destroyChart(content);
      content.replaceChildren(h('div', { class: 'olap-empty' }, h('h2', {}, 'No data for this selection'),
        h('p', {}, 'Nothing matches the rows, columns and filters you chose.'),
        s.filters.length > 0 ? h('button', { type: 'button', class: 'olap-button', onclick: () => change({ filters: [] }) }, 'Clear the filters') : null));
    } else if (s.result) {
      const view = views.find((v) => v.key === s.view) || views[0];
      if (!CHART_VIEWS.some((c) => c.key === view.key)) {
        destroyChart(content);
      }
      view.render(content, s.result, {
        caption: s.across ? 'Two cubes side by side' : `${cubeOf(catalog, s.cube)?.label ?? ''}: ${s.result.measures.map((m) => m.label).join(', ')}`,
        onMember: s.across && s.mode === 'group' ? null : onMember, onCell: s.mode === 'group' ? null : onCell, state: s,
      });
    }
  }

  function render() {
    if (disposed) return;
    renderHeader();
    renderStrip();
    renderControls(controls, { state: store.get(), handlers });
    renderResults();
  }

  // Draw only the parts a change touches: typing in a filter search must not rebuild the results.
  let last = store.get();
  store.subscribe((s) => {
    if (disposed) return;
    const resultsChanged = s.status !== last.status || s.result !== last.result || s.error !== last.error || s.view !== last.view || s.breadcrumb !== last.breadcrumb;
    last = s;
    renderHeader();
    renderStrip();
    renderControls(controls, { state: s, handlers });
    if (resultsChanged) renderResults();
  });
  render();

  const preset = catalog.presets.find((p) => p.key === defaultPreset) || catalog.presets[0];
  if (preset) store.set(presetPatch(store.get(), preset));
  await run();

  return {
    run, getState: store.get, setState: store.set,
    destroy() {
      disposed = true;
      clearTimeout(searchTimer);
      destroyChart(content);
      element.replaceChildren();
      element.classList.remove('olap');
    },
  };
}

export const OlapPage = { mount };
