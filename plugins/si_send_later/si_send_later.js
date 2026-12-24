/**
 * si_send_later — client: botó "Envia més tard" i franja de la carpeta Programats [D-018]
 *
 * Llicència: GPL-3.0-or-later
 */
(function () {
    if (!window.rcmail) {
        return;
    }

    var FIELD = '_si_send_later';

    function label(name, vars) {
        var text = rcmail.get_label(name, 'si_send_later');
        $.each(vars || {}, function (k, v) { text = text.replace('$' + k, v); });
        return text;
    }

    function lang() {
        return String(rcmail.env.locale || 'ca_ES').replace('_', '-');
    }

    function hour() {
        var h = parseInt(rcmail.env.si_send_later_hour, 10);
        return isNaN(h) ? 8 : h;
    }

    function hour_label() {
        return new Intl.DateTimeFormat(lang(), { hour: '2-digit', minute: '2-digit' })
            .format(new Date(2000, 0, 1, hour(), 0));
    }

    function fmt_long(date) {
        return new Intl.DateTimeFormat(lang(), {
            weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit'
        }).format(date);
    }

    function fmt_short(date) {
        return new Intl.DateTimeFormat(lang(), { weekday: 'short', day: 'numeric', month: 'short' }).format(date);
    }

    // Demà a l'hora configurada
    function tomorrow() {
        var d = new Date();
        d.setDate(d.getDate() + 1);
        d.setHours(hour(), 0, 0, 0);
        return d;
    }

    // Proper dilluns (mai avui) a l'hora configurada
    function monday() {
        var d = new Date(), add = (8 - d.getDay()) % 7 || 7;
        d.setDate(d.getDate() + add);
        d.setHours(hour(), 0, 0, 0);
        return d;
    }

    function pad(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function to_input(d) {
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate())
            + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    /**
     * Diàleg de data i hora. done(Date) en acceptar.
     */
    // Data màxima que admet la cua (enter de 32 bits)
    var MAX_TS = 2147483647;

    function pick_datetime(initial, title, done) {
        var min = new Date(Date.now() + 2 * 60000),
            input = $('<input type="datetime-local" class="form-control" required>')
                .attr({ min: to_input(min), max: to_input(new Date(MAX_TS * 1000)), value: to_input(initial || tomorrow()) }),
            content = $('<div class="si-send-later-dialog">').append(
                $('<label>').text(label('dialogtitle')).addClass('voice'), input
            );

        rcmail.simple_dialog(content, title || label('dialogtitle'), function (e, ref, dialog) {
            var value = input.val(), date = value ? new Date(value) : null;
            if (!date || isNaN(date.getTime()) || date.getTime() < Date.now() + 60000) {
                rcmail.display_message(rcmail.get_label('errorpast', 'si_send_later'), 'error');
                input.focus();
                return false;
            }
            if (date.getTime() > MAX_TS * 1000) {
                rcmail.display_message(rcmail.get_label('errordate', 'si_send_later'), 'error');
                input.focus();
                return false;
            }
            done(date);
            return true;
        }, { button: label('schedule'), button_class: 'mainaction save' });

        setTimeout(function () { input.focus(); }, 50);
    }

    /* ---------------------------------------------------------------------
     * Redacció
     * ------------------------------------------------------------------- */

    var pending = null;

    function set_field(ts) {
        var form = rcmail.gui_objects.messageform;
        if (!form) {
            return;
        }
        $(form).find('input[name="' + FIELD + '"]').remove();
        if (ts) {
            $('<input type="hidden">').attr({ name: FIELD, value: ts }).appendTo(form);
        }
    }

    function schedule(date) {
        pending = date;
        set_field(Math.floor(date.getTime() / 1000));
        rcmail.command('send', {});
    }

    function refresh_menu() {
        var menu = $('#si-send-later-menu'), t = tomorrow(), m = monday(), same = t.getTime() == m.getTime();

        menu.find('a.si-tomorrow .si-l').text(label('tomorrow', { hour: hour_label() }));
        menu.find('a.si-tomorrow .si-d').text(fmt_short(t));
        menu.find('a.si-monday .si-l').text(label('monday', { hour: hour_label() }));
        menu.find('a.si-monday .si-d').text(fmt_short(m));
        // Diumenge: "demà" ja és dilluns
        menu.find('a.si-monday').closest('li').toggle(!same);
    }

    function init_compose() {
        var button = $('a.si-send-later');
        if (!button.length) {
            return;
        }

        refresh_menu();
        button.on('mousedown keydown', refresh_menu);

        $('#si-send-later-menu').on('click', 'a[data-preset]', function (e) {
            e.preventDefault();
            var preset = $(this).data('preset');

            $('a.si-send-later').popover('hide');

            if (preset == 'tomorrow') {
                schedule(tomorrow());
            } else if (preset == 'monday') {
                schedule(monday());
            } else {
                pick_datetime(tomorrow(), null, schedule);
            }
        });

        // Un clic normal a "Envia" envia ara: es treu l'hora programada que hagués quedat
        $(document).on('click', 'button.send, a.send', function () {
            if (!$(this).hasClass('si-send-later')) {
                pending = null;
                set_field(null);
            }
        });

        // Missatge de confirmació amb la data prevista
        var orig = rcmail.sent_successfully;
        rcmail.sent_successfully = function (type, msg, folders, save_error) {
            if (pending) {
                msg = rcmail.get_label('scheduledfor', 'si_send_later').replace('$date', fmt_long(pending));
                pending = null;
            }
            return orig.call(rcmail, type, msg, folders, save_error);
        };
    }

    /* ---------------------------------------------------------------------
     * Missatge obert a Programats (vista prèvia o pantalla completa)
     * ------------------------------------------------------------------- */

    function init_banner() {
        var banner = $('#si-send-later-banner');
        if (!banner.length) {
            return;
        }

        var uid = rcmail.env.uid,
            post = function (action, data) {
                rcmail.http_post('plugin.si_send_later.' + action,
                    $.extend({ _uid: uid, _mbox: rcmail.env.mailbox }, data || {}),
                    rcmail.set_busy(true, 'loading'));
            };

        banner.on('click', 'button.si-cancel', function () {
            post('cancel');
        });

        banner.on('click', 'button.si-reschedule', function () {
            var ts = parseInt(banner.data('ts'), 10),
                current = ts && ts * 1000 > Date.now() + 60000 ? new Date(ts * 1000) : tomorrow();

            pick_datetime(current, $(this).text(), function (date) {
                post('reschedule', { _ts: Math.floor(date.getTime() / 1000) });
            });
        });
    }

    // Després de cancel·lar, reprogramar o passar a Enviats: es refresca la llista
    rcmail.addEventListener('plugin.si_send_later_done', function () {
        var target = window.parent && parent.rcmail && parent !== window ? parent.rcmail : rcmail;

        if (target.env.action == 'show' || rcmail.env.action == 'show') {
            target.list_mailbox(target.env.mailbox);
            return;
        }
        if (target.message_list) {
            if (rcmail !== target) {
                target.show_contentframe(false);
            }
            target.list_mailbox(target.env.mailbox, target.env.current_page);
        }
    });

    rcmail.addEventListener('init', function () {
        if (rcmail.env.action == 'compose') {
            init_compose();
        } else {
            init_banner();
        }
    });
})();
