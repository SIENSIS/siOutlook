/**
 * si_calendar — interfície del calendari (FullCalendar) [D-030]
 * Llicència: GPL-3.0-or-later
 */
(function (window, $) {
    'use strict';

    if (!window.rcmail || rcmail.env.task !== 'calendar') {
        return;
    }

    var calendar = null,
        cals = rcmail.env.si_calendar_calendars || [],
        pending = {},
        seq = 0,
        force = false,
        warned = false;

    function L(key, vars) {
        var t = rcmail.get_label(key, 'si_calendar');
        $.each(vars || {}, function (k, v) {
            t = t.replace('$' + k, v);
        });
        return t;
    }

    function cal_by_id(id) {
        for (var i = 0; i < cals.length; i++) {
            if (cals[i].id == id) {
                return cals[i];
            }
        }
        return null;
    }

    function writable() {
        return cals.filter(function (c) { return c.can_write; });
    }

    /* ---------------------------------------------------------------
     * Llista de calendaris
     * ------------------------------------------------------------- */
    function render_list() {
        var ul = $('#si-calendar-list').empty();

        $.each(cals, function (i, c) {
            var id = 'si-cal-' + c.id,
                li = $('<li role="option">').toggleClass('shared', c.shared).attr('aria-selected', c.visible ? 'true' : 'false'),
                box = $('<input type="checkbox">').attr('id', id).prop('checked', c.visible).css('--si-cal-color', c.color)
                    .on('change', function () {
                        c.visible = this.checked;
                        li.attr('aria-selected', c.visible ? 'true' : 'false');
                        rcmail.http_post('calendars', { _op: 'visible', _id: c.id, _visible: c.visible ? 1 : '' });
                        calendar && calendar.refetchEvents();
                    }),
                label = $('<label>').attr('for', id).append($('<span class="name">').text(c.name));

            if (!c.can_write) {
                label.append($('<span class="ro">').attr('title', L('readonly')).text(L('readonly')));
            }
            li.append(box, label);

            li.append($('<a href="#" class="color" role="button">').attr({ title: L('color'), 'aria-label': L('color') + ': ' + c.name })
                .on('click', function (e) {
                    e.preventDefault();
                    color_dialog(c);
                }));

            if (c.manual) {
                li.append($('<a href="#" class="remove" role="button">').attr({ title: L('remove'), 'aria-label': L('remove') })
                    .on('click', function (e) {
                        e.preventDefault();
                        if (confirm(L('removeconfirm', { name: c.name }))) {
                            rcmail.http_post('calendars', { _op: 'remove', _id: c.id }, rcmail.set_busy(true, 'loading'));
                        }
                    }));
            }
            ul.append(li);
        });

        $('.si-calendar-new').toggleClass('disabled', !writable().length);
    }

    /** Color del calendari (només es desa al webmail) [D-031] */
    var PALETTE = ['#0f6cbd', '#4f6bed', '#8764b8', '#c239b3', '#d13438', '#c25400', '#986f0b', '#107c10', '#038387', '#5c5c5c'];

    function color_dialog(c) {
        var chosen = null,
            custom = $('<input type="color" class="si-color-custom">').val(c.color),
            grid = $('<div class="si-color-grid" role="radiogroup">').attr('aria-label', L('color')),
            pick = function (col) {
                chosen = col;
                grid.find('button').each(function () {
                    $(this).attr('aria-checked', $(this).data('color') === col ? 'true' : 'false');
                });
            };

        $.each(PALETTE, function (i, col) {
            grid.append($('<button type="button" role="radio">').data('color', col).css('background', col).attr('aria-label', col)
                .on('click', function () { pick(col); custom.val(col); }));
        });
        custom.on('input change', function () { pick(this.value.toLowerCase()); });
        pick(String(c.color).toLowerCase());

        var body = $('<div class="si-color-dialog">').append(
            grid,
            $('<label class="si-color-other">').append(custom, $('<span>').text(L('othercolor'))),
            $('<p class="hint">').text(L('colorhint'))
        );

        if (c.custom_color) {
            body.append($('<a href="#" role="button" class="si-color-reset">').text(L('colordefault')).on('click', function (e) {
                e.preventDefault();
                rcmail.http_post('calendars', { _op: 'color', _id: c.id, _color: '' }, rcmail.set_busy(true, 'loading'));
                dialog.dialog('close');
            }));
        }

        var dialog = rcmail.simple_dialog(body, L('color') + ': ' + c.name, function () {
            if (chosen) {
                rcmail.http_post('calendars', { _op: 'color', _id: c.id, _color: chosen }, rcmail.set_busy(true, 'loading'));
            }
            return true;
        }, { button: L('save'), button_class: 'mainaction save', width: 380 });
    }

    /* ---------------------------------------------------------------
     * Formulari d'esdeveniment
     * ------------------------------------------------------------- */
    function pad(n) {
        return (n < 10 ? '0' : '') + n;
    }

    function ymd(d) {
        return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate());
    }

    function hm(d) {
        return pad(d.getHours()) + ':' + pad(d.getMinutes());
    }

    function parse_local(date, time) {
        var p = String(date).split('-'), t = String(time || '00:00').split(':');
        return new Date(+p[0], +p[1] - 1, +p[2], +t[0] || 0, +t[1] || 0, 0, 0);
    }

    function field(label, input) {
        var id = 'si-ev-' + (++seq);
        input.attr('id', id);
        return $('<div class="form-group row">').append(
            $('<label class="col-sm-4 col-form-label">').attr('for', id).text(label),
            $('<div class="col-sm-8">').append(input)
        );
    }

    /* ---------------------------------------------------------------
     * Repeticions [D-033]
     * ------------------------------------------------------------- */
    var DAYS = ['MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SU'];

    function day_name(i, style) {
        // 1 de gener del 2024 va ser dilluns
        return new Date(2024, 0, 1 + i).toLocaleDateString(rcmail.env.si_calendar_lang, { weekday: style || 'short' });
    }

    function repeat_summary(m) {
        if (!m) {
            return '';
        }
        if (m.custom) {
            return L('customrepeat');
        }
        var t = m.interval > 1 ? L('everyn', { n: m.interval, unit: L('unit_' + m.freq) }) : L(m.freq.toLowerCase());
        if (m.freq === 'WEEKLY' && m.byday && m.byday.length) {
            t += ': ' + m.byday.map(function (d) { return day_name(DAYS.indexOf(d)); }).join(', ');
        }
        if (m.end === 'count') {
            t += ' · ' + L('ntimes', { n: m.count });
        } else if (m.end === 'until' && m.until) {
            t += ' · ' + L('untildate', { date: parse_local(m.until).toLocaleDateString(rcmail.env.si_calendar_lang) });
        }
        return t;
    }

    /** Pregunta l'abast en un esdeveniment periòdic: cb('this' | 'future' | 'all'); cancel opcional */
    function ask_scope(kind, cb, cancel) {
        var done = false,
            btn = function (scope, cls) {
                return {
                    text: L('scope_' + scope),
                    'class': cls,
                    click: function () {
                        done = true;
                        $(this).dialog('close');
                        cb(scope);
                    }
                };
            };

        rcmail.show_popup_dialog($('<p>').text(L('scopequestion_' + kind)), L('scopetitle_' + kind), [
            btn('this', 'mainaction'), btn('future', ''), btn('all', ''),
            { text: rcmail.get_label('cancel'), 'class': 'cancel', click: function () { $(this).dialog('close'); } }
        ], {
            width: 520,
            close: function () {
                if (!done && cancel) {
                    cancel();
                }
            }
        });
    }

    /** Controls de repetició del formulari. Retorna { el, value() } */
    function repeat_controls(m, start) {
        var custom = m && m.custom,
            freq = $('<select class="custom-select si-rep-freq">'),
            interval = $('<input type="number" min="1" max="999" class="form-control si-rep-interval">').val(m && m.interval || 1),
            unit = $('<span class="si-rep-unit">'),
            days = $('<div class="si-rep-days" role="group">').attr('aria-label', L('ondays')),
            end = $('<select class="custom-select si-rep-end">'),
            count = $('<input type="number" min="1" max="9999" class="form-control si-rep-count">').val(m && m.count || 10),
            times = $('<span>').text(L('times')),
            until = $('<input type="date" class="form-control si-rep-until">'),
            more = $('<div class="si-rep-more">'),
            sel_days = m && m.byday && m.byday.length ? m.byday.slice() : [DAYS[(start.getDay() + 6) % 7]],
            days_touched = !!(m && m.byday && m.byday.length);

        freq.append($('<option value="none">').text(L('norepeat')));
        $.each(['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], function (i, f) {
            freq.append($('<option>').val(f).text(L(f.toLowerCase())));
        });
        if (custom) {
            freq.append($('<option value="custom">').text(L('customrepeat')));
        }
        freq.val(custom ? 'custom' : (m ? m.freq : 'none'));

        $.each(DAYS, function (i, d) {
            days.append($('<button type="button" class="si-rep-day">').text(day_name(i, 'narrow'))
                .attr({ 'aria-pressed': sel_days.indexOf(d) >= 0 ? 'true' : 'false', title: day_name(i, 'long'), 'data-day': d })
                .on('click', function () {
                    var on = $(this).attr('aria-pressed') !== 'true';
                    if (!on && days.find('[aria-pressed=true]').length < 2) {
                        return; // com a mínim un dia
                    }
                    $(this).attr('aria-pressed', on ? 'true' : 'false');
                    days_touched = true;
                }));
        });

        end.append($('<option value="never">').text(L('endnever')), $('<option value="count">').text(L('endcount')),
            $('<option value="until">').text(L('enduntil')));
        end.val(m && m.end || 'never');
        var u = new Date(start.getTime());
        u.setMonth(u.getMonth() + 3);
        until.val(m && m.until || ymd(u));

        more.append(
            $('<div class="si-rep-line">').append($('<span>').text(L('every')), interval, unit),
            $('<div class="si-rep-line si-rep-days-line">').append(days),
            $('<div class="si-rep-line">').append($('<span>').text(L('repeatends')), end, count, times, until)
        );

        var refresh = function () {
            var f = freq.val();
            more.prop('hidden', f === 'none' || f === 'custom');
            unit.text(f !== 'none' && f !== 'custom' ? L('unit_' + f) : '');
            more.find('.si-rep-days-line').prop('hidden', f !== 'WEEKLY');
            count.add(times).prop('hidden', end.val() !== 'count');
            until.prop('hidden', end.val() !== 'until');
        };
        freq.add(end).on('change', refresh);
        refresh();

        var el = $('<div class="si-rep">').append(freq, more);
        // Si no es toca la repetició d'un esdeveniment periòdic, es manté la que té (el servidor ajusta
        // el nombre de cops que queden en partir la sèrie)
        var dirty = false;
        el.on('change input click', 'select, input, button', function () { dirty = true; });
        if (custom) {
            el.append($('<p class="hint si-rep-note">').text(L('customrepeatnote')));
        }

        return {
            el: el,
            // Si l'usuari no ha triat els dies, el de la setmana segueix la data d'inici
            set_start: function (d) {
                if (!days_touched && d) {
                    var day = DAYS[(d.getDay() + 6) % 7];
                    days.find('.si-rep-day').each(function () {
                        $(this).attr('aria-pressed', $(this).data('day') === day ? 'true' : 'false');
                    });
                }
            },
            value: function () {
                var f = freq.val();
                if (m && !dirty) {
                    return 'custom';
                }
                if (f === 'none' || f === 'custom') {
                    return f;
                }
                var v = { freq: f, interval: Math.max(1, parseInt(interval.val(), 10) || 1), end: end.val() };
                if (f === 'WEEKLY') {
                    v.byday = days.find('[aria-pressed=true]').map(function () { return $(this).data('day'); }).get();
                }
                if (v.end === 'count') {
                    v.count = Math.max(1, parseInt(count.val(), 10) || 1);
                } else if (v.end === 'until') {
                    v.until = until.val();
                }
                return JSON.stringify(v);
            }
        };
    }

    function delete_event(p, scope) {
        rcmail.http_post('delete', { _calendar: p.calendar, _href: p.href, _scope: scope || 'all', _rid: p.rid === null || p.rid === undefined ? '' : p.rid },
            rcmail.set_busy(true, 'loading'));
    }

    /**
     * ev: { calendar, href, title, start (Date), end (Date), allDay, location, description }
     * (sense href = nou)
     */
    function edit_dialog(ev) {
        var list = writable();
        if (!list.length) {
            rcmail.display_message(L('errorreadonly'), 'error');
            return;
        }

        var allday_end = ev.allDay ? new Date(ev.end.getTime() - 86400000) : ev.end,
            title = $('<input type="text" class="form-control" required>').val(ev.title || ''),
            sel = $('<select class="custom-select">'),
            allday = $('<input type="checkbox" class="form-check-input">').prop('checked', !!ev.allDay),
            sdate = $('<input type="date" class="form-control" required>').val(ymd(ev.start)),
            stime = $('<input type="time" class="form-control">').val(hm(ev.start)),
            edate = $('<input type="date" class="form-control" required>').val(ymd(allday_end < ev.start ? ev.start : allday_end)),
            etime = $('<input type="time" class="form-control">').val(hm(ev.end)),
            loc = $('<input type="text" class="form-control">').val(ev.location || ''),
            desc = $('<textarea class="form-control" rows="4">').val(ev.description || ''),
            // Una sola ocurrència no té repetició pròpia
            rep = ev.scope === 'this' ? null : repeat_controls(ev.repeat || null, ev.start),
            sync_times = function () {
                stime.add(etime).prop('hidden', allday.prop('checked'));
            };

        $.each(list, function (i, c) {
            sel.append($('<option>').val(c.id).text(c.name));
        });
        sel.val(ev.calendar && cal_by_id(ev.calendar) && cal_by_id(ev.calendar).can_write ? ev.calendar : list[0].id);
        allday.on('change', sync_times);
        sync_times();
        sdate.on('change', function () {
            rep && this.value && rep.set_start(parse_local(this.value));
        });

        var form = $('<form class="propform si-calendar-form" onsubmit="return false">').append(
            field(L('evtitle'), title),
            field(L('calendar'), sel),
            $('<div class="form-group row">').append(
                $('<div class="col-sm-4">'),
                $('<div class="col-sm-8"><div class="form-check"></div></div>').find('.form-check').append(
                    allday.attr('id', 'si-ev-allday'), $('<label class="form-check-label" for="si-ev-allday">').text(L('allday'))
                ).end()
            ),
            field(L('starts'), $('<div class="si-dt">').append(sdate, stime)),
            field(L('ends'), $('<div class="si-dt">').append(edate, etime)),
            rep ? field(L('repeat'), rep.el) : null,
            field(L('location'), loc),
            field(L('description'), desc)
        );

        if (ev.href) {
            form.append($('<div class="si-calendar-delete">').append(
                $('<a href="#" class="btn btn-danger" role="button">').text(L('delete')).on('click', function (e) {
                    e.preventDefault();
                    if (ev.recurring) {
                        ask_scope('delete', function (scope) {
                            delete_event({ calendar: ev.calendar, href: ev.href, rid: ev.rid }, scope);
                            dialog.dialog('close');
                        });
                    } else if (confirm(L('deleteconfirm'))) {
                        delete_event({ calendar: ev.calendar, href: ev.href, rid: null }, 'all');
                        dialog.dialog('close');
                    }
                })
            ));
        }

        var dialog = rcmail.simple_dialog(form, ev.href ? (ev.scope === 'this' ? L('editoccurrence') : ev.recurring ? L('editseries') : L('editevent')) : L('newevent'), function () {
            var is_allday = allday.prop('checked'), data = {
                _calendar: sel.val(),
                _from_calendar: ev.href ? ev.calendar : '',
                _href: ev.href || '',
                _summary: title.val(),
                _location: loc.val(),
                _description: desc.val(),
                _allday: is_allday ? 1 : '',
                _repeat: rep ? rep.value() : 'custom',
                _scope: ev.scope || 'all',
                _rid: ev.rid === null || ev.rid === undefined ? '' : ev.rid
            };

            if (!sdate.val() || !edate.val()) {
                return false;
            }
            if (is_allday) {
                var e = parse_local(edate.val());
                e.setDate(e.getDate() + 1); // fi exclusiva
                data._start = sdate.val();
                data._end = ymd(e);
                if (data._end <= data._start) {
                    rcmail.display_message(L('errorend'), 'error');
                    return false;
                }
            } else {
                data._start = Math.floor(parse_local(sdate.val(), stime.val()).getTime() / 1000);
                data._end = Math.floor(parse_local(edate.val(), etime.val()).getTime() / 1000);
                if (data._end < data._start) {
                    rcmail.display_message(L('errorend'), 'error');
                    return false;
                }
            }
            rcmail.http_post('save', data, rcmail.set_busy(true, 'loading'));
            return true;
        }, { button: L('save'), button_class: 'mainaction save', width: 560 });

        setTimeout(function () { title.trigger('focus'); }, 50);
    }

    /**
     * Fitxa de l'esdeveniment en clicar-hi (com al Synology / Outlook): títol, calendari, organitzador,
     * quan, lloc i descripció, amb els botons d'editar i esborrar si es pot [D-032]
     */
    var popover = null,
        popover_closed_at = 0;

    function close_popover() {
        if (popover) {
            popover.remove();
            popover = null;
            $(document).off('.sicalpop');
        }
    }

    function when_text(fc) {
        var lang = rcmail.env.si_calendar_lang,
            day = { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' },
            time = { hour: '2-digit', minute: '2-digit' },
            end = fc.end;

        if (fc.allDay) {
            var last = end ? new Date(end.getTime() - 86400000) : fc.start;
            return fc.start.toLocaleDateString(lang, day)
                + (last > fc.start ? ' – ' + last.toLocaleDateString(lang, day) : '');
        }
        if (end && end.toDateString() !== fc.start.toDateString()) {
            return fc.start.toLocaleString(lang, $.extend({}, day, time)) + ' – ' + end.toLocaleString(lang, $.extend({}, day, time));
        }
        return fc.start.toLocaleDateString(lang, day) + ', ' + fc.start.toLocaleTimeString(lang, time)
            + (end ? ' – ' + end.toLocaleTimeString(lang, time) : '');
    }

    function show_popover(fc, el) {
        close_popover();

        var p = fc.extendedProps, c = cal_by_id(p.calendar) || {},
            editable = p.can_write,
            row = function (cls, text) {
                return $('<div class="row-item">').addClass(cls).append($('<span class="ico" aria-hidden="true">'), $('<span class="txt">').text(text));
            },
            body = $('<div class="si-pop-body">').append(
                $('<div class="si-pop-title">').append($('<span class="dot">').css('background', c.color), $('<h3>').text(fc.title)),
                $('<div class="si-pop-cal">').text(c.name || '')
            );

        if (p.organizer) {
            body.append(row('org', p.organizer));
        }
        body.append(row('when', when_text(fc)));
        if (p.repeat) {
            body.append(row('rep', repeat_summary(p.repeat)));
        }
        if (p.location) {
            body.append(row('loc', p.location));
        }
        if (p.description) {
            body.append(row('desc', p.description));
        }
        if (!p.can_write) {
            body.append($('<p class="note">').text(L('readonlynote')));
        }

        var actions = $('<div class="si-pop-actions">');
        if (editable) {
            actions.append(
                $('<button type="button" class="edit">').attr({ title: L('edit'), 'aria-label': L('edit') }).on('click', function () {
                    close_popover();
                    var open = function (scope) {
                        edit_dialog({
                            calendar: p.calendar, href: p.href, title: fc.title, start: fc.start,
                            end: fc.end || new Date(fc.start.getTime() + (fc.allDay ? 86400000 : 3600000)),
                            allDay: fc.allDay, location: p.location, description: p.description,
                            recurring: p.recurring, rid: p.rid, repeat: p.repeat, scope: scope
                        });
                    };
                    if (p.recurring) {
                        ask_scope('edit', open);
                    } else {
                        open('all');
                    }
                }),
                $('<button type="button" class="delete">').attr({ title: L('delete'), 'aria-label': L('delete') }).on('click', function () {
                    if (p.recurring) {
                        close_popover();
                        ask_scope('delete', function (scope) { delete_event(p, scope); });
                    } else if (confirm(L('deleteconfirm'))) {
                        close_popover();
                        delete_event(p, 'all');
                    }
                })
            );
        }
        actions.append($('<button type="button" class="close">').attr({ title: rcmail.get_label('close'), 'aria-label': rcmail.get_label('close') })
            .on('click', close_popover));

        popover = $('<div class="si-calendar-popover" role="dialog" aria-modal="false">').attr('aria-label', fc.title)
            .append(body, actions).appendTo(document.body);

        // Al costat de l'esdeveniment, dins la finestra (en pantalla petita el CSS el posa a baix)
        var r = el.getBoundingClientRect(), w = popover.outerWidth(), h = popover.outerHeight(),
            vw = window.innerWidth, vh = window.innerHeight,
            left = r.right + 8 + w <= vw - 8 ? r.right + 8 : Math.max(8, r.left - 8 - w),
            top = Math.min(Math.max(8, r.top), vh - h - 8);
        popover.css({ left: left, top: top });

        setTimeout(function () {
            $(document).on('mousedown.sicalpop touchstart.sicalpop', function (e) {
                if (popover && !$(e.target).closest('.si-calendar-popover, .ui-dialog').length) {
                    // El mateix clic no ha d'obrir també el formulari d'esdeveniment nou
                    popover_closed_at = Date.now();
                    close_popover();
                }
            }).on('keydown.sicalpop', function (e) {
                if (e.key === 'Escape') {
                    close_popover();
                    el.focus && el.focus();
                }
            });
        }, 0);
        // Focus a la fitxa (no a un botó, que mostraria el marc de focus en clicar amb el ratolí)
        popover.attr('tabindex', '-1').trigger('focus');
    }

    /** Arrossegar o canviar la durada */
    function moved(info) {
        var fc = info.event, p = fc.extendedProps, end = fc.end || new Date(fc.start.getTime() + (fc.allDay ? 86400000 : 3600000)),
            send = function (scope) {
                rcmail.http_post('save', {
                    _calendar: p.calendar, _href: p.href, _summary: fc.title, _location: p.location || '', _description: p.description || '',
                    _allday: fc.allDay ? 1 : '',
                    _start: fc.allDay ? ymd(fc.start) : Math.floor(fc.start.getTime() / 1000),
                    _end: fc.allDay ? ymd(end) : Math.floor(end.getTime() / 1000),
                    _repeat: 'custom', _scope: scope, _rid: p.rid === null || p.rid === undefined ? '' : p.rid
                }, rcmail.set_busy(true, 'loading'));
            };

        if (p.recurring) {
            ask_scope('move', send, function () { info.revert(); });
        } else {
            send('all');
        }
    }

    /* ---------------------------------------------------------------
     * Inici
     * ------------------------------------------------------------- */
    rcmail.addEventListener('plugin.si_calendar_events', function (data) {
        var p = pending[data.req];
        delete pending[data.req];
        if (data.calendars) {
            cals = data.calendars;
            render_list();
        }
        if (data.errors && !warned) {
            warned = true;
            rcmail.display_message(L('errorsync'), 'warning');
        }
        p && p.success(data.events || []);
    });

    rcmail.addEventListener('plugin.si_calendar_changed', function () {
        calendar && calendar.refetchEvents();
    });

    rcmail.addEventListener('plugin.si_calendar_calendars', function (data) {
        cals = data.calendars || [];
        render_list();
        calendar && calendar.refetchEvents();
    });

    rcmail.addEventListener('init', function () {
        render_list();

        if (!rcmail.env.si_calendar_configured) {
            $('#si-calendar-setup').prop('hidden', false);
            $('.si-calendar-new, .si-calendar-tools').hide();
            return;
        }

        calendar = new FullCalendar.Calendar(document.getElementById('si-calendar-view'), {
            locale: rcmail.env.si_calendar_lang,
            // En pantalla petita set columnes no hi caben: vista de dia
            initialView: window.matchMedia('(max-width: 768px)').matches ? 'timeGridDay' : 'timeGridWeek',
            firstDay: 1,
            height: '100%',
            nowIndicator: true,
            scrollTime: '08:00:00',
            dayMaxEvents: true,
            selectable: true,
            selectMirror: true,
            headerToolbar: { left: 'prev,next today', center: 'title', right: 'dayGridMonth,timeGridWeek,timeGridDay,listWeek' },
            datesSet: close_popover,
            events: function (info, success, failure) {
                var id = String(++seq);
                pending[id] = { success: success, failure: failure };
                rcmail.http_get('events', {
                    _start: Math.floor(info.start.getTime() / 1000),
                    _end: Math.floor(info.end.getTime() / 1000),
                    _req: id,
                    _force: force ? 1 : ''
                }, rcmail.set_busy(true, 'loading'));
                force = false;
            },
            select: function (info) {
                close_popover();
                calendar.unselect();
                if (Date.now() - popover_closed_at < 1500) {
                    return;
                }
                edit_dialog({ start: info.start, end: info.end, allDay: info.allDay });
            },
            eventClick: function (info) {
                info.jsEvent.preventDefault();
                show_popover(info.event, info.el);
            },
            eventDrop: moved,
            eventResize: moved
        });
        calendar.render();

        $('.si-calendar-new').on('click', function (e) {
            e.preventDefault();
            var s = new Date();
            s.setMinutes(0, 0, 0);
            s.setHours(s.getHours() + 1);
            edit_dialog({ start: s, end: new Date(s.getTime() + 3600000), allDay: false });
        });

        $('.si-calendar-refresh').on('click', function (e) {
            e.preventDefault();
            force = true;
            rcmail.http_post('calendars', { _op: 'discover' }, rcmail.set_busy(true, 'loading'));
        });

        $('.si-calendar-addurl').on('click', function (e) {
            e.preventDefault();
            var input = $('<input type="url" class="form-control" placeholder="https://">');
            rcmail.simple_dialog($('<div>').append($('<p>').text(L('addurlhint')), input), L('addurl'), function () {
                if (!input.val()) {
                    return false;
                }
                rcmail.http_post('calendars', { _op: 'add', _url: input.val() }, rcmail.set_busy(true, 'loading'));
                return true;
            }, { button: L('add') });
        });

        // Amb la sessió oberta, Roundcube refresca cada minut: es mira si hi ha canvis (si toca)
        rcmail.addEventListener('responseafterrefresh', function () {
            calendar.refetchEvents();
        });
    });
})(window, window.jQuery);
