/**
 * TYPO3 v14 backend condition tree editor for shop price rules (cart rule fields "conditions" and "actions", form
 * element RuleConditionsElement). Written by DeepSeek from a fixed contract, reviewed; the PHP side
 * (ConditionTree::normalize) re-checks everything on save, so this file only has to produce the shape below.
 *
 * JSON contract (root is always a group):
 * group:     {"type":"group","aggregator":"all"|"any","value":true|false,"conditions":[…]}
 * cart:      {"type":"cart","attribute":"…","operator":"…","value":"…"}
 * product:   {"type":"product","attribute":"…","operator":"…","value":"…"}
 * found:     {"type":"found","value":true|false,"aggregator":"all"|"any","conditions":[…]}
 * subselect: {"type":"subselect","attribute":"qty"|"row_total","operator":"…","value":"…","aggregator":"all"|"any","conditions":[…]}
 */
const addSelectMap = new WeakMap();
const nodeElementMap = new WeakMap();

export function mount(container) {
  if (!container || container.dataset.wscMounted === '1') return;

  container.dataset.wscMounted = '1';

  const hiddenInput = container.querySelector('input[type="hidden"][data-wsc-conditions-value]');
  if (!hiddenInput) return;

  const mode = container.dataset.mode === 'actions' ? 'actions' : 'cart';

  let options;
  try {
    options = JSON.parse(container.dataset.options || '{}');
  } catch {
    options = {};
  }

  let labels;
  try {
    labels = JSON.parse(container.dataset.labels || '{}');
  } catch {
    labels = {};
  }

  const L = labels;
  const cartAttributes = Array.isArray(options.cartAttributes) ? options.cartAttributes : [];
  const productAttributes = Array.isArray(options.productAttributes) ? options.productAttributes : [];
  const subselectAttributes = Array.isArray(options.subselectAttributes) ? options.subselectAttributes : [];
  const operators = options.operators || {};

  const allOption = { value: 'all', label: L.all };
  const anyOption = { value: 'any', label: L.any };
  const trueOption = { value: 'true', label: L['true'] };
  const falseOption = { value: 'false', label: L['false'] };

  function getAllowedTypes(insideRestricted) {
    if (mode === 'actions') {
      return { group: true, product: true, cart: false, found: false, subselect: false };
    }
    if (insideRestricted) {
      return { group: true, product: true, cart: false, found: false, subselect: false };
    }
    return { group: true, product: false, cart: true, found: true, subselect: true };
  }

  function firstOperator(kind) {
    const ops = operators[kind] || [];
    return ops.length ? ops[0].value : '';
  }

  function defaultValueForKind(kind) {
    return kind === 'boolean' ? '1' : '';
  }

  function defaultGroup() {
    return { type: 'group', aggregator: 'all', value: true, conditions: [] };
  }

  function defaultFound() {
    return { type: 'found', value: true, aggregator: 'all', conditions: [] };
  }

  function defaultSubselect() {
    const firstSub = subselectAttributes.length ? subselectAttributes[0].value : 'qty';
    return {
      type: 'subselect',
      attribute: firstSub,
      operator: firstOperator('number'),
      value: '',
      aggregator: 'all',
      conditions: []
    };
  }

  function newLeaf(type, attribute) {
    const list = type === 'cart' ? cartAttributes : productAttributes;
    const meta = list.find((item) => item.value === attribute);
    const kind = meta ? meta.kind : null;
    return {
      type,
      attribute,
      operator: kind ? firstOperator(kind) : '',
      value: kind ? defaultValueForKind(kind) : ''
    };
  }

  function normalizeGroup(raw) {
    const aggregator = raw.aggregator === 'any' ? 'any' : 'all';
    let value = raw.value;
    if (value === 'true') value = true;
    else if (value === 'false') value = false;
    else if (value !== true && value !== false) value = true;
    return { type: 'group', aggregator, value, conditions: [] };
  }

  function normalizeFound(raw) {
    const aggregator = raw.aggregator === 'any' ? 'any' : 'all';
    let value = raw.value;
    if (value === 'true') value = true;
    else if (value === 'false') value = false;
    else if (value !== true && value !== false) value = true;
    return { type: 'found', value, aggregator, conditions: [] };
  }

  function normalizeSubselect(raw) {
    const firstSub = subselectAttributes.length ? subselectAttributes[0].value : 'qty';
    return {
      type: 'subselect',
      attribute: raw.attribute != null ? String(raw.attribute) : firstSub,
      operator: raw.operator != null ? String(raw.operator) : firstOperator('number'),
      value: raw.value != null ? String(raw.value) : '',
      aggregator: raw.aggregator === 'any' ? 'any' : 'all',
      conditions: []
    };
  }

  function normalizeLeaf(raw, type) {
    const list = type === 'cart' ? cartAttributes : productAttributes;
    const meta = list.find((item) => item.value === raw.attribute);
    const kind = meta ? meta.kind : null;
    return {
      type,
      attribute: raw.attribute != null ? String(raw.attribute) : '',
      operator: raw.operator != null ? String(raw.operator) : (kind ? firstOperator(kind) : ''),
      value: raw.value != null ? String(raw.value) : (kind ? defaultValueForKind(kind) : '')
    };
  }

  function filterConditions(parent, children, insideRestricted) {
    const allowed = getAllowedTypes(insideRestricted);
    const result = [];

    for (const raw of children || []) {
      if (!raw || typeof raw !== 'object') continue;
      const type = raw.type;
      if (!allowed[type]) continue;

      if (type === 'group') {
        const node = normalizeGroup(raw);
        node.conditions = filterConditions(node, raw.conditions, insideRestricted);
        result.push(node);
      } else if (type === 'found') {
        const node = normalizeFound(raw);
        node.conditions = filterConditions(node, raw.conditions, true);
        result.push(node);
      } else if (type === 'subselect') {
        const node = normalizeSubselect(raw);
        node.conditions = filterConditions(node, raw.conditions, true);
        result.push(node);
      } else if (type === 'cart' || type === 'product') {
        result.push(normalizeLeaf(raw, type));
      }
    }

    return result;
  }

  function parseInitial(value) {
    if (!value) return defaultGroup();

    let data;
    try {
      data = JSON.parse(value);
    } catch {
      return defaultGroup();
    }

    if (!data || data.type !== 'group') return defaultGroup();

    const root = normalizeGroup(data);
    root.conditions = filterConditions(root, data.conditions, false);
    return root;
  }

  let root = parseInitial(hiddenInput.value);
  let editorEl = null;

  function serialize() {
    hiddenInput.value = root.conditions.length === 0 ? '' : JSON.stringify(root);
    hiddenInput.dispatchEvent(new Event('change', { bubbles: true }));
  }

  // the server drops a condition whose number it cannot read (ConditionTree::normalize): show that before saving
  function markNumber(input) {
    const valid = /^-?\d{1,12}([.,]\d{1,6})?$/.test(input.value.trim());
    input.classList.toggle('is-invalid', !valid);
    input.setAttribute('aria-invalid', valid ? 'false' : 'true');
  }

  function text(value) {
    return document.createTextNode(value);
  }

  function createOption(value, label) {
    const option = document.createElement('option');
    option.value = value;
    option.textContent = label;
    return option;
  }

  function createOptgroup(label) {
    const optgroup = document.createElement('optgroup');
    optgroup.label = label;
    return optgroup;
  }

  function createSelect(optionList, currentValue, ariaLabel) {
    const select = document.createElement('select');
    select.className = 'form-select form-select-sm';
    select.setAttribute('aria-label', ariaLabel);

    for (const item of optionList) {
      select.appendChild(createOption(item.value, item.label));
    }

    const value = currentValue == null ? '' : String(currentValue);
    if (value && !optionList.some((item) => String(item.value) === value)) {
      select.appendChild(createOption(value, value));
    }
    select.value = value;

    return select;
  }

  function getNodeDescription(node) {
    if (node.type === 'group') {
      return `${L['if']} ${node.aggregator === 'all' ? L.all : L.any}`;
    }
    if (node.type === 'found') return L.found;
    if (node.type === 'subselect') return L.addSubselect;
    if (node.type === 'cart' || node.type === 'product') {
      const list = node.type === 'cart' ? cartAttributes : productAttributes;
      const meta = list.find((item) => item.value === node.attribute);
      return meta ? meta.label : `${L.unknown} ${node.attribute}`;
    }
    return '';
  }

  function createRemoveButton(parent, node) {
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-default btn-sm';
    button.textContent = L.remove;
    button.setAttribute('aria-label', `${L.remove}: ${getNodeDescription(node)}`);

    button.addEventListener('click', () => {
      const index = parent.conditions.indexOf(node);
      if (index !== -1) parent.conditions.splice(index, 1);
      serialize();
      render();
      const addSelect = addSelectMap.get(parent);
      if (addSelect) addSelect.focus();
    });

    return button;
  }

  function createValueControl(attrMeta, node) {
    const kind = attrMeta.kind;

    if (kind === 'list') {
      const select = document.createElement('select');
      select.className = 'form-select form-select-sm';
      select.multiple = true;
      const choices = Array.isArray(attrMeta.choices) ? attrMeta.choices : [];
      select.size = Math.max(1, Math.min(6, choices.length));
      select.setAttribute('aria-label', L.value);

      const selectedValues = node.value ? String(node.value).split(',') : [];
      for (const choice of choices) {
        const option = createOption(choice.value, choice.label);
        if (selectedValues.includes(choice.value)) option.selected = true;
        select.appendChild(option);
      }

      select.addEventListener('change', () => {
        node.value = Array.from(select.selectedOptions).map((option) => option.value).join(',');
        serialize();
      });

      return select;
    }

    if (kind === 'boolean') {
      const select = createSelect(
        [
          { value: '1', label: L.yes },
          { value: '0', label: L.no }
        ],
        node.value === '0' ? '0' : '1',
        L.value
      );

      select.addEventListener('change', (event) => {
        node.value = event.target.value;
        serialize();
      });

      return select;
    }

    const input = document.createElement('input');
    input.type = 'text';
    input.className = 'form-control form-control-sm';
    input.value = node.value != null ? node.value : '';
    input.setAttribute('aria-label', L.value);
    if (kind === 'number') {
      input.inputMode = 'decimal';
      markNumber(input);
    }

    input.addEventListener('input', (event) => {
      node.value = event.target.value;
      if (kind === 'number') markNumber(input);
      serialize();
    });

    return input;
  }

  function renderLeaf(parent, node) {
    const li = document.createElement('li');
    li.className = 'wsc-conditions__node';

    const row = document.createElement('div');
    row.className = 'wsc-conditions__row';

    const attrList = node.type === 'cart' ? cartAttributes : productAttributes;
    const attrMeta = attrList.find((item) => item.value === node.attribute);

    const label = document.createElement('span');
    label.className = 'wsc-conditions__label';
    label.textContent = attrMeta ? attrMeta.label : `${L.unknown} ${node.attribute}`;
    row.appendChild(label);

    if (!attrMeta) {
      const operatorInput = document.createElement('input');
      operatorInput.type = 'text';
      operatorInput.className = 'form-control form-control-sm';
      operatorInput.value = node.operator != null ? node.operator : '';
      operatorInput.setAttribute('aria-label', L.operator);
      operatorInput.addEventListener('input', (event) => {
        node.operator = event.target.value;
        serialize();
      });
      row.appendChild(operatorInput);

      const valueInput = document.createElement('input');
      valueInput.type = 'text';
      valueInput.className = 'form-control form-control-sm';
      valueInput.value = node.value != null ? node.value : '';
      valueInput.setAttribute('aria-label', L.value);
      valueInput.addEventListener('input', (event) => {
        node.value = event.target.value;
        serialize();
      });
      row.appendChild(valueInput);
    } else {
      const operatorSelect = createSelect(operators[attrMeta.kind] || [], node.operator, L.operator);
      operatorSelect.addEventListener('change', (event) => {
        node.operator = event.target.value;
        serialize();
      });
      row.appendChild(operatorSelect);
      row.appendChild(createValueControl(attrMeta, node));
    }

    row.appendChild(createRemoveButton(parent, node));
    li.appendChild(row);

    nodeElementMap.set(node, li);
    return li;
  }

  function renderAddSelectItem(parent, insideRestricted) {
    const li = document.createElement('li');
    li.className = 'wsc-conditions__add';

    const select = document.createElement('select');
    select.className = 'form-select form-select-sm';
    select.setAttribute('aria-label', L.add);

    select.appendChild(createOption('', L.add));

    const allowed = getAllowedTypes(insideRestricted);

    if (allowed.group) {
      select.appendChild(createOption('__group', L.addGroup));
    }

    if (allowed.cart && cartAttributes.length) {
      const group = createOptgroup(L.cartGroup);
      for (const attr of cartAttributes) {
        group.appendChild(createOption(`__cart:${attr.value}`, attr.label));
      }
      select.appendChild(group);
    }

    if (allowed.product && productAttributes.length) {
      const group = createOptgroup(L.productGroup);
      for (const attr of productAttributes) {
        group.appendChild(createOption(`__product:${attr.value}`, attr.label));
      }
      select.appendChild(group);
    }

    if (allowed.found) {
      select.appendChild(createOption('__found', L.addFound));
    }

    if (allowed.subselect) {
      select.appendChild(createOption('__subselect', L.addSubselect));
    }

    select.addEventListener('change', () => {
      const value = select.value;
      if (!value) return;

      let newNode = null;
      if (value === '__group') newNode = defaultGroup();
      else if (value === '__found') newNode = defaultFound();
      else if (value === '__subselect') newNode = defaultSubselect();
      else if (value.startsWith('__cart:')) newNode = newLeaf('cart', value.slice('__cart:'.length));
      else if (value.startsWith('__product:')) newNode = newLeaf('product', value.slice('__product:'.length));

      select.value = '';

      if (!newNode) return;

      parent.conditions.push(newNode);
      serialize();
      render();

      const nodeEl = nodeElementMap.get(newNode);
      if (nodeEl) {
        const firstControl = nodeEl.querySelector('select, input, button');
        if (firstControl) firstControl.focus();
      }
    });

    addSelectMap.set(parent, select);
    li.appendChild(select);
    return li;
  }

  function renderGroup(parent, node, insideRestricted, isRoot) {
    const containerEl = isRoot ? document.createElement('div') : document.createElement('li');
    containerEl.className = isRoot ? 'wsc-conditions__group' : 'wsc-conditions__node';

    const row = document.createElement('div');
    row.className = 'wsc-conditions__row';

    row.appendChild(text(L['if']));
    row.appendChild(text(' '));

    const aggregatorSelect = createSelect([allOption, anyOption], node.aggregator, L.combination);
    aggregatorSelect.addEventListener('change', (event) => {
      node.aggregator = event.target.value;
      serialize();
    });
    row.appendChild(aggregatorSelect);

    row.appendChild(text(' '));
    row.appendChild(text(L.ofTheseConditions));
    row.appendChild(text(' '));

    const valueSelect = createSelect(
      [trueOption, falseOption],
      node.value === true || node.value === 'true' ? 'true' : 'false',
      L.result
    );
    valueSelect.addEventListener('change', (event) => {
      node.value = event.target.value === 'true';
      serialize();
    });
    row.appendChild(valueSelect);
    row.appendChild(text(':'));

    if (!isRoot) {
      row.appendChild(createRemoveButton(parent, node));
    }

    containerEl.appendChild(row);

    if (isRoot && node.conditions.length === 0) {
      const hint = document.createElement('p');
      hint.className = 'wsc-conditions__hint';
      hint.textContent = mode === 'cart' ? L.empty : L.emptyActions;
      containerEl.appendChild(hint);
    }

    const list = document.createElement('ul');
    list.className = 'wsc-conditions__list';

    for (const child of node.conditions) {
      list.appendChild(renderChildNode(node, child, insideRestricted));
    }

    list.appendChild(renderAddSelectItem(node, insideRestricted));
    containerEl.appendChild(list);

    nodeElementMap.set(node, containerEl);
    return containerEl;
  }

  function renderFound(parent, node) {
    const li = document.createElement('li');
    li.className = 'wsc-conditions__node';

    const row = document.createElement('div');
    row.className = 'wsc-conditions__row';

    row.appendChild(text(L.itemFoundPrefix));
    row.appendChild(text(' '));

    const foundSelect = createSelect(
      [
        { value: 'true', label: L.found },
        { value: 'false', label: L.notFound }
      ],
      node.value === true || node.value === 'true' ? 'true' : 'false',
      L.found
    );
    foundSelect.addEventListener('change', (event) => {
      node.value = event.target.value === 'true';
      serialize();
    });
    row.appendChild(foundSelect);

    row.appendChild(text(' '));
    row.appendChild(text(L.itemFoundSuffix));
    row.appendChild(text(' '));

    const aggregatorSelect = createSelect([allOption, anyOption], node.aggregator, L.combination);
    aggregatorSelect.addEventListener('change', (event) => {
      node.aggregator = event.target.value;
      serialize();
    });
    row.appendChild(aggregatorSelect);

    row.appendChild(text(' '));
    row.appendChild(text(L.ofTheseConditions));
    row.appendChild(text(':'));
    row.appendChild(createRemoveButton(parent, node));

    li.appendChild(row);

    const list = document.createElement('ul');
    list.className = 'wsc-conditions__list';

    for (const child of node.conditions) {
      list.appendChild(renderChildNode(node, child, true));
    }

    list.appendChild(renderAddSelectItem(node, true));
    li.appendChild(list);

    nodeElementMap.set(node, li);
    return li;
  }

  function renderSubselect(parent, node) {
    const li = document.createElement('li');
    li.className = 'wsc-conditions__node';

    const row = document.createElement('div');
    row.className = 'wsc-conditions__row';

    row.appendChild(text(L.subselectPrefix));
    row.appendChild(text(' '));

    const attributeSelect = createSelect(
      subselectAttributes.map((item) => ({ value: item.value, label: item.label })),
      node.attribute,
      L.attribute
    );
    attributeSelect.addEventListener('change', (event) => {
      node.attribute = event.target.value;
      serialize();
    });
    row.appendChild(attributeSelect);

    row.appendChild(text(' '));

    const operatorSelect = createSelect(operators.number || [], node.operator, L.operator);
    operatorSelect.addEventListener('change', (event) => {
      node.operator = event.target.value;
      serialize();
    });
    row.appendChild(operatorSelect);

    row.appendChild(text(' '));

    const valueInput = document.createElement('input');
    valueInput.type = 'text';
    valueInput.inputMode = 'decimal';
    valueInput.className = 'form-control form-control-sm';
    valueInput.value = node.value != null ? node.value : '';
    valueInput.setAttribute('aria-label', L.value);
    markNumber(valueInput);
    valueInput.addEventListener('input', (event) => {
      node.value = event.target.value;
      markNumber(valueInput);
      serialize();
    });
    row.appendChild(valueInput);

    row.appendChild(text(' '));
    row.appendChild(text(L.subselectMiddle));
    row.appendChild(text(' '));

    const aggregatorSelect = createSelect([allOption, anyOption], node.aggregator, L.combination);
    aggregatorSelect.addEventListener('change', (event) => {
      node.aggregator = event.target.value;
      serialize();
    });
    row.appendChild(aggregatorSelect);

    row.appendChild(text(' '));
    row.appendChild(text(L.ofTheseConditions));
    row.appendChild(text(':'));
    row.appendChild(createRemoveButton(parent, node));

    li.appendChild(row);

    const list = document.createElement('ul');
    list.className = 'wsc-conditions__list';

    for (const child of node.conditions) {
      list.appendChild(renderChildNode(node, child, true));
    }

    list.appendChild(renderAddSelectItem(node, true));
    li.appendChild(list);

    nodeElementMap.set(node, li);
    return li;
  }

  function renderChildNode(parent, child, insideRestricted) {
    if (child.type === 'group') return renderGroup(parent, child, insideRestricted, false);
    if (child.type === 'found') return renderFound(parent, child);
    if (child.type === 'subselect') return renderSubselect(parent, child);
    if (child.type === 'cart' || child.type === 'product') return renderLeaf(parent, child);
    return null;
  }

  function render() {
    if (!editorEl) {
      editorEl = document.createElement('div');
      editorEl.className = 'wsc-conditions';
      container.appendChild(editorEl);
    }

    editorEl.replaceChildren();
    editorEl.appendChild(renderGroup(null, root, false, true));
  }

  render();
}

document.querySelectorAll('[data-wsc-conditions]').forEach(mount);