/**
 * si_calendar — botó de la secció Calendari (a totes les seccions)
 * Llicència: GPL-3.0-or-later
 */
window.rcmail && rcmail.addEventListener('init', function () {
    rcmail.register_command('calendar', function () {
        rcmail.switch_task('calendar');
    }, true);
});
