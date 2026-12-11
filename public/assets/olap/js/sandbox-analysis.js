// Sandbox only: mounts the Analysis page on the sandbox shell. The main project mounts OlapPage in its own pages.
import { OlapPage } from './olap/olap-page.js';

const root = document.getElementById('olap-root');
OlapPage.mount(root, {
  apiBase: root.dataset.apiBase,
  mode: root.dataset.mode,
  csrfToken: root.dataset.csrf,
}).catch(() => { /* the page already shows the error and a retry button */ });
