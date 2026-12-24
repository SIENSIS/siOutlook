/**
 * si_outlook_fluent — JS auxiliar del tema (Roundcube 1.7.7, fill d'Elastic)
 *
 * No substitueix ni modifica ui.js / app.js: s'executa després i només
 *  - aplica les preferències visuals com a atributs data-* al <body>;
 *  - sincronitza el tema clar/fosc amb el mecanisme nadiu de l'Elastic (cookie colorMode + html.dark-mode);
 *  - construeix la capçalera superior (#of-topbar) i hi MOU (no clona) la cerca i el selector d'identitat,
 *    i els retorna al seu lloc en pantalles petites, perquè l'Elastic i els plugins continuïn funcionant.
 *
 * Preferències (vegeu també el plugin si_outlook_fluent_prefs):
 *   theme   : light | dark | auto
 *   accent  : orange | blue | green | purple | charcoal   (orange = taronja siensis, per defecte)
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
        STORE_KEY = 'si_outlook_fluent.prefs',
        DEFAULTS = { theme: 'auto', accent: 'orange', layout: 'three', density: 'comfortable' },
        VALID = {
            theme: ['light', 'dark', 'auto'],
            accent: ['orange', 'blue', 'green', 'purple', 'charcoal'],
            layout: ['three', 'bottom', 'focus'],
            density: ['comfortable', 'compact'],
        },
        media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null,
        is_frame = /\biframe\b/.test(html.className),
        prefs = {},
        moved = [];

    /* ------------------------------------------------------------------ *
     * Textos (el plugin si_outlook_fluent_prefs n'aporta la traducció completa;
     * aquests són el recurs quan el plugin no està actiu)
     * ------------------------------------------------------------------ */
    var TEXTS = {
        ca: { act_junk: 'Marca com a correu brossa', act_notjunk: 'No és correu brossa', act_print: 'Imprimeix', act_toolbar: 'Accions del missatge', act_reply: 'Respon', act_replyall: 'Respon a tots', act_forward: 'Reenvia', act_delete: 'Suprimeix', act_archive: 'Arxiva', act_unread: 'Marca com a no llegit', act_read: 'Marca com a llegit', menu: 'Mostra/amaga les carpetes', settings: 'Configuració', quick: 'Aparença', newmail: 'Correu nou', folders: 'Carpetes', otheraccounts: 'no llegits en altres comptes', unreadtotal: 'no llegits en total' },
        es: { act_junk: 'Marcar como correo no deseado', act_notjunk: 'No es correo no deseado', act_print: 'Imprimir', act_toolbar: 'Acciones del mensaje', act_reply: 'Responder', act_replyall: 'Responder a todos', act_forward: 'Reenviar', act_delete: 'Eliminar', act_archive: 'Archivar', act_unread: 'Marcar como no leído', act_read: 'Marcar como leído', menu: 'Mostrar/ocultar carpetas', settings: 'Configuración', quick: 'Apariencia', newmail: 'Correo nuevo', folders: 'Carpetas', otheraccounts: 'no leídos en otras cuentas', unreadtotal: 'no leídos en total' },
        en: { act_junk: 'Mark as junk', act_notjunk: 'Not junk', act_print: 'Print', act_toolbar: 'Message actions', act_reply: 'Reply', act_replyall: 'Reply all', act_forward: 'Forward', act_delete: 'Delete', act_archive: 'Archive', act_unread: 'Mark as unread', act_read: 'Mark as read', menu: 'Show/hide folders', settings: 'Settings', quick: 'Appearance', newmail: 'New mail', folders: 'Folders', otheraccounts: 'unread in other accounts', unreadtotal: 'unread in total' },
    };

    function t(key) {
        var label = 'si_outlook_fluent_prefs.' + key,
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
        var server = rcmail.env.si_outlook_fluent_prefs, // l'injecta el plugin (font de veritat)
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

        $(document).trigger('si_outlook_fluent:apply', [p]);
    }

    function save(key, value) {
        if (!VALID[key] || $.inArray(value, VALID[key]) < 0) {
            return;
        }

        prefs[key] = value;
        write_store(prefs);
        apply(prefs);

        // Desat al servidor (rcmail.save_pref) si el plugin si_outlook_fluent_prefs està actiu
        if (rcmail.env.si_outlook_fluent_prefs) {
            rcmail.env.si_outlook_fluent_prefs[key] = value;
            rcmail.save_pref({ name: 'si_outlook_fluent_' + key, value: value });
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
            var isw = $('#layout-sidebar > .header > #identity_switch_menu').first();

            if (isw.length) {
                // identity_switch: el selector es queda damunt de les carpetes (D-012)
                body.addClass('of-has-isw');
                isw.wrap('<span class="of-isw-wrap"></span>');
            } else {
                // Sense identity_switch, el nom d'usuari va a la capçalera superior
                register_move($('#layout-sidebar > .header > .header-title.username').first(), end.find('.of-identity'));
            }
        }

        relocate();

        // L'Elastic canvia la classe de l'<html> en redimensionar (layout-large/normal/small/phone)
        if (window.MutationObserver) {
            new MutationObserver(relocate).observe(html, { attributes: true, attributeFilter: ['class'] });
        }

        // identity_switch: el desplegable (position:fixed al plugin) s'obre just sota el selector,
        // amb la seva amplada; el plugin el mostra/amaga en el mateix clic.
        $(document).on('click', '#identity_switch_menu', function () {
            var rect = this.getBoundingClientRect(),
                width = Math.max(rect.width, 220);

            $('#identity_switch_dropdown').css({
                top: Math.round(rect.bottom + 4) + 'px',
                left: Math.round(Math.min(rect.left, window.innerWidth - width - 8)) + 'px',
                right: 'auto',
                width: Math.round(width) + 'px',
            });
        });

        init_identity_unread();
    }

    /* ------------------------------------------------------------------ *
     * identity_switch: no llegits al selector tancat (D-014)
     *  - dins del selector, a la dreta: els del compte actual (Safata d'entrada,
     *    el mateix número que mostra la llista de carpetes);
     *  - bombolla a la cantonada: el total de TOTS els comptes (actual + altres),
     *    només si hi ha no llegits en altres comptes;
     *  - tooltip amb el desglossament per compte.
     * Els dels altres comptes es llegeixen dels comptadors que identity_switch
     * escriu a #identity_switch_unseen_<iid> (MutationObserver).
     * ------------------------------------------------------------------ */
    function init_identity_unread() {
        var menu = $('#identity_switch_menu'),
            dropdown = $('#identity_switch_dropdown');

        if (!menu.length || !dropdown.length || !window.MutationObserver) {
            return;
        }

        var local = $('<span class="of-isw-local" aria-hidden="true" hidden>'),
            badge = $('<span class="of-isw-total" aria-hidden="true" hidden>'),
            voice = $('<span class="voice" aria-live="polite">'),
            fmt = function (n) {
                return n > 999 ? '999+' : String(n);
            },
            // Fila del compte actiu. Mètode principal: el plugin crida
            // identity_switch_toggle_menu(<fila> * <alçada de fila>) i l'alçada és el line-height
            // del desplegable. Alternativa: comparar amb el text del botó (primer text no buit).
            active_index = function () {
                var m = /identity_switch_toggle_menu\(\s*(\d+)\s*\)/.exec(menu.attr('onclick') || ''),
                    size = parseInt(dropdown[0].style.lineHeight, 10);

                if (m && size > 0 && parseInt(m[1], 10) % size === 0) {
                    return parseInt(m[1], 10) / size;
                }

                return -1;
            },
            active_label = function () {
                var nodes = menu[0].childNodes;

                for (var i = 0; i < nodes.length; i++) {
                    if (nodes[i].nodeType == 3 && $.trim(nodes[i].nodeValue)) {
                        return $.trim(nodes[i].nodeValue);
                    }
                }

                return '';
            },
            current_unread = function () {
                var counts = rcmail.env.unread_counts || {};

                return parseInt(counts.INBOX, 10) || 0;
            },
            update = function () {
                var rows = dropdown.find('li'),
                    idx = active_index(),
                    active = active_label(),
                    mine = current_unread(),
                    others = 0,
                    parts = [];

                if (idx < 0 || idx >= rows.length) {
                    idx = -1;
                    rows.each(function (i) {
                        if ($.trim($(this).find('a').clone().children().remove().end().text()) === active) {
                            idx = i;
                            return false;
                        }
                    });
                }

                rows.each(function (i) {
                    var n = parseInt($.trim($(this).find('.unseen').text()), 10) || 0,
                        label = $.trim($(this).find('a').clone().children().remove().end().text()),
                        is_active = i === idx;

                    $(this).toggleClass('of-isw-active', is_active);

                    // comptador propi del compte actiu (Safata d'entrada actual)
                    var own = $(this).find('a > .of-isw-mine');

                    if (is_active) {
                        if (!own.length) {
                            own = $('<span class="of-isw-mine">').appendTo($(this).children('a'));
                        }
                        if (own.text() !== fmt(mine)) {
                            own.text(fmt(mine));
                        }
                        own.prop('hidden', mine === 0);
                    } else {
                        own.remove();
                    }

                    if (is_active) {
                        parts.unshift(label + ' ' + mine);
                    } else if (n > 0) {
                        others += n;
                        parts.push(label + ' ' + n);
                    }
                });

                var total = mine + others,
                    title = total ? fmt(total) + ' ' + t('unreadtotal') + ' · ' + parts.join(' · ') : '';

                local.prop('hidden', mine === 0).text(fmt(mine));
                badge.prop('hidden', others === 0).text(fmt(total));
                menu.attr('title', title);
                voice.text(title);
            };

        // L'update també escriu dins del desplegable (comptador del compte actiu): es desconnecta
        // l'observador mentre s'actualitza per no tornar-se a disparar en bucle.
        var observer = new MutationObserver(function () {
                refresh();
            }),
            observe = function () {
                observer.observe(dropdown[0], { subtree: true, childList: true, characterData: true });
            },
            refresh = function () {
                observer.disconnect();
                try {
                    update();
                } finally {
                    observe();
                }
            };

        // El número del compte actual va DINS del botó (no pot quedar fora de la píndola);
        // pointer-events:none perquè el clic arribi al botó del plugin.
        menu.append(local);
        menu.after(badge, voice); // dins de .of-isw-wrap
        rcmail.addEventListener('set-unread-count', refresh);
        refresh();

        // identity_switch només fa la comprovació immediata dels altres comptes el primer cop
        // (desa una marca "init"); després espera l'interval de refresc i, mentrestant, mostra
        // els valors desats. En obrir el correu es demana al mateix plugin que els comprovi ara,
        // esglaonadament i com a màxim un cop per minut (es recorda a sessionStorage).
        check_other_accounts(dropdown, active_index);
    }

    function check_other_accounts(dropdown, active_index) {
        var KEY = 'si_outlook_fluent.isw_checked',
            now = Date.now(),
            last = 0;

        if (typeof window.identity_switch_check_newmail !== 'function') {
            return;
        }

        try {
            last = parseInt(window.sessionStorage.getItem(KEY), 10) || 0;
        } catch (e) { /* ignore */ }

        if (now - last < 60000) {
            return;
        }

        try {
            window.sessionStorage.setItem(KEY, String(now));
        } catch (e) { /* ignore */ }

        var active = active_index(),
            delay = 300;

        dropdown.find('li').each(function (i) {
            var m = /identity_switch_run\(\s*(\d+)\s*\)/.exec($(this).attr('onclick') || '');

            if (m && i !== active) {
                setTimeout(window.identity_switch_check_newmail, delay, m[1]);
                delay += 1200; // una connexió IMAP cada vegada
            }
        });
    }

    function register_move(node, target) {
        if (node && node.length) {
            moved.push({ node: node, target: target, placeholder: $(document.createComment('si_outlook_fluent')).insertBefore(node) });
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

        // Fragments del cos (D-007): els envia el plugin si_outlook_fluent_prefs amb cada llistat
        rcmail.addEventListener('plugin.si_outlook_fluent_previews', function (data) {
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
     * Panell ràpid d'aparença (capçalera)
     * ------------------------------------------------------------------ */
    var QUICK_TEXTS = {
        ca: {
            appearance: 'Aparença', allsettings: 'Totes les opcions',
            theme: 'Tema de color', theme_light: 'Clar', theme_dark: 'Fosc', theme_auto: 'Automàtic (sistema)',
            accent: 'Color d\'accent', accent_orange: 'Taronja siensis', accent_blue: 'Blau Outlook', accent_green: 'Verd', accent_purple: 'Lila', accent_charcoal: 'Carbó',
            layout: 'Disposició', layout_three: '3 columnes clàssiques', layout_bottom: 'Panell de lectura inferior', layout_focus: 'Vista enfocada / compacta',
            density: 'Densitat de la llista', density_comfortable: 'Còmoda (amb previsualització)', density_compact: 'Compacta',
        },
        es: {
            appearance: 'Apariencia', allsettings: 'Todas las opciones',
            theme: 'Tema de color', theme_light: 'Claro', theme_dark: 'Oscuro', theme_auto: 'Automático (sistema)',
            accent: 'Color de acento', accent_orange: 'Naranja siensis', accent_blue: 'Azul Outlook', accent_green: 'Verde', accent_purple: 'Lila', accent_charcoal: 'Carbón',
            layout: 'Disposición', layout_three: '3 columnas clásicas', layout_bottom: 'Panel de lectura inferior', layout_focus: 'Vista enfocada / compacta',
            density: 'Densidad de la lista', density_comfortable: 'Cómoda (con vista previa)', density_compact: 'Compacta',
        },
        en: {
            appearance: 'Appearance', allsettings: 'All settings',
            theme: 'Color theme', theme_light: 'Light', theme_dark: 'Dark', theme_auto: 'Automatic (system)',
            accent: 'Accent color', accent_orange: 'siensis orange', accent_blue: 'Outlook blue', accent_green: 'Green', accent_purple: 'Purple', accent_charcoal: 'Charcoal',
            layout: 'Layout', layout_three: 'Classic 3 columns', layout_bottom: 'Reading pane at the bottom', layout_focus: 'Focused / compact view',
            density: 'List density', density_comfortable: 'Comfortable (with preview)', density_compact: 'Compact',
        },
    };

    function qt(key) {
        var txt = rcmail.labels && rcmail.labels['si_outlook_fluent_prefs.' + key];

        if (txt) {
            return txt;
        }

        var lang = String(rcmail.env.locale || 'en').substr(0, 2);

        return (QUICK_TEXTS[lang] || QUICK_TEXTS.en)[key] || key;
    }

    function build_quickpanel() {
        var end = $('#of-topbar .of-topbar-end');

        if (!end.length) {
            return;
        }

        var btn = $('<button type="button" class="of-tbtn of-quick" aria-haspopup="dialog" aria-expanded="false" aria-controls="of-quickpanel">')
                .attr('title', qt('appearance'))
                .append($('<span class="inner">').text(qt('appearance'))),
            panel = $('<div id="of-quickpanel" role="dialog" aria-modal="false" hidden>')
                .attr('aria-label', qt('appearance')),
            groups = [
                { key: 'theme', type: 'segmented' },
                { key: 'accent', type: 'swatch' },
                { key: 'layout', type: 'cards' },
                { key: 'density', type: 'segmented' },
            ];

        $('<div class="of-qp-title">').text(qt('appearance')).appendTo(panel);

        $.each(groups, function (i, g) {
            var group = $('<div class="of-qp-group" role="radiogroup">').addClass('of-qp-' + g.type),
                label_id = 'of-qp-label-' + g.key;

            $('<div class="of-qp-label">').attr('id', label_id).text(qt(g.key)).appendTo(panel);
            group.attr('aria-labelledby', label_id);

            $.each(VALID[g.key], function (j, value) {
                var opt = $('<button type="button" role="radio" class="of-qp-opt">')
                    .attr({ 'data-key': g.key, 'data-value': value, title: qt(g.key + '_' + value) })
                    .addClass('of-qp-' + g.key + '-' + value);

                if (g.type == 'swatch') {
                    opt.append($('<span class="of-qp-dot" aria-hidden="true">'))
                        .append($('<span class="inner">').text(qt(g.key + '_' + value)));
                } else if (g.type == 'cards') {
                    opt.append($('<span class="of-qp-mini" aria-hidden="true"><i></i><i></i><i></i></span>'))
                        .append($('<span class="of-qp-text">').text(qt(g.key + '_' + value)));
                } else {
                    opt.text(qt(g.key + '_' + value));
                }

                group.append(opt);
            });

            panel.append(group);
        });

        $('<a class="of-qp-more">')
            .attr('href', task_url('settings') + '&_action=preferences')
            .text(qt('allsettings'))
            .on('click', function (e) {
                close();
                rcmail.command('preferences', '', this, e);
                return false;
            })
            .appendTo(panel);

        var sync = function () {
            panel.find('.of-qp-opt').each(function () {
                var on = prefs[$(this).data('key')] == $(this).data('value');

                $(this).attr({ 'aria-checked': on ? 'true' : 'false', tabindex: on ? 0 : -1 }).toggleClass('selected', on);
            });
        };

        var open = function () {
            sync();
            panel.prop('hidden', false);
            btn.attr('aria-expanded', 'true');
            panel.find('.of-qp-opt.selected').first().focus();
        };

        var close = function (refocus) {
            if (panel.prop('hidden')) {
                return;
            }

            panel.prop('hidden', true);
            btn.attr('aria-expanded', 'false');

            if (refocus) {
                btn.focus();
            }
        };

        btn.on('click', function (e) {
            e.stopPropagation();

            if (panel.prop('hidden')) {
                open();
            } else {
                close();
            }
        });

        panel.on('click', '.of-qp-opt', function () {
            save($(this).data('key'), String($(this).data('value')));
            sync();
            $(this).focus();
        });

        // Navegació amb fletxes dins de cada grup (patró radiogroup)
        panel.on('keydown', '.of-qp-opt', function (e) {
            var opts = $(this).closest('.of-qp-group').find('.of-qp-opt'),
                idx = opts.index(this),
                next = null;

            if (e.key == 'ArrowRight' || e.key == 'ArrowDown') {
                next = opts.eq((idx + 1) % opts.length);
            } else if (e.key == 'ArrowLeft' || e.key == 'ArrowUp') {
                next = opts.eq((idx - 1 + opts.length) % opts.length);
            }

            if (next) {
                next.click();
                e.preventDefault();
            }
        });

        $(document).on('keydown', function (e) {
            if (e.key == 'Escape') {
                close(true);
            }
        }).on('click', function (e) {
            if (!$(e.target).closest('#of-quickpanel').length) {
                close();
            }
        });

        // Clic dins d'un iframe (previsualització) també tanca el panell
        $(window).on('blur', function () {
            close();
        });

        btn.insertBefore(end.children('.of-settings'));
        panel.appendTo(document.body);
        $(document).on('si_outlook_fluent:apply', sync);
    }

    /* ------------------------------------------------------------------ *
     * show_folder_size: accés directe al peu del panell de carpetes
     * (executa l'ordre del mateix plugin; no se'n duplica la lògica)
     * ------------------------------------------------------------------ */
    function init_folder_footer() {
        var item = $('#mailboxoptions-menu a.show-folder-size').first(),
            footer = $('#layout-sidebar > .footer');

        if (!item.length || !footer.length || footer.find('.of-foldersize').length) {
            return;
        }

        $('<a class="of-foldersize" href="#" role="button">')
            .text($.trim(item.text()))
            .attr('title', $.trim(item.text()))
            .on('click', function (e) {
                return rcmail.command('plugin.show_folder_size.show-data', '', this, e);
            })
            .appendTo(footer);

        footer.removeClass('hidden');
    }

    /* ------------------------------------------------------------------ *
     * Vista enfocada: botó hamburguesa
     * ------------------------------------------------------------------ */
    var COLLAPSE_KEY = 'si_outlook_fluent.sidebar_collapsed';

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

        $(document).on('si_outlook_fluent:apply', update);
        update();
    }

    /* ------------------------------------------------------------------ *
     * Botons d'acció dins del missatge que es llegeix (com l'Outlook web, D-021):
     * a la capçalera, només icones (amb title): Respon, Respon a tots, Reenvia |
     * Suprimeix, Arxiva, Marca com a no llegit; i, sota el cos, Respon / Respon a tots /
     * Reenvia amb text. A la previsualització les ordres les executa la finestra principal
     * (actuen sobre el missatge seleccionat, que és el que es veu); a la vista completa
     * (_action=show), aquesta mateixa.
     * ------------------------------------------------------------------ */
    function message_target() {
        try {
            if (rcmail.env.action == 'preview' && parent !== window && parent.rcmail
                && parent.rcmail.env.task == 'mail' && parent.rcmail.message_list) {
                return parent.rcmail;
            }
        } catch (e) { /* origen diferent */ }

        return rcmail;
    }

    function message_is_unread(rc) {
        var row = rc.message_list && rc.message_list.rows && rc.message_list.rows[rcmail.env.uid];

        return !!(row && row.unread);
    }

    function init_message_actions() {
        var header = $('#message-header > .header');

        if (!header.length || !rcmail.env.uid || header.find('.of-msg-actions').length) {
            return;
        }

        // Correus que encara no s'han enviat (Programats) o esborranys: no tenen sentit aquí
        if (rcmail.env.mailbox && (rcmail.env.mailbox == rcmail.env.drafts_mailbox
            || rcmail.env.mailbox == rcmail.env.si_send_later_mbox)) {
            return;
        }

        var rc = message_target(),
            enabled = function (cmd) {
                return !!(rc.commands && rc.commands[cmd]);
            },
            run = function (cmd, prop) {
                if (!enabled(cmd)) {
                    return;
                }
                rc.command(cmd, prop || '');
            },
            make = function (cls, key, onclick, with_text) {
                var a = $('<a href="#" role="button" class="of-act">')
                    .addClass('of-act-' + cls)
                    .attr({ title: t(key), 'aria-label': t(key) })
                    .on('click', function (e) {
                        e.preventDefault();
                        onclick($(this));
                    });

                if (with_text) {
                    a.append($('<span class="inner">').text(t(key)));
                }

                return a;
            },
            bar = $('<div class="of-msg-actions" role="toolbar">').attr('aria-label', t('act_toolbar')),
            reply_buttons = function (with_text) {
                return [
                    make('reply', 'act_reply', function () { run('reply'); }, with_text),
                    make('replyall', 'act_replyall', function () { run('reply-all'); }, with_text),
                    make('forward', 'act_forward', function () { run('forward'); }, with_text),
                ];
            },
            unread = make('unread', 'act_unread', function (btn) {
                var to_unread = !btn.hasClass('of-act-read');

                if (rc === rcmail) {
                    rcmail.command('mark', to_unread ? 'unread' : 'read');
                } else {
                    rc.mark_message(to_unread ? 'unread' : 'read', rcmail.env.uid);
                }
                set_unread_state(to_unread);
            }),
            set_unread_state = function (is_unread) {
                var key = is_unread ? 'act_read' : 'act_unread';

                unread.toggleClass('of-act-read', is_unread).attr({ title: t(key), 'aria-label': t(key) });
            };

        bar.append(reply_buttons(false))
            .append('<span class="of-act-sep" aria-hidden="true"></span>')
            .append(make('delete', 'act_delete', function () { run('delete'); }));

        if (rc.env.archive_folder && rcmail.env.mailbox != rc.env.archive_folder) {
            bar.append(make('archive', 'act_archive', function () { run('plugin.archive'); }));
        }

        // Correu brossa (plugin markasjunk): a la carpeta de brossa, "No és brossa"
        if (rc.commands && 'plugin.markasjunk.junk' in rc.commands) {
            if (rc.env.markasjunk_spam_mailbox && rcmail.env.mailbox == rc.env.markasjunk_spam_mailbox) {
                bar.append(make('notjunk', 'act_notjunk', function () { run('plugin.markasjunk.not_junk'); }));
            } else {
                bar.append(make('junk', 'act_junk', function () { run('plugin.markasjunk.junk'); }));
            }
        }

        bar.append(unread);

        if (rc.commands && 'print' in rc.commands) {
            bar.append(make('print', 'act_print', function () { run('print'); }));
        }

        set_unread_state(message_is_unread(rc));
        header.addClass('of-has-actions').prepend(bar);

        // Barra sota el cos del missatge: respondre i suprimir
        if (!$('.of-msg-replybar').length && $('#messagebody').length) {
            $('<div class="of-msg-replybar">')
                .append(reply_buttons(true))
                .append(make('delete', 'act_delete', function () { run('delete'); }, true))
                .insertAfter('#messagebody');
        }

        // Ordres no disponibles (p. ex. sense identitat per reenviar): botó desactivat
        bar.add('.of-msg-replybar').find('a.of-act').each(function () {
            var cmd = { reply: 'reply', replyall: 'reply-all', forward: 'forward', delete: 'delete', archive: 'plugin.archive',
                junk: 'plugin.markasjunk.junk', notjunk: 'plugin.markasjunk.not_junk', print: 'print' }[
                (this.className.match(/of-act-(\w+)/) || [])[1]];

            if (cmd && !enabled(cmd)) {
                $(this).addClass('disabled').attr('aria-disabled', 'true');
            }
        });
    }

    /* ------------------------------------------------------------------ *
     * Inici
     * ------------------------------------------------------------------ */
    /* ------------------------------------------------------------------ *
     * Menú flotant de la fila (Roundcube 1.7: mida + bandera + paperera)
     * El menú queda just a sobre del punt de "no llegit" i el tapa. S'hi afegeixen els
     * botons "Marca com a llegit / no llegit" que l'Elastic ja té previstos (comentats),
     * de manera que l'acció continua a l'abast. L'Elastic mateix n'ensenya el que toca
     * (read si el missatge no està llegit, unread si ho està).
     * Cal registrar-ho abans que ui.js inicialitzi la llista (document ready).
     * ------------------------------------------------------------------ */
    var hover_record = null;

    rcmail.addEventListener('skin-message-list-hover-menu-init', function (e) {
        var menu = e && e.menu;

        if (!menu || menu.find('a.read').length) {
            return;
        }

        var hide = function () {
                menu.css({ top: '-1000px' });
            },
            button = function (flag, label) {
                return $('<a class="button" href="#" role="button">')
                    .addClass(flag)
                    .attr({ 'data-flag': flag, title: rcmail.gettext(label) })
                    .on('click', function (ev) {
                        ev.preventDefault();
                        if (hover_record) {
                            rcmail.mark_message(flag, hover_record.uid);
                        }
                        hide();
                    });
            };

        menu.addClass('of-hover-menu');
        button('read', 'markasread').insertBefore(menu.find('a.flag'));
        button('unread', 'markasunread').addClass('d-none').insertBefore(menu.find('a.flag'));
    });

    rcmail.addEventListener('skin-message-list-hover-menu', function (e) {
        hover_record = e && e.record;
    });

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

        if (rcmail.env.task == 'mail' && (rcmail.env.action == 'preview' || rcmail.env.action == 'show')) {
            init_message_actions();
        }

        if (is_frame) {
            return;
        }

        build_ribbon();
        build_quickpanel();
        init_messagelist();
        init_hamburger();
        init_folder_footer();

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
