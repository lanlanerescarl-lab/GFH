import { OlapPage } from './olap/olap-page.js';

const root = document.getElementById('olap-root');
if (root) {
  OlapPage.mount(root, {
    apiBase: root.dataset.apiBase || '',
    mode: root.dataset.mode || 'group',
    csrfToken: root.dataset.csrf || '',
  }).catch(() => {
    // OlapPage.mount renders an accessible alert card inside #olap-root on startup failure.
  });
}
