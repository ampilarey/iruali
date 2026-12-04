{{-- A small "Copy" button for a value the customer types into another app (an account number, an amount, a
     reference). Without JavaScript or the clipboard it is not shown: the value beside it can still be selected. --}}
@props(['value', 'what' => null])
<button type="button" hidden data-copy-value="{{ $value }}" data-copied="{{ __('Copied') }}" @if($what) aria-label="{{ __('Copy') }}: {{ $what }}" @endif
        {{ $attributes->merge(['class' => 'inline-flex min-h-11 min-w-16 shrink-0 items-center justify-center rounded-lg border border-primary-300 bg-white px-3 text-xs font-semibold text-primary-700 hover:bg-primary-50']) }}>{{ __('Copy') }}</button>
@once
    <script @nonce>
        document.addEventListener('DOMContentLoaded', function () {
            document.querySelectorAll('[data-copy-value]').forEach(function (button) {
                var label = button.textContent;
                button.hidden = false;
                button.addEventListener('click', function () {
                    var value = button.dataset.copyValue;
                    function done() { button.textContent = button.dataset.copied; setTimeout(function () { button.textContent = label; }, 2000); }
                    function fallback() {
                        var area = document.createElement('textarea');
                        area.value = value; area.setAttribute('readonly', ''); area.style.position = 'fixed'; area.style.opacity = '0';
                        document.body.appendChild(area); area.select();
                        try { if (document.execCommand('copy')) { done(); } } catch (e) {}
                        area.remove();
                    }
                    if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(value).then(done, fallback); } else { fallback(); }
                });
            });
        });
    </script>
@endonce
