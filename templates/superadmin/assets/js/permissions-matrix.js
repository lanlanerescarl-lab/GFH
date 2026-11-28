// Super Admin role-permission matrix checkbox consistency (ES module, no globals, no HTML sinks).
// Keeps View, Edit and Delete checkboxes consistent in one module row while the server remains
// the authoritative validator: Edit requires View, and Delete requires Edit.

/**
 * Pure helper computing the consistent { view, edit, delete } state for one module row
 * after a single checkbox changes.
 *
 * @param {{ view: boolean, edit: boolean, delete: boolean }} flags
 * @param {'view'|'edit'|'delete'} changedAction
 * @returns {{ view: boolean, edit: boolean, delete: boolean }}
 */
export function reconcileModuleFlags(flags, changedAction) {
  let view = Boolean(flags.view);
  let edit = Boolean(flags.edit);
  let del = Boolean(flags.delete);

  if (changedAction === 'delete' && del) {
    edit = true;
    view = true;
  } else if (changedAction === 'edit') {
    if (edit) {
      view = true;
    } else {
      del = false;
    }
  } else if (changedAction === 'view' && !view) {
    edit = false;
    del = false;
  }

  return { view, edit, delete: del };
}

/**
 * Wires change listeners on permission matrix forms so checking Edit ticks View, checking Delete
 * ticks View and Edit, unchecking View clears Edit and Delete, and unchecking Edit clears Delete.
 */
export function initPermissionsMatrix(root = document) {
  if (!root || typeof root.addEventListener !== 'function') {
    return null;
  }

  const onChange = (event) => {
    const target = event.target;
    if (!target || typeof target.getAttribute !== 'function') {
      return;
    }

    const action = target.getAttribute('data-sa-perm-action');
    if (action !== 'view' && action !== 'edit' && action !== 'delete') {
      return;
    }

    const row = typeof target.closest === 'function' ? target.closest('[data-sa-perm-row]') : null;
    if (!row || typeof row.querySelectorAll !== 'function') {
      return;
    }

    const boxes = {};
    for (const input of row.querySelectorAll('input[type="checkbox"][data-sa-perm-action]')) {
      const key = input.getAttribute('data-sa-perm-action');
      if (key === 'view' || key === 'edit' || key === 'delete') {
        boxes[key] = input;
      }
    }

    const next = reconcileModuleFlags(
      {
        view: Boolean(boxes.view?.checked),
        edit: Boolean(boxes.edit?.checked),
        delete: Boolean(boxes.delete?.checked),
      },
      action,
    );

    if (boxes.view) {
      boxes.view.checked = next.view;
    }
    if (boxes.edit) {
      boxes.edit.checked = next.edit;
    }
    if (boxes.delete) {
      boxes.delete.checked = next.delete;
    }
  };

  root.addEventListener('change', onChange);

  return { onChange };
}

if (typeof document !== 'undefined') {
  initPermissionsMatrix(document);
}
