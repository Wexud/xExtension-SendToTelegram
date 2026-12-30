<?php
$strings = require dirname(__DIR__) . '/en/ext.php';
$strings['sendtotelegram'] = [
	'bot_token' => 'Bot-Token',
	'chat_id' => 'Chat-ID',
	'about' => array (
		'title' => 'Send To Telegram',
		'content' => 'Eine benutzerdefinierte „Über“-Seite, bereitgestellt von der Erweiterung „xExtension-SendToTelegram“.',
	),
] + $strings['sendtotelegram'];
return $strings;
