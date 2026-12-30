<?php
$strings = require dirname(__DIR__) . '/en/ext.php';
$strings['sendtotelegram'] = [
	'bot_token' => 'Jeton du bot',
	'chat_id' => 'ID du chat',
	'about' => array (
		'title' => 'Send To Telegram',
		'content' => 'Une page « À propos » personnalisée fournie par l’extension « xExtension-SendToTelegram ».',
	),
] + $strings['sendtotelegram'];
return $strings;
