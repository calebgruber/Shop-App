/*
 * RMS front-end glue. Everything here progressively enhances standard
 * Tabler markup produced by the PHP view helpers (app/lib/View.php):
 *
 *   page loader          #app-loader (shown on navigation / form submit)
 *   advanced selects     every select.form-select   -> Tom Select
 *   date pickers         [data-bs-toggle=datepicker] (Tabler native)
 *   colour pickers       [data-coloris]              -> Coloris
 *   drag & drop order    [data-sortable][data-sort-url] -> SortableJS
 *   rich text            textarea[data-editor]      -> HugeRTE
 *   charts               [data-chart]  (JSON ApexCharts options)
 *   calendars            [data-calendar][data-events-url] -> FullCalendar
 *   confirmations        form[data-confirm] / a[data-confirm] -> Tabler modal
 *
 * No inline event handlers are used so the strict CSP stays intact.
 */
(function () {
    'use strict';

    var doc = document;
    var html = doc.documentElement;
    var meta = function (name) {
        var m = doc.querySelector('meta[name="' + name + '"]');
        return m ? m.getAttribute('content') : '';
    };
    var CSRF = meta('csrf-token');
    var BASE = meta('base-url') || '';
    var PALETTE = ['#066fd1', '#4299e1', '#4263eb', '#ae3ec9', '#d6336c', '#d63939', '#f76707',
        '#f59f00', '#74b816', '#2fb344', '#0ca678', '#17a2b8', '#868e96', '#182433'];

    var App = window.App = {
        url: function (path) { return BASE + '/' + String(path || '').replace(/^\//, ''); },
        csrf: CSRF,
        isDark: function () { return html.getAttribute('data-bs-theme') === 'dark'; },
        esc: function (s) {
            return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
                return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
            });
        }
    };

    /* ------------------------------------------------------------------
     * Page loader
     * ---------------------------------------------------------------- */
    var loader = doc.getElementById('app-loader');
    App.loader = {
        show: function () { if (loader) { loader.classList.remove('is-hidden'); } },
        hide: function () { if (loader) { loader.classList.add('is-hidden'); } }
    };
    window.addEventListener('load', App.loader.hide);
    window.addEventListener('pageshow', function (e) { if (e.persisted) { App.loader.hide(); } });
    setTimeout(App.loader.hide, 6000); // never block the UI if a CDN asset stalls

    doc.addEventListener('click', function (e) {
        var a = e.target.closest('a[href]');
        if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
        var href = a.getAttribute('href');
        if (!href || href.charAt(0) === '#' || a.target === '_blank' || a.hasAttribute('download') ||
            a.hasAttribute('data-no-loader') || a.hasAttribute('data-bs-toggle') || /^(mailto|tel|javascript):/i.test(href)) { return; }
        if (a.origin && a.origin !== window.location.origin) { return; }
        App.loader.show();
    });

    /* ------------------------------------------------------------------
     * Toasts (Tabler toast component)
     * ---------------------------------------------------------------- */
    App.toast = function (message, type) {
        var wrap = doc.getElementById('app-toasts');
        if (!wrap) {
            wrap = doc.createElement('div');
            wrap.id = 'app-toasts';
            wrap.className = 'toast-container position-fixed bottom-0 end-0 p-3';
            doc.body.appendChild(wrap);
        }
        var t = doc.createElement('div');
        t.className = 'toast align-items-center border-0 show text-bg-' + (type || 'success');
        t.setAttribute('role', 'status');
        t.innerHTML = '<div class="d-flex"><div class="toast-body">' + App.esc(message) +
            '</div><button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button></div>';
        wrap.appendChild(t);
        setTimeout(function () { t.remove(); }, type === 'danger' ? 6000 : 2500);
    };

    /* ------------------------------------------------------------------
     * Flash messages: compact, dismissible, and auto-hidden (errors stay
     * until dismissed). Hovering or focusing a message pauses its timer.
     * ---------------------------------------------------------------- */
    var FLASH_MS = { success: 3000, info: 4000, warning: 7000 };
    function dismissFlash(el) {
        if (!el.isConnected) { return; }
        el.classList.remove('show');
        setTimeout(function () {
            var stack = el.parentNode;
            el.remove();
            if (stack && stack.classList.contains('flash-stack') && !stack.children.length) { stack.remove(); }
        }, 200);
    }
    doc.querySelectorAll('[data-flash]').forEach(function (el) {
        var ms = FLASH_MS[el.getAttribute('data-flash')];
        if (!ms) { return; }
        var timer = setTimeout(function () { dismissFlash(el); }, ms);
        var hold = function () { clearTimeout(timer); };
        var release = function () { clearTimeout(timer); timer = setTimeout(function () { dismissFlash(el); }, 1500); };
        el.addEventListener('mouseenter', hold);
        el.addEventListener('focusin', hold);
        el.addEventListener('mouseleave', release);
        el.addEventListener('focusout', release);
    });
    doc.addEventListener('click', function (e) {
        var close = e.target.closest('.flash-stack [data-bs-dismiss="alert"]');
        if (!close) { return; }
        e.preventDefault();
        e.stopPropagation();
        dismissFlash(close.closest('[data-flash]'));
    }, true);

    /* ------------------------------------------------------------------
     * Confirm dialogs (Tabler modal-status) for [data-confirm]
     * ---------------------------------------------------------------- */
    var confirmModal = null;
    App.confirm = function (message, onYes) {
        if (!window.tabler || !window.tabler.Modal) {
            if (window.confirm(message)) { onYes(); }
            return;
        }
        if (!confirmModal) {
            var el = doc.createElement('div');
            el.className = 'modal modal-blur fade';
            el.tabIndex = -1;
            el.innerHTML = '<div class="modal-dialog modal-sm modal-dialog-centered"><div class="modal-content">' +
                '<button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>' +
                '<div class="modal-status bg-danger"></div>' +
                '<div class="modal-body text-center py-4"><i class="ti ti-alert-triangle icon mb-2 text-danger icon-lg"></i>' +
                '<h3>Are you sure?</h3><div class="text-secondary" data-confirm-message></div></div>' +
                '<div class="modal-footer"><div class="w-100"><div class="row">' +
                '<div class="col"><button type="button" class="btn w-100" data-bs-dismiss="modal">Cancel</button></div>' +
                '<div class="col"><button type="button" class="btn btn-danger w-100" data-confirm-yes>Yes, continue</button></div>' +
                '</div></div></div></div></div>';
            doc.body.appendChild(el);
            confirmModal = { el: el, modal: new window.tabler.Modal(el), cb: null };
            el.querySelector('[data-confirm-yes]').addEventListener('click', function () {
                var cb = confirmModal.cb;
                confirmModal.cb = null;
                confirmModal.modal.hide();
                if (cb) { cb(); }
            });
        }
        confirmModal.el.querySelector('[data-confirm-message]').textContent = message;
        confirmModal.cb = onYes;
        confirmModal.modal.show();
    };

    doc.addEventListener('submit', function (e) {
        var form = e.target;
        if (form.hasAttribute('data-confirm') && !form.dataset.confirmed) {
            e.preventDefault();
            App.confirm(form.getAttribute('data-confirm'), function () {
                form.dataset.confirmed = '1';
                App.loader.show();
                form.submit();
            });
            return;
        }
        if (!e.defaultPrevented && !form.hasAttribute('data-no-loader') && form.target !== '_blank') {
            App.loader.show();
            var btn = form.querySelector('[type="submit"]');
            if (btn) { setTimeout(function () { btn.disabled = true; }, 0); }
        }
    });

    doc.addEventListener('click', function (e) {
        var a = e.target.closest('a[data-confirm]');
        if (!a) { return; }
        e.preventDefault();
        e.stopImmediatePropagation();
        App.confirm(a.getAttribute('data-confirm'), function () { App.loader.show(); window.location.href = a.href; });
    }, true);

    /* ------------------------------------------------------------------
     * Advanced selects (Tom Select) – every .form-select
     * ---------------------------------------------------------------- */
    function renderOption(data, escape) {
        var dot = data.color ? '<span class="badge me-2" style="background:' + escape(data.color) + ';width:.6rem;height:.6rem;padding:0"></span>' : '';
        var ico = data.icon ? '<i class="ti ti-' + escape(data.icon) + ' me-2"></i>' : '';
        var sub = data.sub ? '<div class="text-secondary small">' + escape(data.sub) + '</div>' : '';
        return '<div><div class="d-flex align-items-center">' + dot + ico + '<span>' + escape(data.text) + '</span></div>' + sub + '</div>';
    }
    function renderItem(data, escape) {
        var dot = data.color ? '<span class="badge me-2" style="background:' + escape(data.color) + ';width:.6rem;height:.6rem;padding:0"></span>' : '';
        var ico = data.icon ? '<i class="ti ti-' + escape(data.icon) + ' me-2"></i>' : '';
        return '<div class="d-flex align-items-center">' + dot + ico + escape(data.text) + '</div>';
    }

    /* Tabler ships the plugin-less tom-select.base build, so provide a small
     * remove_button plugin (× on each chosen item of a multi-select). */
    function defineRemoveButton() {
        var TS = window.TomSelect;
        if (!TS || !TS.define || (TS.plugins && TS.plugins.remove_button)) { return; }
        TS.define('remove_button', function () {
            var self = this;
            self.hook('after', 'setupTemplates', function () {
                var orig = self.settings.render.item;
                self.settings.render.item = function (data, escape) {
                    var item = orig.call(self, data, escape);
                    if (typeof item === 'string') {
                        var tpl = doc.createElement('template');
                        tpl.innerHTML = item.trim();
                        item = tpl.content.firstElementChild;
                    }
                    if (!item) { return item; }
                    var a = doc.createElement('a');
                    a.href = '#';
                    a.className = 'remove';
                    a.tabIndex = -1;
                    a.title = 'Remove';
                    a.setAttribute('aria-label', 'Remove');
                    a.textContent = '×';
                    a.addEventListener('mousedown', function (e) { e.preventDefault(); e.stopPropagation(); });
                    a.addEventListener('click', function (e) {
                        e.preventDefault();
                        e.stopPropagation();
                        if (self.isLocked) { return; }
                        self.removeItem(item.getAttribute('data-value'));
                        self.refreshOptions(false);
                        self.inputState();
                    });
                    item.appendChild(a);
                    return item;
                };
            });
        });
    }

    App.initSelects = function (root) {
        if (!window.TomSelect) { return; }
        defineRemoveButton();
        (root || doc).querySelectorAll('select.form-select:not([data-no-ts]):not(.tomselected)').forEach(function (el) {
            var opts = {
                copyClassesToDropdown: false,
                dropdownParent: 'body',
                controlInput: '<input>',
                maxOptions: 500,
                allowEmptyOption: !el.multiple,
                placeholder: el.getAttribute('data-placeholder') || undefined,
                plugins: el.multiple ? ['remove_button'] : [],
                render: {
                    option: renderOption,
                    item: renderItem,
                    no_results: function () { return '<div class="no-results text-secondary p-2">No matches</div>'; }
                },
                onInitialize: function () {
                    var self = this;
                    Array.prototype.forEach.call(el.options, function (o) {
                        if (self.options[o.value]) {
                            self.options[o.value].color = o.getAttribute('data-color') || '';
                            self.options[o.value].icon = o.getAttribute('data-icon') || '';
                            self.options[o.value].sub = o.getAttribute('data-sub') || '';
                        }
                    });
                    self.refreshOptions(false);
                    self.refreshItems();
                    if (!el.multiple) { self.close(); }
                }
            };
            if (el.closest('.modal')) { opts.dropdownParent = null; }
            if (el.hasAttribute('data-create')) { opts.create = true; opts.createOnBlur = true; }
            var remote = el.getAttribute('data-remote');
            if (remote) {
                opts.valueField = 'value';
                opts.labelField = 'text';
                opts.searchField = ['text', 'sub'];
                opts.load = function (q, cb) {
                    fetch(remote + (remote.indexOf('?') > -1 ? '&' : '?') + 'q=' + encodeURIComponent(q), {
                        headers: { 'Accept': 'application/json' }, credentials: 'same-origin'
                    }).then(function (r) { return r.json(); }).then(function (j) { cb(j.results || j); }).catch(function () { cb(); });
                };
            }
            var ts = new window.TomSelect(el, opts);
            if (el.hasAttribute('data-submit-on-change')) {
                ts.on('change', function () { if (el.form) { App.loader.show(); el.form.requestSubmit ? el.form.requestSubmit() : el.form.submit(); } });
            }
        });
    };

    /* ------------------------------------------------------------------
     * Colour pickers (Coloris) with the Tabler palette as swatches
     * ---------------------------------------------------------------- */
    App.initColors = function () {
        if (!window.Coloris || !doc.querySelector('[data-coloris]')) { return; }
        window.Coloris({
            el: '[data-coloris]',
            alpha: false,
            format: 'hex',
            swatches: PALETTE,
            themeMode: App.isDark() ? 'dark' : 'light',
            theme: 'polaroid',
            clearButton: false
        });
        doc.addEventListener('input', function (e) {
            if (!e.target.matches('[data-coloris]')) { return; }
            var p = e.target.closest('.input-group');
            var prev = p && p.querySelector('[data-color-preview]');
            if (prev && /^#[0-9a-f]{6}$/i.test(e.target.value)) { prev.style.background = e.target.value; }
        });
    };

    /* ------------------------------------------------------------------
     * Drag & drop ordering (SortableJS)
     *   <tbody data-sortable data-sort-url="/sort" data-sort-table="project_statuses">
     *     <tr data-id="3"><td><span class="sortable-handle">…
     * ---------------------------------------------------------------- */
    App.initSortables = function (root) {
        if (!window.Sortable) { return; }
        (root || doc).querySelectorAll('[data-sortable]').forEach(function (list) {
            if (list._sortable) { return; }
            var hasHandle = !!list.querySelector('.sortable-handle');
            list._sortable = window.Sortable.create(list, {
                animation: 150,
                handle: hasHandle ? '.sortable-handle' : undefined,
                draggable: '[data-id]',
                ghostClass: 'sortable-ghost',
                chosenClass: 'sortable-chosen',
                group: list.getAttribute('data-sort-group') || undefined,
                onEnd: function () {
                    var url = list.getAttribute('data-sort-url');
                    if (!url) { return; }
                    var ids = Array.prototype.map.call(list.querySelectorAll(':scope > [data-id]'), function (n) { return parseInt(n.getAttribute('data-id'), 10); });
                    var payload = { ids: ids, table: list.getAttribute('data-sort-table') || '', scope: list.getAttribute('data-sort-scope') || '' };
                    fetch(url, {
                        method: 'POST',
                        credentials: 'same-origin',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': CSRF },
                        body: JSON.stringify(payload)
                    }).then(function (r) {
                        if (!r.ok) { throw new Error('HTTP ' + r.status); }
                        App.toast('Order saved', 'success');
                        list.querySelectorAll(':scope > [data-id] [data-sort-index]').forEach(function (n, i) { n.textContent = i + 1; });
                    }).catch(function () { App.toast('Could not save the new order', 'danger'); });
                }
            });
        });
    };

    /* ------------------------------------------------------------------
     * Rich text editor (HugeRTE – the TinyMCE fork bundled with Tabler)
     * ---------------------------------------------------------------- */
    App.initEditors = function () {
        if (!window.hugerte || !doc.querySelector('textarea[data-editor]')) { return; }
        window.hugerte.init({
            selector: 'textarea[data-editor]',
            height: 420,
            menubar: false,
            statusbar: false,
            promotion: false,
            license_key: 'gpl',
            plugins: 'advlist autolink lists link image charmap preview anchor searchreplace visualblocks code fullscreen table wordcount',
            toolbar: 'undo redo | blocks | bold italic underline forecolor | alignleft aligncenter alignright | bullist numlist outdent indent | link table | removeformat code',
            skin: App.isDark() ? 'oxide-dark' : 'oxide',
            content_css: App.isDark() ? 'dark' : 'default',
            setup: function (ed) { ed.on('change', function () { ed.save(); }); }
        });
    };

    /* ------------------------------------------------------------------
     * Charts: <div data-chart='{"chart":{"type":"bar"},...}'></div>
     * ---------------------------------------------------------------- */
    App.initCharts = function () {
        if (!window.ApexCharts) { return; }
        doc.querySelectorAll('[data-chart]').forEach(function (el) {
            var opts;
            try { opts = JSON.parse(el.getAttribute('data-chart')); } catch (err) { return; }
            var primary = getComputedStyle(html).getPropertyValue('--tblr-primary').trim() || '#066fd1';
            opts.chart = Object.assign({ height: 300, fontFamily: 'inherit', parentHeightOffset: 0, toolbar: { show: false }, animations: { enabled: true } }, opts.chart || {});
            opts.colors = opts.colors || [primary].concat(PALETTE);
            opts.grid = opts.grid || { strokeDashArray: 4, padding: { top: -10 } };
            opts.dataLabels = opts.dataLabels || { enabled: false };
            opts.theme = { mode: App.isDark() ? 'dark' : 'light' };
            opts.tooltip = Object.assign({ theme: App.isDark() ? 'dark' : 'light' }, opts.tooltip || {});
            new window.ApexCharts(el, opts).render();
        });
    };

    /* ------------------------------------------------------------------
     * Calendars: <div data-calendar data-events-url="/projects/calendar?feed=1">
     * ---------------------------------------------------------------- */
    App.initCalendars = function () {
        if (!window.FullCalendar) { return; }
        doc.querySelectorAll('[data-calendar]').forEach(function (el) {
            var cal = new window.FullCalendar.Calendar(el, {
                initialView: el.getAttribute('data-view') || 'dayGridMonth',
                headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek,listMonth' },
                firstDay: 1,
                height: 'auto',
                nowIndicator: true,
                dayMaxEvents: 4,
                events: el.getAttribute('data-events-url'),
                eventClick: function (info) {
                    if (info.event.url) { info.jsEvent.preventDefault(); App.loader.show(); window.location.href = info.event.url; }
                },
                loading: function (isLoading) { el.classList.toggle('opacity-50', isLoading); }
            });
            el._calendar = cal;
            cal.render();
            window.setInterval(function () {
                if (!doc.hidden && el.isConnected) { cal.refetchEvents(); }
            }, 15000);
        });
    };

    /* ------------------------------------------------------------------
     * Small helpers: range outputs, icon previews, theme toggle,
     * client-side list filter, tabs remembering, auto-dismiss alerts
     * ---------------------------------------------------------------- */
    doc.addEventListener('input', function (e) {
        var t = e.target;
        if (t.matches('[data-range-output]')) {
            var out = doc.querySelector(t.getAttribute('data-range-output'));
            if (out) { out.textContent = t.value; }
        }
        if (t.matches('[data-icon-input]')) {
            var prev = t.closest('.input-group').querySelector('[data-icon-preview] i');
            var name = t.value.replace(/^ti-/, '').replace(/[^a-z0-9-]/g, '');
            if (prev) { prev.className = 'ti ti-' + (name || 'point'); }
        }
        if (t.matches('[data-filter]')) {
            var q = t.value.toLowerCase();
            doc.querySelectorAll(t.getAttribute('data-filter')).forEach(function (row) {
                row.classList.toggle('d-none', q !== '' && row.textContent.toLowerCase().indexOf(q) === -1);
            });
        }
    });

    doc.addEventListener('click', function (e) {
        var tg = e.target.closest('[data-theme-toggle]');
        if (!tg) { return; }
        e.preventDefault();
        var next = App.isDark() ? 'light' : 'dark';
        html.setAttribute('data-bs-theme', next);
        var fd = new FormData();
        fd.append('_csrf', CSRF);
        fd.append('action', 'theme');
        fd.append('theme', next);
        fetch(App.url('account'), { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } });
    });

    doc.addEventListener('click', function (e) {
        var el = e.target.closest('[data-print]');
        if (el) { e.preventDefault(); window.print(); }
    });

    /* ------------------------------------------------------------------
     * Passkeys (WebAuthn) – base64url <-> ArrayBuffer helpers
     * ---------------------------------------------------------------- */
    var b64u = {
        toBuf: function (s) {
            s = String(s).replace(/-/g, '+').replace(/_/g, '/');
            while (s.length % 4) { s += '='; }
            var bin = atob(s), out = new Uint8Array(bin.length);
            for (var i = 0; i < bin.length; i++) { out[i] = bin.charCodeAt(i); }
            return out.buffer;
        },
        fromBuf: function (buf) {
            var bytes = new Uint8Array(buf), bin = '';
            for (var i = 0; i < bytes.length; i++) { bin += String.fromCharCode(bytes[i]); }
            return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
        }
    };
    App.passkey = {
        supported: function () { return !!(window.PublicKeyCredential && navigator.credentials && window.isSecureContext); },
        post: function (url, data) {
            var fd = new FormData();
            fd.append('_csrf', App.csrf);
            Object.keys(data).forEach(function (k) { fd.append(k, data[k] == null ? '' : data[k]); });
            return fetch(url, { method: 'POST', body: fd, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) {
                    return r.json().catch(function () { return { error: 'Unexpected server response (' + r.status + ').' }; })
                        .then(function (j) { if (j && j.csrf) { App.csrf = j.csrf; } return j; });
                });
        },
        get: function (o) {
            o.challenge = b64u.toBuf(o.challenge);
            (o.allowCredentials || []).forEach(function (c) { c.id = b64u.toBuf(c.id); });
            return navigator.credentials.get({ publicKey: o }).then(function (cred) {
                return {
                    id: cred.id,
                    clientDataJSON: b64u.fromBuf(cred.response.clientDataJSON),
                    authenticatorData: b64u.fromBuf(cred.response.authenticatorData),
                    signature: b64u.fromBuf(cred.response.signature)
                };
            });
        },
        create: function (o) {
            o.challenge = b64u.toBuf(o.challenge);
            o.user.id = b64u.toBuf(o.user.id);
            (o.excludeCredentials || []).forEach(function (c) { c.id = b64u.toBuf(c.id); });
            return navigator.credentials.create({ publicKey: o }).then(function (cred) {
                var t = cred.response.getTransports ? cred.response.getTransports() : [];
                return {
                    id: cred.id,
                    clientDataJSON: b64u.fromBuf(cred.response.clientDataJSON),
                    attestationObject: b64u.fromBuf(cred.response.attestationObject),
                    transports: (t || []).join(',')
                };
            });
        },
        message: function (err) {
            if (err && err.name === 'NotAllowedError') { return 'The passkey request was cancelled or timed out.'; }
            if (err && err.name === 'InvalidStateError') { return 'This device already has a passkey for your account.'; }
            if (err && err.name === 'SecurityError') { return 'Passkeys need HTTPS and the site\'s own domain name.'; }
            return (err && err.message) || 'Something went wrong with the passkey.';
        }
    };

    /* Identifier-first login with animated steps */
    App.initLogin = function () {
        var form = doc.querySelector('[data-login-flow]');
        if (!form) { return; }
        var url = form.getAttribute('action');
        var idInput = form.querySelector('#f_identifier');
        var pw = form.querySelector('[data-login-password]');
        var errBox = form.querySelector('[data-login-error]');
        var subtitle = doc.querySelector('[data-login-subtitle]');
        var hasPasskey = false;
        var lookupTimer;
        var lookupVersion = 0;
        var busy = function (btn, on) {
            if (!btn) { return; }
            btn.disabled = on;
            var sp = btn.querySelector('.spinner-border');
            if (sp) { sp.classList.toggle('d-none', !on); }
        };
        var error = function (msg) {
            errBox.textContent = msg || '';
            errBox.classList.toggle('d-none', !msg);
        };
        var step = function (name, automatic) {
            form.setAttribute('data-step', name);
            idInput.readOnly = false;
            pw.required = name === 'password';
            form.querySelectorAll('[data-login-panel]').forEach(function (p) {
                var on = p.getAttribute('data-login-panel') === name;
                p.classList.toggle('is-active', on);
                p.toggleAttribute('inert', !on);
            });
            form.querySelector('[data-login-passkey-link]').classList.toggle('d-none', !hasPasskey);
            if (subtitle) {
                subtitle.textContent = name === 'identify' ? 'Enter your username or email to continue.'
                    : name === 'passkey' ? 'Use the passkey saved on this device.' : 'Enter your password to sign in.';
            }
            if (!automatic && name === 'password') { setTimeout(function () { pw.focus(); }, 260); }
            if (!automatic && name === 'passkey') { setTimeout(function () { form.querySelector('[data-login-passkey]').focus(); }, 260); }
            if (!automatic && name === 'identify') { setTimeout(function () { idInput.focus(); idInput.select(); }, 50); }
        };
        form.classList.add('login-js');
        // after a failed password attempt we come back straight to the password step
        step(form.getAttribute('data-step') === 'password' && idInput.value ? 'password' : 'identify');
        if (form.querySelector('.is-invalid')) { error(form.querySelector('.invalid-feedback').textContent); form.querySelector('.invalid-feedback').remove(); pw.classList.remove('is-invalid'); }

        var lookup = function (automatic) {
            var version = ++lookupVersion;
            var identifier = idInput.value;
            var status = form.querySelector('[data-login-lookup]');
            if (!idInput.value.trim()) { idInput.reportValidity(); return; }
            error('');
            status.textContent = 'Checking sign-in options…';
            App.passkey.post(url, { action: 'lookup', identifier: identifier }).then(function (j) {
                if (version !== lookupVersion || idInput.value !== identifier) { return; }
                if (j.error) { error(j.error); return; }
                hasPasskey = !!j.passkey && App.passkey.supported();
                step(hasPasskey ? 'passkey' : 'password', automatic);
            }).catch(function () {
                if (version === lookupVersion && idInput.value === identifier) { step('password', automatic); }
            });
        };
        idInput.addEventListener('input', function () {
            clearTimeout(lookupTimer);
            ++lookupVersion;
            hasPasskey = false;
            pw.value = '';
            step('identify', true);
            error('');
            form.querySelector('[data-login-lookup]').textContent = 'Sign-in options appear as you type.';
            var value = idInput.value.trim();
            if (value.length >= 3 && (value.indexOf('@') < 0 || /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(value))) {
                lookupTimer = setTimeout(function () { lookup(true); }, 650);
            }
        });

        form.addEventListener('submit', function (e) {
            if (form.getAttribute('data-step') === 'identify') { e.preventDefault(); clearTimeout(lookupTimer); lookup(false); return; }
            if (form.getAttribute('data-step') === 'passkey') { e.preventDefault(); return; }
            App.loader.show();
        });
        form.querySelector('[data-login-change]').addEventListener('click', function (e) {
            e.preventDefault(); clearTimeout(lookupTimer); ++lookupVersion; error(''); hasPasskey = false; pw.value = ''; step('identify');
        });
        form.querySelector('[data-login-use-password]').addEventListener('click', function (e) { e.preventDefault(); error(''); step('password'); });
        form.querySelector('[data-login-use-passkey]').addEventListener('click', function (e) { e.preventDefault(); error(''); step('passkey'); });
        form.querySelector('[data-login-passkey]').addEventListener('click', function () {
            var btn = this;
            error('');
            busy(btn, true);
            App.passkey.post(url, { action: 'passkey_options', identifier: idInput.value }).then(function (j) {
                if (j.error) { throw new Error(j.error); }
                return App.passkey.get(j.options);
            }).then(function (assertion) {
                assertion.action = 'passkey_verify';
                assertion.next = form.querySelector('[name="next"]').value;
                return App.passkey.post(url, assertion);
            }).then(function (j) {
                if (j.error) { throw new Error(j.error); }
                App.loader.show();
                window.location.href = j.redirect;
            }).catch(function (err) { busy(btn, false); error(App.passkey.message(err)); });
        });
    };

    App.initSearchShortcuts = function () {
        var search = doc.getElementById('app-global-search');
        if (!search) { return; }
        var form = doc.getElementById('app-nav-search');
        var toggle = doc.getElementById('app-search-toggle');
        var close = doc.getElementById('app-search-close');
        var navbar = search.closest('.app-topbar');
        function expanded(open, restoreFocus) {
            form.hidden = !open;
            navbar.classList.toggle('is-searching', open);
            toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            toggle.setAttribute('aria-label', open ? 'Close search' : 'Open search');
            if (open) { search.focus(); search.select(); }
            else if (restoreFocus) { toggle.focus(); }
        }
        toggle.addEventListener('click', function () { expanded(form.hidden, true); });
        close.addEventListener('click', function () { expanded(false, true); });
        doc.addEventListener('keydown', function (event) {
            var target = event.target;
            var editing = target && (target.closest('input, textarea, select, [contenteditable="true"]') || target.isContentEditable);
            if (((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') ||
                (event.key === '/' && !editing && !event.metaKey && !event.ctrlKey && !event.altKey)) {
                event.preventDefault();
                expanded(true, false);
            } else if (event.key === 'Escape' && !form.hidden) {
                expanded(false, true);
            }
        });
    };

    App.initNumberPickers = function (root) {
        (root || doc).querySelectorAll('input[type="number"]:not([data-number-picker])').forEach(function (input) {
            if (input.hasAttribute('data-no-number-picker')) { return; }
            input.setAttribute('data-number-picker', '');
            var group = input.parentElement;
            if (group.classList.contains('input-icon')) {
                group.classList.remove('input-icon');
                group.classList.add('input-group');
                var addon = group.querySelector('.input-icon-addon');
                if (addon) {
                    addon.classList.remove('input-icon-addon');
                    addon.classList.add('input-group-text');
                }
            }
            if (!group.classList.contains('input-group')) {
                group = doc.createElement('div');
                group.className = 'input-group';
                input.parentNode.insertBefore(group, input);
                group.appendChild(input);
            }
            group.classList.add('app-number-picker');
            var label = input.getAttribute('aria-label') ||
                (input.labels && input.labels[0] ? input.labels[0].textContent.trim() : input.name || 'value');
            input._numberButtons = [];
            [-1, 1].forEach(function (direction) {
                var button = doc.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-icon btn-outline-secondary';
                button.textContent = direction < 0 ? '−' : '+';
                button.setAttribute('aria-label', (direction < 0 ? 'Decrease ' : 'Increase ') + label);
                button.disabled = input.disabled || input.readOnly;
                input._numberButtons.push(button);
                button.addEventListener('click', function () {
                    if (input.disabled || input.readOnly) { return; }
                    var before = input.value;
                    if (input.step === 'any') {
                        var value = input.valueAsNumber;
                        if (!Number.isFinite(value)) { value = Number(input.min || 0); }
                        value += direction;
                        if (input.min !== '') { value = Math.max(value, Number(input.min)); }
                        if (input.max !== '') { value = Math.min(value, Number(input.max)); }
                        input.value = String(value);
                    } else {
                        try { direction < 0 ? input.stepDown() : input.stepUp(); }
                        catch (error) { return; }
                    }
                    if (before !== input.value) {
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                        input.dispatchEvent(new Event('change', { bubbles: true }));
                    }
                });
                if (direction < 0) { group.insertBefore(button, input); }
                else { group.insertBefore(button, input.nextSibling); }
            });
        });
    };

    /* Account › Security: register a new passkey */
    App.initPasskeyRegister = function () {
        var form = doc.querySelector('[data-passkey-register]');
        if (!form) { return; }
        var errBox = form.querySelector('[data-passkey-error]');
        if (!App.passkey.supported()) {
            errBox.textContent = 'This browser or connection does not support passkeys (HTTPS is required).';
            errBox.classList.remove('d-none');
            form.querySelector('[type="submit"]').disabled = true;
            return;
        }
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var btn = form.querySelector('[type="submit"]');
            var url = form.getAttribute('action');
            var name = form.querySelector('[name="passkey_name"]').value;
            errBox.classList.add('d-none');
            btn.disabled = true;
            App.passkey.post(url, { action: 'passkey_options' }).then(function (j) {
                if (j.error) { throw new Error(j.error); }
                return App.passkey.create(j.options);
            }).then(function (att) {
                att.action = 'passkey_register';
                att.passkey_name = name;
                return App.passkey.post(url, att);
            }).then(function (j) {
                if (j.error) { throw new Error(j.error); }
                App.loader.show();
                window.location.href = j.redirect;
            }).catch(function (err) {
                btn.disabled = false;
                errBox.textContent = App.passkey.message(err);
                errBox.classList.remove('d-none');
            });
        });
    };

    /* ------------------------------------------------------------------
     * Boot
     * ---------------------------------------------------------------- */
    function boot() {
        App.initSelects();
        App.initColors();
        App.initSortables();
        App.initEditors();
        App.initCharts();
        App.initCalendars();
        App.initLogin();
        App.initSearchShortcuts();
        App.initNumberPickers();
        var numberRefreshPending = false;
        new MutationObserver(function (mutations) {
            mutations.forEach(function (mutation) {
                var input = mutation.target;
                if (mutation.type === 'attributes' && input._numberButtons) {
                    input._numberButtons.forEach(function (button) { button.disabled = input.disabled || input.readOnly; });
                }
            });
            if (numberRefreshPending || !mutations.some(function (mutation) {
                return mutation.type === 'childList' && mutation.addedNodes.length;
            })) { return; }
            numberRefreshPending = true;
            window.requestAnimationFrame(function () {
                numberRefreshPending = false;
                App.initNumberPickers();
            });
        }).observe(doc.body, { childList: true, subtree: true, attributes: true, attributeFilter: ['disabled', 'readonly'] });
        App.initPasskeyRegister();
        // re-init selects inside modals once they open (correct width)
        doc.querySelectorAll('.modal').forEach(function (m) {
            m.addEventListener('shown.bs.modal', function () { App.initSelects(m); });
        });
        var firstInvalid = doc.querySelector('.is-invalid');
        if (firstInvalid && firstInvalid.closest('.modal') && window.tabler && window.tabler.Modal) {
            window.tabler.Modal.getOrCreateInstance(firstInvalid.closest('.modal')).show();
        }
    }
    if (doc.readyState === 'loading') { doc.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();

/* ------------------------------------------------------------------
 * Live updates (app/pages/live.php)
 *
 * Polls for changes made by anyone (any device) and reloads the page when a
 * relevant change happened – but only when it is safe: no open modal /
 * offcanvas / dropdown and no unsaved form input. Otherwise the page reloads
 * by itself once it becomes safe; a small, one-time hint offering a reload only
 * appears if that has been blocked for a while.
 * Also enforces sign-out immediately (idle timeout, deactivation, password
 * or role changes) by redirecting to the sign-in page on a 401.
 *
 * Pages with their own live mechanism opt out of reloading with
 * page(['live' => false]) or call window.AppLive.pause()/resume().
 * ---------------------------------------------------------------- */
(function () {
    'use strict';

    /* live:pure:start */
    /** Whether an audit change should refresh the page described by ctx {module, page, ids, user}. */
    function liveRelevant(change, ctx) {
        var action = String(change.action || '');
        var scan = action === 'project.operation';
        if (change.module === 'global' || /^settings?\./.test(action) || action.indexOf('role.') === 0) { return true; }
        if (action.indexOf('user.') === 0 && ctx.user && change.entity_id === ctx.user) { return true; }
        if (!ctx.module) {
            return ctx.page === 'home' && !scan && (change.module === 'projects' || change.module === 'maintenance');
        }
        if (change.module !== ctx.module) { return false; }
        if (ctx.ids && ctx.ids.length) { return ctx.ids.indexOf(change.entity_id) !== -1; }
        return !scan;
    }

    var LIVE_SKIP_TYPES = ['hidden', 'submit', 'button', 'reset', 'image', 'file'];

    /** Controls whose value counts towards "unsaved changes". */
    function liveEditable(el) {
        if (!el || (el.hasAttribute && el.hasAttribute('data-live-ignore'))) { return false; }
        var tag = String(el.tagName || '').toLowerCase();
        if (tag === 'textarea' || tag === 'select') { return true; }
        if (tag === 'input') { return LIVE_SKIP_TYPES.indexOf(String(el.type || 'text').toLowerCase()) === -1; }
        return el.isContentEditable === true;
    }

    function liveValue(el) {
        var tag = String(el.tagName || '').toLowerCase();
        var type = String(el.type || '').toLowerCase();
        if (tag === 'select') {
            return Array.prototype.filter.call(el.options || [], function (o) { return o.selected; })
                .map(function (o) { return o.value; }).join('\u0001');
        }
        if (tag === 'input' && (type === 'checkbox' || type === 'radio')) { return el.checked ? '1' : '0'; }
        if (tag !== 'input' && tag !== 'textarea' && el.isContentEditable) { return String(el.innerHTML); }
        return String(el.value == null ? '' : el.value);
    }

    /** Value as originally rendered (for controls added after the snapshot). */
    function liveDefault(el) {
        var tag = String(el.tagName || '').toLowerCase();
        var type = String(el.type || '').toLowerCase();
        if (tag === 'select') {
            return Array.prototype.filter.call(el.options || [], function (o) { return o.defaultSelected; })
                .map(function (o) { return o.value; }).join('\u0001');
        }
        if (tag === 'input' && (type === 'checkbox' || type === 'radio')) { return el.defaultChecked ? '1' : '0'; }
        if (tag !== 'input' && tag !== 'textarea') { return ''; }
        return String(el.defaultValue == null ? '' : el.defaultValue);
    }

    function liveSnapshot(controls) {
        var snap = new Map();
        controls.forEach(function (el) { if (liveEditable(el)) { snap.set(el, liveValue(el)); } });
        return snap;
    }

    /** True when any control differs from the snapshot (or a non-empty password was typed). */
    function liveDirty(snap, controls) {
        return controls.some(function (el) {
            if (!liveEditable(el)) { return false; }
            var value = liveValue(el);
            if (String(el.type || '').toLowerCase() === 'password' && value !== '') { return true; }
            if (snap.has(el)) { return snap.get(el) !== value; }
            if (String(el.tagName || '').toLowerCase() === 'select' && !value) { return false; }
            return value !== liveDefault(el);
        });
    }

    /** Relative path for ?next= on the sign-in page (null when it is not a valid target). */
    function liveNextPath(pathname, base) {
        var path = String(pathname || '');
        if (base && path.indexOf(base) === 0) { path = path.slice(base.length); }
        path = path.replace(/^\/index\.php/, '').replace(/\/+$/, '');
        return /^\/[a-z0-9][a-z0-9\/\-]*$/.test(path) ? path : null;
    }
    /* live:pure:end */

    var doc = document;
    var cfgEl = doc.getElementById('app-live-config');
    if (!cfgEl || !window.fetch) { return; }
    var cfg;
    try { cfg = JSON.parse(cfgEl.textContent || '{}'); } catch (e) { return; }
    if (!cfg.url) { return; }
    var ctx = { module: cfg.module || null, page: cfg.page || '', ids: cfg.ids || [], user: cfg.user || 0 };

    var VISIBLE_MS = 2500, HIDDEN_MS = 20000, MAX_BACKOFF_MS = 60000;
    var cursor = cfg.cursor || 0, opCursor = cfg.op_cursor || 0;
    var timer = null, expiryTimer = null, inflight = false, failures = 0, interacted = false;
    var stopped = false, paused = false, pending = false, snapshot = null, notice = null, busyUntil = 0;
    var NOTICE_DELAY_MS = 15000, blockedSince = 0, noticeDismissed = false;
    var stateKey = 'app-live:' + location.pathname + location.search;

    function controls() {
        return Array.prototype.slice.call(doc.querySelectorAll('input, textarea, select, [contenteditable=""], [contenteditable="true"]'));
    }
    function editorsDirty() {
        var h = window.hugerte;
        try { return !!(h && h.get && h.get().some(function (ed) { return ed.isDirty(); })); } catch (e) { return false; }
    }
    function overlayOpen() {
        return !!(doc.querySelector('.modal.show, .modal.showing, .offcanvas.show, .offcanvas.showing, .dropdown-menu.show, .ts-dropdown[style*="block"], .availability-fullscreen-fallback, #availability-panel[aria-busy="true"]') ||
            doc.fullscreenElement);
    }
    function safeToReload() {
        return !overlayOpen() && Date.now() > busyUntil && !(snapshot && liveDirty(snapshot, controls())) && !editorsDirty();
    }

    function saveState() {
        var a = doc.activeElement, focus = null;
        if (a && a !== doc.body && (a.id || a.name)) { focus = { id: a.id || '', name: a.name || '' }; }
        try { sessionStorage.setItem(stateKey, JSON.stringify({ x: window.scrollX, y: window.scrollY, focus: focus })); } catch (e) { /* private mode */ }
    }
    function restoreState() {
        var raw = null;
        try { raw = sessionStorage.getItem(stateKey); sessionStorage.removeItem(stateKey); } catch (e) { return; }
        if (!raw) { return; }
        var st;
        try { st = JSON.parse(raw); } catch (e) { return; }
        var apply = function () {
            window.scrollTo(st.x || 0, st.y || 0);
            if (st.focus) {
                var el = st.focus.id ? doc.getElementById(st.focus.id) : null;
                if (!el && st.focus.name && window.CSS && CSS.escape) { el = doc.querySelector('[name="' + CSS.escape(st.focus.name) + '"]'); }
                if (el && el.focus) { try { el.focus({ preventScroll: true }); } catch (e) { el.focus(); } }
            }
        };
        apply();
        if (doc.readyState !== 'complete') { window.addEventListener('load', apply); }
    }

    function reload() {
        stopped = true;
        saveState();
        location.reload();
    }
    // The "updated" hint is deliberately quiet: it only appears when a reload has been
    // blocked for a while (not for a briefly open dropdown), shows once per page, and
    // once dismissed never returns – the page still reloads by itself when it is safe.
    function showNotice() {
        if (notice || noticeDismissed) { return; }
        notice = doc.createElement('div');
        notice.className = 'live-notice d-print-none';
        notice.setAttribute('role', 'status');
        var text = doc.createElement('span');
        text.textContent = 'Updated elsewhere';
        var btn = doc.createElement('button');
        btn.type = 'button';
        btn.className = 'btn btn-link btn-sm p-0';
        btn.textContent = 'Reload';
        btn.addEventListener('click', reload);
        var close = doc.createElement('button');
        close.type = 'button';
        close.className = 'btn-close';
        close.setAttribute('aria-label', 'Dismiss');
        close.addEventListener('click', function () { notice.remove(); notice = null; noticeDismissed = true; });
        notice.append(text, btn, close);
        doc.body.appendChild(notice);
    }
    function maybeReload() {
        if (!pending || paused || !cfg.reload) { return; }
        if (safeToReload()) { reload(); return; }
        if (!blockedSince) { blockedSince = Date.now(); }
        if (Date.now() - blockedSince >= NOTICE_DELAY_MS) { showNotice(); }
    }

    function signedOut() {
        stopped = true;
        var next = liveNextPath(location.pathname, cfg.base || '');
        var login = String(cfg.login || '/');
        if (login.charAt(0) !== '/' || login.charAt(1) === '/' || login.indexOf('\\') !== -1) { login = '/'; }
        location.assign(new URL(login + (next ? '?next=' + encodeURIComponent(next) : ''), location.origin).href);
    }
    function interval() { return doc.hidden ? HIDDEN_MS : VISIBLE_MS; }
    function schedule(ms) {
        clearTimeout(timer);
        if (!stopped) { timer = setTimeout(poll, ms); }
    }
    function scheduleExpiry(seconds) {
        clearTimeout(expiryTimer);
        expiryTimer = setTimeout(poll, Math.min(2147483000, (seconds + 1) * 1000));
    }

    function poll() {
        if (stopped || inflight) { return; }
        inflight = true;
        var mode = interacted ? 'active' : 'passive';
        interacted = false;
        var sep = cfg.url.indexOf('?') === -1 ? '?' : '&';
        fetch(cfg.url + sep + 'after=' + cursor + '&after_op=' + opCursor, {
            headers: { 'Accept': 'application/json', 'X-Live-Poll': mode },
            cache: 'no-store',
            credentials: 'same-origin'
        }).then(function (res) {
            if (res.status === 401) { signedOut(); return null; }
            if (!res.ok) { throw new Error('HTTP ' + res.status); }
            return res.json();
        }).then(function (data) {
            failures = 0;
            if (!data || stopped) { return; }
            if (typeof data.expires_in === 'number') { scheduleExpiry(data.expires_in); }
            if (data.paused) { return; }
            if (data.cursor) { cursor = Math.max(cursor, data.cursor); }
            if (data.op_cursor) { opCursor = Math.max(opCursor, data.op_cursor); }
            if ((data.changes || []).some(function (c) { return liveRelevant(c, ctx); })) { pending = true; }
            maybeReload();
        }).catch(function () {
            failures++;
        }).then(function () {
            inflight = false;
            schedule(failures ? Math.min(MAX_BACKOFF_MS, interval() * Math.pow(2, Math.min(failures, 5))) : interval());
        });
    }

    ['keydown', 'pointerdown', 'wheel', 'touchstart'].forEach(function (name) {
        doc.addEventListener(name, function () { interacted = true; }, { capture: true, passive: true });
    });
    // A submit or navigation in progress must never be interrupted by a reload.
    doc.addEventListener('submit', function () { busyUntil = Date.now() + 10000; }, true);
    window.addEventListener('pagehide', function () { stopped = true; clearTimeout(timer); clearTimeout(expiryTimer); });
    window.addEventListener('pageshow', function (e) { if (e.persisted) { stopped = false; schedule(0); } });
    doc.addEventListener('visibilitychange', function () { if (!doc.hidden) { schedule(0); } });

    window.AppLive = {
        pause: function () { paused = true; },
        resume: function () { paused = false; maybeReload(); }
    };

    function start() {
        restoreState();
        // Let JS widgets (Tom Select, date pickers…) settle before taking the "clean" snapshot.
        setTimeout(function () { snapshot = liveSnapshot(controls()); }, 800);
        schedule(VISIBLE_MS);
    }
    if (doc.readyState === 'loading') { doc.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
