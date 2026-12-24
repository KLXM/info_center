/**
 * Info Center 3 – Seitenleiste für REDAXO 5 (Backend und Frontend).
 *
 * Läuft im Shadow DOM von <info-center>. Ohne Abhängigkeiten (kein jQuery).
 *
 * Schnittstelle für Widgets anderer AddOns:
 *   InfoCenter.widget('<id>', function (element, ctx) { … })
 *     element – <section class="ic-widget"> des Widgets (im Shadow DOM bzw. im Light DOM bei älteren Widgets)
 *     ctx     – { root, host, config, fetchJson(url, options), toast(text), escape(text) }
 *   Wird bei jedem (Nach-)Laden des Widgets aufgerufen.
 */
(function () {
    'use strict';

    var registry = window.InfoCenterWidgets = window.InfoCenterWidgets || {};
    var IC = window.InfoCenter = window.InfoCenter || {};
    var app = null;

    IC.widget = function (id, fn) {
        registry[id] = fn;
        if (app) { app.runWidgetHook(id); }
    };

    // ------------------------------------------------------------------------------------------------------
    // Hilfsfunktionen
    // ------------------------------------------------------------------------------------------------------

    var isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);

    // Kleiner Rechner ohne eval (CSP ohne unsafe-eval): + - * / Klammern, Vorzeichen
    function calc(expr) {
        var tokens = expr.match(/\d+(?:\.\d+)?|[+\-*/()]/g) || [];
        var pos = 0;
        function peek() { return tokens[pos]; }
        function next() { return tokens[pos++]; }
        function factor() {
            var t = next();
            if (t === '-') { return -factor(); }
            if (t === '+') { return factor(); }
            if (t === '(') { var v = sum(); if (next() !== ')') { throw new Error('paren'); } return v; }
            if (t === undefined || isNaN(parseFloat(t))) { throw new Error('token'); }
            return parseFloat(t);
        }
        function product() {
            var v = factor();
            while (peek() === '*' || peek() === '/') { v = next() === '*' ? v * factor() : v / factor(); }
            return v;
        }
        function sum() {
            var v = product();
            while (peek() === '+' || peek() === '-') { v = next() === '+' ? v + product() : v - product(); }
            return v;
        }
        var result = sum();
        if (pos !== tokens.length) { throw new Error('rest'); }
        return result;
    }

    function esc(text) {
        return String(text == null ? '' : text).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    function store(key, value) {
        try {
            if (value === undefined) { return JSON.parse(localStorage.getItem(key) || 'null'); }
            localStorage.setItem(key, JSON.stringify(value));
        } catch (e) { /* ohne Speicher */ }
        return null;
    }

    function session(key, value) {
        try {
            if (value === undefined) { return sessionStorage.getItem(key); }
            sessionStorage.setItem(key, value);
        } catch (e) { /* ohne Speicher */ }
        return null;
    }

    function isTyping(e) {
        var el = e.composedPath ? e.composedPath()[0] : e.target;
        if (!el || !el.tagName) { return false; }
        return el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName);
    }

    function kbdLabel(combo) {
        return combo.split('+').map(function (k) {
            switch (k) {
                case 'mod': return isMac ? '⌘' : (/^de/i.test(document.documentElement.lang || '') ? 'Strg' : 'Ctrl');
                case 'alt': return isMac ? '⌥' : 'Alt';
                case 'shift': return '⇧';
                case 'esc': return 'Esc';
                case 'enter': return '↵';
                case 'up': return '↑';
                case 'down': return '↓';
                case 'left': return '←';
                case 'right': return '→';
                default: return k.length === 1 ? k.toUpperCase() : k;
            }
        });
    }

    function kbd(combo) {
        return kbdLabel(combo).map(function (k) { return '<kbd>' + esc(k) + '</kbd>'; }).join('');
    }

    function debounce(fn, ms) {
        var t;
        return function () {
            var args = arguments, self = this;
            clearTimeout(t);
            t = setTimeout(function () { fn.apply(self, args); }, ms);
        };
    }

    function highlight(text, words) {
        var html = esc(text);
        if (!words || !words.length) { return html; }
        words.forEach(function (w) {
            if (w.length < 1) { return; }
            var re = new RegExp('(' + esc(w).replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'ig');
            html = html.replace(/(<[^>]*>)|([^<]+)/g, function (m, tag, txt) {
                return tag ? tag : txt.replace(re, '<mark>$1</mark>');
            });
        });
        return html;
    }

    // ------------------------------------------------------------------------------------------------------
    // App
    // ------------------------------------------------------------------------------------------------------

    function App(host, root, config) {
        this.host = host;
        this.root = root;
        this.cfg = config;
        this.t = config.i18n || {};
        this.prefs = config.prefs;
        this.ic = root.querySelector('.ic');
        this.panel = root.querySelector('.ic-panel');
        this.widgetsEl = root.querySelector('[data-ic-widgets]');
        this.loadedLazy = {};
        this.treeLoaded = false;
        this.savePrefs = debounce(this.savePrefsNow.bind(this), 400);
        this.uid = config.user ? config.user.id : 0;
    }

    App.prototype.icon = function (name, cls) {
        var paths = this.cfg.icons[name] || this.cfg.icons.widgets;
        return '<svg class="' + (cls || 'ic-icon') + '" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">' + paths + '</svg>';
    };

    App.prototype.init = function () {
        var self = this;

        // Tastenkürzel in Hinweisen
        this.root.querySelectorAll('[data-ic-kbd]').forEach(function (el) { el.outerHTML = kbd(el.getAttribute('data-ic-kbd')); });
        this.root.querySelectorAll('[data-ic-hint]').forEach(function (el) {
            el.title = el.title + ' (' + kbdLabel(el.getAttribute('data-ic-hint')).join(isMac ? '' : '+') + ')';
        });

        this.applyTheme();
        this.decorateWidgets(this.root);
        this.decorateLegacy();
        this.bind();
        this.timetracker = new TimeTracker(this);

        if (session('ic.open') === '1') { this.open(false); }
        if (this.prefs.tab === 'structure' && this.isOpen()) { this.loadTree(); }

        Object.keys(registry).forEach(function (id) { self.runWidgetHook(id); });
    };

    App.prototype.ctx = function () {
        var self = this;
        return {
            root: this.root,
            host: this.host,
            config: this.cfg,
            escape: esc,
            toast: function (text) { self.toast(text); },
            fetchJson: function (url, options) { return self.fetchJson(url, options); }
        };
    };

    App.prototype.runWidgetHook = function (id) {
        var fn = registry[id];
        if (typeof fn !== 'function') { return; }
        var self = this;
        var els = [];
        this.root.querySelectorAll('.ic-widget[data-id="' + CSS.escape(id) + '"]').forEach(function (el) { els.push(el); });
        this.host.querySelectorAll('[slot] [data-id="' + CSS.escape(id) + '"]').forEach(function (el) { els.push(el); });
        els.forEach(function (el) {
            if (el.classList.contains('is-loading') || el.__icHooked) { return; }
            el.__icHooked = true;
            try { fn(el, self.ctx()); } catch (e) { if (window.console) { console.error('InfoCenter widget ' + id, e); } }
        });
    };

    App.prototype.fetchJson = function (url, options) {
        options = options || {};
        options.credentials = 'same-origin';
        options.headers = Object.assign({ 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, options.headers || {});
        return fetch(url, options).then(function (r) {
            return r.json().catch(function () { return { success: false, error: 'response' }; });
        });
    };

    App.prototype.post = function (url, data) {
        var body = new URLSearchParams();
        Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
        return this.fetchJson(url, { method: 'POST', body: body });
    };

    App.prototype.toast = function (text) {
        var el = this.root.querySelector('[data-ic-toast]');
        el.textContent = text;
        el.classList.add('is-on');
        clearTimeout(this.toastTimer);
        this.toastTimer = setTimeout(function () { el.classList.remove('is-on'); }, 2200);
    };

    App.prototype.savePrefsNow = function () {
        var self = this;
        this.post(this.cfg.api.prefs, { prefs: JSON.stringify(this.prefs) }).then(function (data) {
            if (!data || !data.success) { self.toast(self.t.error); }
        }).catch(function () { self.toast(self.t.error); });
    };

    // ---- Öffnen / Schließen -----------------------------------------------------------------------------

    App.prototype.isOpen = function () { return this.ic.classList.contains('is-open'); };

    App.prototype.open = function (focus) {
        this.ic.classList.add('is-open');
        this.panel.setAttribute('data-open', 'true');
        this.root.querySelector('.ic-launcher').setAttribute('aria-expanded', 'true');
        session('ic.open', '1');
        if (this.timetracker) { this.timetracker.renderMini(); }
        this.loadLazyWidgets();
        if (this.prefs.tab === 'structure') { this.loadTree(); }
        if (focus === true) {
            var first = this.panel.querySelector('.ic-actionbar a, .ic-searchbar__btn');
            if (first) { first.focus({ preventScroll: true }); }
        }
    };

    App.prototype.close = function () {
        if (this.editing) { this.endCustomize(); }
        this.ic.classList.remove('is-open');
        this.panel.setAttribute('data-open', 'false');
        var launcher = this.root.querySelector('.ic-launcher');
        launcher.setAttribute('aria-expanded', 'false');
        session('ic.open', '0');
        if (this.timetracker) { this.timetracker.renderMini(); }
        if (this.root.activeElement && this.panel.contains(this.root.activeElement)) { launcher.focus({ preventScroll: true }); }
    };

    App.prototype.toggle = function () { if (this.isOpen()) { this.close(); } else { this.open(); } };

    // ---- Darstellung -----------------------------------------------------------------------------------

    App.prototype.applyTheme = function () {
        this.ic.setAttribute('data-theme', this.prefs.theme);
        this.ic.setAttribute('data-width', this.prefs.width);
        this.ic.setAttribute('data-side', this.prefs.side);
        this.host.setAttribute('data-side', this.prefs.side);
        var btn = this.root.querySelector('[data-ic-cmd="theme"]');
        if (btn) {
            btn.innerHTML = this.icon({ auto: 'contrast', light: 'sun', dark: 'moon' }[this.prefs.theme] || 'contrast');
            btn.setAttribute('aria-label', this.t['theme_' + this.prefs.theme] || '');
        }
    };

    App.prototype.cycleTheme = function () {
        var order = ['auto', 'light', 'dark'];
        this.prefs.theme = order[(order.indexOf(this.prefs.theme) + 1) % order.length];
        this.applyTheme();
        this.toast(this.t['theme_' + this.prefs.theme]);
        this.savePrefs();
    };

    App.prototype.toggleTimetracker = function () {
        var box = this.root.querySelector('[data-ic-timetracker]');
        if (!box) { return; }
        this.prefs.timetracker = !this.prefs.timetracker;
        box.hidden = !this.prefs.timetracker;
        var btn = this.root.querySelector('[data-ic-cmd="timetracker"]');
        if (btn) { btn.setAttribute('aria-pressed', this.prefs.timetracker ? 'true' : 'false'); }
        this.toast(this.prefs.timetracker ? this.t.timetracker_on : this.t.timetracker_off);
        if (this.prefs.timetracker) { this.showTab('widgets'); if (!this.isOpen()) { this.open(); } }
        this.savePrefs();
    };

    App.prototype.showTab = function (tab) {
        this.prefs.tab = tab;
        this.root.querySelectorAll('[data-ic-tab]').forEach(function (b) { b.setAttribute('aria-selected', b.getAttribute('data-ic-tab') === tab ? 'true' : 'false'); });
        this.root.querySelectorAll('[data-ic-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-ic-pane') !== tab; });
        // In der Struktur ersetzt der Filter das Suchfeld (⌘K öffnet die Suche weiterhin)
        var searchbar = this.root.querySelector('[data-ic-searchbar]');
        if (searchbar) { searchbar.hidden = tab === 'structure'; }
        // Struktur-Ansicht beendet das Anpassen
        if (tab !== 'widgets' && this.editing) { this.endCustomize(); }
        if (tab === 'structure') { this.loadTree(); }
        this.savePrefs();
    };

    // ---- Ereignisse ------------------------------------------------------------------------------------

    App.prototype.bind = function () {
        var self = this;

        this.root.addEventListener('click', function (e) {
            var cmd = e.target.closest('[data-ic-cmd]');
            if (cmd) {
                e.preventDefault();
                self.command(cmd.getAttribute('data-ic-cmd'), cmd);
                return;
            }
            var tab = e.target.closest('[data-ic-tab]');
            if (tab) { self.showTab(tab.getAttribute('data-ic-tab')); return; }

            var more = e.target.closest('[data-ic-more-toggle]');
            if (more) {
                var box = more.previousElementSibling;
                var showing = box.hidden;
                box.hidden = !showing;
                if (!more.dataset.more) { more.dataset.more = more.textContent; }
                more.textContent = showing ? more.dataset.less : more.dataset.more;
                return;
            }

            // Ebene des Issue Trackers öffnen (deren Skript sieht Klicks im Shadow DOM nicht)
            var it = e.target.closest('a[data-it-app-open], a[data-it-app-new]');
            if (it && window.ITLaunch && !e.metaKey && !e.ctrlKey && !e.shiftKey && e.button === 0) {
                e.preventDefault();
                window.ITLaunch.open(it);
            }
        });

        this.root.addEventListener('submit', function (e) {
            var form = e.target.closest('[data-ic-it-form]');
            if (form) { e.preventDefault(); issueSubmit(self, form); }
        });

        document.addEventListener('keydown', function (e) { self.onKey(e); }, true);

        // Klick neben die Leiste schließt sie – nicht bei Dialogen, die aus dem Info Center heraus geöffnet wurden
        // (Uppy, Issue Tracker, Bootstrap-Modals, Bestätigungen) und nicht beim Anpassen.
        document.addEventListener('pointerdown', function (e) {
            if (!self.isOpen() || self.editing || e.button !== 0) { return; }
            var path = e.composedPath ? e.composedPath() : [e.target];
            if (path.indexOf(self.host) !== -1) { return; }
            for (var i = 0; i < path.length; i++) {
                var n = path[i];
                if (n && n.nodeType === 1 && (n.getAttribute('role') === 'dialog' || n.getAttribute('aria-modal') === 'true'
                    || (n.classList && (n.classList.contains('modal') || n.classList.contains('uppy-Dashboard') || n.classList.contains('swal2-container'))))) {
                    return;
                }
            }
            self.close();
        });

        // Tasten aus Eingabefeldern des Info Centers nicht an die Seite weiterreichen: durch den Shadow DOM
        // sehen Tastenkürzel-Skripte der Seite sonst nur <info-center> als Ziel und reagieren auf Buchstaben.
        ['keydown', 'keypress', 'keyup'].forEach(function (type) {
            self.root.addEventListener(type, function (e) {
                var t = e.composedPath ? e.composedPath()[0] : e.target;
                if (t && (t.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(t.tagName))) { e.stopPropagation(); }
            });
        });

        if (window.jQuery) {
            window.jQuery(document).on('rex:ready', function () { self.refreshContext(); });
        }
    };

    App.prototype.command = function (cmd, el) {
        switch (cmd) {
            case 'toggle': if (this.isOpen()) { this.close(); } else { this.open(!!this.viaKeyboard); } this.viaKeyboard = false; break;
            case 'close': this.close(); break;
            case 'search': this.palette(); break;
            case 'theme': this.cycleTheme(); break;
            case 'timetracker': this.toggleTimetracker(); break;
            case 'help': this.help(); break;
            case 'customize': if (this.editing) { this.endCustomize(); } else { this.customize(); } break;
            case 'collapse': this.collapse(el.closest('.ic-widget')); break;
            case 'remove-widget': this.removeWidget(el.closest('[data-id]').getAttribute('data-id')); break;
            case 'add-widget': this.addWidget(el.getAttribute('data-id')); break;
            case 'width': this.prefs.width = el.getAttribute('data-value'); this.applyTheme(); this.renderCustomizeBar(); this.savePrefs(); break;
            case 'side': this.prefs.side = el.getAttribute('data-value'); this.applyTheme(); this.renderCustomizeBar(); this.savePrefs(); break;
            case 'theme-set': this.prefs.theme = el.getAttribute('data-value'); this.applyTheme(); this.renderCustomizeBar(); this.savePrefs(); break;
        }
    };

    App.prototype.onKey = function (e) {
        var mod = isMac ? e.metaKey : e.ctrlKey;
        var paletteOpen = this.paletteEl && !this.paletteEl.hidden;

        if (mod && !e.altKey && !e.shiftKey && (e.key === 'k' || e.key === 'K')) {
            e.preventDefault();
            e.stopPropagation();
            if (paletteOpen) { this.closePalette(); } else { this.palette(); }
            return;
        }
        if (paletteOpen) { return; } // Palette hat eigene Tasten

        if (e.altKey && !mod && !e.shiftKey) {
            var map = { KeyI: 'toggle', KeyD: 'theme', KeyT: 'timetracker', KeyE: 'edit', KeyB: 'customize' };
            var action = map[e.code];
            if (!action) { return; }
            e.preventDefault();
            if (action === 'edit') {
                var primary = this.root.querySelector('.ic-actionbar__primary a');
                if (primary) { primary.click(); }
                return;
            }
            if (action === 'customize' && !this.isOpen()) { this.open(); }
            this.viaKeyboard = true;
            this.command(action);
            return;
        }

        if (e.key === 'Escape' && this.isOpen()) {
            var helpOpen = this.helpEl && !this.helpEl.hidden;
            if (helpOpen) { this.helpEl.hidden = true; return; }
            if (this.editing) { this.endCustomize(); return; }
            // nur schließen, wenn der Fokus in der Leiste ist oder nirgends
            if (e.composedPath().indexOf(this.host) !== -1 || document.activeElement === document.body) {
                e.preventDefault();
                this.close();
            }
            return;
        }

        if (e.key === '?' && !isTyping(e) && this.isOpen() && e.composedPath().indexOf(this.host) !== -1) {
            e.preventDefault();
            this.help();
        }
    };

    // ---- Kontext nach PJAX -----------------------------------------------------------------------------

    App.prototype.refreshContext = function () {
        if (this.cfg.context !== 'backend') { return; }
        var self = this;
        var url = window.location.pathname + window.location.search + (window.location.search ? '&' : '?') + 'rex-api-call=' + this.cfg.api.context;
        this.fetchJson(url).then(function (data) {
            if (!data || !data.success) { return; }
            self.renderActions(data.actions || [], data.subject || {});
            // Strukturbaum der neuen Position folgen (PJAX-Wechsel in der Struktur)
            var before = self.cfg.article ? self.cfg.article.id : 0;
            self.cfg.article = data.article || null;
            if (self.treeLoaded && (self.cfg.article ? self.cfg.article.id : 0) !== before && !self.followDomain()) { self.markCurrent(); self.expandCurrent(true); }
        });
        // Issue-Tracker-Formular: aktuelle Seite übernehmen
        this.root.querySelectorAll('[data-ic-it]').forEach(syncIssuePage);
    };

    App.prototype.renderActions = function (actions, subject) {
        var self = this;
        var bar = this.root.querySelector('[data-ic-actions]');
        var primary = '', secondary = '';
        actions.forEach(function (a) {
            var attrs = ' href="' + esc(a.url) + '" data-ic-action="' + esc(a.id) + '"' + (a.newTab ? ' target="_blank" rel="noopener"' : '');
            if (a.primary) {
                primary += '<a class="ic-btn ic-btn--primary ic-btn--lg"' + attrs + '>' + self.icon(a.icon) + '<span>' + esc(a.label) + '</span></a>';
            } else {
                secondary += '<a class="ic-btn ic-btn--default"' + attrs + '>' + self.icon(a.icon) + '<span>' + esc(a.label) + '</span></a>';
            }
        });
        bar.innerHTML = (primary ? '<div class="ic-actionbar__primary">' + primary + '</div>' : '') + (secondary ? '<div class="ic-actionbar__secondary">' + secondary + '</div>' : '');
        bar.hidden = !actions.length;

        // Kopf zeigt nur Website/Backend und den Status; der Seitentitel steht im Tooltip
        var subj = this.root.querySelector('[data-ic-subject]');
        if (subj) {
            var oldDot = subj.querySelector('.ic-dot');
            if (oldDot) { oldDot.remove(); }
            if (subject.online === true || subject.online === false) {
                subj.insertAdjacentHTML('afterbegin', '<span class="ic-dot ' + (subject.online ? 'is-online' : 'is-offline') + '"></span>');
            }
            subj.title = [subject.title, subject.meta].filter(Boolean).join(' · ');
        }
    };

    // ---- Widgets ---------------------------------------------------------------------------------------

    App.prototype.decorateWidgets = function (scope) {
        var self = this;
        scope.querySelectorAll('.ic-widget').forEach(function (w) { self.decorateWidget(w); });
    };

    App.prototype.decorateWidget = function (w) {
        var head = w.querySelector('.ic-widget__head');
        if (!head || head.querySelector('.ic-widget__tools')) { return; }
        var id = w.getAttribute('data-id');
        var tools = document.createElement('span');
        tools.className = 'ic-widget__tools';
        tools.innerHTML = '<button type="button" class="ic-widget__tool" data-ic-cmd="collapse" data-ic-collapse aria-expanded="true" title="' + esc(this.t.collapse) + '">' + this.icon('chevron-down') + '</button>';
        head.appendChild(tools);
        if (this.prefs.collapsed.indexOf(id) !== -1) { this.setCollapsed(w, true); }
    };

    App.prototype.decorateLegacy = function () {
        // Ältere Widgets im Light DOM: Rahmen kommt vom Slot, Kopf vom Widget selbst
        var self = this;
        this.host.querySelectorAll(':scope > [slot]').forEach(function (el) {
            el.classList.add('info-center-legacy');
            el.querySelectorAll(':scope > .ic-widget').forEach(function (w) { self.decorateWidget(w); });
        });
    };

    App.prototype.setCollapsed = function (w, collapsed) {
        w.classList.toggle('is-collapsed', collapsed);
        var btn = w.querySelector('[data-ic-collapse]');
        if (btn) {
            btn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            btn.title = collapsed ? this.t.expand : this.t.collapse;
        }
    };

    App.prototype.collapse = function (w) {
        var id = w.getAttribute('data-id');
        var collapsed = !w.classList.contains('is-collapsed');
        this.setCollapsed(w, collapsed);
        var list = this.prefs.collapsed.filter(function (x) { return x !== id; });
        if (collapsed) { list.push(id); }
        this.prefs.collapsed = list;
        if (!collapsed && w.classList.contains('is-loading')) { this.loadWidget(w); }
        this.savePrefs();
    };

    App.prototype.loadLazyWidgets = function () {
        var self = this;
        this.root.querySelectorAll('.ic-widget.is-loading').forEach(function (w) {
            if (!w.classList.contains('is-collapsed')) { self.loadWidget(w); }
        });
    };

    App.prototype.widgetUrl = function (id) {
        var a = this.cfg.article;
        return this.cfg.api.widget + '&id=' + encodeURIComponent(id) + '&ic_context=' + this.cfg.context + (a ? '&ic_article=' + a.id + '&ic_clang=' + a.clang : '');
    };

    App.prototype.loadWidget = function (w) {
        var self = this;
        var id = w.getAttribute('data-id');
        if (this.loadedLazy[id]) { return; }
        this.loadedLazy[id] = true;
        this.fetchJson(this.widgetUrl(id)).then(function (data) {
            if (!data || !data.success || !data.html) {
                if (data && data.success && !data.html) { w.remove(); return; }
                w.querySelector('.ic-widget__body').innerHTML = '<div class="ic-empty">' + esc(self.t.error) + '</div>';
                w.classList.remove('is-loading');
                return;
            }
            var fresh = self.htmlToWidget(data.html);
            if (!fresh) { w.remove(); return; }
            var collapsed = w.classList.contains('is-collapsed');
            w.replaceWith(fresh);
            self.decorateWidget(fresh);
            self.setCollapsed(fresh, collapsed);
            self.runWidgetHook(id);
        });
    };

    App.prototype.htmlToWidget = function (html) {
        var tpl = document.createElement('template');
        tpl.innerHTML = html.trim();
        var el = tpl.content.querySelector('.ic-widget, .info-center-widget');
        return el || null;
    };

    // ---- Anpassen (wie macOS/iOS) ------------------------------------------------------------------------

    App.prototype.customize = function () {
        if (!this.isOpen()) { this.open(); }
        this.showTab('widgets');
        this.editing = true;
        this.ic.classList.add('is-editing');
        this.root.querySelectorAll('.ic-head [data-ic-cmd="customize"]').forEach(function (b) { b.setAttribute('aria-pressed', 'true'); });

        var pane = this.root.querySelector('[data-ic-pane="widgets"]');
        var bar = document.createElement('div');
        bar.className = 'ic-customize';
        bar.setAttribute('data-ic-customize', '');
        pane.insertBefore(bar, pane.firstChild);
        this.renderCustomizeBar();

        var self = this;
        this.widgetItems().forEach(function (item) { self.editDecorate(item); });
        this.renderGallery();
        this.enableDrag();
    };

    App.prototype.endCustomize = function () {
        this.editing = false;
        this.ic.classList.remove('is-editing');
        this.root.querySelectorAll('.ic-head [data-ic-cmd="customize"]').forEach(function (b) { b.setAttribute('aria-pressed', 'false'); });
        var bar = this.root.querySelector('[data-ic-customize]');
        if (bar) { bar.remove(); }
        this.root.querySelectorAll('.ic-remove, .ic-grip').forEach(function (el) { el.remove(); });
        this.widgetItems().forEach(function (item) { item.removeAttribute('draggable'); });
        var gallery = this.root.querySelector('[data-ic-gallery]');
        gallery.hidden = true;
        gallery.innerHTML = '';
        this.loadLazyWidgets();
    };

    App.prototype.renderCustomizeBar = function () {
        var bar = this.root.querySelector('[data-ic-customize]');
        if (!bar) { return; }
        var p = this.prefs;
        var seg = function (cmd, current, values) {
            return '<div class="ic-segmented" role="group">' + values.map(function (v) {
                return '<button type="button" data-ic-cmd="' + cmd + '" data-value="' + v[0] + '" aria-pressed="' + (current === v[0] ? 'true' : 'false') + '">' + esc(v[1]) + '</button>';
            }).join('') + '</div>';
        };
        bar.innerHTML =
            '<div class="ic-customize__row"><span>' + esc(this.t.width) + '</span>' + seg('width', p.width, [['s', 'S'], ['m', 'M'], ['l', 'L'], ['xl', 'XL']]) + '</div>' +
            '<div class="ic-customize__row"><span>' + esc(this.t.theme) + '</span>' + seg('theme-set', p.theme, [['auto', this.t.theme_auto], ['light', this.t.theme_light], ['dark', this.t.theme_dark]]) + '</div>' +
            '<div class="ic-customize__row"><span>' + esc(this.t.side || 'Seite') + '</span>' + seg('side', p.side, [['left', '←'], ['right', '→']]) + '</div>' +
            '<p class="ic-hint">' + esc(this.t.customize_drag) + '</p>' +
            '<div class="ic-customize__foot">' +
            '<button type="button" class="ic-btn ic-btn--ghost" data-ic-cmd="help">' + this.icon('keyboard') + '<span>' + esc(this.t.shortcuts) + '</span></button>' +
            (this.cfg.links.settings ? '<a class="ic-btn ic-btn--ghost" href="' + esc(this.cfg.links.settings) + '">' + this.icon('wrench') + '<span>' + esc(this.t.settings) + '</span></a>' : '') +
            '<button type="button" class="ic-btn ic-btn--primary" data-ic-cmd="customize">' + this.icon('check') + '<span>' + esc(this.t.customize_done) + '</span></button>' +
            '</div>';
    };

    /** Widgets in der Anzeige: <section> im Shadow DOM und <slot> für ältere Widgets */
    App.prototype.widgetItems = function () {
        return Array.prototype.slice.call(this.widgetsEl.children).filter(function (el) { return el.hasAttribute('data-id') || el.hasAttribute('data-slot-for'); });
    };

    App.prototype.itemId = function (item) { return item.getAttribute('data-id') || item.getAttribute('data-slot-for'); };

    App.prototype.editDecorate = function (item) {
        var id = this.itemId(item);
        var remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'ic-remove';
        remove.setAttribute('data-ic-cmd', 'remove-widget');
        remove.setAttribute('aria-label', this.t.customize_remove);
        remove.title = this.t.customize_remove;
        remove.innerHTML = this.icon('minus');
        var grip = document.createElement('span');
        grip.className = 'ic-grip';
        grip.setAttribute('aria-hidden', 'true');
        grip.innerHTML = this.icon('grip');
        item.setAttribute('draggable', 'true');

        var head = item.querySelector && item.querySelector('.ic-widget__head');
        if (head) {
            head.insertBefore(remove, head.firstChild);
            head.appendChild(grip);
        } else {
            // Slot älterer Widgets: eigene Kopfzeile davor
            var bar = document.createElement('div');
            bar.className = 'ic-widget__head ic-legacy-head';
            bar.setAttribute('data-id', id);
            bar.innerHTML = '<span class="ic-widget__title"></span>';
            bar.querySelector('.ic-widget__title').textContent = (this.meta(id) || {}).title || id;
            bar.insertBefore(remove, bar.firstChild);
            bar.appendChild(grip);
            item.parentNode.insertBefore(bar, item);
            remove.addEventListener('click', function () { bar.remove(); });
        }
    };

    App.prototype.meta = function (id) {
        for (var i = 0; i < this.cfg.widgets.length; i++) { if (this.cfg.widgets[i].id === id) { return this.cfg.widgets[i]; } }
        return null;
    };

    App.prototype.renderGallery = function () {
        var self = this;
        var gallery = this.root.querySelector('[data-ic-gallery]');
        var hidden = this.cfg.widgets.filter(function (w) { return self.prefs.hidden.indexOf(w.id) !== -1; });
        gallery.hidden = false;
        gallery.innerHTML = '<h4 class="ic-subhead">' + esc(this.t.customize_hidden) + ' <span class="ic-count">' + hidden.length + '</span></h4>' +
            (hidden.length ? '<div class="ic-gallery__list">' + hidden.map(function (w) {
                return '<div class="ic-gallery__item"><button type="button" class="ic-add" data-ic-cmd="add-widget" data-id="' + esc(w.id) + '" aria-label="' + esc(self.t.customize_add + ': ' + w.title) + '">' + self.icon('plus') + '</button>' +
                    '<span class="ic-gallery__icon">' + self.icon(w.icon) + '</span>' +
                    '<span class="ic-gallery__text"><strong>' + esc(w.title) + '</strong>' + (w.description ? '<span>' + esc(w.description) + '</span>' : '') + '</span></div>';
            }).join('') + '</div>' : '<p class="ic-hint">' + esc(this.t.customize_empty) + '</p>');
    };

    App.prototype.syncOrder = function () {
        var self = this;
        var visible = this.widgetItems().map(function (el) { return self.itemId(el); });
        var hidden = this.prefs.hidden.slice();
        // Reihenfolge: sichtbare zuerst, ausgeblendete behalten ihren Platz am Ende
        this.prefs.order = visible.concat(this.cfg.widgets.map(function (w) { return w.id; }).filter(function (id) { return visible.indexOf(id) === -1; }));
        this.prefs.hidden = hidden;
        this.savePrefs();
    };

    App.prototype.removeWidget = function (id) {
        var item = this.widgetItems().filter(function (el) { return (el.getAttribute('data-id') || el.getAttribute('data-slot-for')) === id; })[0];
        if (item) {
            var prev = item.previousElementSibling;
            if (prev && prev.classList.contains('ic-legacy-head')) { prev.remove(); }
            item.remove();
        }
        if (this.prefs.hidden.indexOf(id) === -1) { this.prefs.hidden.push(id); }
        delete this.loadedLazy[id];
        this.renderGallery();
        this.syncOrder();
    };

    App.prototype.addWidget = function (id) {
        var self = this;
        var meta = this.meta(id) || { title: id, icon: 'widgets' };
        this.prefs.hidden = this.prefs.hidden.filter(function (x) { return x !== id; });
        this.renderGallery();

        var placeholder = document.createElement('section');
        placeholder.className = 'ic-widget is-loading';
        placeholder.setAttribute('data-id', id);
        placeholder.innerHTML = '<header class="ic-widget__head"><span class="ic-widget__icon">' + this.icon(meta.icon) + '</span><h3 class="ic-widget__title">' + esc(meta.title) + '</h3></header><div class="ic-widget__body"><div class="ic-skeleton"><span></span><span></span><span></span></div></div>';
        this.widgetsEl.insertBefore(placeholder, this.widgetsEl.firstChild);
        this.editDecorate(placeholder);
        this.syncOrder();

        this.fetchJson(this.widgetUrl(id)).then(function (data) {
            if (!data || !data.success || !data.html) { placeholder.querySelector('.ic-widget__body').innerHTML = '<div class="ic-empty">' + esc(self.t.customize_empty) + '</div>'; return; }
            if (meta.isolated || meta.lazy) {
                var fresh = self.htmlToWidget(data.html);
                if (!fresh) { return; }
                placeholder.replaceWith(fresh);
                self.decorateWidget(fresh);
                if (self.editing) { self.editDecorate(fresh); }
                self.runWidgetHook(id);
            } else {
                // älteres Widget: in den Light DOM, angezeigt über einen Slot
                var holder = document.createElement('div');
                holder.setAttribute('slot', 'w-' + id);
                holder.setAttribute('data-id', id);
                holder.className = 'info-center-legacy';
                holder.innerHTML = data.html;
                self.host.appendChild(holder);
                holder.querySelectorAll(':scope > .ic-widget').forEach(function (w) { self.decorateWidget(w); });
                var slot = document.createElement('slot');
                slot.name = 'w-' + id;
                slot.setAttribute('data-slot-for', id);
                placeholder.replaceWith(slot);
                if (self.editing) { self.editDecorate(slot); }
                self.runWidgetHook(id);
            }
        });
    };

    App.prototype.enableDrag = function () {
        if (this.dragBound) { return; }
        this.dragBound = true;
        var self = this;
        var dragged = null;
        var list = this.widgetsEl;

        function clear() { list.querySelectorAll('.ic-drop-before, .ic-drop-after').forEach(function (el) { el.classList.remove('ic-drop-before', 'ic-drop-after'); }); }
        function target(e) {
            var path = e.composedPath();
            for (var i = 0; i < path.length; i++) {
                if (path[i].parentNode === list && path[i] !== dragged && (path[i].hasAttribute && (path[i].hasAttribute('data-id') || path[i].hasAttribute('data-slot-for')))) { return path[i]; }
            }
            return null;
        }

        list.addEventListener('dragstart', function (e) {
            if (!self.editing) { return; }
            dragged = e.target.closest ? e.target.closest('[draggable="true"]') : null;
            if (!dragged) { return; }
            dragged.classList.add('is-dragging');
            e.dataTransfer.effectAllowed = 'move';
            try { e.dataTransfer.setData('text/plain', self.itemId(dragged)); } catch (err) { /* IE */ }
        });
        list.addEventListener('dragover', function (e) {
            if (!dragged) { return; }
            e.preventDefault();
            var t = target(e);
            clear();
            if (!t) { return; }
            var r = t.getBoundingClientRect();
            t.classList.add(e.clientY < r.top + r.height / 2 ? 'ic-drop-before' : 'ic-drop-after');
        });
        list.addEventListener('drop', function (e) {
            if (!dragged) { return; }
            e.preventDefault();
            var t = target(e);
            if (t) {
                var r = t.getBoundingClientRect();
                var before = e.clientY < r.top + r.height / 2;
                var head = dragged.previousElementSibling && dragged.previousElementSibling.classList.contains('ic-legacy-head') ? dragged.previousElementSibling : null;
                list.insertBefore(dragged, before ? t : t.nextSibling);
                if (head) { list.insertBefore(head, dragged); }
                self.syncOrder();
            }
            clear();
        });
        list.addEventListener('dragend', function () {
            if (dragged) { dragged.classList.remove('is-dragging'); }
            dragged = null;
            clear();
        });

        // Tastatur: Alt+↑/↓ verschiebt das fokussierte Widget
        list.addEventListener('keydown', function (e) {
            if (!self.editing || !e.altKey || (e.key !== 'ArrowUp' && e.key !== 'ArrowDown')) { return; }
            var item = e.target.closest('[draggable="true"]');
            if (!item) { return; }
            e.preventDefault();
            var sibling = e.key === 'ArrowUp' ? item.previousElementSibling : item.nextElementSibling;
            if (!sibling) { return; }
            if (e.key === 'ArrowUp') { list.insertBefore(item, sibling); } else { list.insertBefore(sibling, item); }
            e.target.focus();
            self.syncOrder();
        });
    };

    // ---- Struktur ---------------------------------------------------------------------------------------

    App.prototype.loadTree = function () {
        if (this.treeLoaded) { return; }
        this.treeLoaded = true;
        var self = this;
        var box = this.root.querySelector('[data-ic-tree]');
        var clangSelect = '';
        if (this.cfg.clangs.length > 1) {
            clangSelect = '<select data-ic-tree-clang aria-label="Sprache">' + this.cfg.clangs.map(function (c) {
                return '<option value="' + c.id + '"' + (c.id === self.cfg.clang ? ' selected' : '') + '>' + esc(c.code) + '</option>';
            }).join('') + '</select>';
        }
        // Domain-Filter (YRewrite, nur bei mehreren Domains)
        var domains = this.cfg.domains || [];
        var domainTools = '';
        this.treeDomain = 0;
        if (domains.length > 1) {
            var a = this.cfg.article;
            var start = this.prefs.domain_auto && a && a.domain ? a.domain : this.prefs.domain;
            this.treeDomain = this.domainMount(start) ? start : 0;
            domainTools = '<div class="ic-tree__domain"><select data-ic-tree-domain aria-label="' + esc(this.t.tree_domain) + '">' +
                '<option value="0">' + esc(this.t.tree_domain_all) + '</option>' +
                domains.map(function (d) { return '<option value="' + d.id + '"' + (d.id === self.treeDomain ? ' selected' : '') + '>' + esc(d.name) + '</option>'; }).join('') +
                '</select><button type="button" class="ic-iconbtn" data-ic-tree-auto aria-pressed="' + (this.prefs.domain_auto ? 'true' : 'false') + '" title="' + esc(this.t.tree_domain_auto) + '" aria-label="' + esc(this.t.tree_domain_auto) + '">' + this.icon('refresh') + '</button></div>';
        }
        box.innerHTML = '<div class="ic-tree__tools">' + domainTools + '<label class="ic-tree__filter">' + this.icon('search') + '<input type="search" data-ic-tree-filter placeholder="' + esc(this.t.tree_filter) + '" aria-label="' + esc(this.t.tree_filter) + '"></label>' + clangSelect + '</div><ul data-ic-tree-root role="tree"></ul>';
        this.treeClang = this.cfg.clang;
        var rootList = box.querySelector('[data-ic-tree-root]');

        box.addEventListener('click', function (e) {
            var toggle = e.target.closest('.ic-node__toggle');
            if (toggle) { self.toggleNode(toggle.closest('li')); }
        });
        box.addEventListener('keydown', function (e) {
            var node = e.target.closest('.ic-node');
            if (!node) { return; }
            var li = node.parentNode;
            if (e.key === 'ArrowRight' && li.dataset.children === '1' && node.getAttribute('aria-expanded') !== 'true') { e.preventDefault(); self.toggleNode(li); }
            if (e.key === 'ArrowLeft' && node.getAttribute('aria-expanded') === 'true') { e.preventDefault(); self.toggleNode(li); }
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                var links = Array.prototype.slice.call(box.querySelectorAll('.ic-node__link'));
                var i = links.indexOf(e.target.closest('.ic-node__link') || node.querySelector('.ic-node__link'));
                var next = links[i + (e.key === 'ArrowDown' ? 1 : -1)];
                if (next) { next.focus(); }
            }
        });
        var filter = box.querySelector('[data-ic-tree-filter]');
        filter.addEventListener('input', debounce(function () {
            var q = filter.value.trim();
            if (!q) { self.reloadTree(); return; }
            self.fetchJson(self.cfg.api.tree + '&q=' + encodeURIComponent(q) + self.treeParams()).then(function (data) {
                rootList.innerHTML = '';
                (data.items || []).forEach(function (n) { rootList.appendChild(self.treeNode(n, true)); });
                if (!(data.items || []).length) { rootList.innerHTML = '<li class="ic-empty">' + esc(self.t.tree_empty) + '</li>'; }
            });
        }, 200));
        var sel = box.querySelector('[data-ic-tree-clang]');
        if (sel) {
            sel.addEventListener('change', function () {
                self.treeClang = parseInt(sel.value, 10);
                self.reloadTree();
            });
        }
        var domainSel = box.querySelector('[data-ic-tree-domain]');
        if (domainSel) {
            domainSel.addEventListener('change', function () { self.setTreeDomain(parseInt(domainSel.value, 10) || 0, true); });
            box.querySelector('[data-ic-tree-auto]').addEventListener('click', function (e) {
                self.prefs.domain_auto = !self.prefs.domain_auto;
                e.currentTarget.setAttribute('aria-pressed', self.prefs.domain_auto ? 'true' : 'false');
                self.toast(self.prefs.domain_auto ? self.t.tree_domain_auto_on : self.t.tree_domain_auto_off);
                self.savePrefs();
                self.followDomain();
            });
        }

        this.reloadTree();
    };

    App.prototype.treeParams = function () {
        return '&clang=' + this.treeClang + '&domain=' + (this.treeDomain || 0);
    };

    App.prototype.domainMount = function (id) {
        var d = (this.cfg.domains || []).filter(function (x) { return x.id === id; })[0];
        return d ? d.mount : 0;
    };

    // Oberste Ebene neu laden (bzw. die Suche neu ausführen), dann zur aktuellen Position aufklappen
    App.prototype.reloadTree = function () {
        var self = this;
        var filter = this.root.querySelector('[data-ic-tree-filter]');
        if (filter && filter.value.trim()) { filter.dispatchEvent(new Event('input')); return; }
        var rootList = this.root.querySelector('[data-ic-tree-root]');
        this.loadChildren(rootList, 0).then(function () { return self.openDomainRoot(); }).then(function () { self.expandCurrent(); });
    };

    // Bei gewählter Domain ihren Mountpoint aufklappen
    App.prototype.openDomainRoot = function () {
        var mount = this.domainMount(this.treeDomain);
        var li = mount ? this.root.querySelector('[data-ic-tree-root] > li[data-id="' + mount + '"]') : null;
        if (li && li.querySelector('.ic-node').getAttribute('aria-expanded') !== 'true') { return this.toggleNode(li); }
        return Promise.resolve();
    };

    App.prototype.setTreeDomain = function (id, save) {
        this.treeDomain = this.domainMount(id) ? id : 0;
        var sel = this.root.querySelector('[data-ic-tree-domain]');
        if (sel) { sel.value = String(this.treeDomain); }
        if (save) { this.prefs.domain = this.treeDomain; this.savePrefs(); }
        this.reloadTree();
    };

    // Automatisch zur Domain der aktuellen Seite wechseln; true, wenn gewechselt wurde
    App.prototype.followDomain = function () {
        var d = this.cfg.article ? this.cfg.article.domain : 0;
        if (this.prefs.domain_auto && d && d !== this.treeDomain && this.domainMount(d)) {
            this.setTreeDomain(d, false);
            return true;
        }
        return false;
    };

    App.prototype.loadChildren = function (ul, categoryId) {
        var self = this;
        ul.innerHTML = '<li class="ic-empty">' + esc(this.t.tree_loading) + '</li>';
        return this.fetchJson(this.cfg.api.tree + '&category_id=' + categoryId + this.treeParams()).then(function (data) {
            ul.innerHTML = '';
            var items = (data && data.items) || [];
            if (!items.length) { ul.innerHTML = '<li class="ic-empty">' + esc(self.t.tree_empty) + '</li>'; }
            items.forEach(function (n) { ul.appendChild(self.treeNode(n, false)); });
        });
    };

    App.prototype.treeNode = function (n, flat) {
        var li = document.createElement('li');
        li.setAttribute('role', 'treeitem');
        li.dataset.id = n.id;
        li.dataset.type = n.type;
        li.dataset.children = n.children ? '1' : '0';
        var current = this.cfg.article && this.cfg.article.id === n.id;
        var icon = n.type === 'category' ? 'folder' : (n.home ? 'home' : 'article');
        li.innerHTML = '<div class="ic-node' + (n.online ? '' : ' is-offline') + (current ? ' is-current' : '') + '"' + (n.children && !flat ? ' aria-expanded="false"' : '') + '>' +
            (n.children && !flat ? '<button type="button" class="ic-node__toggle" tabindex="-1" aria-label="' + esc(this.t.expand) + '">' + this.icon('chevron-right') + '</button>' : '<span class="ic-node__spacer"></span>') +
            '<a class="ic-node__link" href="' + esc(n.type === 'category' ? n.structure : n.edit) + '" title="' + esc(n.name + ' · ID ' + n.id) + '">' + this.icon(icon) +
            '<span class="ic-node__text"><span class="ic-node__name">' + esc(n.name) + '</span>' + (n.domain || n.path ? '<span class="ic-node__meta">' + esc(n.domain || n.path) + '</span>' : '') + '</span></a>' +
            '<span class="ic-node__actions">' +
            '<a class="ic-iconbtn" href="' + esc(n.edit) + '" title="' + esc(this.t.shortcut_edit) + '">' + this.icon('edit') + '</a>' +
            '<a class="ic-iconbtn" href="' + esc(n.view) + '" target="_blank" rel="noopener" title="' + esc(this.t.search_open_new_tab) + '">' + this.icon('eye') + '</a>' +
            '</span></div>';
        if (n.type === 'category' && n.children && !flat) {
            var ul = document.createElement('ul');
            ul.setAttribute('role', 'group');
            ul.hidden = true;
            li.appendChild(ul);
        }
        return li;
    };

    App.prototype.toggleNode = function (li) {
        var node = li.querySelector('.ic-node');
        var ul = li.querySelector(':scope > ul');
        if (!ul) { return Promise.resolve(); }
        var open = node.getAttribute('aria-expanded') === 'true';
        node.setAttribute('aria-expanded', open ? 'false' : 'true');
        ul.hidden = open;
        if (!open && !ul.dataset.loaded) {
            ul.dataset.loaded = '1';
            return this.loadChildren(ul, parseInt(li.dataset.id, 10));
        }
        return Promise.resolve();
    };

    App.prototype.markCurrent = function () {
        var id = this.cfg.article ? String(this.cfg.article.id) : '';
        this.root.querySelectorAll('[data-ic-tree-root] li[data-id]').forEach(function (li) {
            var node = li.querySelector(':scope > .ic-node');
            if (node) { node.classList.toggle('is-current', li.dataset.id === id); }
        });
    };

    App.prototype.collapseTree = function (keep) {
        var self = this;
        this.root.querySelectorAll('[data-ic-tree-root] .ic-node[aria-expanded="true"]').forEach(function (node) {
            var li = node.parentNode;
            if (keep.indexOf(li.dataset.id) === -1) { self.toggleNode(li); }
        });
    };

    App.prototype.expandCurrent = function (collapseOthers) {
        var a = this.cfg.article;
        // Mountpoint der gewählten Domain bleibt offen
        var keep = this.treeDomain ? [String(this.domainMount(this.treeDomain))] : [];
        // Hauptebene: kein aktueller Artikel, alles zuklappen
        if (!a) {
            if (collapseOthers) { this.collapseTree(keep); }
            return;
        }
        var self = this;
        this.fetchJson(this.cfg.api.tree + '&path=' + a.id + this.treeParams()).then(function (data) {
            var ids = (data && data.path) || [];
            if (collapseOthers) { self.collapseTree(ids.map(String).concat(keep)); }
            var chain = Promise.resolve();
            ids.forEach(function (id) {
                chain = chain.then(function () {
                    var li = self.root.querySelector('[data-ic-tree-root] li[data-id="' + id + '"][data-type="category"]');
                    if (li && li.querySelector('.ic-node').getAttribute('aria-expanded') !== 'true') { return self.toggleNode(li); }
                });
            });
            chain.then(function () {
                var cur = self.root.querySelector('[data-ic-tree] .ic-node.is-current');
                if (cur) { cur.scrollIntoView({ block: 'center' }); }
            });
        });
    };

    // ---- Tastaturkürzel-Hilfe -------------------------------------------------------------------------

    App.prototype.help = function () {
        if (!this.helpEl) {
            this.helpEl = document.createElement('div');
            this.helpEl.className = 'ic-palette';
            this.helpEl.addEventListener('click', function (e) { if (e.target === e.currentTarget || e.target.closest('[data-ic-help-close]')) { e.currentTarget.hidden = true; } });
            this.ic.appendChild(this.helpEl);
        }
        var t = this.t;
        var row = function (label, combo) { return '<dt>' + esc(label) + '</dt><dd>' + combo.split(' ').map(kbd).join(' ') + '</dd>'; };
        this.helpEl.innerHTML = '<div class="ic-dialog" role="dialog" aria-modal="true" aria-label="' + esc(t.shortcuts) + '">' +
            '<div class="ic-dialog__head">' + this.icon('keyboard') + '<strong class="ic-u-grow ic-u-py16">' + esc(t.shortcuts) + '</strong><button type="button" class="ic-iconbtn" data-ic-help-close aria-label="' + esc(t.shortcut_close) + '">' + this.icon('close') + '</button></div>' +
            '<dl class="ic-keys"><h4>Info Center</h4>' +
            row(t.shortcut_search, 'mod+k') + row(t.shortcut_toggle, 'alt+i') + (this.cfg.context === 'frontend' ? row(t.shortcut_edit, 'alt+e') : '') +
            row(t.shortcut_theme, 'alt+d') + (this.cfg.timetracker ? row(t.shortcut_timetracker, 'alt+t') : '') + row(t.customize, 'alt+b') + row(t.shortcut_help, '?') + row(t.shortcut_close, 'esc') +
            '<h4>' + esc(t.search_placeholder) + '</h4>' +
            row(t.shortcut_navigate, 'up down') + row(t.shortcut_open, 'enter') + row(t.search_open_new_tab, 'mod+enter') + row(t.search_more_actions, 'right') +
            row(t.shortcut_favorite, 'mod+d') + row(t.shortcut_scope, 'tab') +
            '</dl></div>';
        this.helpEl.hidden = false;
        this.helpEl.querySelector('[data-ic-help-close]').focus();
    };

    // ------------------------------------------------------------------------------------------------------
    // Befehlspalette
    // ------------------------------------------------------------------------------------------------------

    var SCOPES = [
        { key: '', prefix: '', label: 'search_scope_all', icon: 'search' },
        { key: 'f', prefix: 'f:', label: 'search_favorites', icon: 'star' },
        { key: 'a', prefix: 'a:', label: 'group_articles', icon: 'article' },
        { key: 'm', prefix: 'm:', label: 'group_media', icon: 'image' },
        { key: 'y', prefix: 'y:', label: 'group_records', icon: 'record' },
        { key: 'p', prefix: 'p:', label: 'group_pages', icon: 'page' },
        { key: 't', prefix: 't:', label: 'group_modules', icon: 'module' },
        { key: 'u', prefix: 'u:', label: 'group_users', icon: 'user' },
        { key: '>', prefix: '>', label: 'group_commands', icon: 'command' }
    ];

    App.prototype.palette = function (initial) {
        var self = this;
        if (!this.paletteEl) {
            this.paletteEl = this.root.querySelector('[data-ic-palette]');
            this.paletteEl.innerHTML = '<div class="ic-dialog" role="dialog" aria-modal="true" aria-label="' + esc(this.t.search_placeholder) + '">' +
                '<div class="ic-dialog__head">' + this.icon('search') + '<span class="ic-scope-chip" data-ic-chip hidden></span>' +
                '<input class="ic-dialog__input" type="text" role="combobox" aria-expanded="true" aria-controls="ic-results" aria-autocomplete="list" autocomplete="off" spellcheck="false" placeholder="' + esc(this.t.search_hint) + '">' +
                '<kbd>Esc</kbd></div>' +
                '<div class="ic-results__loading" data-ic-loading></div>' +
                '<div class="ic-scopes" role="toolbar">' + SCOPES.filter(function (s) { return s.key !== '>' || true; }).map(function (s) {
                    return '<button type="button" class="ic-scope" data-scope="' + esc(s.key) + '" aria-pressed="false">' + esc(self.t[s.label] || s.label) + (s.prefix ? ' <kbd>' + esc(s.prefix) + '</kbd>' : '') + '</button>';
                }).join('') + '</div>' +
                '<div class="ic-results" id="ic-results" role="listbox" data-ic-results></div>' +
                '<div class="ic-dialog__foot"><span>' + kbd('up') + kbd('down') + ' ' + esc(this.t.shortcut_navigate) + '</span><span>' + kbd('enter') + ' ' + esc(this.t.shortcut_open) + '</span><span>' + kbd('mod+enter') + ' ' + esc(this.t.search_open_new_tab) + '</span><span>' + kbd('right') + ' ' + esc(this.t.search_more_actions) + '</span><span>' + kbd('mod+d') + ' ' + esc(this.t.shortcut_favorite) + '</span></div>' +
                '</div>';
            this.input = this.paletteEl.querySelector('.ic-dialog__input');
            this.resultsEl = this.paletteEl.querySelector('[data-ic-results]');
            this.scope = '';
            this.search = debounce(this.runSearch.bind(this), 130);

            this.input.addEventListener('input', function () { self.onInput(); });
            this.input.addEventListener('keydown', function (e) { self.paletteKey(e); });
            this.paletteEl.addEventListener('mousedown', function (e) { if (e.target === self.paletteEl) { self.closePalette(); } });
            this.paletteEl.addEventListener('click', function (e) {
                var scope = e.target.closest('.ic-scope');
                if (scope) { self.setScope(scope.getAttribute('data-scope')); self.input.focus(); return; }
                var action = e.target.closest('[data-ic-result-action]');
                var item = e.target.closest('.ic-result');
                if (action && item) {
                    e.preventDefault();
                    var a = item.__item.actions[parseInt(action.getAttribute('data-ic-result-action'), 10)];
                    self.openItem(a, e.metaKey || e.ctrlKey || a.newTab);
                    return;
                }
                var star = e.target.closest('[data-ic-star]');
                if (star && item) { e.preventDefault(); self.toggleFavorite(item.__item); return; }
                if (item) { e.preventDefault(); self.activate(item.__item, e.metaKey || e.ctrlKey || e.shiftKey); return; }
                var back = e.target.closest('[data-ic-back]');
                if (back) { self.onInput(); self.input.focus(); }
                var copy = e.target.closest('[data-ic-copy]');
                if (copy) { self.copy(copy.getAttribute('data-ic-copy')); }
            });
            this.paletteEl.addEventListener('mousemove', function (e) {
                var item = e.target.closest('.ic-result');
                if (item && item.getAttribute('aria-selected') !== 'true') { self.select(self.items.indexOf(item)); }
            });
        }
        this.lastFocus = document.activeElement;
        this.paletteEl.hidden = false;
        this.input.value = initial || '';
        this.setScope('');
        this.input.focus();
        this.onInput();
    };

    App.prototype.closePalette = function () {
        if (!this.paletteEl) { return; }
        this.paletteEl.hidden = true;
        if (this.abort) { this.abort.abort(); }
        if (this.lastFocus && this.lastFocus.focus) { try { this.lastFocus.focus({ preventScroll: true }); } catch (e) { /* */ } }
    };

    App.prototype.setScope = function (key) {
        this.scope = key;
        var chip = this.paletteEl.querySelector('[data-ic-chip]');
        var s = SCOPES.filter(function (x) { return x.key === key; })[0] || SCOPES[0];
        chip.hidden = !key;
        chip.textContent = key ? (this.t[s.label] || s.label) : '';
        this.paletteEl.querySelectorAll('.ic-scope').forEach(function (b) { b.setAttribute('aria-pressed', b.getAttribute('data-scope') === key ? 'true' : 'false'); });
        this.onInput();
    };

    /** Präfix im Text erkennen ("m: logo" → Medien, "logo") */
    App.prototype.parse = function () {
        var raw = this.input.value;
        var m = raw.match(/^\s*([famypt]):\s*/i);
        if (m) {
            this.input.value = raw.slice(m[0].length);
            this.setScope(m[1].toLowerCase());
            return { scope: this.scope, term: this.input.value.trim() };
        }
        if (/^\s*>/.test(raw) && this.scope !== '>') {
            this.input.value = raw.replace(/^\s*>\s*/, '');
            this.setScope('>');
            return { scope: '>', term: this.input.value.trim() };
        }
        return { scope: this.scope, term: raw.trim() };
    };

    App.prototype.onInput = function () {
        if (!this.paletteEl || this.paletteEl.hidden) { return; }
        var q = this.parse();
        this.words = q.term.toLowerCase().split(/\s+/).filter(Boolean);
        var local = this.localGroups(q);
        this.render(local, true);
        if (q.scope === 'f' || q.scope === '>') { return; }
        this.search(q, local);
    };

    App.prototype.runSearch = function (q, local) {
        var self = this;
        if (this.abort) { this.abort.abort(); }
        this.abort = window.AbortController ? new AbortController() : null;
        var loading = this.paletteEl.querySelector('[data-ic-loading]');
        loading.classList.add('is-on');
        var url = this.cfg.api.search + '&q=' + encodeURIComponent(q.term) + '&scope=' + encodeURIComponent(q.scope) + '&clang=' + (this.cfg.clang || 0);
        this.fetchJson(url, this.abort ? { signal: this.abort.signal } : {}).then(function (data) {
            loading.classList.remove('is-on');
            if (!data || !data.success) { return; }
            var current = self.parse();
            if (current.term !== q.term || current.scope !== q.scope) { return; }
            self.render(local.concat(data.groups || []), false);
        }).catch(function (e) {
            if (e && e.name === 'AbortError') { return; }
            loading.classList.remove('is-on');
        });
    };

    App.prototype.recentKey = function () { return 'ic.recent.' + this.uid; };
    App.prototype.favKey = function () { return 'ic.fav.' + this.uid; };

    App.prototype.matches = function (item) {
        var hay = ((item.title || '') + ' ' + (item.meta || '')).toLowerCase();
        return this.words.every(function (w) { return hay.indexOf(w) !== -1; });
    };

    App.prototype.localGroups = function (q) {
        var self = this;
        var groups = [];
        var favs = store(this.favKey()) || [];

        if (q.scope === '>') {
            groups.push({ key: 'commands', label: this.t.group_commands, items: this.commands(q.term) });
            return groups;
        }
        if (q.scope === 'f') {
            groups.push({ key: 'favorites', label: this.t.search_favorites, items: favs.filter(this.matches.bind(this)) });
            return groups;
        }
        if (q.scope) { return groups; }

        var tools = this.quickTools(q.term);
        if (tools.length) { groups.push({ key: 'tools', label: this.t.group_tools, items: tools }); }

        var favMatches = favs.filter(this.matches.bind(this)).slice(0, q.term ? 5 : 8);
        if (favMatches.length) { groups.push({ key: 'favorites', label: this.t.search_favorites, items: favMatches }); }

        if (!q.term) {
            var recent = (store(this.recentKey()) || []).filter(function (r) { return !favs.some(function (f) { return f.url === r.url; }); }).slice(0, 6);
            if (recent.length) { groups.push({ key: 'recent', label: this.t.search_recent, items: recent }); }
        } else {
            var cmds = this.commands(q.term).slice(0, 3);
            if (cmds.length) { groups.push({ key: 'commands', label: this.t.group_commands, items: cmds }); }
        }
        return groups;
    };

    App.prototype.render = function (groups, pending) {
        var self = this;
        var favs = (store(this.favKey()) || []).map(function (f) { return f.url; });
        var html = '';
        var seen = {};
        this.items = [];
        groups.forEach(function (g) {
            var items = (g.items || []).filter(function (it) {
                var key = it.url || it.title;
                if (it.run || !key) { return true; }
                if (seen[key] && g.key !== 'favorites') { return false; }
                seen[key] = true;
                return true;
            });
            if (!items.length) { return; }
            html += '<div class="ic-results__group" role="presentation"><span>' + esc(g.label) + '</span></div>';
            items.forEach(function (it) {
                var actions = (it.actions || []).map(function (a, i) {
                    return '<button type="button" class="ic-result__action" data-ic-result-action="' + i + '" title="' + esc(a.label) + '" tabindex="-1">' + self.icon(a.icon || 'chevron-right') + '</button>';
                }).join('');
                var star = it.url && !it.run ? '<button type="button" class="ic-result__action ic-result__star' + (favs.indexOf(it.url) !== -1 ? ' is-on' : '') + '" data-ic-star tabindex="-1" title="' + esc(favs.indexOf(it.url) !== -1 ? self.t.search_favorite_remove : self.t.search_favorite_add) + '">' + self.icon('star') + '</button>' : '';
                html += '<a class="ic-result" role="option" aria-selected="false" href="' + esc(it.url || '#') + '" data-index="' + self.items.length + '"' + (it.newTab ? ' target="_blank" rel="noopener"' : '') + '>' +
                    '<span class="ic-result__icon">' + (it.thumb ? '<img src="' + esc(it.thumb) + '" alt="" loading="lazy">' : self.icon(it.icon || 'chevron-right')) + '</span>' +
                    '<span class="ic-result__text"><span class="ic-result__title">' + highlight(it.title, self.words) + '</span>' + (it.meta ? '<span class="ic-result__meta">' + highlight(it.meta, self.words) + '</span>' : '') + '</span>' +
                    (it.badge ? '<span class="ic-badge">' + esc(it.badge) + '</span>' : '') +
                    '<span class="ic-result__actions">' + actions + star + '</span></a>';
                self.items.push(it);
            });
        });
        if (!html) {
            html = pending ? '' : '<div class="ic-results__empty">' + esc(this.t.search_no_results) + '</div>';
        }
        this.resultsEl.innerHTML = html;
        var nodes = this.resultsEl.querySelectorAll('.ic-result');
        this.items = this.items.map(function (it, i) { nodes[i].__item = it; return nodes[i]; });
        this.actionIndex = -1;
        this.select(0);
    };

    App.prototype.select = function (i) {
        if (!this.items || !this.items.length) { this.selected = -1; return; }
        i = Math.max(0, Math.min(this.items.length - 1, i));
        this.items.forEach(function (el, n) { el.setAttribute('aria-selected', n === i ? 'true' : 'false'); });
        this.selected = i;
        this.actionIndex = -1;
        this.paletteEl.querySelectorAll('.ic-result__action.is-active').forEach(function (el) { el.classList.remove('is-active'); });
        var el = this.items[i];
        this.input.setAttribute('aria-activedescendant', '');
        el.scrollIntoView({ block: 'nearest' });
    };

    App.prototype.paletteKey = function (e) {
        var mod = isMac ? e.metaKey : e.ctrlKey;
        var cur = this.items && this.items[this.selected];
        switch (e.key) {
            case 'Escape':
                e.preventDefault();
                e.stopPropagation();
                if (this.resultsEl.querySelector('.ic-detail')) { this.onInput(); return; }
                if (this.input.value) { this.input.value = ''; this.onInput(); return; }
                if (this.scope) { this.setScope(''); return; }
                this.closePalette();
                return;
            case 'ArrowDown': e.preventDefault(); this.select(this.selected + 1); return;
            case 'ArrowUp': e.preventDefault(); this.select(this.selected - 1); return;
            case 'PageDown':
            case 'PageUp': {
                e.preventDefault();
                var heads = [], self = this;
                this.items.forEach(function (el, n) { if (n === 0 || el.previousElementSibling && el.previousElementSibling.classList.contains('ic-results__group')) { heads.push(n); } });
                var pos = heads.filter(function (h) { return e.key === 'PageDown' ? h > self.selected : h < self.selected; });
                if (pos.length) { this.select(e.key === 'PageDown' ? pos[0] : pos[pos.length - 1]); }
                return;
            }
            case 'Backspace':
                if (!this.input.value && this.scope) { e.preventDefault(); this.setScope(''); }
                return;
            case 'Tab': {
                e.preventDefault();
                var keys = SCOPES.map(function (s) { return s.key; });
                var idx = keys.indexOf(this.scope);
                this.setScope(keys[(idx + (e.shiftKey ? keys.length - 1 : 1)) % keys.length]);
                return;
            }
            case 'ArrowRight':
            case 'ArrowLeft': {
                if (!cur || !cur.__item.actions || !cur.__item.actions.length || this.input.selectionStart !== this.input.value.length) { return; }
                e.preventDefault();
                var btns = cur.querySelectorAll('[data-ic-result-action]');
                this.actionIndex = Math.max(-1, Math.min(btns.length - 1, this.actionIndex + (e.key === 'ArrowRight' ? 1 : -1)));
                btns.forEach(function (b, n) { b.classList.toggle('is-active', n === this.actionIndex); }, this);
                return;
            }
            case 'Enter':
                e.preventDefault();
                if (!cur) { return; }
                if (this.actionIndex >= 0) {
                    var a = cur.__item.actions[this.actionIndex];
                    this.openItem(a, mod || e.shiftKey || a.newTab);
                } else {
                    this.activate(cur.__item, mod || e.shiftKey);
                }
                return;
            case 'd':
            case 'D':
                if (mod) { e.preventDefault(); if (cur) { this.toggleFavorite(cur.__item); } }
                return;
        }
    };

    App.prototype.activate = function (item, newTab) {
        if (item.run) { item.run(); return; }
        this.remember(item);
        this.openItem(item, newTab || item.newTab);
    };

    App.prototype.openItem = function (item, newTab) {
        if (!item || !item.url) { return; }
        if (newTab) {
            window.open(item.url, '_blank', 'noopener');
        } else {
            this.closePalette();
            window.location.href = item.url;
        }
    };

    App.prototype.clean = function (item) {
        return { title: item.title, url: item.url, meta: item.meta || '', icon: item.icon || '', thumb: item.thumb || '', actions: item.actions || [] };
    };

    App.prototype.remember = function (item) {
        if (!item.url) { return; }
        var list = (store(this.recentKey()) || []).filter(function (r) { return r.url !== item.url; });
        list.unshift(this.clean(item));
        store(this.recentKey(), list.slice(0, 20));
    };

    App.prototype.toggleFavorite = function (item) {
        if (!item.url || item.run) { return; }
        var list = store(this.favKey()) || [];
        var exists = list.some(function (f) { return f.url === item.url; });
        list = exists ? list.filter(function (f) { return f.url !== item.url; }) : [this.clean(item)].concat(list);
        store(this.favKey(), list.slice(0, 50));
        this.toast(exists ? this.t.search_favorite_remove : this.t.search_favorite_add);
        var sel = this.selected;
        this.onInput();
        this.select(sel);
    };

    App.prototype.copy = function (text) {
        var self = this;
        if (navigator.clipboard) {
            navigator.clipboard.writeText(text).then(function () { self.toast(self.t.copied); });
        }
    };

    App.prototype.detail = function (html) {
        this.items = [];
        this.resultsEl.innerHTML = '<div class="ic-detail">' + html + '<div class="ic-detail__actions"><button type="button" class="ic-btn" data-ic-back>' + this.icon('arrow-left') + '<span>' + esc(this.t.cmd_back) + '</span></button></div></div>';
    };

    // ---- Werkzeuge ohne Präfix (Rechner, px/rem, Adresse) ----------------------------------------------

    App.prototype.quickTools = function (term) {
        var self = this;
        var tools = [];
        if (!term) { return tools; }

        var unit = term.match(/^(\d+(?:[.,]\d+)?)\s*(px|rem|em)$/i);
        if (unit) {
            var v = parseFloat(unit[1].replace(',', '.'));
            var base = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
            var out = unit[2].toLowerCase() === 'px' ? (Math.round(v / base * 10000) / 10000) + 'rem' : Math.round(v * base * 100) / 100 + 'px';
            tools.push({ title: v + unit[2].toLowerCase() + ' = ' + out, meta: this.t.cmd_px + ' · ' + base + 'px · ' + this.t.cmd_copy_hint, icon: 'calculator', run: function () { self.copy(out); } });
        }

        if (/^[\d\s+\-*/().,%]+$/.test(term) && /[+\-*/%]/.test(term) && /\d/.test(term)) {
            var expr = term.replace(/,/g, '.').replace(/(\d+(?:\.\d+)?)%/g, '($1/100)');
            if (/^[\d\s+\-*/().]+$/.test(expr)) {
                try {
                    var result = calc(expr);
                    if (typeof result === 'number' && isFinite(result)) {
                        var r = String(Math.round(result * 1e10) / 1e10);
                        tools.push({ title: '= ' + r, meta: this.t.cmd_calc + ' · ' + this.t.cmd_copy_hint, icon: 'calculator', run: function () { self.copy(r); } });
                    }
                } catch (e) { /* kein Ausdruck */ }
            }
        }

        if (/^https?:\/\/\S+$/i.test(term)) {
            tools.push({ title: term, meta: this.t.cmd_url, icon: 'external', url: term, newTab: true });
        }
        return tools;
    };

    // ---- Befehle (">") ------------------------------------------------------------------------------------

    App.prototype.commands = function (term) {
        var self = this;
        var t = this.t;
        var admin = this.cfg.user.admin && this.cfg.api.command;
        var words = term.split(/\s+/).filter(Boolean);
        var first = (words[0] || '').toLowerCase();
        var rest = words.slice(1);
        var list = [];

        list.push({ id: 'theme', title: t.shortcut_theme, meta: kbdLabel('alt+d').join(' '), icon: 'contrast', run: function () { self.closePalette(); self.cycleTheme(); } });
        if (this.cfg.timetracker) { list.push({ id: 'timetracker', title: t.shortcut_timetracker, meta: kbdLabel('alt+t').join(' '), icon: 'timer', run: function () { self.closePalette(); self.toggleTimetracker(); } }); }
        list.push({ id: 'customize', title: t.customize, meta: kbdLabel('alt+b').join(' '), icon: 'sliders', run: function () { self.closePalette(); self.customize(); } });
        list.push({ id: 'help', title: t.shortcuts, meta: '?', icon: 'keyboard', run: function () { self.closePalette(); self.help(); } });
        list.push({ id: 'newarticle', title: t.cmd_new_article, icon: 'plus', url: this.cfg.links.backend + '?page=structure&category_id=' + (this.cfg.article ? this.cfg.article.category : 0) + '&function=add_art' });
        list.push({ id: 'upload', title: t.cmd_upload, icon: 'image', url: this.cfg.links.backend + '?page=mediapool/upload' });
        list.push({ id: 'pw', keyword: 'pw', title: t.cmd_password, meta: 'pw [Länge]', icon: 'lock', run: function () { self.cmdPassword(parseInt(rest[0], 10) || 16); } });
        list.push({ id: 'ts', keyword: 'ts', title: t.cmd_timestamp, meta: 'ts [Zeitstempel|now]', icon: 'history', run: function () { self.cmdTimestamp(rest[0] || 'now'); } });
        list.push({ id: 'blindtext', keyword: 'blindtext', title: t.cmd_blindtext, meta: 'blindtext [Zeichen]', icon: 'article', run: function () { self.cmdBlindtext(parseInt(rest[0], 10) || 400); } });
        list.push({ id: 'docs', keyword: 'docs', title: t.cmd_docs, meta: 'docs <Begriff>', icon: 'help', url: 'https://redaxo.org/doku/main/suche?search=' + encodeURIComponent(rest.join(' ') || ''), newTab: true });

        if (admin) {
            list.push({ id: 'clearcache', keyword: 'clearcache', title: t.cmd_clearcache, icon: 'refresh', run: function () { self.adminCommand('clearcache'); } });
            list.push({ id: 'showusers', keyword: 'showusers', title: t.cmd_users, icon: 'user', run: function () { self.adminCommand('showusers'); } });
            list.push({ id: 'mediasize', keyword: 'mediasize', title: t.cmd_mediasize, icon: 'image', run: function () { self.adminCommand('mediasize'); } });
            list.push({ id: 'logview', keyword: 'logview', title: t.cmd_log, meta: 'logview [Anzahl]', icon: 'list', run: function () { self.adminCommand('logview' + (rest[0] ? ' ' + parseInt(rest[0], 10) : '')); } });
            list.push({ id: 'user', keyword: 'user', title: t.cmd_user_create, meta: 'user <login> <e-mail> [Rolle]', icon: 'user', needsArgs: 2, run: function () { self.confirmCommand('user ' + rest.join(' '), t.cmd_user_create + ': ' + rest.join(' ')); } });
            list.push({ id: 'userdisable', keyword: 'userdisable', title: t.cmd_user_disable, meta: 'userdisable <login>', icon: 'lock', needsArgs: 1, run: function () { self.confirmCommand('userdisable ' + rest[0], t.cmd_user_disable + ': ' + rest[0]); } });
            list.push({ id: 'userenable', keyword: 'userenable', title: t.cmd_user_enable, meta: 'userenable <login>', icon: 'user', needsArgs: 1, run: function () { self.adminCommand('userenable ' + rest[0]); } });
            list.push({ id: 'passwd', keyword: 'passwd', title: t.cmd_passwd, meta: 'passwd <login>', icon: 'lock', needsArgs: 1, run: function () { self.confirmCommand('passwd ' + rest[0], t.cmd_passwd + ': ' + rest[0]); } });
        }

        if (!term) { return list.filter(function (c) { return !c.needsArgs; }); }
        var lower = term.toLowerCase();
        return list.filter(function (c) {
            if (c.keyword && c.keyword === first) { return !c.needsArgs || rest.length >= c.needsArgs; }
            if (c.needsArgs) { return c.keyword.indexOf(first) === 0 && !rest.length; }
            return (c.title + ' ' + (c.keyword || '') + ' ' + (c.meta || '')).toLowerCase().indexOf(lower) !== -1 || (c.keyword && c.keyword.indexOf(first) === 0);
        }).map(function (c) {
            if (c.needsArgs && rest.length < c.needsArgs) { return Object.assign({}, c, { run: function () { self.input.value = c.keyword + ' '; self.onInput(); } }); }
            return c;
        });
    };

    App.prototype.confirmCommand = function (command, label) {
        var self = this;
        this.detail('<p class="ic-u-mb12">' + esc(label) + '</p><button type="button" class="ic-btn ic-btn--primary" data-ic-confirm>' + this.icon('check') + '<span>' + esc(this.t.cmd_run) + '</span></button>');
        var btn = this.resultsEl.querySelector('[data-ic-confirm]');
        btn.focus();
        btn.addEventListener('click', function () { self.adminCommand(command); });
    };

    App.prototype.adminCommand = function (command) {
        var self = this;
        this.detail('<div class="ic-skeleton"><span></span><span></span><span></span></div>');
        this.post(this.cfg.api.command, { command: command }).then(function (res) {
            if (!res || !res.success) { self.detail('<div class="ic-notice ic-notice--danger">' + self.icon('warning') + '<div><p>' + esc((res && res.message) || self.t.error) + '</p></div></div>'); return; }
            var d = res.data || {};
            var name = command.split(' ')[0];
            if (name === 'showusers') {
                self.detail('<table><thead><tr><th>Login</th><th>Name</th><th>Rolle</th><th>Login</th></tr></thead><tbody>' + (d || []).map(function (u) {
                    return '<tr><td><a href="' + esc(u.url_edit) + '">' + esc(u.login) + '</a>' + (u.admin ? ' <span class="ic-badge ic-badge--info">Admin</span>' : '') + (u.status ? '' : ' <span class="ic-badge ic-badge--offline">inaktiv</span>') + '</td><td>' + esc(u.name) + '</td><td>' + esc(u.role || '–') + '</td><td>' + esc(u.lastlogin) + '</td></tr>';
                }).join('') + '</tbody></table>');
            } else if (name === 'mediasize') {
                self.detail('<div class="ic-stats"><div class="ic-stat"><span class="ic-stat__value">' + esc(d.total_size_human) + '</span><span class="ic-stat__label">Gesamt</span></div><div class="ic-stat"><span class="ic-stat__value">' + esc(d.file_count) + '</span><span class="ic-stat__label">Dateien</span></div></div>' +
                    '<table class="ic-u-mt12"><tbody>' + (d.top_files || []).map(function (f) { return '<tr><td>' + esc(f.name) + '</td><td class="ic-u-right">' + esc(f.size_human) + '</td></tr>'; }).join('') + '</tbody></table>');
            } else if (name === 'logview') {
                self.detail('<p class="ic-hint ic-u-m0 ic-u-mb8">' + esc(d.shown + ' / ' + d.total) + '</p><pre>' + esc((d.entries || []).join('\n')) + '</pre>');
            } else if (d.password) {
                self.detail('<p class="ic-u-mb8">' + esc(res.message || '') + '</p><div class="ic-secret"><span class="ic-u-grow">' + esc(d.password) + '</span><button type="button" class="ic-iconbtn" data-ic-copy="' + esc(d.password) + '" title="' + esc(self.t.copied) + '">' + self.icon('copy') + '</button></div>' +
                    (d.url_backend ? '<p class="ic-u-mt8"><a href="' + esc(d.url_backend) + '">' + esc(d.login) + '</a></p>' : ''));
            } else {
                self.detail('<div class="ic-notice ic-notice--success">' + self.icon('check') + '<div><p>' + esc(res.message || self.t.saved) + '</p></div></div>');
            }
        }).catch(function () { self.detail('<div class="ic-notice ic-notice--danger">' + self.icon('warning') + '<div><p>' + esc(self.t.error) + '</p></div></div>'); });
    };

    App.prototype.cmdPassword = function (length) {
        length = Math.max(8, Math.min(64, length));
        var chars = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789!$%&*+-_=?';
        var values = new Uint32Array(length);
        crypto.getRandomValues(values);
        var pw = '';
        for (var i = 0; i < length; i++) { pw += chars[values[i] % chars.length]; }
        this.detail('<div class="ic-secret"><span class="ic-u-grow">' + esc(pw) + '</span><button type="button" class="ic-iconbtn" data-ic-copy="' + esc(pw) + '">' + this.icon('copy') + '</button></div>');
    };

    App.prototype.cmdTimestamp = function (value) {
        var date = value === 'now' ? new Date() : null;
        if (!date) {
            var n = parseInt(value, 10);
            date = !isNaN(n) && /^\d+$/.test(value) ? new Date(value.length <= 10 ? n * 1000 : n) : new Date(value);
        }
        if (isNaN(date.getTime())) { this.detail('<p>' + esc(this.t.error) + '</p>'); return; }
        var unix = String(Math.floor(date.getTime() / 1000));
        this.detail('<dl class="ic-facts"><div><dt>Unix</dt><dd>' + esc(unix) + ' <button type="button" class="ic-iconbtn" data-ic-copy="' + unix + '">' + this.icon('copy') + '</button></dd></div><div><dt>Lokal</dt><dd>' + esc(date.toLocaleString()) + '</dd></div><div><dt>ISO 8601</dt><dd>' + esc(date.toISOString()) + '</dd></div></dl>');
    };

    App.prototype.cmdBlindtext = function (length) {
        var words = 'Lorem ipsum dolor sit amet consetetur sadipscing elitr sed diam nonumy eirmod tempor invidunt ut labore et dolore magna aliquyam erat sed diam voluptua at vero eos et accusam et justo duo dolores et ea rebum stet clita kasd gubergren no sea takimata sanctus est'.split(' ');
        var text = '';
        var i = 0;
        length = Math.max(20, Math.min(10000, length));
        while (text.length < length) { text += (text ? ' ' : '') + words[i++ % words.length]; }
        text = text.slice(0, length).replace(/\s+\S*$/, '') + '.';
        text = text.charAt(0).toUpperCase() + text.slice(1);
        this.detail('<pre>' + esc(text) + '</pre><p class="ic-u-mt8"><button type="button" class="ic-btn" data-ic-copy="' + esc(text) + '">' + this.icon('copy') + '<span>' + esc(this.t.copied) + '</span></button></p>');
    };

    // ------------------------------------------------------------------------------------------------------
    // Issue Tracker Widget
    // ------------------------------------------------------------------------------------------------------

    function syncIssuePage(root) {
        if (root.dataset.icItContext !== 'backend') { return; }
        var url = window.location.href.split('#')[0];
        var title = (document.title || '').split(' · ')[0].trim();
        var rel = url.indexOf('index.php') !== -1 ? url.substring(url.indexOf('index.php')) : url;
        var set = function (sel, prop, value) { var el = root.querySelector(sel); if (el) { el[prop] = value; } };
        set('[data-ic-it-page-title]', 'textContent', title);
        set('[data-ic-it-page-url]', 'textContent', rel);
        set('[data-ic-it-field-title]', 'value', title);
        set('[data-ic-it-field-url]', 'value', url);
    }

    function issueMessage(root, type, text, link) {
        var box = root.querySelector('[data-ic-it-msg]');
        if (!box) { return; }
        box.className = 'ic-it-msg' + (type ? ' ic-it-msg--' + type : '');
        box.textContent = '';
        if (!text) { return; }
        var span = document.createElement('span');
        span.textContent = text;
        box.appendChild(span);
        if (link && link.url) {
            box.appendChild(document.createTextNode(' '));
            var a = document.createElement('a');
            a.href = link.url;
            a.textContent = link.label;
            if (root.dataset.icItContext === 'backend') { a.setAttribute('data-it-app-open', ''); a.setAttribute('data-pjax', 'false'); }
            box.appendChild(a);
        }
    }

    function issueSubmit(app, form) {
        var root = form.closest('[data-ic-it]');
        if (!root || form.dataset.busy === '1') { return; }
        syncIssuePage(root);
        var title = form.elements.title;
        title.removeAttribute('aria-invalid');
        if (!title.value.trim()) {
            title.setAttribute('aria-invalid', 'true');
            issueMessage(root, 'error', root.dataset.icItMsgTitleRequired);
            title.focus();
            return;
        }
        var button = form.querySelector('[type="submit"]');
        form.dataset.busy = '1';
        if (button) { button.disabled = true; }
        issueMessage(root, '', root.dataset.icItMsgSending);
        app.fetchJson(root.dataset.icItApi, { method: 'POST', body: new URLSearchParams(new FormData(form)) }).then(function (data) {
            if (data && data.success) {
                form.elements.title.value = '';
                form.elements.description.value = '';
                issueMessage(root, 'success', data.message, { url: data.url, label: data.link_label });
            } else {
                if (data && data.field === 'title') { title.setAttribute('aria-invalid', 'true'); title.focus(); }
                issueMessage(root, 'error', (data && data.message) || root.dataset.icItMsgError);
            }
        }).catch(function () {
            issueMessage(root, 'error', root.dataset.icItMsgError);
        }).then(function () {
            form.dataset.busy = '';
            if (button) { button.disabled = false; }
        });
    }

    // ------------------------------------------------------------------------------------------------------
    // Timetracker (nur im Browser, keine Server-Aufrufe)
    // ------------------------------------------------------------------------------------------------------

    var TT_KEY = 'infocenter_timetracker_v3';
    var TT_IDLE = 10 * 60 * 1000;

    function TimeTracker(app) {
        this.app = app;
        this.el = app.root.querySelector('[data-ic-tt]');
        this.btn = app.root.querySelector('[data-ic-cmd="timetracker"]');
        this.mini = app.root.querySelector('[data-ic-mini]');
        if (!this.el) { return; }
        var self = this;
        this.state = store(TT_KEY) || { status: 'idle', start: 0, elapsed: 0 };
        var onClick = function (e) {
            var b = e.target.closest('[data-tt]');
            if (b) { self[b.getAttribute('data-tt')](); }
        };
        this.el.addEventListener('click', onClick);
        if (this.mini) { this.mini.addEventListener('click', onClick); }
        ['pointerdown', 'keydown', 'scroll'].forEach(function (type) {
            document.addEventListener(type, function () { self.lastActivity = Date.now(); }, { passive: true, capture: true });
        });
        this.lastActivity = Date.now();
        window.addEventListener('storage', function (e) { if (e.key === TT_KEY) { self.state = store(TT_KEY) || self.state; self.render(); } });
        this.render();
        setInterval(function () { self.tick(); }, 1000);
    }

    TimeTracker.prototype.now = function () {
        return this.state.elapsed + (this.state.status === 'running' ? Date.now() - this.state.start : 0);
    };
    TimeTracker.prototype.save = function () { store(TT_KEY, this.state); this.render(); };
    TimeTracker.prototype.start = function () {
        if (this.state.status === 'running') { return; }
        this.state.status = 'running';
        this.state.start = Date.now();
        this.save();
    };
    TimeTracker.prototype.pause = function () {
        if (this.state.status !== 'running') { return; }
        this.state.elapsed = this.now();
        this.state.status = 'paused';
        this.save();
    };
    TimeTracker.prototype.stop = function () {
        var total = this.now();
        if (total > 0) {
            var key = 'infocenter_timetracker_daily_' + new Date().toDateString();
            try { localStorage.setItem(key, String((parseInt(localStorage.getItem(key), 10) || 0) + total)); } catch (e) { /* */ }
        }
        this.state = { status: 'idle', start: 0, elapsed: 0 };
        this.save();
    };
    TimeTracker.prototype.tick = function () {
        if (this.state.status === 'running' && Date.now() - this.lastActivity > TT_IDLE) {
            // Inaktiv: Zeit bis zur letzten Aktivität zählen, dann pausieren
            this.state.elapsed += Math.max(0, this.lastActivity - this.state.start);
            this.state.status = 'paused';
            this.save();
            this.app.toast(this.app.t.timetracker_off);
            return;
        }
        if (this.state.status === 'running') { this.renderTime(); }
    };
    TimeTracker.prototype.fmt = function (ms, seconds) {
        var s = Math.floor(ms / 1000), h = Math.floor(s / 3600), m = Math.floor(s % 3600 / 60);
        var pad = function (n) { return (n < 10 ? '0' : '') + n; };
        return pad(h) + ':' + pad(m) + (seconds ? ':' + pad(s % 60) : '');
    };
    TimeTracker.prototype.dayTotal = function (date) {
        try { return parseInt(localStorage.getItem('infocenter_timetracker_daily_' + date.toDateString()), 10) || 0; } catch (e) { return 0; }
    };
    TimeTracker.prototype.renderTime = function () {
        var time = this.fmt(this.now(), true);
        this.el.querySelector('[data-tt-time]').textContent = time;
        if (this.mini) { this.mini.querySelector('[data-tt-time]').textContent = time; }
    };
    /** Mini-Anzeige: sichtbar, solange die Uhr läuft oder pausiert ist und das Info Center geschlossen ist */
    TimeTracker.prototype.renderMini = function () {
        if (!this.mini) { return; }
        var st = this.state.status;
        this.mini.hidden = st === 'idle' || this.app.isOpen();
        this.mini.classList.toggle('is-running', st === 'running');
        this.mini.classList.toggle('is-paused', st === 'paused');
        this.mini.querySelector('[data-tt="start"]').hidden = st === 'running';
        this.mini.querySelector('[data-tt="pause"]').hidden = st !== 'running';
    };
    TimeTracker.prototype.render = function () {
        var st = this.state.status;
        this.renderTime();
        this.el.classList.toggle('is-running', st === 'running');
        this.el.classList.toggle('is-paused', st === 'paused');
        this.el.querySelector('[data-tt="start"]').disabled = st === 'running';
        this.el.querySelector('[data-tt="pause"]').disabled = st !== 'running';
        this.el.querySelector('[data-tt="stop"]').disabled = st === 'idle';
        var t = this.app.t;
        var labels = { idle: t.tt_ready, running: t.tt_running, paused: t.tt_paused };
        this.el.querySelector('[data-tt-state]').textContent = labels[st] || '';
        var today = new Date();
        this.el.querySelector('[data-tt-today]').textContent = this.fmt(this.dayTotal(today) + this.now());
        var week = 0;
        for (var i = 0; i < 7; i++) {
            var d = new Date(today);
            d.setDate(today.getDate() - i);
            if (i > 0 && d.getDay() === 0) { break; }
            week += this.dayTotal(d);
            if (d.getDay() === 1) { break; }
        }
        this.el.querySelector('[data-tt-week]').textContent = this.fmt(week + this.now());
        if (this.btn) { this.btn.classList.toggle('is-running', st === 'running' && !this.app.prefs.timetracker); }
        this.renderMini();
    };

    // ------------------------------------------------------------------------------------------------------
    // Start
    // ------------------------------------------------------------------------------------------------------

    function boot() {
        var host = document.getElementById('info-center');
        if (!host || app) { return; }
        var root = host.shadowRoot;
        if (!root) {
            // Browser ohne Declarative Shadow DOM
            var tpl = host.querySelector(':scope > template[shadowrootmode]');
            if (!tpl) { return; }
            root = host.attachShadow({ mode: 'open' });
            root.appendChild(tpl.content);
            tpl.remove();
        }
        var cfgEl = root.querySelector('[data-ic-config]');
        if (!cfgEl) { return; }
        var config;
        try { config = JSON.parse(cfgEl.textContent); } catch (e) { return; }
        app = new App(host, root, config);
        IC.app = app;
        IC.open = function () { app.open(); };
        IC.close = function () { app.close(); };
        IC.search = function (q) { app.palette(q); };
        app.init();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', boot);
    } else {
        boot();
    }
})();
