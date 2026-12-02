/**
 * outlook_fluent — JS auxiliar del tema (Roundcube 1.7.7, fill d'Elastic)
 *
 * No substitueix ni modifica ui.js / app.js: s'executa després i només
 *  - aplica les preferències visuals com a atributs data-* al <body>;
 *  - sincronitza el tema clar/fosc amb el mecanisme nadiu de l'Elastic (cookie colorMode + html.dark-mode);
 *  - construeix la capçalera superior (#of-topbar) i hi MOU (no clona) la cerca i el selector d'identitat,
 *    i els retorna al seu lloc en pantalles petites, perquè l'Elastic i els plugins continuïn funcionant.
 *
 * Preferències (vegeu també el plugin outlook_fluent_prefs):
 *   theme   : light | dark | auto
 *   accent  : blue | green | purple | charcoal
 *   layout  : three | bottom | focus
 *   density : comfortable | compact
 *
 * Llicència: GPL-3.0-or-later
 */
(function (window, document, $) {
    'use strict';

    if (!window.rcmail || !$) {
        return;
    }

    var rcmail = window.rcmail,
        html = document.documentElement,
        STORE_KEY = 'outlook_fluent.prefs',
        DEFAULTS = { theme: 'auto', accent: 'blue', layout: 'three', density: 'comfortable' },
        VALID = {
            theme: ['light', 'dark', 'auto'],
            accent: ['blue', 'green', 'purple', 'charcoal'],
            layout: ['three', 'bottom', 'focus'],
            density: ['comfortable', 'compact'],
        },
        media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null,
        is_frame = /\biframe\b/.test(html.className),
        prefs = {},
        moved = [];

    /* ------------------------------------------------------------------ *
     * Textos (el plugin outlook_fluent_prefs n'aporta la traducció completa;
     * aquests són el recurs quan el plugin no està actiu)
     * ------------------------------------------------------------------ */
    var TEXTS = {
        ca: { menu: 'Mostra/amaga les carpetes', settings: 'Configuració', quick: 'Aparença' },
        es: { menu: 'Mostrar/ocultar carpetas', settings: 'Configuración', quick: 'Apariencia' },
        en: { menu: 'Show/hide folders', settings: 'Settings', quick: 'Appearance' },
    };

    function t(key) {
        var label = 'outlook_fluent_prefs.' + key,
            txt = rcmail.labels && rcmail.labels[label];

        if (txt) {
            return txt;
        }

        var lang = String(rcmail.env.locale || 'en').substr(0, 2);

        return (TEXTS[lang] || TEXTS.en)[key] || key;
    }

    /* ------------------------------------------------------------------ *
     * Preferències
     * ------------------------------------------------------------------ */
    function sanitize(p) {
        var out = {};

        $.each(DEFAULTS, function (key, def) {
            out[key] = p && $.inArray(p[key], VALID[key]) > -1 ? p[key] : def;
        });

        return out;
    }

    function read_store() {
        try {
            return JSON.parse(window.localStorage.getItem(STORE_KEY) || 'null');
        } catch (e) {
            return null;
        }
    }

    function write_store(p) {
        try {
            window.localStorage.setItem(STORE_KEY, JSON.stringify(p));
        } catch (e) { /* mode privat, emmagatzematge bloquejat... */ }
    }

    function load_prefs() {
        var server = rcmail.env.outlook_fluent_prefs, // l'injecta el plugin (font de veritat)
            parent_of;

        if (is_frame) {
            try {
                parent_of = window.parent !== window && window.parent.OutlookFluent;
            } catch (e) { /* origen diferent */ }
        }

        if (parent_of) {
            return sanitize(parent_of.get());
        }

        if (server && typeof server === 'object') {
            prefs = sanitize(server);
            write_store(prefs);

            return prefs;
        }

        return sanitize(read_store());
    }

    /* ------------------------------------------------------------------ *
     * Aplicació (atributs data-* + tema clar/fosc)
     * ------------------------------------------------------------------ */
    function is_dark(p) {
        return p.theme == 'dark' || (p.theme == 'auto' && !!(media && media.matches));
    }

    function apply_color_mode(dark, win) {
        win = win || window;

        try {
            var doc = win.document;

            $(doc.documentElement)[dark ? 'addClass' : 'removeClass']('dark-mode');

            // iframes (previsualització, editor, configuració...) també
            $('iframe', doc).each(function () {
                try {
                    apply_color_mode(dark, this.contentWindow);
                } catch (e) { /* origen diferent */ }
            });
        } catch (e) { /* ignore */ }
    }

    function sync_elastic_theme_button(dark) {
        // Mateix comportament que color_mode_init() de l'Elastic per al botó del menú
        var btn = $('#taskmenu a.theme');

        if (dark) {
            btn.removeClass('dark').addClass('light').find('span').text(rcmail.gettext('lightmode'));
        } else {
            btn.removeClass('light').addClass('dark').find('span').text(rcmail.gettext('darkmode'));
        }
    }

    function apply(p) {
        var body = $(document.body),
            dark = is_dark(p);

        body.attr({
            'data-of-theme': p.theme,
            'data-of-accent': p.accent,
            'data-of-layout': p.layout,
            'data-of-density': p.density,
        });

        if (!is_frame) {
            // Cookie de l'Elastic: el seu script del <head> l'usa per evitar el parpelleig
            if (p.theme == 'auto') {
                rcmail.set_cookie('colorMode', '', new Date(0));
            } else {
                rcmail.set_cookie('colorMode', p.theme, false);
            }

            sync_elastic_theme_button(dark);
            refresh_logo();
        }

        apply_color_mode(dark);

        $(document).trigger('outlook_fluent:apply', [p]);
    }

    function save(key, value) {
        if (!VALID[key] || $.inArray(value, VALID[key]) < 0) {
            return;
        }

        prefs[key] = value;
        write_store(prefs);
        apply(prefs);

        // Desat al servidor (rcmail.save_pref) si el plugin outlook_fluent_prefs està actiu
        if (rcmail.env.outlook_fluent_prefs) {
            rcmail.env.outlook_fluent_prefs[key] = value;
            rcmail.save_pref({ name: 'outlook_fluent_' + key, value: value });
        }
    }

    /* ------------------------------------------------------------------ *
     * Capçalera superior
     * ------------------------------------------------------------------ */
    function product_name() {
        // Títol de la pàgina: "(n) Producte :: Carpeta"
        var title = String(document.title || '').replace(/^\(\d+\)\s*/, '');

        return title.indexOf(' :: ') > -1 ? title.split(' :: ')[0] : title;
    }

    function task_url(task) {
        var base = String(rcmail.env.comm_path || '?_task=mail');

        return base.replace(/_task=[a-z0-9_-]+/i, '_task=' + task);
    }

    function refresh_logo() {
        var src = $('#layout-menu #logo').attr('src');

        if (src) {
            $('#of-topbar .of-brand img').attr('src', src);
        }
    }

    function build_topbar() {
        var body = $(document.body);

        if (is_frame || !$('#layout').length || body.is('.task-login, .task-error-login, .task-logout')) {
            return;
        }

        var bar = $('<header id="of-topbar" role="banner">'),
            start = $('<div class="of-topbar-start">'),
            center = $('<div class="of-topbar-center" role="search">'),
            end = $('<div class="of-topbar-end">'),
            logo = $('#layout-menu #logo'),
            brand = $('<a class="of-brand">').attr('href', task_url('mail'));

        $('<button type="button" class="of-tbtn of-hamburger" aria-controls="layout-sidebar">')
            .attr({ title: t('menu'), 'aria-expanded': 'true' })
            .append($('<span class="inner">').text(t('menu')))
            .appendTo(start);

        if (logo.length) {
            $('<img alt="">').attr('src', logo.attr('src')).appendTo(brand);
        }

        $('<span>').text(product_name()).appendTo(brand);
        brand.appendTo(start);

        $('<div class="of-identity">').appendTo(end);

        $('<a class="of-tbtn of-settings">')
            .attr({ href: task_url('settings'), title: t('settings') })
            .on('click', function (e) {
                return rcmail.command('settings', '', this, e);
            })
            .append($('<span class="inner">').text(t('settings')))
            .appendTo(end);

        bar.append(start, center, end).insertBefore('#layout');
        body.addClass('of-has-topbar');

        // Elements que es mouen a la capçalera (cerca i identitat)
        if (body.is('.task-mail.action-none, .task-addressbook.action-none')) {
            register_move($('#layout-list > .searchbar').first(), center);
        }

        if (body.is('.task-mail')) {
            var ident = $('#layout-sidebar > .header > #identity_switch_menu');

            if (!ident.length) {
                ident = $('#layout-sidebar > .header > .header-title.username');
            }

            register_move(ident.first(), end.find('.of-identity'));
        }

        relocate();

        // L'Elastic canvia la classe de l'<html> en redimensionar (layout-large/normal/small/phone)
        if (window.MutationObserver) {
            new MutationObserver(relocate).observe(html, { attributes: true, attributeFilter: ['class'] });
        }

        // identity_switch: obre el desplegable alineat sota el botó
        $(document).on('click', '#of-topbar #identity_switch_menu', function () {
            var rect = this.getBoundingClientRect();

            $('#identity_switch_dropdown').css('right', Math.max(8, window.innerWidth - rect.right) + 'px');
        });
    }

    function register_move(node, target) {
        if (node && node.length) {
            moved.push({ node: node, target: target, placeholder: $(document.createComment('outlook_fluent')).insertBefore(node) });
        }
    }

    function topbar_mode() {
        return /\blayout-(large|normal)\b/.test(html.className);
    }

    function relocate() {
        var into_topbar = topbar_mode();

        $.each(moved, function (i, m) {
            var in_bar = $.contains(m.target[0], m.node[0]);

            if (into_topbar && !in_bar) {
                m.target.append(m.node);
            } else if (!into_topbar && in_bar) {
                m.node.insertAfter(m.placeholder);
            }
        });
    }

    /* ------------------------------------------------------------------ *
     * Inici
     * ------------------------------------------------------------------ */
    prefs = load_prefs();

    window.OutlookFluent = {
        get: function () {
            return $.extend({}, prefs);
        },
        set: save,
        apply: function () {
            apply(prefs);
        },
        defaults: $.extend({}, DEFAULTS),
        valid: VALID,
        t: t,
    };

    apply(prefs);

    $(function () {
        build_topbar();

        if (is_frame) {
            return;
        }

        // L'usuari fa servir el botó "Mode fosc" del menú de l'Elastic: es desa com a preferència
        $('#taskmenu a.theme').on('click', function () {
            // l'Elastic ja ha canviat la classe en aquest punt
            save('theme', /\bdark-mode\b/.test(html.className) ? 'dark' : 'light');
        });

        // Canvi del tema del sistema: l'Elastic el segueix sempre; si l'usuari ha fixat
        // clar o fosc, es torna a aplicar la seva tria.
        if (media) {
            var on_change = function () {
                apply(prefs);
            };

            if (media.addEventListener) {
                media.addEventListener('change', on_change);
            } else if (media.addListener) {
                media.addListener(on_change);
            }
        }
    });
})(window, document, window.jQuery);
