(function () {
    'use strict';
    var edited = false;
    var busyMenu;
    var resetTimer;

    function clearBusy() {
        window.clearTimeout(resetTimer);
        window.removeEventListener('scroll', afterScroll, true);
        if (busyMenu) {
            busyMenu.removeAttribute('aria-busy');
            busyMenu = null;
        }
    }

    function afterScroll() {
        window.clearTimeout(resetTimer);
        resetTimer = window.setTimeout(clearBusy, 160);
    }

    function showBusy(link) {
        busyMenu = link.closest('.ab-sub-wrapper');
        if (busyMenu) { busyMenu.setAttribute('aria-busy', 'true'); }
    }

    window.addEventListener('pagehide', clearBusy);
    window.addEventListener('pageshow', clearBusy);
    document.addEventListener('input', function (event) {
        var adminBar = document.getElementById('wpadminbar');
        if (adminBar && adminBar.contains(event.target)) { return; }
        if (event.target.form || event.target.isContentEditable) { edited = true; }
    });
    document.addEventListener('click', function (event) {
        var link = event.target.closest && event.target.closest('#wp-admin-bar-assetcleanup-optimize-page a');
        if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) { return; }
        var host = document.getElementById('wpacu_wrap_assets');
        if (host && link.getAttribute('href') === '#wpacu_wrap_assets') {
            event.preventDefault();
            showBusy(link);
            window.addEventListener('scroll', afterScroll, true);
            afterScroll();
            host.scrollIntoView({block: 'start', behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth'});
        } else if (edited) {
            link.target = '_blank';
            link.rel = 'noopener';
        } else if ((!link.target || link.target === '_self') && link.getAttribute('href') !== '#wpacu_wrap_assets') {
            showBusy(link);
            // A stopped or cancelled navigation can leave the current document active.
            window.clearTimeout(resetTimer);
            resetTimer = window.setTimeout(clearBusy, 30000);
            window.setTimeout(function () {
                if (event.defaultPrevented) { clearBusy(); }
            }, 0);
        }
    });
}());
