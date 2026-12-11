// Chart views for the OLAP Analysis page (Stage O6 steps 2-3).
// Reuses the locally vendored Chart.js (v4.4.8) and --olap-* tokens with zero external requests.
import { h } from './olap-dom.js';
import { formatDelta, formatValue, memberText } from './olap-format.js';
import { renderFlat } from './olap-pivot.js';

const TIME_LEVELS = new Set(['year', 'quarter', 'month', 'week', 'iso_year', 'day', 'date', 'day_of_week', 'daypart']);
const instances = new WeakMap();

export function readChartTheme(root = typeof document !== 'undefined' ? document.documentElement : null) {
  const styles = root && typeof getComputedStyle === 'function' ? getComputedStyle(root) : null;
  const token = (name, fallback) => {
    if (!styles) return fallback;
    const val = styles.getPropertyValue(name);
    return val ? val.trim() || fallback : fallback;
  };
  return {
    series: [
      token('--olap-c500', '#3182BD'),
      token('--olap-c800', '#08519C'),
      token('--olap-c300', '#6BAED6'),
      token('--olap-c200', '#9ECAE1'),
      token('--olap-green', '#16a34a'),
      token('--olap-amber', '#d97706'),
    ],
    grid: token('--olap-c100', '#C6DBEF'),
    ink: token('--olap-ink', '#1a2a3a'),
    muted: token('--olap-muted', '#43586d'),
    surface: token('--olap-white', '#ffffff'),
    font: token('--olap-font', 'Inter, system-ui, sans-serif'),
  };
}

function prefersReducedMotion() {
  return typeof window !== 'undefined'
    && typeof window.matchMedia === 'function'
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

function isTimeAxis(levels) {
  return Array.isArray(levels) && levels.some((l) => l.dimension === 'time' || TIME_LEVELS.has(l.name) || TIME_LEVELS.has(l.level));
}

/**
 * Automatically suggests the best chart view ('line', 'stacked', 'pie', or 'bar')
 * based on the query axes, measures, and row count.
 */
export function suggestChartType(result, state = null) {
  const rowLevels = result?.axes?.rows?.levels || [];
  const colLevels = result?.axes?.columns?.levels || [];
  const rowMembers = (result?.axes?.rows?.members || []).filter((m) => m.kind === 'member');
  const colMembers = (result?.axes?.columns?.members || []).filter((m) => m.kind === 'member');
  const measures = result?.measures || [];
  const nonDeltaMeasures = measures.filter((m) => !String(m.key || '').endsWith('@delta_pct'));

  if (isTimeAxis(rowLevels) || isTimeAxis(state?.rows)) {
    return 'line';
  }
  if (colLevels.length > 0 && colMembers.length >= 2) {
    return 'stacked';
  }
  if (colLevels.length === 0 && nonDeltaMeasures.length === 1 && rowMembers.length >= 2 && rowMembers.length <= 6) {
    const idx = measures.indexOf(nonDeltaMeasures[0]);
    const allNonNeg = (result?.cells || []).every((c) => {
      const m = result.axes.rows.members[c.r];
      if (!m || m.kind !== 'member') return true;
      const v = c.v?.[idx];
      return v === null || v === undefined || v >= 0;
    });
    if (allNonNeg) return 'pie';
  }
  return 'bar';
}

function formatMeasureTick(value, measure) {
  if (value === null || value === undefined || !Number.isFinite(Number(value))) return '';
  const n = Number(value);
  if (String(measure?.key || '').endsWith('@delta_pct')) return formatDelta(n);
  return formatValue(n, measure || { format: 'number', decimals: 0 });
}

function measureUnitGroup(measure) {
  if (String(measure?.key || '').endsWith('@delta_pct')) return 'percent';
  return measure?.format || 'number';
}

/**
 * Builds a Chart.js configuration object from an OLAP query/across result.
 * Filters out total/subtotal rows so summary rows never distort chart scales.
 */
export function buildChartConfig(type, result, state = null, theme = readChartTheme(null)) {
  const measures = result?.measures || [];
  const rowMembers = result?.axes?.rows?.members || [];
  const colMembers = result?.axes?.columns?.members || [];
  const hasColumns = (result?.axes?.columns?.levels?.length || 0) > 0;

  const byCell = new Map();
  (result?.cells || []).forEach((cell) => {
    byCell.set(`${cell.r}|${cell.c}`, cell.v || []);
  });

  const detailRows = rowMembers
    .map((m, r) => ({ m, r }))
    .filter(({ m }) => m.kind === 'member');
  const labels = detailRows.map(({ m }) => memberText(m));

  const detailCols = hasColumns
    ? colMembers.map((m, c) => ({ m, c })).filter(({ m }) => m.kind === 'member')
    : [{ m: { kind: 'all', labels: [] }, c: 0 }];

  const primaryMeasure = measures[0] || { format: 'number', decimals: 2 };
  const primaryUnit = measureUnitGroup(primaryMeasure);
  const secondaryMeasure = !hasColumns && type !== 'pie'
    ? measures.find((m) => measureUnitGroup(m) !== primaryUnit) || null
    : null;

  const datasets = [];
  const datasetMeasures = [];
  if (hasColumns) {
    const mIndex = 0;
    const measure = primaryMeasure;
    detailCols.forEach(({ m, c }, idx) => {
      const color = theme.series[idx % theme.series.length];
      const data = detailRows.map(({ r }) => {
        const val = byCell.get(`${r}|${c}`)?.[mIndex];
        return val === null || val === undefined ? null : Number(val);
      });
      datasets.push({
        label: memberText(m) || measure.label,
        data,
        borderColor: color,
        backgroundColor: color,
        borderWidth: type === 'line' ? 2 : 1,
        tension: 0.25,
        fill: false,
      });
      datasetMeasures.push(measure);
    });
  } else {
    const activeMeasures = type === 'pie' ? measures.slice(0, 1) : measures;
    activeMeasures.forEach((measure, mIdx) => {
      const data = detailRows.map(({ r }) => {
        const val = byCell.get(`${r}|0`)?.[mIdx];
        return val === null || val === undefined ? null : Number(val);
      });
      const color = theme.series[mIdx % theme.series.length];
      const useSecondary = Boolean(secondaryMeasure && measureUnitGroup(measure) !== primaryUnit);
      const ds = {
        label: measure.label || measure.key,
        data,
        borderColor: type === 'pie' ? theme.surface : color,
        backgroundColor: type === 'pie'
          ? detailRows.map((_, i) => theme.series[i % theme.series.length])
          : color,
        borderWidth: type === 'line' ? 2 : 1,
        tension: 0.25,
        fill: false,
      };
      if (type !== 'pie' && secondaryMeasure) {
        ds.yAxisID = useSecondary ? 'y1' : 'y';
      }
      datasets.push(ds);
      datasetMeasures.push(measure);
    });
  }

  const hasNumeric = datasets.some((ds) => ds.data.some((v) => v !== null && Number.isFinite(v)));
  if (!hasNumeric || labels.length === 0) {
    return null;
  }

  const chartJsType = type === 'stacked' ? 'bar' : (type === 'pie' ? 'doughnut' : type);

  const options = {
    responsive: true,
    maintainAspectRatio: false,
    ...(prefersReducedMotion() ? { animation: false } : {}),
    plugins: {
      legend: {
        position: 'bottom',
        labels: { color: theme.ink, boxWidth: 12 },
      },
      tooltip: {
        callbacks: {
          label(ctx) {
            const raw = ctx.parsed && typeof ctx.parsed === 'object' ? ctx.parsed.y : ctx.parsed;
            const measure = datasetMeasures[ctx.datasetIndex] || primaryMeasure;
            const label = ctx.dataset?.label ? `${ctx.dataset.label}: ` : '';
            return `${label}${formatMeasureTick(raw, measure)}`;
          },
        },
      },
    },
  };

  if (chartJsType !== 'doughnut') {
    const stacked = type === 'stacked';
    options.scales = {
      x: {
        stacked,
        grid: { display: false },
        ticks: { color: theme.muted },
      },
      y: {
        stacked,
        grid: { color: theme.grid },
        ticks: {
          color: theme.muted,
          callback(value) {
            return formatMeasureTick(value, primaryMeasure);
          },
        },
      },
    };
    if (secondaryMeasure) {
      options.scales.y1 = {
        position: 'right',
        stacked: false,
        grid: { drawOnChartArea: false },
        ticks: {
          color: theme.muted,
          callback(value) {
            return formatMeasureTick(value, secondaryMeasure);
          },
        },
      };
    }
  }

  return {
    type: chartJsType,
    data: { labels, datasets },
    options,
  };
}

export function destroyChart(container) {
  if (!container) return;
  const prev = instances.get(container);
  if (prev && typeof prev.destroy === 'function') {
    prev.destroy();
  }
  instances.delete(container);
}

/**
 * Renders a Chart.js view and an accessible data table fallback inside container.
 */
export function renderChart(container, type, result, options = {}) {
  destroyChart(container);
  const ChartCtor = options.ChartCtor ?? (typeof globalThis !== 'undefined' ? globalThis.Chart : null);
  const theme = readChartTheme(typeof document !== 'undefined' ? document.documentElement : null);
  const config = buildChartConfig(type, result, options.state || null, theme);

  if (!config) {
    container.replaceChildren(h('div', { class: 'olap-empty' },
      h('h2', {}, 'No numeric values to chart'),
      h('p', {}, 'Try choosing a numeric measure or clearing filters to see a chart.')));
    return null;
  }

  const suggested = suggestChartType(result, options.state || null);
  const titles = { bar: 'Bar chart', line: 'Line chart', stacked: 'Stacked bar chart', pie: 'Share chart' };
  const label = `${titles[type] || 'Chart'}: ${options.caption || 'Analysis results'}`;
  const canvas = h('canvas', { role: 'img', 'aria-label': label });
  const wrap = h('div', { class: 'olap-chart-wrap' }, canvas);

  const tableHost = h('div', { class: 'olap-chart-table-host' });
  renderFlat(tableHost, result, { ...options, caption: `${options.caption || 'Results'} (data table)` });
  const details = h('details', { class: 'olap-chart-table' },
    h('summary', {}, 'View chart data table'),
    tableHost);

  const headerMeta = [
    h('span', { class: 'olap-chart-caption' }, options.caption || titles[type] || 'Chart'),
    suggested === type ? h('span', { class: 'olap-chip-org olap-good' }, 'Suggested for this view') : null,
  ];

  container.replaceChildren(
    h('div', { class: 'olap-chart-card' },
      h('div', { class: 'olap-chart-head' }, ...headerMeta),
      wrap,
      details));

  if (typeof ChartCtor === 'function') {
    if (ChartCtor.defaults) {
      ChartCtor.defaults.color = theme.muted;
      ChartCtor.defaults.borderColor = theme.grid;
      if (ChartCtor.defaults.font) ChartCtor.defaults.font.family = theme.font;
    }
    const chart = new ChartCtor(canvas, config);
    instances.set(container, chart);
    return chart;
  }
  return null;
}

export const CHART_VIEWS = [
  { key: 'bar', label: 'Bar chart', render: (el, result, o) => renderChart(el, 'bar', result, o) },
  { key: 'line', label: 'Line chart', render: (el, result, o) => renderChart(el, 'line', result, o) },
  { key: 'stacked', label: 'Stacked bar', render: (el, result, o) => renderChart(el, 'stacked', result, o) },
  { key: 'pie', label: 'Share (doughnut)', render: (el, result, o) => renderChart(el, 'pie', result, o) },
];
