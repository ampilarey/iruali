// Product page: option buttons choose a variant; price, stock, SKU, image and the form follow.
// Markup: the buy form in resources/views/products/show.blade.php ([data-variant-picker]).
// Without JS the <select name="product_variant_id"> does the same job.

function initPicker(form) {
    let variants;
    try {
        variants = JSON.parse(form.dataset.variants || '[]');
    } catch (e) {
        return;
    }
    if (!variants.length) return;

    const select = form.querySelector('[data-variant-select]');
    const selectLabel = form.querySelector('[data-variant-select-label]');
    const groups = Array.from(form.querySelectorAll('[data-option-group]'));
    const unavailable = form.querySelector('[data-variant-unavailable]');
    const submit = form.querySelector('[data-add-to-cart]');
    const qty = form.querySelector('input[name="quantity"]');
    const priceBox = document.querySelector('[data-variant-price] .price');
    const stockBox = document.querySelector('[data-variant-stock]');
    const skuBox = document.querySelector('[data-variant-sku]');
    const mainImage = document.querySelector('[data-gallery-main]');
    const alertSelect = document.querySelector('[data-alert-variant]');
    // Pre-orders: an option with no stock can be ordered when the shop takes pre-orders (variant.preorder = units left)
    const buyLabel = form.querySelector('[data-buy-label]');
    const preorderNotice = document.querySelector('[data-preorder-notice]');
    const orderable = (v) => v.stock > 0 || v.preorder > 0;
    const chosen = {};

    // Buttons take over from the select
    if (select) select.classList.add('hidden');
    if (selectLabel) selectLabel.classList.add('hidden');
    groups.forEach((g) => g.querySelector('[data-option-buttons]').classList.remove('hidden'));

    function matches(variant, selection) {
        return Object.keys(selection).every((k) => String(variant.attributes[k]) === String(selection[k]));
    }

    function current() {
        if (Object.keys(chosen).length < groups.length) return null;
        return variants.find((v) => matches(v, chosen)) || null;
    }

    function refreshButtons() {
        groups.forEach((group) => {
            const option = group.dataset.optionGroup;
            group.querySelectorAll('[data-option-value]').forEach((button) => {
                const value = button.dataset.optionValue;
                // Is there an in-stock variant with this value and everything else already chosen?
                const others = Object.assign({}, chosen);
                delete others[option];
                others[option] = value;
                const possible = variants.some((v) => orderable(v) && matches(v, others));
                button.disabled = !possible;
                button.setAttribute('aria-pressed', chosen[option] === value ? 'true' : 'false');
            });
            const label = group.querySelector('[data-option-chosen]');
            if (label) label.textContent = chosen[option] || '';
        });
    }

    function setStock(stock, preorder) {
        if (!stockBox) return;
        const p = stockBox.querySelector('p');
        if (!p) return;
        p.classList.remove('text-danger', 'text-sun-ink', 'text-success', 'text-primary');
        if (stock <= 0 && preorder > 0 && stockBox.dataset.textPreorder) {
            p.textContent = stockBox.dataset.textPreorder;
            p.classList.add('text-primary');
        } else if (stock <= 0) {
            p.textContent = stockBox.dataset.textOut;
            p.classList.add('text-danger');
        } else if (stock <= 5) {
            p.textContent = stockBox.dataset.textLow.replace('#', stock);
            p.classList.add('text-sun-ink');
        } else {
            p.textContent = stockBox.dataset.textIn;
            p.classList.add('text-success');
        }
    }

    function apply() {
        refreshButtons();
        const variant = current();
        const complete = Object.keys(chosen).length === groups.length;
        if (select) select.value = variant ? String(variant.id) : '';
        if (unavailable) unavailable.classList.toggle('hidden', !(complete && !variant));
        // data-holiday: the shop is on holiday, so the button stays disabled whatever is picked
        if (submit) submit.disabled = !variant || !orderable(variant) || submit.hasAttribute('data-holiday');
        // Every option sold out: it is a pre-order whatever is picked; otherwise only the sold-out options are
        const allPreorder = !variants.some((v) => v.stock > 0);
        const preordering = variant ? variant.stock <= 0 && variant.preorder > 0 : allPreorder;
        if (buyLabel) buyLabel.textContent = preordering ? buyLabel.dataset.textPreorder : buyLabel.dataset.textCart;
        if (preorderNotice && !allPreorder) preorderNotice.classList.toggle('hidden', !preordering);
        if (!variant) return;

        if (priceBox) {
            priceBox.textContent = variant.price_text;
        }
        // Options sharing one stock: what this one holds and its price per piece or per 100 g
        const unitNote = form.querySelector('[data-variant-unit-note]');
        if (unitNote) {
            unitNote.textContent = variant.unit_note || '';
            unitNote.classList.toggle('hidden', !variant.unit_note);
        }
        setStock(variant.stock, variant.preorder);
        applyTyped(variant);
        if (qty) {
            const most = variant.stock > 0 ? variant.stock : variant.preorder;
            qty.max = Math.max(1, most);
            if (parseInt(qty.value, 10) > most) qty.value = Math.max(1, most);
            // An option sold from a minimum quantity (a wholesale box "from 2"); a typed amount sets its own
            if (!variant.typed) {
                qty.min = Math.max(1, variant.min || 1);
                if (parseInt(qty.value, 10) < qty.min) qty.value = qty.min;
            } else {
                qty.min = 1;
            }
        }
        if (skuBox && variant.sku) skuBox.textContent = variant.sku;
        if (mainImage && variant.image) {
            mainImage.src = variant.image;
            if (variant.srcset) mainImage.srcset = variant.srcset; else mainImage.removeAttribute('srcset');
        }
        if (alertSelect) alertSelect.value = String(variant.id);
    }

    // An option whose amount the shopper types: the amount box replaces the quantity stepper and sets the
    // quantity to the number of steps (350 g in steps of 50 g is a quantity of 7)
    const typedBox = form.querySelector('[data-typed-amount-box]');
    const typedInput = form.querySelector('[data-typed-amount-input]');
    const typedSummary = form.querySelector('[data-typed-summary]');
    const qtyWrap = form.querySelector('[data-qty]');
    const qtyLabel = form.querySelector('[data-qty-label]');
    let typed = null;

    function typedSync() {
        if (!typed || !typedInput || !qty) return;
        const most = Math.max(typed.min, typed.max);
        let amount = parseInt(typedInput.value, 10);
        if (isNaN(amount)) amount = typed.min;
        amount = Math.min(most, Math.max(typed.min, Math.round(amount / typed.step) * typed.step));
        const steps = Math.round(amount / typed.step);
        qty.value = steps;
        if (typedSummary) {
            const range = typedSummary.dataset.textRange.replace(':min', typed.min + ' ' + typed.unit).replace(':max', most + ' ' + typed.unit).replace(':step', typed.step + ' ' + typed.unit);
            typedSummary.textContent = amount + ' ' + typed.unit + ' · ' + typed.currency + ' ' + (steps * typed.price).toFixed(2) + ' · ' + range;
        }
        return amount;
    }

    function applyTyped(variant) {
        const wasTyped = !!typed;
        typed = variant.typed ? Object.assign({ price: Number(variant.price), currency: (variant.price_text || '').replace(/[\d.,\s]+$/, '').trim() }, variant.typed) : null;
        if (!typedBox) return;
        typedBox.classList.toggle('hidden', !typed);
        if (qtyWrap) qtyWrap.classList.toggle('hidden', !!typed);
        if (qtyLabel) qtyLabel.classList.toggle('hidden', !!typed);
        if (!typed) {
            if (wasTyped && qty) qty.value = 1; // back to counting whole options
            return;
        }
        typedBox.querySelector('[data-typed-unit]').textContent = typed.unit;
        typedInput.min = typed.min;
        typedInput.max = Math.max(typed.min, typed.max);
        typedInput.step = typed.step;
        if (!typedInput.value) typedInput.value = typed.min;
        typedSync();
    }

    if (typedInput) {
        typedInput.addEventListener('input', typedSync);
        // On leaving the box the amount is rounded to a step, so what is shown is what is bought
        typedInput.addEventListener('change', () => { const amount = typedSync(); if (amount) typedInput.value = amount; });
    }

    groups.forEach((group) => {
        group.addEventListener('click', (e) => {
            const button = e.target.closest('[data-option-value]');
            if (!button || button.disabled) return;
            const option = group.dataset.optionGroup;
            if (chosen[option] === button.dataset.optionValue) delete chosen[option];
            else chosen[option] = button.dataset.optionValue;
            apply();
        });
    });

    // "Add to cart" before an option is chosen (the sticky bar on a phone sits outside the form, so it is
    // never disabled): the hidden select stops the form, and the browser can't point at a hidden field,
    // so say so here and bring the options into view
    const hint = form.querySelector('[data-variant-hint]');
    if (select) {
        select.addEventListener('invalid', (e) => {
            e.preventDefault();
            // Everything chosen but that combination does not exist: "not available" already says so
            const complete = Object.keys(chosen).length === groups.length;
            if (hint && !complete) hint.classList.remove('hidden');
            const target = groups.find((g) => !chosen[g.dataset.optionGroup]) || groups[0];
            if (target) {
                target.scrollIntoView({ behavior: 'smooth', block: 'center' });
                const firstButton = target.querySelector('[data-option-value]:not(:disabled)');
                if (firstButton) firstButton.focus({ preventScroll: true });
            }
        });
    }
    groups.forEach((group) => group.addEventListener('click', () => {
        if (hint && current()) hint.classList.add('hidden');
    }));

    // One option type with a single in-stock (or pre-order) value: pick it for the shopper
    if (groups.length === 1) {
        const inStock = variants.filter(orderable);
        if (inStock.length === 1) {
            chosen[groups[0].dataset.optionGroup] = inStock[0].attributes[groups[0].dataset.optionGroup];
        }
    }
    apply();
}

document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('[data-variant-picker]').forEach(initPicker);
});
