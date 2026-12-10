/* The parent owns the frame's placement; all manager interactions stay in its document. */
(function () {
    'use strict';

    if (window.frameElement && window.frameElement.id === 'wpacu-frontend-manager-frame') {
        // A mapped public domain can differ from site_url(). Use the actual
        // parent's origin and query string for collection and form submission.
        var pageUrl = (window.frameElement.dataset.wpacuWorkspaceUrl || window.parent.location.href).split('#')[0];
        window.wpacu_object.frontend_manager_url = pageUrl;
        window.wpacu_object.page_url = pageUrl;
        document.querySelector('base').href = pageUrl;
        var form = document.getElementById('wpacu-frontend-form');
        if (form && form.tagName === 'FORM') {
            form.action = pageUrl + '#wpacu_wrap_assets';
        }
        var returnUrl = document.querySelector('#wpacu-plugins-frontend-form [name="wpacu_plugins_frontend_return"]');
        if (returnUrl) { returnUrl.value = pageUrl; }
        // Domain-mapped public pages can have a different host from site_url().
        // Keep workspace navigation on the public host without re-encoding its query.
        Array.prototype.forEach.call(document.querySelectorAll('[data-wpacu-manager-tab]'), function (tab) {
            var target = new URL(tab.href, pageUrl);
            var current = new URL(pageUrl);
            target.protocol = current.protocol;
            target.host = current.host;
            tab.href = target.href;
        });
    }

    function ready(callback) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', callback);
        } else {
            callback();
        }
    }

    ready(function () {
        var frame = document.getElementById('wpacu-frontend-manager-frame');
        if (!frame) {
            // Keep fragment-only UI links within the manager despite the _top base target.
            if (window.frameElement && window.frameElement.id === 'wpacu-frontend-manager-frame') {
                var assetsForm = document.getElementById('wpacu-frontend-form');
                if (assetsForm) {
                    var leaving = false;
                    function fieldChanged(field) {
                        if (!field.name || field.type === 'hidden' || field.tagName === 'BUTTON'
                            || field.type === 'submit') { return false; }
                        if (field.type === 'checkbox' || field.type === 'radio') {
                            return field.checked !== field.defaultChecked;
                        }
                        if (field.tagName === 'SELECT') {
                            var hasDefault = Array.prototype.some.call(field.options, function (option) { return option.defaultSelected; });
                            return Array.prototype.some.call(field.options, function (option, index) {
                                return option.selected !== (option.defaultSelected || (!field.multiple && !hasDefault && index === 0));
                            });
                        }
                        return field.value !== field.defaultValue;
                    }
                    function hasChanges() {
                        return Array.prototype.some.call(assetsForm.elements, fieldChanged);
                    }

                    var status = assetsForm.querySelector('[data-wpacu-save-status]');
                    if (status) {
                        var timer;
                        function updateStatus() {
                            var count = 0, radios = new Set();
                            Array.prototype.forEach.call(assetsForm.elements, function (field) {
                                if (!fieldChanged(field)) { return; }
                                if (field.type === 'radio') { radios.add(field.name); }
                                else { count++; }
                            });
                            count += radios.size;
                            var label = count === 0 ? status.dataset.zero : (count === 1 ? status.dataset.one : status.dataset.many);
                            var message = '(' + count + ') ' + label;
                            if (status.textContent !== message) { status.textContent = message; }
                            status.parentElement.classList.toggle('has-unsaved-changes', count > 0);
                        }
                        function scheduleStatus() {
                            window.clearTimeout(timer);
                            timer = window.setTimeout(updateStatus, 40);
                        }
                        // Chosen also reports selections via jQuery's synthetic change event.
                        if (window.jQuery) { window.jQuery(assetsForm).on('input change reset', scheduleStatus); }
                        else {
                            ['input', 'change', 'reset'].forEach(function (type) {
                                assetsForm.addEventListener(type, scheduleStatus);
                            });
                        }
                        updateStatus();
                    }
                    assetsForm.addEventListener('submit', function () { leaving = true; });
                    window.addEventListener('wpacu-workspace-stay', function () { leaving = false; });
                    Array.prototype.forEach.call(document.querySelectorAll('[data-wpacu-manager-tab]'), function (tab) {
                        tab.addEventListener('click', function (event) {
                            if (event.defaultPrevented || event.button !== 0 || event.ctrlKey
                                || event.metaKey || event.shiftKey || event.altKey) { return; }
                            if (hasChanges() && !window.confirm(window.wpacu_object.frontend_unsaved_changes)) {
                                event.preventDefault();
                            } else { leaving = true; }
                        });
                    });
                    window.addEventListener('beforeunload', function (event) {
                        if (!leaving && hasChanges()) { event.preventDefault(); event.returnValue = ''; }
                    });
                }
                document.addEventListener('click', function (event) {
                    var link = event.target.closest ? event.target.closest('a[href]') : null;
                    if (!link || event.defaultPrevented) {
                        return;
                    }
                    var switchTab = window.frameElement.parentNode.wpacuSwitchWorkspace;
                    if (switchTab && link.hasAttribute('data-wpacu-manager-tab')) {
                        switchTab(event);
                        return;
                    }
                    var href = link.getAttribute('href');
                    if (href && href.charAt(0) === '#') {
                        event.preventDefault();
                        var target = document.getElementById(href.slice(1));
                        if (target) {
                            target.scrollIntoView({block: 'start'});
                        }
                    }
                });
            }
            return;
        }

        var host = frame.parentNode;
        // wp_footer() can run inside the theme wrapper or before the actual footer.
        var followedByContent = false;
        for (var sibling = host.nextSibling; sibling; sibling = sibling.nextSibling) {
            if ((sibling.nodeType === 3 && sibling.textContent.trim()) ||
                (sibling.nodeType === 1 && sibling.getClientRects().length)) {
                followedByContent = true;
                break;
            }
        }
        if (host.parentNode !== document.body || followedByContent) {
            if (document.body.moveBefore) {
                document.body.moveBefore(host, null);
            } else {
                document.body.appendChild(host);
            }
        }

        // A height-limited theme wrapper can paint text beyond its own footer.
        // Reserve that space above the manager without resizing the theme or reloading the editor.
        var extraMargin = 0;
        function alignBelowContent() {
            var normalTop = host.getBoundingClientRect().top - extraMargin;
            var needed = 0;
            for (var block = host.previousElementSibling; block; block = block.previousElementSibling) {
                var overflow = block.scrollHeight - block.clientHeight;
                if (overflow <= 0) { continue; }
                var style = window.getComputedStyle(block);
                if (style.overflowY !== 'visible' || (style.position !== 'static' && style.position !== 'relative')) { continue; }
                var bottom = block.getBoundingClientRect().bottom + overflow;
                needed = Math.max(needed, Math.ceil(bottom + 24 - normalTop));
            }
            if (extraMargin !== needed) {
                extraMargin = needed;
                host.style.setProperty('margin-top', (24 + needed) + 'px', 'important');
            }
        }
        alignBelowContent();
        window.addEventListener('resize', alignBelowContent);
        window.addEventListener('load', alignBelowContent);
        if (window.ResizeObserver) {
            var pageObserver = new ResizeObserver(alignBelowContent);
            document.querySelectorAll('main, [role="main"], .entry-content, article, footer').forEach(function (section) {
                pageObserver.observe(section);
            });
        }

        // Switch the editor in this frame and leave the theme document at its current scroll position.
        var savedEntry = history.state && history.state.wpacuWorkspace;
        var workspaceIndex = savedEntry ? savedEntry.index : 0;
        var pendingTab = null;
        var restoringEntry = null;
        function historyEntry(url, workspace, index) {
            return Object.assign({}, window.history.state, {
                wpacuWorkspace: {url: url, workspace: workspace, index: index}
            });
        }
        function switchTab(event) {
            var tab = event.target.closest && event.target.closest('a[data-wpacu-manager-tab]');
            if (!tab || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey ||
                event.shiftKey || event.altKey || !window.fetch || !window.AbortController || !window.crypto || !frame.hasAttribute('srcdoc')) { return; }
            var destination = new URL(restoringEntry ? restoringEntry.url : tab.href);
            if (destination.origin !== location.origin || destination.pathname !== location.pathname) { return; }
            event.preventDefault();
            if (pendingTab) { return; }
            var oldTab = frame.contentDocument.querySelector('[data-wpacu-manager-tab][aria-current="page"]');
            if (!oldTab) { location.assign(destination.href); return; }
            var entry = restoringEntry;
            var focusTab = event.detail === 0 && !entry;
            var workspace = tab.getAttribute('data-wpacu-manager-tab');
            var initialUrl = location.href;
            var index = workspaceIndex;
            var ticket = Array.from(crypto.getRandomValues(new Uint8Array(16)), function (n) {
                return ('0' + n.toString(16)).slice(-2);
            }).join('');
            var request = new AbortController();
            pendingTab = request;
            oldTab.removeAttribute('aria-busy');
            tab.setAttribute('aria-busy', 'true');
            request.signal.addEventListener('abort', function () { tab.removeAttribute('aria-busy'); });
            frame.setAttribute('aria-busy', 'true');
            frame.inert = true;
            fetch(destination.href, {credentials: 'same-origin', cache: 'no-store', mode: 'same-origin', signal: request.signal,
                headers: {'X-WPACU-Workspace-Request': ticket}
            }).then(function (response) {
                // A fresh document policy (for example a per-request CSP nonce) needs native navigation.
                if (!response.ok || response.redirected || response.headers.has('Content-Security-Policy')) {
                    throw new Error('Use page navigation');
                }
                return response.text();
            }).then(function (html) {
                if (request.signal.aborted) { return; }
                var page = document.createElement('template');
                page.innerHTML = html;
                var incoming = page.content.querySelector('[data-wpacu-frontend-frame-host] > iframe[data-wpacu-workspace-request="' + ticket + '"]');
                if (!incoming || !incoming.hasAttribute('srcdoc') || page.content.querySelector('meta[http-equiv="Content-Security-Policy" i]')) {
                    throw new Error('Manager unavailable');
                }
                // A fresh iframe avoids a second (nested) session-history entry for the srcdoc change.
                var next = frame.cloneNode(false);
                next.title = incoming.title;
                next.dataset.wpacuWorkspaceUrl = destination.href;
                next.srcdoc = incoming.getAttribute('srcdoc');
                // Keep the clicked tab and its spinner painted while the new editor loads its own assets.
                var previous = frame;
                var frameId = previous.id;
                previous.removeAttribute('id');
                host.style.setProperty('position', 'relative', 'important');
                next.style.setProperty('position', 'absolute', 'important');
                next.style.setProperty('inset', '0 auto auto 0', 'important');
                next.style.setProperty('visibility', 'hidden', 'important');
                function discardNext() {
                    next.remove();
                    previous.id = frameId;
                    host.style.removeProperty('position');
                }
                request.signal.addEventListener('abort', discardNext, {once: true});
                return new Promise(function (resolve) {
                    next.addEventListener('load', resolve, {once: true});
                    host.appendChild(next);
                }).then(function () {
                    if (request.signal.aborted) { return; }
                    request.signal.removeEventListener('abort', discardNext);
                    if (!entry) {
                        history.replaceState(historyEntry(initialUrl, oldTab.dataset.wpacuManagerTab, index), '', initialUrl);
                        history.pushState(historyEntry(destination.href, workspace, index + 1), '', destination.href);
                    }
                    workspaceIndex = entry ? entry.index : index + 1;
                    var shortcut = document.querySelector('#wp-admin-bar-assetcleanup-optimize-page a');
                    var newShortcut = page.content.querySelector('#wp-admin-bar-assetcleanup-optimize-page a');
                    if (shortcut && newShortcut) { shortcut.setAttribute('href', newShortcut.getAttribute('href')); }
                    frame = next;
                    next.inert = false;
                    next.removeAttribute('aria-busy');
                    delete next.dataset.wpacuWorkspaceUrl;
                    next.style.removeProperty('position');
                    next.style.removeProperty('inset');
                    next.style.removeProperty('visibility');
                    host.style.removeProperty('position');
                    previous.remove();
                    pendingTab = null;
                    next.addEventListener('load', observeFrame);
                    observeFrame();
                    if (focusTab) {
                        var active = next.contentDocument.querySelector('[data-wpacu-manager-tab][aria-current="page"]');
                        if (active) { active.focus({preventScroll: true}); }
                    }
                });
            }).catch(function () {
                if (request.signal.aborted) { return; }
                pendingTab = null;
                tab.removeAttribute('aria-busy');
                frame.inert = false;
                frame.removeAttribute('aria-busy');
                if (entry) { location.reload(); }
                else { location.assign(destination.href); }
            });
        }
        host.wpacuSwitchWorkspace = switchTab;
        window.addEventListener('popstate', function (event) {
            var entry = event.state && event.state.wpacuWorkspace;
            // History can return to the still-visible editor before the other tab finishes loading.
            if (pendingTab) {
                pendingTab.abort();
                pendingTab = null;
                frame.inert = false;
                frame.removeAttribute('aria-busy');
                frame.contentWindow.dispatchEvent(new Event('wpacu-workspace-stay'));
            }
            if (!entry || entry.index === workspaceIndex) { return; }
            var tabs = frame.contentDocument.querySelectorAll('[data-wpacu-manager-tab]');
            var tab = Array.prototype.find.call(tabs, function (link) {
                return link.dataset.wpacuManagerTab === entry.workspace;
            });
            if (!tab) { location.reload(); return; }
            // Run the same editor confirmation as a click before replacing an unsaved form.
            restoringEntry = entry;
            tab.click();
            restoringEntry = null;
            if (!pendingTab) { history.go(workspaceIndex - entry.index); }
        });

        var resizeObserver;
        var scheduled = false;
        function updateViewport() {
            var doc = frame.contentDocument;
            var rect = frame.getBoundingClientRect();
            var viewport = window.visualViewport;
            var left = viewport ? viewport.offsetLeft : 0;
            var top = viewport ? viewport.offsetTop : 0;
            var right = left + (viewport ? viewport.width : document.documentElement.clientWidth);
            var bottom = top + (viewport ? viewport.height : window.innerHeight);
            var adminBar = document.getElementById('wpadminbar');
            if (adminBar && window.getComputedStyle(adminBar).position === 'fixed') {
                var barRect = adminBar.getBoundingClientRect();
                if (barRect.top <= top && barRect.bottom > top) {
                    top = Math.min(bottom, barRect.bottom);
                }
            }

            // Fixed elements inside srcdoc use the full iframe as their viewport.
            // Share only its visible intersection with the parent for dialog layout.
            var frameLeft = rect.left + frame.clientLeft;
            var frameTop = rect.top + frame.clientTop;
            var visibleLeft = Math.max(left, frameLeft);
            var visibleTop = Math.max(top, frameTop);
            var values = {
                left: Math.max(0, visibleLeft - frameLeft),
                top: Math.max(0, visibleTop - frameTop),
                width: Math.max(0, Math.min(right, frameLeft + frame.clientWidth) - visibleLeft),
                height: Math.max(0, Math.min(bottom, frameTop + frame.clientHeight) - visibleTop)
            };
            Object.keys(values).forEach(function (key) {
                var name = '--wpacu-visible-' + key;
                var value = values[key] + 'px';
                if (doc.documentElement.style.getPropertyValue(name) !== value) {
                    doc.documentElement.style.setProperty(name, value);
                }
            });

            var updateArea = doc.getElementById('wpacu-update-front-settings-area');
            var manager = doc.getElementById('wpacu_wrap_assets');
            if (updateArea && manager) {
                // Move the original controls, retaining their form, validation,
                // disabled state and submit handlers. The layout space at the
                // end of the form stays reserved so the last row is accessible.
                var previousOffset = parseFloat(updateArea.style.getPropertyValue('--wpacu-update-offset')) || 0;
                var areaRect = updateArea.getBoundingClientRect();
                var naturalTop = areaRect.top - previousOffset;
                var naturalBottom = areaRect.bottom - previousOffset;
                // Start floating only once the asset groups reach the viewport,
                // keeping the introductory page details clear of the controls.
                var firstGroup = manager.querySelector('.wpacu-assets-collapsible-wrap, .wpacu-pm-page-list');
                var firstGroupRect = firstGroup ? firstGroup.getBoundingClientRect() : null;
                var canFloat = values.height > 0 && firstGroupRect && firstGroupRect.height > 0
                    && firstGroupRect.top < values.top + values.height;
                var offset = canFloat
                    ? Math.min(0, values.top + values.height - naturalBottom) : 0;
                if (canFloat) {
                    offset = Math.max(firstGroupRect.top - naturalTop, offset);
                }
                if (previousOffset !== offset) {
                    updateArea.style.setProperty('--wpacu-update-offset', offset + 'px');
                }
            }
        }

        function resize() {
            scheduled = false;
            try {
                if (!frame.contentDocument || !frame.contentDocument.body) {
                    return;
                }
                // Match the natural document height so scrolling stays in the
                // parent page, including after AJAX and group expansion.
                var contentHeight = Math.ceil(frame.contentDocument.body.getBoundingClientRect().height) + 2;
                var height = Math.max(320, contentHeight) + 'px';
                if (frame.style.height !== height) {
                    frame.style.setProperty('height', height, 'important');
                }
                updateViewport();
            } catch (error) {
                // A separately targeted navigation must not break the host page.
            }
        }
        function scheduleResize() {
            if (!scheduled) {
                scheduled = true;
                window.requestAnimationFrame(resize);
            }
        }
        function observeFrame() {
            if (resizeObserver) {
                resizeObserver.disconnect();
            }
            try {
                if (window.ResizeObserver && frame.contentDocument && frame.contentDocument.body) {
                    resizeObserver = new ResizeObserver(scheduleResize);
                    resizeObserver.observe(frame.contentDocument.body);
                }
            } catch (error) {
                return;
            }
            scheduleResize();
        }
        frame.addEventListener('load', observeFrame);
        window.addEventListener('resize', scheduleResize);
        window.addEventListener('scroll', scheduleResize, true);
        if (window.visualViewport) {
            window.visualViewport.addEventListener('resize', scheduleResize);
            window.visualViewport.addEventListener('scroll', scheduleResize);
        }
        observeFrame();
    });
}());
