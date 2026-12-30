<?php
// Receives the "Bli medlem" form and sends the visitor back to a message on the front page.
declare(strict_types=1);
require __DIR__ . '/admin/lib.php';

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
finish('takk');
