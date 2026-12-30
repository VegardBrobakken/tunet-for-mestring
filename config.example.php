<?php
// Copy to private/config.php, outside the published web folder. Never commit config.php.
return [
	// Local testing:
	'dsn' => 'sqlite:' . __DIR__ . '/local.sqlite',
	'user' => null,
	'password' => null,

	// Domeneshop (values from the control panel):
	// 'dsn' => 'mysql:host=...;dbname=...;charset=utf8mb4',
	// 'user' => '...',
	// 'password' => '...',
];
