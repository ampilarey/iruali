// "Share" buttons (components/share-button.blade.php): the phone's own share sheet where the browser has one, otherwise
// a small menu with the usual apps and "Copy link". A product's shares are counted (data-share-count).
(function () {
    function count(button, via) {
        var url = button.dataset.shareCount;
        var token = document.querySelector('meta[name="csrf-token"]');
        if (!url || !token) { return; }
        fetch(url + '?via=' + via, { method: 'POST', headers: { 'X-CSRF-TOKEN': token.content, 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' }).catch(function () {});
    }

    function said(button) {
        var text = button.dataset.copied || 'Link copied';
        if (window.NotificationManager) { window.NotificationManager.success(text, ''); } else { alert(text); }
    }

    function closeAll(except) {
        document.querySelectorAll('[data-share-menu]').forEach(function (menu) {
            if (menu !== except) {
                menu.classList.add('hidden');
                var button = menu.parentElement && menu.parentElement.querySelector('[data-share]');
                if (button) { button.setAttribute('aria-expanded', 'false'); }
            }
        });
    }

    document.addEventListener('click', function (event) {
        var button = event.target.closest('[data-share]');
        if (button) {
            event.preventDefault();
            event.stopPropagation();
            var data = { title: button.dataset.shareTitle, text: button.dataset.shareText, url: button.dataset.shareUrl };
            if (navigator.share) {
                navigator.share(data).then(function () { count(button, 'share'); }).catch(function () {});
                return;
            }
            var menu = button.parentElement.querySelector('[data-share-menu]');
            if (menu) {
                closeAll(menu);
                var open = menu.classList.toggle('hidden') === false;
                button.setAttribute('aria-expanded', open ? 'true' : 'false');
            }
            return;
        }
        var copy = event.target.closest('[data-share-copy]');
        if (copy) {
            event.preventDefault();
            var wrap = copy.closest('[data-share-wrap]');
            var source = wrap && wrap.querySelector('[data-share]');
            if (!source) { return; }
            var done = function () { said(source); count(source, 'copy'); closeAll(null); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(source.dataset.shareUrl).then(done).catch(function () { window.prompt('', source.dataset.shareUrl); });
            } else {
                window.prompt('', source.dataset.shareUrl);
            }
            return;
        }
        if (!event.target.closest('[data-share-menu]')) { closeAll(null); }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') { closeAll(null); }
    });
})();
