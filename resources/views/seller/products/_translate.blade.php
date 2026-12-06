{{-- Seller product form: "Translate to Dhivehi" (App\Services\Ai\ListingTranslator), for shops that have the listing helper.
     It fills the form's Dhivehi boxes from the English ones and saves nothing: the shop reads and corrects, then saves.
     Without JavaScript the button is not shown. --}}
@if(\App\Services\Ai\AiAccess::allowed(\App\Support\CurrentShop::get()))
    <div class="rounded-lg border border-primary-200 bg-primary-50 p-3 text-sm" hidden data-translate-dhivehi data-url="{{ route('seller.products.translate-dhivehi') }}">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <p class="min-w-0 flex-1 text-gray-700">{{ __('Fill the Dhivehi name, description, key points and box items from the English ones. Read and correct them before you save.') }}</p>
            <button type="button" data-translate-button class="min-h-11 shrink-0 rounded-lg bg-primary-600 px-4 py-2 text-sm font-semibold text-white hover:bg-primary-700 disabled:opacity-60"
                    data-busy="{{ __('Translating…') }}">{{ __('Translate to Dhivehi') }}</button>
        </div>
        <p class="mt-2 hidden text-sm" data-translate-status role="status"></p>
    </div>
    <script @nonce>
        (function () {
            var box = document.querySelector('[data-translate-dhivehi]');
            var form = box && box.closest('form');
            if (!box || !form || !window.fetch) { return; }
            box.hidden = false;
            var button = box.querySelector('[data-translate-button]'), status = box.querySelector('[data-translate-status]'), label = button.textContent;
            var messages = {
                done: @json(__('The Dhivehi boxes are filled. Read them, correct them, then save.')),
                replace: @json(__('This replaces what is in the Dhivehi boxes now. Go on?')),
                failed: @json(__('The translation could not be made just now. Try again in a minute, or type the Dhivehi yourself.')),
            };
            function say(text, bad) { status.textContent = text; status.className = 'mt-2 text-sm ' + (bad ? 'text-red-700' : 'text-green-800'); }
            function values(name) {
                return Array.prototype.map.call(form.querySelectorAll('input[name="' + name + '"]'), function (i) { return i.value.trim(); }).filter(function (v) { return v !== ''; });
            }
            // A list's Dhivehi lines: the boxes that are there are filled, and more are added with the list's own button
            function fillList(key, items) {
                var fieldset = form.querySelector('[data-list="' + key + '"]');
                if (!fieldset) { return; }
                var details = fieldset.querySelector('details'), rows = details && details.querySelector('[data-list-rows]'), add = details && details.querySelector('[data-list-add]');
                if (!rows) { return; }
                for (var guard = 0; rows.querySelectorAll('[data-list-row]').length < items.length && add && guard < 40; guard++) { add.click(); }
                var inputs = rows.querySelectorAll('input');
                Array.prototype.forEach.call(inputs, function (input, i) { input.value = items[i] || ''; });
                if (items.length) { details.open = true; }
            }
            button.addEventListener('click', function () {
                var name = form.querySelector('#name_en'), nameDv = form.querySelector('#name_dv'), text = form.querySelector('#description_en'), textDv = form.querySelector('#description_dv');
                var already = (nameDv && nameDv.value.trim() !== '') || (textDv && textDv.value.trim() !== '') || values('highlights[dv][]').length || values('in_the_box[dv][]').length;
                if (already && !window.confirm(messages.replace)) { return; }
                button.disabled = true; button.textContent = button.dataset.busy; status.className = 'mt-2 hidden text-sm';
                fetch(box.dataset.url, {
                    method: 'POST', credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': (form.querySelector('input[name="_token"]') || {}).value || '' },
                    body: JSON.stringify({ name: name ? name.value : '', description: text ? text.value : '', highlights: values('highlights[en][]'), in_the_box: values('in_the_box[en][]') }),
                }).then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); }).then(function (result) {
                    if (!result.ok) {
                        var errors = result.data && result.data.errors, first = errors ? errors[Object.keys(errors)[0]][0] : null;
                        say(first || (result.data && result.data.message) || messages.failed, true);

                        return;
                    }
                    if (nameDv) { nameDv.value = result.data.name || ''; }
                    if (textDv) { textDv.value = result.data.description || ''; }
                    fillList('highlights', result.data.highlights || []);
                    fillList('in_the_box', result.data.in_the_box || []);
                    say(messages.done, false);
                }).catch(function () { say(messages.failed, true); }).then(function () { button.disabled = false; button.textContent = label; });
            });
        })();
    </script>
@endif
