(function () {

    const isSupportPage = document.body.classList.contains('tools_page_support_wp') || document.body.classList.contains('toplevel_page_support_wp_multisite');

    let controller = null;
    let currentTabHash = '';
    let suppressHashChange = false;

    /* ================================
     * Chart Init
     * ================================ */
    function initSupportWpCharts(scope = document) {
        scope.querySelectorAll('canvas[data-chart]').forEach(canvas => {

            try {
                const config = JSON.parse(canvas.dataset.chart);
                const ctx = canvas.getContext('2d');

                if (canvas._chart) {
                    canvas._chart.destroy();
                }

                canvas._chart = new Chart(ctx, config);

            } catch (err) {
                console.error('Chart Init Fehler:', err);
            }
        });
    }

    const tabs = document.querySelector('.support-wp-tabs');

    // bulk-select checkboxes are row selection UI, not settings to be saved –
    // exclude them so ticking one doesn't raise the "unsaved changes" bar.
    // Same for [data-support-wp-no-unsaved] (e.g. a live table search box):
    // it lives inside a settings tab panel but isn't a setting either.
    const isFormField = el => el.matches('input, textarea, select') && !el.matches('[data-support-wp-bulk-checkbox], [data-support-wp-bulk-select-all], [data-support-wp-no-unsaved]');
    const isTextualInput = el => el.matches('input[type="text"], input[type="email"], input[type="number"], textarea');

    /* ================================
     * Bulk-select checkboxes (e.g. Registered tasks / WordPress Tables tables)
     *
     * A table opts in with an id + [data-support-wp-bulk-checkbox] on each row
     * checkbox, and optionally a [data-support-wp-bulk-select-all="#tableId"]
     * checkbox in its header. A modal_bulk_trigger_button() button elsewhere
     * on the page references the same "#tableId" via data-support-wp-bulk-
     * source and stays disabled until at least one row is checked (see the
     * click handler below, which reads the checked values at click time).
     * ================================ */
    function updateBulkTriggers(source) {
        const container = document.querySelector(source);
        const count = container ? container.querySelectorAll('[data-support-wp-bulk-checkbox]:checked').length : 0;

        document.querySelectorAll(`[data-support-wp-bulk-source="${source}"]`).forEach(btn => {
            btn.disabled = count === 0;
        });
    }

    /* ================================
     * Unsaved Handling (per tab panel)
     * ================================ */
    function markUnsaved(input) {
        if (input.dataset.unsaved !== 'true') {
            input.dataset.unsaved = 'true';

            const label = input.id ? document.querySelector(`label[for="${input.id}"]`) : null;
            if (label && !label.querySelector('.support-wp-unsaved-indicator')) {
                const indicator = document.createElement('span');
                indicator.className = 'support-wp-unsaved-indicator';
                indicator.textContent = supportWpSettings.unsavedText || '(unsaved)';
                label.appendChild(indicator);
            }
        }

        const panel = input.closest('.support-wp-tabs-item');
        if (panel && panel.dataset.unsaved !== 'true') {
            panel.dataset.unsaved = 'true';
            const bar = panel.querySelector('.support-wp-submit');
            if (bar) requestAnimationFrame(() => bar.classList.add('is-visible'));
        }
    }

    function clearPanelUnsaved(panel) {
        if (!panel) return;
        panel.dataset.unsaved = '';
        panel.querySelectorAll('.support-wp-unsaved-indicator').forEach(el => el.remove());
        panel.querySelectorAll('[data-unsaved]').forEach(el => el.dataset.unsaved = '');
        panel.querySelector('.support-wp-submit')?.classList.remove('is-visible');
    }

    function hasDirtyPanel(except) {
        return [...document.querySelectorAll('.support-wp-tabs-item[data-unsaved="true"]')].some(p => p !== except);
    }

    /* ================================
     * Tab groups (collapsible menu sections)
     * ================================ */
    const GROUP_STORE_KEY = 'supportWpTabGroups';

    function readGroupStore() {
        try {
            return JSON.parse(localStorage.getItem(GROUP_STORE_KEY)) || {};
        } catch (e) {
            return {};
        }
    }

    function writeGroupStore(store) {
        try {
            localStorage.setItem(GROUP_STORE_KEY, JSON.stringify(store));
        } catch (e) {
            /* storage unavailable – ignore, state just won't persist */
        }
    }

    function setGroupOpen(group, open, persist) {
        if (!group) return;

        group.classList.toggle('is-open', open);
        group.querySelector('.support-wp-tabs-group-toggle')
            ?.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (persist) {
            const store = readGroupStore();
            store[group.dataset.supportWpGroup] = open;
            writeGroupStore(store);
        }
    }

    function revealGroupForLink(link) {
        setGroupOpen(link?.closest('.support-wp-tabs-group'), true, false);
    }

    /* The menu link of a tab: its own, or the entry of the set of tabs it
       belongs to (e.g. "Database analysis", see render_subtab_bars()) */
    function menuLinkFor(hash) {
        if (!hash) return null;
        const key = hash.replace('#support-wp-tab-', '');
        return document.querySelector(`.support-wp-tabs-menu a[href="${hash}"]`)
            || document.querySelector(`.support-wp-tabs-menu a[data-support-wp-subtabs~="${key}"]`);
    }

    /* Shows the tab bar of the set the open tab belongs to, with that tab marked */
    function updateSubtabBars(hash) {
        const key = hash.replace('#support-wp-tab-', '');
        // only the bars of a set of tabs, not the pane bars inside a page (e.g. Statistics)
        document.querySelectorAll('.support-wp-subtabs[data-support-wp-subtabs]').forEach((bar) => {
            const keys = (bar.dataset.supportWpSubtabs || '').split(' ');
            bar.classList.toggle('is-visible', keys.includes(key));
            bar.querySelectorAll('a').forEach(a => a.classList.toggle('tab-active', a.getAttribute('href') === hash));
        });
    }

    function initTabGroups() {
        const groups = [...document.querySelectorAll('.support-wp-tabs-group')];
        if (!groups.length) return;

        const store = readGroupStore();

        groups.forEach((group) => {
            const id = group.dataset.supportWpGroup;
            const open = Object.prototype.hasOwnProperty.call(store, id) ? !!store[id] : false;
            setGroupOpen(group, open, false);
        });

        // the group owning the tab we're about to show must always be open
        const hash = (window.location.hash || '').replace('#_', '#');
        const initialTab = tabs?.dataset.supportWpInitialTab;
        const targetLink = (hash && menuLinkFor(hash))
            || (initialTab && menuLinkFor(`#support-wp-tab-${initialTab}`))
            || document.querySelector('.support-wp-tabs-menu a');
        revealGroupForLink(targetLink);
    }

    /* ================================
     * Tabs
     * ================================ */
    function activateTab(hash) {
        if (!hash) return false;

        const newHash = hash.replace('#_', '#');
        const target = document.querySelector(newHash);

        if (!target) return false;

        // warn before leaving a tab with unsaved changes; on confirm the panel
        // is dropped and reloaded fresh so the pending edits are discarded
        const current = document.querySelector('.support-wp-tabs-item.tab-active');
        if (current && current !== target && current.dataset.unsaved === 'true') {
            if (!window.confirm(supportWpSettings.unsavedConfirmText)) return false;

            clearPanelUnsaved(current);
            current.dataset.loaded = '';
            current.innerHTML = '<div class="support-wp-spinner-inline"></div>';
        }

        document.querySelectorAll('.support-wp-tabs-menu a')
            .forEach(el => el.classList.remove('tab-active'));

        document.querySelectorAll('.support-wp-tabs-item')
            .forEach(el => el.classList.remove('tab-active'));

        const activeLink = menuLinkFor(newHash);

        activeLink?.classList.add('tab-active');
        updateSubtabBars(newHash);
        revealGroupForLink(activeLink);
        target.classList.add('tab-active');
        currentTabHash = newHash;

        if (target.hasAttribute('data-support-wp-ajax-load')) {
            // Tabs frequently show data that changes under the user (cron runs,
            // logs, analytics, wp-config state …). Pull fresh content every time
            // the tab is opened – and on an explicit re-click of the tab already
            // shown, unless it has unsaved edits. The old content stays visible
            // until the new markup arrives, so there is no spinner flash.
            const isSwitch = current !== target;
            if ((isSwitch || target.dataset.unsaved !== 'true') && target.dataset.loaded === 'true') {
                target.dataset.loaded = '';
            }
            loadAjaxWidget(target);
        }

        setTimeout(() => {
            initLazyWidgets();
        }, 50);

        return true;
    }

    /* ================================
     * AJAX Textchange
     * ================================ */
    const doAjaxSearch = async () => {
        const input = document.querySelector('#support_wp_textchange_original_string');
        const resultBox = document.querySelector('#support_wp_textchange_string_discovery');

        if (!input || !resultBox) return;

        if (controller) controller.abort();
        controller = new AbortController();

        resultBox.innerHTML = '<span class="support-wp-spinner-inline"></span>';

        try {
            const params = new URLSearchParams({
                action: 'support_wp_action_textchange_discovery',
                searchstring: input.value,
                _support_wp_nonce: supportWpSettings.ajaxNonce
            });

            const response = await fetch(supportWpSettings.ajaxUrl, {
                method: 'POST',
                body: params,
                signal: controller.signal
            });

            const data = await response.json();
            const target = document.querySelector(data.item);

            if (target) target.innerHTML = data.data;

        } catch (err) {
            if (err.name !== 'AbortError') {
                console.error('AJAX Fehler:', err);
            }
        }
    };

    const debounce = (fn, delay = 300) => {
        let timer;
        return (...args) => {
            clearTimeout(timer);
            timer = setTimeout(() => fn.apply(this, args), delay);
        };
    };

    const debouncedSearch = debounce(doAjaxSearch);

    /* ================================
     * AJAX Modal
     *
     * A [data-support-wp-modal] trigger carries a data-support-wp-attributes
     * JSON payload ({ action, _support_wp_nonce, ... }) that is POSTed to
     * admin-ajax.php. The endpoint answers with { data: <html>, refresh:
     * <selector> }. `data` is injected into the modal body; forms inside the
     * modal are submitted the same way (add a hidden step=submit field).
     * `refresh`, when present, names an ajax-load panel that is reloaded once
     * the modal closes, so only that panel updates – no full page reload.
     * ================================ */
    let modalRefreshTarget = null;

    function reloadAjaxPanel(selector) {
        const target = selector && document.querySelector(selector);
        if (!target) return;
        target.dataset.loaded = '';
        target.innerHTML = '<div class="support-wp-spinner-inline"></div>';
        loadAjaxWidget(target);
    }

    function onModalKeydown(e) {
        if (e.key === 'Escape') closeModal();
    }

    function closeModal() {
        const overlay = document.querySelector('.support-wp-modal-overlay');
        if (!overlay) return;

        overlay.remove();
        document.body.classList.remove('support-wp-modal-open');
        document.removeEventListener('keydown', onModalKeydown);

        const pending = modalRefreshTarget;
        modalRefreshTarget = null;

        if (pending) {
            // a modal action changed server state – reload the tab on screen now
            // so the result (and its notice) shows. Every other tab reloads on
            // its own the next time it is opened (see activateTab), and the
            // handler's target tab, if not the one on screen, picks up the
            // stashed notice when the user gets there.
            const active = document.querySelector('.support-wp-tabs-item.tab-active[data-support-wp-ajax-load]');
            if (active) {
                reloadAjaxPanel('#' + active.id);
            }
        }
    }

    function openModal(wide) {
        closeModal();
        modalRefreshTarget = null;

        const overlay = document.createElement('div');
        overlay.className = 'support-wp-modal-overlay';
        overlay.innerHTML =
            '<div class="support-wp-modal' + (wide ? ' support-wp-modal-wide' : '') + '" role="dialog" aria-modal="true">'
            + '<button type="button" class="support-wp-modal-close" data-support-wp-modal-close aria-label="'
            + (supportWpSettings.closeText || 'Close') + '">&times;</button>'
            + '<div class="support-wp-modal-body"><div class="support-wp-spinner-inline"></div></div>'
            + '</div>';

        overlay.addEventListener('click', (e) => {
            if (e.target === overlay) closeModal();
        });

        document.body.appendChild(overlay);
        document.body.classList.add('support-wp-modal-open');
        document.addEventListener('keydown', onModalKeydown);

        return overlay.querySelector('.support-wp-modal-body');
    }

    async function modalRequest(params, body) {
        const response = await fetch(supportWpSettings.ajaxUrl, { method: 'POST', body: params });
        const data = await response.json();

        if (data.refresh) modalRefreshTarget = data.refresh;

        if (typeof data.data === 'string') {
            body.innerHTML = data.data;

            /* Batch flows (e.g. orphaned-data cleanup) mark their continuation
             * step with this hidden field so the modal keeps submitting
             * itself until the work is done, instead of making the user
             * click through every batch by hand. The submit listener below
             * reads the form and calls back into modalRequest(). */
            const form = body.querySelector('form[data-support-wp-modal-form]');
            if (form && form.querySelector('input[name="_support_wp_autocontinue"]')) {
                /* A short pause between batches keeps the progress bar readable
                 * and avoids firing admin-ajax.php requests back-to-back with
                 * zero delay, which security/rate-limiting plugins on some
                 * hosts treat as suspicious. */
                setTimeout(() => form.requestSubmit(), 300);
                return;
            }

            body.querySelector('input, select, textarea, button')?.focus();
        } else {
            closeModal();
        }
    }

    function modalError(body) {
        body.innerHTML = '<div class="support-wp-notice support-wp-notice-error">'
            + (supportWpSettings.tabErrorText || 'This section could not be loaded. Please reload the page.')
            + '</div>';
    }

    /* ================================
     * GLOBAL EVENT HANDLER
     * ================================ */

    document.addEventListener('click', async (e) => {

        /* Modal close (X button, footer buttons) */
        if (e.target.closest('[data-support-wp-modal-close]')) {
            e.preventDefault();
            closeModal();
            return;
        }

        /* Modal open */
        const modalTrigger = e.target.closest('[data-support-wp-modal]');
        if (modalTrigger) {
            e.preventDefault();

            if (modalTrigger.disabled) return;

            const raw = modalTrigger.dataset.supportWpAttributes
                ? JSON.parse(modalTrigger.dataset.supportWpAttributes)
                : {};

            /* Bulk-action trigger: pull the checked values out of the
             * referenced table (data-support-wp-bulk-source) at click time
             * and send them as data-support-wp-bulk-key[]. */
            const bulkSource = modalTrigger.dataset.supportWpBulkSource;
            if (bulkSource) {
                const bulkKey = modalTrigger.dataset.supportWpBulkKey || 'items';
                const container = document.querySelector(bulkSource);
                const values = container
                    ? Array.from(container.querySelectorAll('[data-support-wp-bulk-checkbox]:checked')).map(cb => cb.value)
                    : [];
                if (values.length === 0) return;
                raw[bulkKey] = values;
            }

            const body = openModal(modalTrigger.dataset.supportWpModalWide === '1');
            try {
                const params = new URLSearchParams();
                Object.entries(raw).forEach(([key, value]) => {
                    if (Array.isArray(value)) {
                        value.forEach(item => params.append(key + '[]', item));
                    } else {
                        params.append(key, value);
                    }
                });
                await modalRequest(params, body);
            } catch (err) {
                console.error('AJAX Fehler:', err);
                modalError(body);
            }
            return;
        }

        /* Cancel – discard this panel's edits, stay on the tab */
        const cancel = e.target.closest('.support-wp-cancel-button');
        if (cancel) {
            e.preventDefault();
            const panel = cancel.closest('.support-wp-tabs-item');
            if (panel) {
                clearPanelUnsaved(panel);
                reloadAjaxPanel('#' + panel.id);
            }
            return;
        }

        /* Toggle Email */
        const toggle = e.target.closest('[data-toggle-email-details]');
        if (toggle) {
            e.preventDefault();

            const row = toggle.closest('tr');
            const nextRow = row?.nextElementSibling;

            if (nextRow) {
                nextRow.style.display =
                    (nextRow.style.display === 'none' || getComputedStyle(nextRow).display === 'none')
                        ? ''
                        : 'none';
            }
            return;
        }

        /* Tab group toggle */
        const groupToggle = e.target.closest('.support-wp-tabs-group-toggle');
        if (groupToggle) {
            e.preventDefault();
            const group = groupToggle.closest('.support-wp-tabs-group');
            setGroupOpen(group, !group.classList.contains('is-open'), true);
            return;
        }

        /* Tabs Klick */
        /* Panes inside one page (e.g. the services of Statistics) */
        const paneButton = e.target.closest('[data-support-wp-panes] .support-wp-subtabs [data-support-wp-pane]');
        if (paneButton) {
            e.preventDefault();
            const box = paneButton.closest('[data-support-wp-panes]');
            const id = paneButton.dataset.supportWpPane;
            box.querySelectorAll('.support-wp-subtabs [data-support-wp-pane]')
                .forEach(b => b.classList.toggle('tab-active', b === paneButton));
            box.querySelectorAll('.support-wp-pane')
                .forEach(p => p.classList.toggle('is-active', p.dataset.supportWpPaneId === id));
            // widgets of a pane shown for the first time load now
            setTimeout(() => { initLazyWidgets(); }, 50);
            return;
        }

        const tabLink = e.target.closest('.support-wp-tabs .support-wp-tabs-menu a, .support-wp-tabs .support-wp-subtabs a');
        if (tabLink) {
            e.preventDefault();
            const hash = tabLink.getAttribute('href');

            if (activateTab(hash) !== false) {
                history.pushState(null, '', hash);
            }
            return;
        }

        /* Copy Field */
        const copyTrigger = e.target.closest('[data-support-wp-copy]');
        if (copyTrigger) {
            e.preventDefault();

            const target = document.querySelector(copyTrigger.dataset.supportWpCopy);
            if (!target) return;

            const value = target.value || target.textContent || '';
            try {
                const originalText = copyTrigger.dataset.supportWpCopyText || copyTrigger.textContent;
                copyTrigger.dataset.supportWpCopyText = originalText;
                await navigator.clipboard.writeText(value);
                copyTrigger.textContent = supportWpSettings.copiedText || 'Copied';
                setTimeout(() => {
                    copyTrigger.textContent = copyTrigger.dataset.supportWpCopyText;
                }, 1600);
            } catch (err) {
                target.select?.();
                document.execCommand('copy');
            }
            return;
        }

        /* Textchange Auswahl */
        const item = e.target.closest('[data-support-wp-textchange-string-discovery-item]');
        if (item) {
            e.preventDefault();

            document.querySelector('#support_wp_textchange_original_string').value =
                item.dataset.supportWpTextchangeStringDiscoveryItemOriginalText || '';

            document.querySelector('#support_wp_textchange_text_domain').value =
                item.dataset.supportWpTextchangeStringDiscoveryItemTextDomain || '';

            document.querySelector('#support_wp_textchange_text_context').value =
                item.dataset.supportWpTextchangeStringDiscoveryItemTextContext || '';

            return;
        }

        /* Dashboard AJAX */
        const ajaxTrigger = e.target.closest('.support-wp-dashboard-widget [data-support-wp-ajax]');
        if (ajaxTrigger) {
            e.preventDefault();

            const spinner = document.createElement('div');
            spinner.className = 'support-wp-spinner';
            ajaxTrigger.appendChild(spinner);

            try {
                const rawData = ajaxTrigger.dataset.supportWpAttributes
                    ? JSON.parse(ajaxTrigger.dataset.supportWpAttributes)
                    : {};

                const params = new URLSearchParams(rawData);

                const response = await fetch(supportWpSettings.ajaxUrl, {
                    method: 'POST',
                    body: params
                });

                const data = await response.json();
                const item = document.querySelector(data.item);

                if (item) {
                    item.innerHTML = data.data;
                    initSupportWpCharts(item);
                }

            } catch (err) {
                console.error('AJAX Fehler:', err);
            } finally {
                spinner.remove();
            }
        }

    });

    /* ================================
    * Lazy AJAX Loader (NEU)
    * ================================ */

    function loadAjaxWidget(el) {
        if (el.dataset.loaded === 'true') return;

        el.dataset.loaded = 'true';

        (async () => {
            try {
                const rawData = el.dataset.supportWpAttributes
                    ? JSON.parse(el.dataset.supportWpAttributes)
                    : {};

                const params = new URLSearchParams(rawData);

                // Tab content is pulled in via admin-ajax.php, so any $_GET the
                // tab relies on (table filters, pagination, sorting) is lost.
                // Forward the current page URL so the tab renders the state the
                // user actually requested and add_query_arg() inside it builds
                // links back to the settings page instead of admin-ajax.php.
                if (rawData.action === 'support_wp_load_tab') {
                    params.set('support_wp_page_query', window.location.search.replace(/^\?/, ''));
                    params.set('support_wp_page_path', window.location.pathname);
                }

                const response = await fetch(supportWpSettings.ajaxUrl, {
                    method: 'POST',
                    body: params
                });

                const data = await response.json();
                const item = data.item ? document.querySelector(data.item) : el;

                if (item) {
                    item.innerHTML = data.data;
                    initSupportWpCharts(item);
                    // the injected markup may itself contain lazy-loaded
                    // widgets (e.g. the Matomo tab) – (re)scan for them
                    initLazyWidgets();
                }

            } catch (err) {
                console.error('AJAX Fehler:', err);
                el.dataset.loaded = '';
                el.innerHTML = '<div class="support-wp-notice support-wp-notice-error">'
                    + (supportWpSettings.tabErrorText || 'This section could not be loaded. Please reload the page.')
                    + '</div>';
            }
        })();
    }

    const observer = new IntersectionObserver((entries) => {
        entries.forEach(entry => {
            if (entry.isIntersecting) {
                loadAjaxWidget(entry.target);
                observer.unobserve(entry.target);
            }
        });
    }, {
        rootMargin: '100px'
    });

    function isVisible(el) {
        return !!(el.offsetParent !== null);
    }

    function watchVisibility(el) {
        const interval = setInterval(() => {
            if (isVisible(el)) {
                clearInterval(interval);
                el.dataset.watching = '';
                observer.observe(el);
            }
        }, 300);
    }

    function initLazyWidgets() {
        document.querySelectorAll('[data-support-wp-ajax-load]').forEach(el => {

            if (el.dataset.loaded === 'true') return;

            if (isVisible(el)) {
                observer.observe(el);
            } else if (el.dataset.watching !== 'true') {
                el.dataset.watching = 'true';
                watchVisibility(el);
            }

        });
    }

    document.addEventListener('change', (e) => {

        /* Bulk-select "select all" checkbox */
        const bulkSelectAll = e.target.closest('[data-support-wp-bulk-select-all]');
        if (bulkSelectAll) {
            const source = bulkSelectAll.dataset.supportWpBulkSelectAll;
            const container = document.querySelector(source);
            if (container) {
                container.querySelectorAll('[data-support-wp-bulk-checkbox]').forEach(cb => { cb.checked = bulkSelectAll.checked; });
            }
            updateBulkTriggers(source);
            return;
        }

        /* Bulk-select row checkbox */
        const bulkCheckbox = e.target.closest('[data-support-wp-bulk-checkbox]');
        if (bulkCheckbox) {
            const container = bulkCheckbox.closest('table');
            if (container && container.id) {
                const source = '#' + container.id;
                const boxes = Array.from(container.querySelectorAll('[data-support-wp-bulk-checkbox]'));
                const selectAll = document.querySelector(`[data-support-wp-bulk-select-all="${source}"]`);
                if (selectAll) {
                    selectAll.checked = boxes.length > 0 && boxes.every(cb => cb.checked);
                    selectAll.indeterminate = !selectAll.checked && boxes.some(cb => cb.checked);
                }
                updateBulkTriggers(source);
            }
            return;
        }

        /* Select Redirect */
        const select = e.target.closest('[data-reload]');
        if (select) {
            const location = select.options[select.selectedIndex]?.dataset.location;
            if (location) window.location.href = location;
            return;
        }

        /* Unsaved Change */
        if (isSupportPage && tabs && tabs.contains(e.target) && isFormField(e.target)) {
            markUnsaved(e.target);
        }
    });

    document.addEventListener('input', (e) => {
        if (isSupportPage && tabs && tabs.contains(e.target) && isTextualInput(e.target)) {
            markUnsaved(e.target);
        }
    });

    /* Modal forms are submitted through admin-ajax.php, staying in the modal.
     * e.submitter is read into FormData so a form with several named submit
     * buttons (e.g. the database table browser's search vs. pagination
     * buttons) sends only the one that was actually clicked. */
    document.addEventListener('submit', async (e) => {
        const form = e.target.closest('.support-wp-modal-body form');
        if (!form) return;

        e.preventDefault();

        const body = form.closest('.support-wp-modal-body');

        /* Forms with a file input (e.g. the storage upload) go out as
         * multipart FormData, everything else stays urlencoded. A request
         * over the server's upload limits would reach PHP with an empty
         * $_POST (no nonce), so it is stopped here with a readable message. */
        const fileInputs = Array.from(form.querySelectorAll('input[type="file"]'));
        for (const input of fileInputs) {
            const files = Array.from(input.files || []);
            const maxBytes = parseInt(input.dataset.supportWpMaxBytes || '0', 10);
            const maxFiles = parseInt(input.dataset.supportWpMaxFiles || '0', 10);
            const totalBytes = files.reduce((sum, file) => sum + file.size, 0);
            if ((maxBytes > 0 && totalBytes > maxBytes) || (maxFiles > 0 && files.length > maxFiles)) {
                window.alert(input.dataset.supportWpLimitText || '');
                return;
            }
        }

        const formData = new FormData(form, e.submitter);
        const params = fileInputs.length ? formData : new URLSearchParams(formData);
        const submitControls = form.querySelectorAll('button[type="submit"], input[type="submit"]');
        submitControls.forEach(el => { el.disabled = true; });

        try {
            await modalRequest(params, body);
        } catch (err) {
            console.error('AJAX Fehler:', err);
            modalError(body);
        }
    });

    /* Warn when saving one tab while another tab has pending edits */
    document.addEventListener('submit', (e) => {
        const form = e.target.closest('.support-wp-tabs-item form');
        if (!form) return;

        const ownPanel = form.closest('.support-wp-tabs-item');
        if (hasDirtyPanel(ownPanel) && !window.confirm(supportWpSettings.unsavedConfirmText)) {
            e.preventDefault();
            return;
        }

        document.querySelectorAll('.support-wp-tabs-item[data-unsaved="true"]')
            .forEach(p => { p.dataset.unsaved = ''; });
    });

    document.addEventListener('keyup', (e) => {
        if (e.target.matches('#support_wp_textchange_original_string')) {
            e.stopPropagation();
            debouncedSearch();
        }
    });

    window.addEventListener('beforeunload', (e) => {
        if (!document.querySelector('.support-wp-tabs-item[data-unsaved="true"]')) { return; }
        e.preventDefault();
        e.returnValue = '';
    });

    window.addEventListener('hashchange', () => {
        if (suppressHashChange) { suppressHashChange = false; return; }

        const newHash = (window.location.hash || '').replace('#_', '#');
        if (newHash === currentTabHash) { return; }

        if (activateTab(window.location.hash) === false) {
            // switch was cancelled – restore the previous hash silently
            suppressHashChange = true;
            window.location.hash = currentTabHash || '';
        }
    });

    window.addEventListener('load', () => {
        setTimeout(() => {
            const initialTab = tabs?.dataset.supportWpInitialTab;
            const firstLink = document.querySelector('.support-wp-tabs-menu a');

            if (window.location.hash) {
                activateTab(window.location.hash);
            } else if (initialTab) {
                activateTab('#support-wp-tab-' + initialTab);
            } else if (firstLink) {
                activateTab(firstLink.getAttribute('href'));
            }
        }, 50);
    });

    document.addEventListener('DOMContentLoaded', () => {
        initTabGroups();
        initLazyWidgets();
    });

})();
