// The page's state and the rules that turn it into a request. Pure functions plus a tiny store: no DOM here.

export function createStore(initial) {
  let state = initial;
  const listeners = new Set();
  return {
    get: () => state,
    set(patch) {
      state = { ...state, ...(typeof patch === 'function' ? patch(state) : patch) };
      listeners.forEach((fn) => fn(state));
    },
    subscribe(fn) {
      listeners.add(fn);
      return () => listeners.delete(fn);
    },
  };
}

export const cubeOf = (catalog, name) => catalog.cubes.find((c) => c.name === name) || null;
export const dimensionOf = (cube, name) => cube.dimensions.find((d) => d.name === name) || null;
export const levelOf = (dimension, name) => dimension.levels.find((l) => l.name === name) || null;
export const measureOf = (cube, key) => cube.measures.find((m) => m.key === key) || null;

/** Time on the rows at its starting level when the cube has Time, otherwise the first dimension. */
export function defaultAxes(cube) {
  const dim = cube.dimensions.find((d) => d.name === cube.date_dimension) || cube.dimensions[0];
  return { rows: [{ dimension: dim.name, level: dim.start_level }], columns: [] };
}

/** The transient state of the add-filter panel. */
export function emptyAdder() {
  return { open: false, dimension: null, level: null, search: '', members: [], total: 0, checked: {}, loading: false, error: null };
}

export function initialState({ catalog, mode, organizations }) {
  const cube = catalog.cubes[0];
  return {
    catalog, mode,
    organizations: organizations || [],
    selectedOrgs: (organizations || []).map((o) => o.slug),
    cube: cube ? cube.name : null,
    ...(cube ? defaultAxes(cube) : { rows: [], columns: [] }),
    measures: cube ? cube.default_measures.slice(0, 3) : [],
    filters: [],
    totals: { grand: true, subtotals: false },
    rank: 'label', topN: null, compare: null, timeAggregation: 'end_of_period',
    preset: null, across: null, view: 'pivot', breadcrumb: [],
    notice: null, adder: emptyAdder(), crumbFocus: { axis: 'rows', index: 0 },
    status: 'idle', result: null, error: null, warnings: [],
  };
}

/** The request the engine takes, from the state. */
export function toQuery(state) {
  const request = {
    action: 'query', cube: state.cube, rows: state.rows, columns: state.columns, measures: state.measures,
    filters: state.filters.map(({ dimension, level, operator, values, origin }) => ({ dimension, level, operator, values, origin })),
    totals: state.totals,
  };
  if (state.rank === 'measure' && state.rows.length === 1 && state.measures.length > 0) {
    request.order_by = [{ by: 'measure', key: state.measures[0], direction: 'desc' }];
  }
  if (state.topN && state.rows.length === 1) request.limit = state.topN;
  if (state.compare) request.compare = { mode: state.compare };
  if (state.timeAggregation !== 'end_of_period') request.options = { time_aggregation: state.timeAggregation };
  if (state.mode === 'group') request.scope = { organizations: state.selectedOrgs };
  return request;
}

/** The request for a drill-across analysis (two cubes side by side). */
export function toAcross(state) {
  return { ...state.across, action: 'drill_across' };
}

/** The state a preset analysis stands for. */
export function presetPatch(state, preset) {
  const r = preset.request;
  const base = { preset: preset.key, breadcrumb: [], error: null, compare: null, rank: 'label', topN: null, view: preset.view === 'pivot' ? 'pivot' : state.view };
  if (r.action === 'drill_across') {
    return { ...base, across: { rows: r.rows, columns: r.columns || [], measures: r.measures, filters: r.filters || [], totals: r.totals, options: r.options, derived: r.derived }, cube: null };
  }
  const order = r.order_by && r.order_by[0];
  return {
    ...base, across: null, cube: r.cube, rows: r.rows, columns: r.columns || [], measures: r.measures,
    filters: (r.filters || []).map((f) => ({ origin: 'user', ...f, labels: {} })),
    totals: { grand: !!(r.totals && r.totals.grand), subtotals: !!(r.totals && r.totals.subtotals) },
    rank: order && order.by === 'measure' ? 'measure' : 'label', topN: r.limit || null,
  };
}

/** Switching cube keeps what still applies (a dimension the new cube also has) and drops the rest. */
export function cubePatch(state, cubeName) {
  const cube = cubeOf(state.catalog, cubeName);
  const has = (axisItem) => dimensionOf(cube, axisItem.dimension) !== null && levelOf(dimensionOf(cube, axisItem.dimension), axisItem.level) !== null;
  let rows = state.rows.filter(has);
  const columns = state.columns.filter(has);
  if (rows.length === 0) rows = defaultAxes(cube).rows;
  return {
    preset: null, cube: cubeName, across: null, rows, columns, measures: cube.default_measures.slice(0, 3), breadcrumb: [], compare: null,
    filters: state.filters.filter(has), rank: 'label', topN: null, timeAggregation: 'end_of_period',
  };
}

export function swapPatch(state) {
  if (state.columns.length === 0) return null;
  return { rows: state.columns, columns: state.rows, rank: 'label', topN: null, breadcrumb: [] };
}

/** Does anything in this cube need the end-of-period / average choice? */
export function hasSemiAdditive(cube) {
  return cube.measures.some((m) => m.kind === 'semi_additive');
}

/** What the automatic chart suggestion would be (used by the chart picker in the next step). */
export function suggestView(state, result) {
  const rowDims = new Set(state.rows.map((r) => r.dimension));
  const timeOnRows = rowDims.has('time') && state.columns.length === 0;
  if (timeOnRows) return 'line';
  if (state.columns.length === 0 && state.measures.length === 1 && state.rows.length === 1) return 'bar';
  return state.columns.length > 0 ? 'pivot' : 'bar';
}
