<?php
$strings = require dirname(__DIR__) . '/en/ext.php';
$strings['sendtotelegram'] = [
	'bot_token' => 'Bot Token',
	'chat_id' => '聊天 ID',
	'about' => array (
		'title' => 'Send To Telegram',
		'content' => '这是扩展 “xExtension-SendToTelegram” 提供的自定义关于页面。',
	),
] + $strings['sendtotelegram'];
return $strings;
