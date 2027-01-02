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

	// Vipps keys from portal.vippsmobilepay.com: For developers, API keys, Test, Show keys.
	// Without this part, people are asked to pay to the Vippsnummer by hand.
	// Never put test keys on the live server: visitors would be sent to the test version of Vipps.
	// 'vipps' => [
	// 	'url' => 'https://apitest.vipps.no', // live: https://api.vipps.no
	// 	'client_id' => '...',
	// 	'client_secret' => '...',
	// 	'subscription_key' => '...', // Ocp-Apim-Subscription-Key
	// 	'msn' => '...', // Merchant Serial Number of the sales unit
	// 	'site' => 'https://.../', // where Vipps sends people back; https and the last slash are required
	// ],
];
