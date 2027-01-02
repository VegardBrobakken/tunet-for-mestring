<?php
// Vipps sends people back here after paying the membership fee, with ?ref=.
declare(strict_types=1);
require __DIR__ . '/admin/vipps.php';

header('Cache-Control: no-store');

function finish(string $address): never
{
	header("Location: $address", true, 303);
	exit;
}

$reference = is_string($_GET['ref'] ?? null) ? $_GET['ref'] : '';
$status = 'open';
try {
	$payment = q('SELECT * FROM payments WHERE reference = ?', [$reference])->fetch();
	if (!$payment) {
		finish('./');
	}
	// The approval can reach Vipps a moment after the visitor is sent back here.
	for ($try = 0; $try < 3 && $status === 'open'; $try++) {
		$try && sleep(2);
		$status = settle($payment);
	}
} catch (Throwable $e) {
	error_log('Payment not settled: ' . $e->getMessage());
}
finish('./#' . match ($status) {
	'paid' => 'betalt',
	'failed' => 'avbrutt',
	default => 'venter',
});
