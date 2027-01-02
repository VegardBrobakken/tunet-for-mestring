<?php
// Membership payments with the Vipps ePayment API. Used by medlem.php, betaling.php and the admin pages.
declare(strict_types=1);
require_once __DIR__ . '/lib.php';

/** Calls Vipps and returns the decoded answer. Throws on anything but success. */
function vipps(string $method, string $path, array $headers = [], ?array $body = null): array
{
	$c = config()['vipps'];
	$curl = curl_init($c['url'] . $path);
	curl_setopt_array($curl, [
		CURLOPT_CUSTOMREQUEST => $method,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_CONNECTTIMEOUT => 5,
		CURLOPT_TIMEOUT => 10,
		CURLOPT_HTTPHEADER => [
			'Content-Type: application/json',
			'Ocp-Apim-Subscription-Key: ' . $c['subscription_key'],
			'Merchant-Serial-Number: ' . $c['msn'],
			'Vipps-System-Name: tunet-for-mestring',
			...$headers,
		],
	]);
	if ($method === 'POST') {
		curl_setopt($curl, CURLOPT_POSTFIELDS, $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR));
	}
	$answer = curl_exec($curl);
	$status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
	if ($answer === false || $status < 200 || $status > 299) {
		throw new RuntimeException("Vipps $method $path: $status " . ($answer === false ? curl_error($curl) : substr($answer, 0, 500)));
	}
	return json_decode($answer, true, 32, JSON_THROW_ON_ERROR);
}

function epayment(string $method, string $path = '', array $headers = [], ?array $body = null): array
{
	static $token;
	// ponytail: a new token for every page request; store it if Vipps starts limiting us.
	$token ??= vipps('POST', '/accesstoken/get', [
		'client_id: ' . config()['vipps']['client_id'],
		'client_secret: ' . config()['vipps']['client_secret'],
	])['access_token'];
	return vipps($method, "/epayment/v1/payments$path", ["Authorization: Bearer $token", ...$headers], $body);
}

/** The number as Vipps wants it, such as 4712345678, or null if it is not clearly a phone number. */
function vipps_phone(string $phone): ?string
{
	$digits = preg_replace('/^00/', '', preg_replace('/\D/', '', $phone));
	if (strlen($digits) === 8) {
		return "47$digits";
	}
	// Other lengths need a country code, written with + or 00.
	return preg_match('/^\s*\(?(\+|00)/', $phone) && preg_match('/^[1-9]\d{8,14}$/', $digits) ? $digits : null;
}

/** Starts a payment of whole kroner and returns the Vipps address to send the visitor to. */
function start_payment(int $kroner, string $description, int $memberId, string $phone = ''): string
{
	// Not guessable, because betaling.php shows the result to anyone who has it.
	$reference = 'medlem-' . bin2hex(random_bytes(16));
	q("INSERT INTO payments (reference, member_id, amount, status, created) VALUES (?, ?, ?, 'open', ?)", [
		$reference, $memberId, $kroner * 100, time(),
	]);
	// Only fills in the Vipps page, where people can change it. Someone else may be paying.
	$msisdn = vipps_phone($phone);
	try {
		return epayment('POST', '', ["Idempotency-Key: $reference"], [
			'amount' => ['currency' => 'NOK', 'value' => $kroner * 100],
			'paymentMethod' => ['type' => 'WALLET'],
			'reference' => $reference,
			'userFlow' => 'WEB_REDIRECT',
			'returnUrl' => config()['vipps']['site'] . "betaling.php?ref=$reference",
			'paymentDescription' => $description,
			// Vipps shows the link and makes people accept the terms before they can pay.
			'merchantLegalLinks' => ['termsOfSaleUrl' => config()['vipps']['site'] . 'salgsvilkar/'],
		] + ($msisdn ? ['customer' => ['phoneNumber' => $msisdn]] : []))['redirectUrl'];
	} catch (Throwable $e) {
		// The visitor never got the address, so this payment cannot be completed.
		q("UPDATE payments SET status = 'failed' WHERE reference = ?", [$reference]);
		throw $e;
	}
}

/**
 * Asks Vipps about an open payment, collects the money if it is approved, and marks the member as paid.
 * Safe to run several times, also at once: Vipps collects only once for each Idempotency-Key.
 * Returns open, paid or failed.
 */
function settle(array $payment): string
{
	if ($payment['status'] !== 'open') {
		return $payment['status'];
	}
	$reference = $payment['reference'];
	$amount = (int) $payment['amount'];
	$answer = epayment('GET', "/$reference");
	$captured = $answer['aggregate']['capturedAmount']['value'] ?? 0;
	$cancelled = $answer['aggregate']['cancelledAmount']['value'] ?? 0;
	if (in_array($answer['state'], ['ABORTED', 'EXPIRED', 'TERMINATED'], true) || ($cancelled > 0 && $captured === 0)) {
		q("UPDATE payments SET status = 'failed' WHERE reference = ?", [$reference]);
		return 'failed';
	}
	if ($answer['state'] !== 'AUTHORIZED') {
		return 'open';
	}
	if ($captured < $amount) {
		$answer = epayment('POST', "/$reference/capture", ["Idempotency-Key: $reference-capture"], [
			'modificationAmount' => ['currency' => 'NOK', 'value' => $amount],
		]);
		if (($answer['aggregate']['capturedAmount']['value'] ?? 0) < $amount) {
			throw new RuntimeException("Vipps did not collect $reference");
		}
	}
	$year = (int) date('Y', (int) $payment['created']);
	q('UPDATE members SET paid_year = ? WHERE id = ? AND (paid_year IS NULL OR paid_year < ?)', [$year, $payment['member_id'], $year]);
	q("UPDATE payments SET status = 'paid' WHERE reference = ?", [$reference]);
	return 'paid';
}

/**
 * Settles payments from people who never came back from Vipps.
 * ponytail: runs when an administrator opens the list; use Vipps webhooks if it must happen at once.
 */
function settle_open(): void
{
	if (empty(config()['vipps'])) {
		return;
	}
	$start = time();
	foreach (q("SELECT * FROM payments WHERE status = 'open' ORDER BY created DESC LIMIT 20")->fetchAll() as $payment) {
		if (time() - $start > 10) {
			return;
		}
		try {
			settle($payment);
		} catch (Throwable $e) {
			error_log('Payment not settled: ' . $e->getMessage());
		}
	}
}
