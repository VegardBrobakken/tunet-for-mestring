<?php
// Receives the "Bli medlem" form, emails new members their card and sends the visitor on to Vipps to pay the fee.
// Without Vipps, the visitor gets a message on the front page about how to pay.
declare(strict_types=1);
require __DIR__ . '/admin/vipps.php';
require __DIR__ . '/admin/medlemskort.php';

const FEE = 50; // kroner; also written in src/pages/index.astro and salgsvilkar.astro
const MIN_TIME = 3000; // milliseconds; nobody fills in the form faster than this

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
	// "website" is hidden from people, so only bots fill it in. "time" is set by the script on the page,
	// so it is missing when a bot posts the form without running the script.
	$bot = ($_POST['website'] ?? '') !== '' || (int) ($_POST['time'] ?? 0) < MIN_TIME;
	if ($error || $member['address'] === '' || $bot || throttled($visitor, 20)) {
		finish('feil');
	}
	record_attempt($visitor);
	// Someone already registered gets the same answer, so the form does not reveal who is a member.
	$new = add_member($member, date('Y-m-d'));
	$id = (int) q('SELECT id FROM members WHERE email = ? AND name = ?', [$member['email'], $member['name']])->fetchColumn();
} catch (Throwable $e) {
	error_log('Sign-up failed: ' . $e->getMessage());
	finish('feil');
}

// The member is stored by now, so a card that cannot be sent must not look like a failed sign-up.
try {
	$receiver = 'card ' . $member['email'];
	// Anyone can type in someone else's address, so the card must not be usable for sending spam.
	$spam = preg_match('~://|www\.~i', $member['name'] . ' ' . $member['address']);
	if ($new && !$spam && !throttled($receiver, 5)) {
		record_attempt($receiver);
		send_card($member, $id);
	}
} catch (Throwable $e) {
	error_log('Card not sent: ' . $e->getMessage());
}

// For the same reason, problems with Vipps must not look like a failed sign-up.
try {
	if (empty(config()['vipps'])) {
		finish('takk');
	}
	$address = start_payment(FEE, 'Medlemskap ' . date('Y'), $id, $member['phone']);
} catch (Throwable $e) {
	error_log('Payment not started: ' . $e->getMessage());
	finish('takk');
}
header("Location: $address", true, 303);
