<?php

$labels = [];
$labels['sendlater'] = 'Envia més tard';
$labels['tomorrow'] = 'Demà a les $hour';
$labels['monday'] = 'Dilluns a les $hour';
$labels['pickdatetime'] = 'Tria data i hora…';
$labels['dialogtitle'] = 'Programa l\'enviament';
$labels['schedule'] = 'Programa';
$labels['foldername'] = 'Programats';
$labels['reschedule'] = 'Canvia data i hora';
$labels['retry'] = 'Torna-ho a programar';
$labels['cancelsend'] = 'Cancel·la l\'enviament';
$labels['willsend'] = 'S\'enviarà $date';
$labels['sentat'] = 'Enviat $date. Passarà a Enviats en uns moments.';
$labels['failed'] = 'No s\'ha pogut enviar ($date). Torna-ho a programar o cancel·la l\'enviament.';
$labels['notqueued'] = 'Aquest missatge no és a la cua d\'enviament.';

$messages = [];
$messages['scheduledfor'] = 'Missatge programat: s\'enviarà $date';
$messages['rescheduled'] = 'Missatge reprogramat: s\'enviarà $date';
$messages['canceled'] = 'Enviament cancel·lat. El missatge és a Esborranys.';
$messages['toolate'] = 'Aquest missatge ja s\'està enviant o ja s\'ha enviat.';
$messages['errorpast'] = 'Tria una hora com a mínim d\'aquí a un minut.';
$messages['errorqueue'] = 'No s\'ha pogut desar a la cua d\'enviament.';
$messages['errorfolder'] = 'No s\'ha pogut crear la carpeta Programats.';
$messages['failednotice'] = 'No s\'ha pogut enviar el missatge programat "$subject". El trobareu a Programats.';

// Revisió de seguretat (1.6.1)
$messages['errordate'] = 'La data d\'enviament no és vàlida.';
$messages['errorfrom'] = 'No es pot programar amb aquest remitent: ha de ser una de les teves identitats.';
$messages['errortoobig'] = 'El missatge (uns $size) és massa gran per programar-lo en aquest servidor (màxim uns $max). Envia\'l ara o treu-ne adjunts.';
$messages['removednotice'] = 'S\'ha cancel·lat l\'enviament programat de "$subject" perquè ja no és a Programats.';
