/**
 * Attribute set editor (module "Shop > Attribute sets"): groups with their attributes, the attributes not in the set
 * beside them. Attributes move by drag and drop or – without a mouse – with the up/down buttons and the "move to"
 * select; groups can be renamed, moved, added and removed (their attributes go back to the pool). On submit the
 * structure is written into the hidden field as JSON. Also: confirmation for delete forms of the list (data-wsc-confirm).
 */
import Modal from '@typo3/backend/modal.js';
import Severity from '@typo3/backend/severity.js';

const confirmModal = (title, text, okLabel, cancelLabel) => new Promise((resolve) => {
  const modal = Modal.confirm(title, text, Severity.warning, [
    { text: cancelLabel, btnClass: 'btn-default', name: 'cancel', trigger: () => { modal.hideModal(); resolve(false); } },
    { text: okLabel, btnClass: 'btn-warning', name: 'ok', trigger: () => { modal.hideModal(); resolve(true); } },
  ]);
});

// delete confirmation in the list
document.querySelectorAll('form[data-wsc-confirm]').forEach((form) => {
  form.addEventListener('submit', async (event) => {
    if (form.dataset.confirmed === '1') {
      return;
    }
    event.preventDefault();
    const button = form.querySelector('button[type=submit]');
    if (await confirmModal(form.dataset.wscConfirm, '', button ? button.textContent.trim() : 'OK', form.dataset.labelCancel || 'Cancel')) {
      form.dataset.confirmed = '1';
      form.requestSubmit();
    }
  });
});

const form = document.querySelector('[data-wsc-set-editor]');
if (form) {
  const groupsBox = form.querySelector('[data-groups]');
  const pool = form.querySelector('[data-pool]');
  const live = form.querySelector('[data-live]');
  const template = form.querySelector('[data-group-template]');
  const labels = form.dataset;
  let dirty = false;
  let counter = 0;
  let dragged = null;

  const groups = () => Array.from(groupsBox.querySelectorAll('[data-group]'));
  const groupTitle = (group) => group.querySelector('[data-group-title]').value.trim() || labels.labelNewGroup;
  const listOf = (item) => item.closest('[data-list]');
  const announce = (text) => { live.textContent = ''; window.setTimeout(() => { live.textContent = text; }, 50); };
  const changed = () => { dirty = true; refresh(); };
  // attributes in the set when the page was loaded: removing one with values asks first
  const initiallyInSet = new Set(groups().flatMap((g) => Array.from(g.querySelectorAll('[data-attribute]')).map((a) => a.dataset.uid)));

  /** Rebuilds every "move to" select (group titles may have changed) and the empty-group hints. */
  const refresh = () => {
    const targets = groups().map((group, index) => ({ value: String(index), label: groupTitle(group) }));
    targets.push({ value: 'pool', label: labels.labelPool });
    form.querySelectorAll('[data-attribute]').forEach((item) => {
      const select = item.querySelector('[data-move]');
      const list = listOf(item);
      const current = list === pool ? 'pool' : String(groups().indexOf(list.closest('[data-group]')));
      select.replaceChildren(new Option(labels.labelMove + ' …', '', true, true));
      targets.filter((t) => t.value !== current).forEach((t) => select.add(new Option(t.label, t.value)));
    });
    groups().forEach((group) => {
      group.classList.toggle('wsc-set-group--empty', group.querySelector('[data-attribute]') === null);
    });
  };

  const moveTo = (item, target) => {
    const list = target === 'pool' ? pool : groups()[Number(target)]?.querySelector('[data-list]');
    if (!list) {
      return;
    }
    list.append(item);
    item.hidden = false;
    changed();
    announce(labels.labelMoved.replace('%s', item.querySelector('strong').textContent).replace('%s', target === 'pool' ? labels.labelPool : groupTitle(list.closest('[data-group]'))));
    item.querySelector('[data-move]').focus();
  };

  // buttons and selects (event delegation, also for added groups)
  form.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    if (!button) {
      return;
    }
    const item = button.closest('[data-attribute]');
    const group = button.closest('[data-group]');
    if (button.matches('[data-up]') && item?.previousElementSibling) {
      item.previousElementSibling.before(item); changed(); button.focus();
    } else if (button.matches('[data-down]') && item?.nextElementSibling) {
      item.nextElementSibling.after(item); changed(); button.focus();
    } else if (button.matches('[data-group-up]') && group?.previousElementSibling) {
      group.previousElementSibling.before(group); changed(); button.focus();
    } else if (button.matches('[data-group-down]') && group?.nextElementSibling) {
      group.nextElementSibling.after(group); changed(); button.focus();
    } else if (button.matches('[data-group-remove]') && group) {
      group.querySelectorAll('[data-attribute]').forEach((attribute) => pool.append(attribute));
      group.remove(); changed();
      form.querySelector('[data-add-group]')?.focus();
    } else if (button.matches('[data-add-group]')) {
      const clone = template.content.firstElementChild.cloneNode(true);
      const input = clone.querySelector('[data-group-title]');
      counter += 1;
      input.id = 'wsc-group-new-' + counter;
      clone.querySelector('label').htmlFor = input.id;
      groupsBox.append(clone); changed();
      input.focus();
    }
  });
  form.addEventListener('change', (event) => {
    if (event.target.matches('[data-move]') && event.target.value !== '') {
      moveTo(event.target.closest('[data-attribute]'), event.target.value);
    } else if (event.target.matches('[data-group-title]')) {
      changed();
    }
  });
  form.addEventListener('input', (event) => {
    if (event.target.matches('[data-filter]')) {
      const term = event.target.value.trim().toLowerCase();
      pool.querySelectorAll('[data-attribute]').forEach((item) => {
        item.hidden = term !== '' && !item.dataset.label.toLowerCase().includes(term);
      });
    } else if (event.target.name === 'title') {
      dirty = true;
    }
  });

  // drag and drop: insert before the item under the pointer, else at the end of the list
  form.addEventListener('dragstart', (event) => {
    dragged = event.target.closest('[data-attribute]');
    if (dragged) {
      event.dataTransfer.effectAllowed = 'move';
      event.dataTransfer.setData('text/plain', dragged.dataset.uid);
      window.setTimeout(() => dragged?.classList.add('wsc-set-attr--dragging'), 0);
    }
  });
  form.addEventListener('dragend', () => {
    dragged?.classList.remove('wsc-set-attr--dragging');
    form.querySelectorAll('.wsc-set-list--over').forEach((l) => l.classList.remove('wsc-set-list--over'));
    dragged = null;
  });
  form.addEventListener('dragover', (event) => {
    const list = event.target.closest('[data-list]') ?? event.target.closest('[data-group]')?.querySelector('[data-list]');
    if (!dragged || !list) {
      return;
    }
    event.preventDefault();
    form.querySelectorAll('.wsc-set-list--over').forEach((l) => l !== list && l.classList.remove('wsc-set-list--over'));
    list.classList.add('wsc-set-list--over');
    const after = Array.from(list.querySelectorAll('[data-attribute]:not(.wsc-set-attr--dragging)')).find((item) => {
      const box = item.getBoundingClientRect();
      return event.clientY < box.top + box.height / 2;
    });
    after ? after.before(dragged) : list.append(dragged);
  });
  form.addEventListener('drop', (event) => {
    if (dragged) {
      event.preventDefault();
      changed();
    }
  });

  form.addEventListener('submit', async (event) => {
    const structure = groups().map((group) => ({
      uid: Number(group.dataset.uid || 0),
      title: group.querySelector('[data-group-title]').value.trim(),
      attributes: Array.from(group.querySelectorAll('[data-attribute]')).map((a) => Number(a.dataset.uid)),
    }));
    form.querySelector('[data-structure]').value = JSON.stringify(structure);
    if (form.dataset.confirmed === '1') {
      return;
    }
    const losing = Array.from(pool.querySelectorAll('[data-attribute]'))
      .filter((a) => initiallyInSet.has(a.dataset.uid) && Number(a.dataset.products) > 0)
      .map((a) => a.querySelector('strong').textContent + ' (' + a.dataset.products + ')');
    if (losing.length > 0) {
      event.preventDefault();
      if (await confirmModal(labels.labelConfirmTitle, labels.labelConfirmText + ' ' + losing.join(', '), labels.labelConfirmOk, labels.labelCancel)) {
        form.dataset.confirmed = '1';
        dirty = false;
        form.requestSubmit();
      }
      return;
    }
    dirty = false;
  });
  window.addEventListener('beforeunload', (event) => {
    if (dirty) {
      event.preventDefault();
      event.returnValue = labels.labelUnsaved;
    }
  });

  refresh();
}
