{{-- Someone pressed "Connect Telegram": the one-time link that opens the iruali bot, and a check
     every few seconds (the site asks Telegram) until the chat is connected. $pending: [url, to];
     $statusUrl; $open, $steps, $waiting, $check: the words. --}}
<div class="rounded-lg border border-sky-200 bg-sky-50 p-4 text-sm text-sky-900 space-y-3" data-telegram-pending data-status-url="{{ $statusUrl }}">
    <p class="font-semibold">{{ $steps }}</p>
    <a href="{{ $pending['url'] }}" target="_blank" rel="noopener" class="inline-flex min-h-11 items-center gap-2 rounded-lg bg-[#229ED9] px-4 py-2 font-semibold text-white hover:opacity-90">{{ $open }}</a>
    <p class="text-xs" data-telegram-waiting>{{ $waiting }}</p>
    <form method="GET" action="{{ url()->current() }}"><button class="text-xs font-semibold underline">{{ $check }}</button></form>
</div>
<script @nonce>
(function () {
    var box = document.querySelector('[data-telegram-pending]');
    if (!box) return;
    var token = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
    var tries = 0;
    var timer = setInterval(function () {
        if (++tries > 100 || document.hidden) return; // about 5 minutes of looking; "check" still works after
        fetch(box.dataset.statusUrl, { method: 'POST', headers: { 'X-CSRF-TOKEN': token, 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.ok ? r.json() : { connected: false }; })
            .then(function (d) { if (d.connected) { clearInterval(timer); window.location.reload(); } })
            .catch(function () {});
    }, 3000);
})();
</script>
