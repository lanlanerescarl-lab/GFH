/**
 * Super Admin chart setup (SA.3b-2).
 * Reuses the locally vendored Chart.js and shared Admin palette tokens
 * (--chart-1 .. --chart-4: gfh-500, gfh-800, gfh-300, gfh-200) with zero external requests.
 */

export function readChartTheme(root = typeof document !== 'undefined' ? document.documentElement : null) {
  const styles = root && typeof getComputedStyle === 'function' ? getComputedStyle(root) : null;
  const token = (name, fallback) => {
    if (!styles) {
      return fallback;
    }
    const val = styles.getPropertyValue(name);
    return val ? val.trim() || fallback : fallback;
  };

  return {
    series: [
      token('--chart-1', '#3182bd'),
      token('--chart-2', '#08519c'),
      token('--chart-3', '#6baed6'),
      token('--chart-4', '#9ecae1'),
    ],
    fillPrimary: token('--chart-1-fill', 'rgba(49, 130, 189, 0.16)'),
    grid: token('--chart-grid', '#d5e3f0'),
    ink: token('--color-ink', '#1a2a3a'),
    muted: token('--color-muted', '#4a5b6c'),
    fontBody: token('--font-body', 'Inter, system-ui, sans-serif'),
  };
}

export function buildChartConfig(canvas, theme) {
  const type = canvas.getAttribute('data-chart') || 'bar';
  const labels = (canvas.getAttribute('data-chart-labels') || '')
    .split('|')
    .map((s) => s.trim())
    .filter(Boolean);
  const rawSeries = (canvas.getAttribute('data-chart-series') || '')
    .split(';')
    .map((s) => s.trim())
    .filter(Boolean);

  const datasets = rawSeries.map((entry, index) => {
    const colonIdx = entry.indexOf(':');
    const labelPart = colonIdx >= 0 ? entry.slice(0, colonIdx) : `Series ${index + 1}`;
    const valuesPart = colonIdx >= 0 ? entry.slice(colonIdx + 1) : entry;
    const data = valuesPart.split(',').map((v) => {
      const n = Number(v.trim());
      return Number.isFinite(n) ? n : 0;
    });
    const color = theme.series[index % theme.series.length];
    return {
      label: labelPart.trim(),
      data,
      borderColor: color,
      backgroundColor: type === 'line' ? theme.fillPrimary : color,
      borderWidth: 2,
      tension: 0.3,
      fill: type === 'line' && index === 0,
    };
  });

  const isSparkline = canvas.hasAttribute('data-chart-sparkline');
  return {
    type,
    data: { labels, datasets },
    options: isSparkline
      ? {
          responsive: true,
          maintainAspectRatio: false,
          plugins: { legend: { display: false }, tooltip: { enabled: false } },
          scales: { x: { display: false }, y: { display: false } },
          elements: { point: { radius: 0 } },
        }
      : {
          responsive: true,
          maintainAspectRatio: false,
          plugins: {
            legend: { position: 'bottom', labels: { color: theme.ink, boxWidth: 12 } },
          },
          scales: {
            x: { grid: { display: false }, ticks: { color: theme.muted } },
            y: { grid: { color: theme.grid }, ticks: { color: theme.muted } },
          },
        },
  };
}

export function mountSuperAdminCharts(
  root = typeof document !== 'undefined' ? document : null,
  ChartCtor = globalThis.Chart,
) {
  if (!root || !ChartCtor) {
    return [];
  }

  const theme = readChartTheme(root.documentElement || (typeof document !== 'undefined' ? document.documentElement : null));
  if (ChartCtor.defaults) {
    ChartCtor.defaults.color = theme.muted;
    ChartCtor.defaults.borderColor = theme.grid;
    if (ChartCtor.defaults.font) {
      ChartCtor.defaults.font.family = theme.fontBody;
    }
  }

  const instances = [];
  for (const canvas of root.querySelectorAll('canvas[data-chart]')) {
    const config = buildChartConfig(canvas, theme);
    instances.push(new ChartCtor(canvas, config));
  }
  return instances;
}

if (typeof document !== 'undefined') {
  const start = () => mountSuperAdminCharts(document, globalThis.Chart);
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', start);
  } else {
    start();
  }
}
