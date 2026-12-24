#!/usr/bin/env php
<?php

/**
 * si_send_later — envia els correus programats que ja toquen.
 *
 * S'executa des del cron, cada minut, amb l'usuari del servidor web:
 *   * * * * * www-data php /ruta/roundcube/plugins/si_send_later/bin/send_due.php
 *
 * Opcions: -v      mostra cada enviament
 *          --init  només crea la taula si no existeix (ho fa servir install.sh)
 *
 * Llicència: GPL-3.0-or-later
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

define('INSTALL_PATH', realpath(__DIR__ . '/../../..') . '/');

require INSTALL_PATH . 'program/include/clisetup.php';
require_once __DIR__ . '/../lib/si_send_later_queue.php';

$rcube = rcube::get_instance();

// Configuració del plugin (config.inc.php.dist + config.inc.php)
foreach (['config.inc.php.dist', 'config.inc.php'] as $file) {
    if (is_file(__DIR__ . '/../' . $file)) {
        $rcube->config->load_from_file(__DIR__ . '/../' . $file);
    }
}

$queue = new si_send_later_queue($rcube->get_dbh(), $rcube->config);

if (in_array('--init', $argv ?? [])) {
    $ok = $queue->ensure_schema();
    echo $ok ? "Taula preparada\n" : "No s'ha pogut crear la taula (vegeu el README)\n";
    exit($ok ? 0 : 1);
}

if (!$queue->ensure_schema()) {
    rcube::write_log('si_send_later', 'No es pot crear o llegir la taula de la cua');
    exit(1);
}

// Un sol procés alhora
$lock_file = rtrim($rcube->config->get('temp_dir', sys_get_temp_dir()), '/') . '/si_send_later.lock';
$lock = @fopen($lock_file, 'c');
if (!$lock) {
    // Sense el fitxer de bloqueig no s'envia res: que quedi constància (p. ex. permisos)
    rcube::write_log('si_send_later', 'No es pot obrir ' . $lock_file . ' (permisos?): no s\'ha enviat res');
    exit(1);
}
if (!flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // un altre procés ja hi treballa
}

$verbose = in_array('-v', $argv ?? []);

[$sent, $failed] = $queue->send_due(static function ($line) use ($verbose, $rcube) {
    rcube::write_log('si_send_later', $line);
    if ($verbose) {
        echo $line, "\n";
    }
});

if ($verbose) {
    echo "Enviats: {$sent}, errors: {$failed}\n";
}

flock($lock, LOCK_UN);
exit($failed > 0 ? 1 : 0);
