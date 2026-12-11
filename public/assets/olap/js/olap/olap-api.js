// Talks to the module's API handler. The host gives the address and the CSRF token; nothing here knows about SQL.

export class ApiError extends Error {
  constructor(error, status) {
    super(error.message);
    this.name = 'ApiError';
    this.code = error.code;
    this.fields = error.fields || {};
    this.status = status;
  }
}

/**
 * @param {{apiBase: string, csrfToken: string, fetchImpl?: typeof fetch}} options
 * apiBase is the address the host mounted the handler at; it may carry a query string.
 */
export function createApi({ apiBase, csrfToken, fetchImpl }) {
  const doFetch = fetchImpl || ((...args) => fetch(...args));
  const controllers = new Map();

  /** Sends one request. A newer request with the same key cancels the older one. */
  async function call(payload, key = null) {
    let signal;
    if (key !== null) {
      controllers.get(key)?.abort();
      const controller = new AbortController();
      controllers.set(key, controller);
      signal = controller.signal;
    }
    let response;
    try {
      response = await doFetch(apiBase, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken },
        body: JSON.stringify(payload),
        credentials: 'same-origin',
        signal,
      });
    } catch (error) {
      if (error.name === 'AbortError') throw error;
      throw new ApiError({ code: 'network', message: 'The server could not be reached. Check your connection and try again.' }, 0);
    }
    let body;
    try {
      body = await response.json();
    } catch {
      throw new ApiError({ code: 'bad_response', message: 'The server sent an answer that could not be read.' }, response.status);
    }
    if (!body.ok) throw new ApiError(body.error, response.status);
    return body.data;
  }

  /** Downloads a CSV through the export action. A byte-order mark is added so spreadsheets read UTF-8 correctly. */
  async function exportCsv(request) {
    const data = await call({ action: 'export_csv', request });
    return { filename: data.filename, blob: new Blob(['\uFEFF', data.content], { type: data.mime }) };
  }

  return { call, exportCsv };
}
