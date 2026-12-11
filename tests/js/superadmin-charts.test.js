import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { dirname, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

import {
  buildChartConfig,
  mountSuperAdminCharts,
  readChartTheme,
} from '../../templates/superadmin/assets/js/charts.js';

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');

function makeCanvas(attrs) {
  return {
    attrs: { ...attrs },
    getAttribute(name) {
      return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null;
    },
    hasAttribute(name) {
      return Object.prototype.hasOwnProperty.call(this.attrs, name);
    },
  };
}

test('buildChartConfig parses line chart and sparkline without axes', () => {
  const theme = readChartTheme(null);

  const trendCanvas = makeCanvas({
    'data-chart': 'line',
    'data-chart-labels': '01 Dec|02 Dec|03 Dec',
    'data-chart-series': 'Gross profit (₱):100.50,200.00,300.25;Net sales (₱):500.00,600.00,700.00',
  });
  const trendConfig = buildChartConfig(trendCanvas, theme);
  assert.equal(trendConfig.type, 'line');
  assert.deepEqual(trendConfig.data.labels, ['01 Dec', '02 Dec', '03 Dec']);
  assert.equal(trendConfig.data.datasets.length, 2);
  assert.equal(trendConfig.data.datasets[0].label, 'Gross profit (₱)');
  assert.deepEqual(trendConfig.data.datasets[0].data, [100.5, 200, 300.25]);
  assert.equal(trendConfig.data.datasets[0].borderColor, theme.series[0]);
  assert.equal(trendConfig.data.datasets[1].borderColor, theme.series[1]);
  assert.equal(trendConfig.options.scales.x.grid.display, false);
  assert.equal(trendConfig.options.plugins.legend.position, 'bottom');

  const sparkCanvas = makeCanvas({
    'data-chart': 'line',
    'data-chart-sparkline': '',
    'data-chart-labels': '01 Dec|02 Dec',
    'data-chart-series': 'Net sales:100,250',
  });
  const sparkConfig = buildChartConfig(sparkCanvas, theme);
  assert.equal(sparkConfig.options.scales.x.display, false);
  assert.equal(sparkConfig.options.scales.y.display, false);
  assert.equal(sparkConfig.options.plugins.legend.display, false);
  assert.equal(sparkConfig.options.plugins.tooltip.enabled, false);
  assert.equal(sparkConfig.options.elements.point.radius, 0);
});

test('mountSuperAdminCharts initializes Chart instances and applies theme defaults', () => {
  const calls = [];
  class FakeChart {
    static defaults = { color: '', borderColor: '', font: { family: '' } };
    constructor(canvas, config) {
      calls.push({ canvas, config });
    }
  }

  const barCanvas = makeCanvas({
    'data-chart': 'bar',
    'data-chart-labels': 'Alpha|Beta',
    'data-chart-series': 'Net sales (₱):1200,800',
  });

  const fakeDoc = {
    documentElement: null,
    querySelectorAll(selector) {
      assert.equal(selector, 'canvas[data-chart]');
      return [barCanvas];
    },
  };

  const instances = mountSuperAdminCharts(fakeDoc, FakeChart);
  assert.equal(instances.length, 1);
  assert.equal(calls.length, 1);
  assert.equal(calls[0].config.type, 'bar');
  assert.notEqual(FakeChart.defaults.color, '');
  assert.notEqual(FakeChart.defaults.font.family, '');
});

test('charts.js uses no innerHTML sinks or external hosts', () => {
  const source = readFileSync(resolve(root, 'templates/superadmin/assets/js/charts.js'), 'utf8');
  assert.equal(source.includes('innerHTML'), false);
  assert.equal(source.includes('outerHTML'), false);
  assert.equal(source.includes('insertAdjacentHTML'), false);
  assert.equal(/https?:\/\//i.test(source), false);
});
