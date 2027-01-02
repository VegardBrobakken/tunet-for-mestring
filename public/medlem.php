<?php
// Receives the "Bli medlem" form and sends the visitor on to Vipps to pay the fee.
// Without Vipps, the visitor gets a message on the front page about how to pay.
declare(strict_types=1);
require __DIR__ . '/admin/vipps.php';

const FEE = 50; // kroner; also written in src/pages/index.astro

function finish(string $message): never
{
	header("Location: ./#$message", true, 303);
	exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
	finish('medlem');
}

try {
	$visitor = 'signup ' . $_SERVER['REMOTE_ADDR'];
	[$member, $error] = clean_member($_POST);
	// "website" is hidden from people, so only bots fill it in.
	if ($error || $member['address'] === '' || ($_POST['website'] ?? '') !== '' || throttled($visitor, 20)) {
		finish('feil');
	}
	record_attempt($visitor);
	// Someone already registered gets the same answer, so the form does not reveal who is a member.
	add_member($member, date('Y-m-d'));
} catch (Throwable $e) {
	error_log('Sign-up failed: ' . $e->getMessage());
	finish('feil');
}

// The member is stored by now, so problems with Vipps must not look like a failed sign-up.
try {
	if (empty(config()['vipps'])) {
		finish('takk');
	}
	$id = (int) q('SELECT id FROM members WHERE email = ? AND name = ?', [$member['email'], $member['name']])->fetchColumn();
	$address = start_payment(FEE, 'Medlemskap ' . date('Y'), $id, $member['phone']);
} catch (Throwable $e) {
	error_log('Payment not started: ' . $e->getMessage());
	finish('takk');
}
header("Location: $address", true, 303);
