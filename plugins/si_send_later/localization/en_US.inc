<?php

$labels = [];
$labels['sendlater'] = 'Send later';
$labels['tomorrow'] = 'Tomorrow at $hour';
$labels['monday'] = 'Monday at $hour';
$labels['pickdatetime'] = 'Pick date and time…';
$labels['dialogtitle'] = 'Schedule sending';
$labels['schedule'] = 'Schedule';
$labels['foldername'] = 'Scheduled';
$labels['reschedule'] = 'Change date and time';
$labels['retry'] = 'Schedule again';
$labels['cancelsend'] = 'Cancel sending';
$labels['willsend'] = 'Will be sent $date';
$labels['sentat'] = 'Sent $date. It will move to Sent shortly.';
$labels['failed'] = 'Could not be sent ($date). Schedule it again or cancel sending.';
$labels['notqueued'] = 'This message is not in the sending queue.';

$messages = [];
$messages['scheduledfor'] = 'Message scheduled: it will be sent $date';
$messages['rescheduled'] = 'Message rescheduled: it will be sent $date';
$messages['canceled'] = 'Sending canceled. The message is in Drafts.';
$messages['toolate'] = 'This message is already being sent or has been sent.';
$messages['errorpast'] = 'Pick a time at least one minute from now.';
$messages['errorqueue'] = 'Could not save to the sending queue.';
$messages['errorfolder'] = 'Could not create the Scheduled folder.';
$messages['failednotice'] = 'The scheduled message "$subject" could not be sent. You will find it in Scheduled.';
