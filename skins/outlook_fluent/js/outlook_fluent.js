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
        ca: { menu: 'Mostra/amaga les carpetes', settings: 'Configuració', quick: 'Aparença', newmail: 'Correu nou', folders: 'Carpetes' },
        es: { menu: 'Mostrar/ocultar carpetas', settings: 'Configuración', quick: 'Apariencia', newmail: 'Correo nuevo', folders: 'Carpetas' },
        en: { menu: 'Show/hide folders', settings: 'Settings', quick: 'Appearance', newmail: 'New mail', folders: 'Folders' },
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
     * Ribbon (barra d'ordres) a la vista de correu
     * ------------------------------------------------------------------ */
    function build_ribbon() {
        var body = $(document.body),
            header = $('#layout-content > .header');

        var toolbar = header.children('.toolbar').first(); // l'Elastic converteix #mailtoolbar en ul#toolbar-menu

        if (is_frame || !body.is('.task-mail.action-none') || !toolbar.length) {
            return;
        }

        $('<a class="of-newmail" href="#" role="button">')
            .attr('title', rcmail.gettext('writenewmessage'))
            .append($('<span class="inner">').text(t('newmail')))
            .on('click', function (e) {
                return rcmail.command('compose', '', this, e);
            })
            .insertBefore(toolbar);

        $('<span class="of-sep" aria-hidden="true">').insertBefore(toolbar);

        body.addClass('of-ribbon');

        // Títol del panell de carpetes (el nom d'usuari ha anat a la capçalera)
        $('<span class="of-sidebar-title">').text(t('folders'))
            .prependTo('#layout-sidebar > .header');

        // Títol de la llista: nom de la carpeta actual
        var list_title = function () {
            var link = $('#mailboxlist li.mailbox.selected > a').first(),
                name = link.length ? link.clone().children().remove().end().text() : '';

            $('#layout-list > .header > .header-title').text($.trim(name));
        };

        rcmail.addEventListener('listupdate', list_title);
        list_title();
    }

    /* ------------------------------------------------------------------ *
     * Llista de missatges: avatars d'inicials i fragment del cos
     * ------------------------------------------------------------------ */
    var previews = {};

    function initials(name) {
        var words = $.trim(String(name || '').replace(/["'<>()\[\]]/g, ' ').replace(/@.*$/, ''))
            .split(/[\s._-]+/)
            .filter(function (w) {
                return w && /[0-9A-Za-zÀ-ÿ]/.test(w);
            });

        if (!words.length) {
            return '?';
        }

        var first = words[0].charAt(0),
            last = words.length > 1 ? words[words.length - 1].charAt(0) : (words[0].charAt(1) || '');

        return (first + last).toUpperCase();
    }

    function color_index(str) {
        var hash = 0;

        str = String(str || '').toLowerCase();

        for (var i = 0; i < str.length; i++) {
            hash = ((hash << 5) - hash + str.charCodeAt(i)) | 0;
        }

        return (Math.abs(hash) % 8) + 1;
    }

    function decorate_row(tr, uid) {
        var cell = $('td.subject', tr);

        if (!cell.length) {
            return;
        }

        if (!cell.children('.of-avatar').length) {
            var adr = $('span.fromto .adr', cell).first(),
                contact = adr.find('[title]').first(),
                name = $.trim(adr.text() || $('span.fromto', cell).text()),
                email = contact.attr('title') || name;

            $('<span class="of-avatar" aria-hidden="true">')
                .attr('data-of-c', color_index(email))
                .text(initials(name))
                .prependTo(cell);
        }

        if (!cell.children('.of-preview').length) {
            $('<span class="of-preview">').appendTo(cell);
        }

        if (uid && previews[uid] !== undefined) {
            cell.children('.of-preview').text(previews[uid]);
        }
    }

    function init_messagelist() {
        if (is_frame || !rcmail.message_list) {
            return;
        }

        rcmail.addEventListener('insertrow', function (e) {
            if (e.row && e.row.obj) {
                decorate_row(e.row.obj, e.uid);
            }
        });

        // Fragments del cos (D-007): els envia el plugin outlook_fluent_prefs amb cada llistat
        rcmail.addEventListener('plugin.outlook_fluent_previews', function (data) {
            $.extend(previews, data || {});

            $.each(data || {}, function (uid, text) {
                var row = rcmail.message_list.rows[uid];

                if (row && row.obj) {
                    decorate_row(row.obj, uid);
                }
            });
        });

        $.each(rcmail.message_list.rows || {}, function (uid, row) {
            if (row && row.obj) {
                decorate_row(row.obj, uid);
            }
        });
    }

    /* ------------------------------------------------------------------ *
     * Vista enfocada: botó hamburguesa
     * ------------------------------------------------------------------ */
    var COLLAPSE_KEY = 'outlook_fluent.sidebar_collapsed';

    function init_hamburger() {
        var body = $(document.body),
            btn = $('#of-topbar .of-hamburger'),
            collapsed;

        if (!btn.length) {
            return;
        }

        try {
            collapsed = window.localStorage.getItem(COLLAPSE_KEY);
        } catch (e) { /* ignore */ }

        // Per defecte, en entrar a la vista enfocada les carpetes es pleguen
        collapsed = collapsed === null || collapsed === undefined ? true : collapsed === '1';

        var update = function () {
            var on = prefs.layout == 'focus' && collapsed;

            body.toggleClass('of-sidebar-collapsed', on);
            btn.attr('aria-expanded', on ? 'false' : 'true');
        };

        btn.on('click', function () {
            // Pantalla gran: plega/desplega. Pantalla mitjana o petita: l'Elastic mostra
            // un sol panell; es fan servir els seus propis botons per anar a carpetes/llista.
            if (/\blayout-large\b/.test(html.className)) {
                collapsed = !collapsed;

                try {
                    window.localStorage.setItem(COLLAPSE_KEY, collapsed ? '1' : '0');
                } catch (e) { /* ignore */ }

                update();
            } else if ($('#layout-sidebar').is(':visible')) {
                $('#layout-sidebar a.back-list-button:visible, #layout-sidebar .header a.button.back-list-button').first().click();
            } else {
                $('#layout-list a.back-sidebar-button').first().click();
            }
        });

        $(document).on('outlook_fluent:apply', update);
        update();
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

        build_ribbon();
        init_messagelist();
        init_hamburger();

        // Quan es carrega qualsevol iframe (previsualització, diàlegs...) l'Elastic hi copia el
        // seu propi estat de color; s'hi torna a aplicar la preferència de l'usuari després.
        document.addEventListener('load', function (e) {
            var frame = e.target;

            if (frame && frame.tagName == 'IFRAME') {
                // després del gestor de l'Elastic (fase de captura => s'executaria abans)
                setTimeout(function () {
                    try {
                        apply_color_mode(is_dark(prefs), frame.contentWindow);
                    } catch (err) { /* origen diferent */ }
                }, 0);
            }
        }, true);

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
