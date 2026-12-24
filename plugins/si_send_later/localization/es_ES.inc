<?php

$labels = [];
$labels['sendlater'] = 'Enviar más tarde';
$labels['tomorrow'] = 'Mañana a las $hour';
$labels['monday'] = 'Lunes a las $hour';
$labels['pickdatetime'] = 'Elegir fecha y hora…';
$labels['dialogtitle'] = 'Programar el envío';
$labels['schedule'] = 'Programar';
$labels['foldername'] = 'Programados';
$labels['reschedule'] = 'Cambiar fecha y hora';
$labels['retry'] = 'Volver a programar';
$labels['cancelsend'] = 'Cancelar el envío';
$labels['willsend'] = 'Se enviará $date';
$labels['sentat'] = 'Enviado $date. Pasará a Enviados en unos momentos.';
$labels['failed'] = 'No se ha podido enviar ($date). Vuelve a programarlo o cancela el envío.';
$labels['notqueued'] = 'Este mensaje no está en la cola de envío.';

$messages = [];
$messages['scheduledfor'] = 'Mensaje programado: se enviará $date';
$messages['rescheduled'] = 'Mensaje reprogramado: se enviará $date';
$messages['canceled'] = 'Envío cancelado. El mensaje está en Borradores.';
$messages['toolate'] = 'Este mensaje ya se está enviando o ya se ha enviado.';
$messages['errorpast'] = 'Elige una hora como mínimo dentro de un minuto.';
$messages['errorqueue'] = 'No se ha podido guardar en la cola de envío.';
$messages['errorfolder'] = 'No se ha podido crear la carpeta Programados.';
$messages['failednotice'] = 'No se ha podido enviar el mensaje programado "$subject". Lo encontrarás en Programados.';

// Revisió de seguretat (1.6.1)
$messages['errordate'] = 'La fecha de envío no es válida.';
$messages['errorfrom'] = 'No se puede programar con este remitente: debe ser una de tus identidades.';
$messages['errortoobig'] = 'El mensaje (unos $size) es demasiado grande para programarlo en este servidor (máximo unos $max). Envíalo ahora o quítale adjuntos.';
$messages['removednotice'] = 'Se ha cancelado el envío programado de "$subject" porque ya no está en Programados.';
