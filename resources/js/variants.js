// Seller product form: option types -> generated variant rows (plain JS, no framework).
// Markup: see resources/views/seller/products/_variants.blade.php

function slug(text) {
    return String(text).trim().toUpperCase().replace(/[^A-Z0-9]+/g, '-').replace(/^-|-$/g, '');
}

function cartesian(lists) {
    return lists.reduce((acc, list) => acc.flatMap((combo) => list.map((v) => combo.concat([v]))), [[]]);
}

function initEditor(editor) {
    const toggle = editor.querySelector('[data-has-variants]');
    const section = editor.querySelector('[data-variants-section]');
    const rowsBody = editor.querySelector('[data-variant-rows]');
    const template = editor.querySelector('[data-variant-template]');
    const empty = editor.querySelector('[data-no-variants]');
    const generate = editor.querySelector('[data-generate-variants]');
    const productStock = document.querySelector('[data-product-stock]');
    const stockInput = productStock ? productStock.querySelector('input') : null;
    const stockNote = productStock ? productStock.querySelector('[data-stock-derived]') : null;
    const productSku = document.getElementById(rowsBody.dataset.productSkuInput || 'sku');

    // Options that share one stock: the product's Stock box stays, and each row says what it uses
    const shared = editor.querySelector('[data-shared-stock]');
    const sharedFields = editor.querySelector('[data-shared-stock-fields]');

    function applyShared() {
        const on = !!(shared && shared.checked);
        if (sharedFields) sharedFields.classList.toggle('hidden', !on);
        editor.querySelectorAll('[data-uses-cell]').forEach((cell) => cell.classList.toggle('hidden', !on));
        editor.querySelectorAll('[data-own-stock-cell]').forEach((cell) => cell.classList.toggle('hidden', on));
        rowsBody.querySelectorAll('[data-uses-input]').forEach((input) => {
            input.disabled = !on;
            if (input.name.endsWith('[units]')) input.required = on;
        });
        // The smallest amount belongs to the one option whose amount shoppers type
        rowsBody.querySelectorAll('[data-typed-smallest]').forEach((input) => {
            const box = input.closest('td').querySelector('[data-typed-amount]');
            (input.closest('[data-typed-smallest-box]') || input).classList.toggle('hidden', !(box && box.checked));
        });
        // A typed option's least is its smallest amount, so its "Sold from" box is not used
        rowsBody.querySelectorAll('[data-min-quantity]').forEach((input) => {
            const box = input.closest('tr').querySelector('[data-typed-amount]');
            const typedRow = on && box && box.checked;
            input.disabled = !!typedRow;
            input.closest('[data-min-quantity-box]').classList.toggle('hidden', !!typedRow);
        });
        rowsBody.querySelectorAll('input[name$="[stock_quantity]"]').forEach((input) => { input.disabled = on; });
    }

    function applyToggle() {
        const on = toggle.checked;
        const ownStock = on && !(shared && shared.checked);
        section.classList.toggle('hidden', !on);
        // Wholesale and quantity prices of a product without variants: with variants each option has its own
        const plain = document.querySelector('[data-quantity-fieldset]');
        if (plain) plain.classList.toggle('hidden', on);
        if (productStock) {
            productStock.classList.toggle('hidden', ownStock);
            if (stockInput) stockInput.disabled = ownStock;
            if (stockNote) stockNote.classList.toggle('hidden', !ownStock);
        }
        applyShared();
    }

    function refreshEmpty() {
        const count = rowsBody.querySelectorAll('[data-variant-row]').length;
        if (empty) empty.classList.toggle('hidden', count > 0);
    }

    function nextIndex() {
        let max = -1;
        rowsBody.querySelectorAll('[name^="variants["]').forEach((input) => {
            const m = input.name.match(/^variants\[(\d+)\]/);
            if (m) max = Math.max(max, parseInt(m[1], 10));
        });
        return max + 1;
    }

    function existingCombos() {
        const combos = new Set();
        rowsBody.querySelectorAll('[data-variant-row]').forEach((row) => {
            combos.add(normalise(row.dataset.attributes));
        });
        return combos;
    }

    function normalise(json) {
        try {
            const obj = JSON.parse(json || '{}');
            return JSON.stringify(Object.keys(obj).map((k) => [k.trim().toLowerCase(), String(obj[k]).trim().toLowerCase()]));
        } catch (e) {
            return '';
        }
    }

    function readOptions() {
        const options = [];
        editor.querySelectorAll('[data-option-types] > div').forEach((box) => {
            const name = box.querySelector('[data-option-name]').value.trim();
            const values = box.querySelector('[data-option-values]').value.split(',').map((v) => v.trim()).filter(Boolean);
            if (name && values.length) options.push({ name, values: [...new Set(values)] });
        });
        return options.slice(0, 3);
    }

    function addRow(attributes) {
        const index = nextIndex();
        const html = template.innerHTML.replace(/__I__/g, index);
        const wrapper = document.createElement('tbody');
        wrapper.innerHTML = html.trim();
        const row = wrapper.querySelector('tr');
        const json = JSON.stringify(attributes);
        row.dataset.attributes = json;
        row.querySelector('[data-variant-attributes]').value = json;
        row.querySelector('[data-variant-label]').textContent = Object.keys(attributes).map((k) => k + ': ' + attributes[k]).join(' / ');
        const base = productSku && productSku.value ? slug(productSku.value) : 'VAR';
        row.querySelector('input[name$="[sku]"]').value = base + '-' + Object.values(attributes).map(slug).join('-');
        rowsBody.appendChild(row);
        applyShared();
    }

    generate.addEventListener('click', () => {
        const options = readOptions();
        if (!options.length) return;
        const combos = cartesian(options.map((o) => o.values));
        const have = existingCombos();
        combos.forEach((values) => {
            const attributes = {};
            options.forEach((o, i) => { attributes[o.name] = values[i]; });
            if (!have.has(normalise(JSON.stringify(attributes)))) addRow(attributes);
        });
        refreshEmpty();
    });

    rowsBody.addEventListener('click', (e) => {
        const del = e.target.closest('[data-variant-delete]');
        if (del) {
            del.closest('[data-variant-row]').remove();
            refreshEmpty();
        }
    });

    rowsBody.addEventListener('change', (e) => {
        if (e.target.matches('[data-typed-amount]')) {
            // Only one option can be the typed one
            if (e.target.checked) rowsBody.querySelectorAll('[data-typed-amount]').forEach((box) => { if (box !== e.target) box.checked = false; });
            applyShared();
        }
        if (e.target.matches('[data-variant-remove]')) {
            e.target.closest('[data-variant-row]').classList.toggle('opacity-50', e.target.checked);
        }
    });

    // ---- Sold by weight or volume --------------------------------------------------------------------
    const setup = editor.querySelector('[data-weight-setup]');
    const unitSelect = editor.querySelector('select[name="stock_unit"]');

    // "250 g", "1 kg", "1.5kg", "750" (the small unit) -> grams or millilitres; 0 when it is not an amount
    function parseAmount(text) {
        const m = String(text).trim().toLowerCase().replace(',', '.').match(/^(\d+(?:\.\d+)?)\s*(kg|kilo|kilos|g|gram|grams|l|lt|ltr|litre|litres|liter|liters|ml)?$/);
        if (!m) return 0;
        const large = ['kg', 'kilo', 'kilos', 'l', 'lt', 'ltr', 'litre', 'litres', 'liter', 'liters'].includes(m[2]);
        return Math.round(parseFloat(m[1]) * (large ? 1000 : 1));
    }

    // Under each row's "Uses": what its price comes to per kg or litre, so the shop never does the sum
    function perLarge() {
        if (!setup) return;
        const on = !!(shared && shared.checked) && unitSelect && unitSelect.value !== 'piece';
        const words = on ? (unitSelect.value === 'ml' ? setup.dataset.perLitre : setup.dataset.perKg) : '';
        rowsBody.querySelectorAll('[data-variant-row]').forEach((row) => {
            const out = row.querySelector('[data-per-large]');
            if (!out) return;
            const price = parseFloat(row.querySelector('input[name$="[price]"]').value);
            const units = parseInt(row.querySelector('input[name$="[units]"]').value, 10);
            out.textContent = on && price > 0 && units > 0 ? words.replace(':price', (price / units * 1000).toFixed(2)) : '';
        });
    }

    function initSetup() {
        const unit = setup.querySelector('[data-ws-unit]');
        const sizes = setup.querySelector('[data-ws-sizes]');
        const typedBox = setup.querySelector('[data-ws-typed]');
        const status = setup.querySelector('[data-ws-status]');
        const key = () => (unit.value === 'ml' ? 'litre' : 'kg');

        function words() {
            setup.querySelectorAll('[data-ws-price-label], [data-ws-stock-label]').forEach((el) => { el.textContent = el.dataset[key()]; });
            setup.querySelectorAll('[data-ws-small-unit]').forEach((el) => { el.textContent = unit.value; });
            setup.querySelectorAll('[data-ws-step-option]').forEach((el) => { el.textContent = el.value + ' ' + unit.value; });
            // The example sizes follow the unit while they are still the example
            if (sizes.value === sizes.dataset.kg || sizes.value === sizes.dataset.litre) sizes.value = sizes.dataset[key()];
        }
        unit.addEventListener('change', words);
        typedBox.addEventListener('change', () => setup.querySelector('[data-ws-typed-fields]').classList.toggle('hidden', !typedBox.checked));
        words();

        function rowFor(option, label) {
            const want = label.trim().toLowerCase();
            let found = null;
            rowsBody.querySelectorAll('[data-variant-row]').forEach((row) => {
                try {
                    const values = Object.values(JSON.parse(row.dataset.attributes || '{}')).map((v) => String(v).trim().toLowerCase());
                    if (values.length === 1 && values[0] === want) found = row;
                } catch (e) { /* not a row of ours */ }
            });
            if (!found) {
                addRow({ [option]: label });
                found = rowsBody.querySelector('[data-variant-row]:last-child');
            }
            return found;
        }

        setup.querySelector('[data-ws-apply]').addEventListener('click', () => {
            const perLargePrice = parseFloat(setup.querySelector('[data-ws-price]').value);
            if (!(perLargePrice > 0)) {
                status.textContent = setup.dataset.needPrice;
                setup.querySelector('[data-ws-price]').focus();
                return;
            }
            toggle.checked = true;
            if (shared) shared.checked = true;
            if (unitSelect) unitSelect.value = unit.value;
            applyToggle();

            // One option type holds the sizes (the name already there is kept)
            const nameBox = editor.querySelector('[data-option-name]');
            const valuesBox = editor.querySelector('[data-option-values]');
            const option = nameBox.value.trim() || (unit.value === 'ml' ? setup.dataset.labelVolume : setup.dataset.labelWeight);
            nameBox.value = option;
            const picked = sizes.value.split(',').map((v) => v.trim()).filter((v) => parseAmount(v) > 0);
            const labels = picked.slice();
            const priceOf = (amount) => (Math.round(perLargePrice * amount / 10) / 100).toFixed(2);

            picked.forEach((label) => {
                const row = rowFor(option, label);
                row.querySelector('input[name$="[units]"]').value = parseAmount(label);
                row.querySelector('input[name$="[price]"]').value = priceOf(parseAmount(label));
            });
            rowsBody.querySelectorAll('[data-typed-amount]').forEach((box) => { box.checked = false; });
            if (typedBox.checked) {
                const step = parseInt(setup.querySelector('[data-ws-step]').value, 10) || 50;
                const row = rowFor(option, setup.dataset.labelOther);
                labels.push(setup.dataset.labelOther);
                row.querySelector('input[name$="[units]"]').value = step;
                row.querySelector('input[name$="[price]"]').value = priceOf(step);
                row.querySelector('[data-typed-amount]').checked = true;
                row.querySelector('[data-typed-smallest]').value = Math.max(step, parseInt(setup.querySelector('[data-ws-smallest]').value, 10) || step);
            }
            const before = valuesBox.value.split(',').map((v) => v.trim()).filter(Boolean);
            valuesBox.value = [...new Set(before.concat(labels))].join(', ');

            const stock = parseFloat(setup.querySelector('[data-ws-stock]').value);
            if (stockInput && stock >= 0) stockInput.value = Math.round(stock * 1000);

            applyShared();
            refreshEmpty();
            perLarge();
            status.textContent = setup.dataset.done;
            section.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        });
    }

    if (setup) {
        initSetup();
        rowsBody.addEventListener('input', perLarge);
        if (unitSelect) unitSelect.addEventListener('change', perLarge);
        if (shared) shared.addEventListener('change', perLarge);
        generate.addEventListener('click', perLarge);
        perLarge();
    }

    toggle.addEventListener('change', applyToggle);
    if (shared) shared.addEventListener('change', applyToggle);
    applyToggle();
    refreshEmpty();
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-variant-editor]').forEach(initEditor);
});
