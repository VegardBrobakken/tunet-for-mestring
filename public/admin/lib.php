<?php
// Shared by the sign-up form (medlem.php) and the admin pages.
declare(strict_types=1);

date_default_timezone_set('Europe/Oslo');
if (PHP_SAPI !== 'cli') {
	ini_set('display_errors', '0');
}

function config(): array
{
	// The web folder is public_html/default/ on the server, so private/ is one level further up there.
	static $config;
	return $config ??= require dirname(__DIR__, basename(dirname(__DIR__, 2)) === 'public_html' ? 3 : 2) . '/private/config.php';
}

function db(): PDO
{
	static $pdo;
	if (!$pdo) {
		$c = config();
		$pdo = new PDO($c['dsn'], $c['user'], $c['password'], [
			PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
			PDO::ATTR_EMULATE_PREPARES => false,
		]);
	}
	return $pdo;
}

function q(string $sql, array $params = []): PDOStatement
{
	$statement = db()->prepare($sql);
	$statement->execute($params);
	return $statement;
}

/** Cleans submitted member fields. Returns [member, error message or null]. */
function clean_member(array $in): array
{
	$text = fn(string $key) => trim(is_string($in[$key] ?? null) ? $in[$key] : '');
	$member = [
		'name' => $text('name'),
		'email' => mb_strtolower($text('email')),
		'phone' => $text('phone'),
		'address' => $text('address'),
	];
	$error = match (true) {
		!preg_match('/^[^\p{C}]{1,100}$/u', $member['name']) => 'Skriv inn et navn på høyst 100 tegn.',
		strlen($member['email']) > 254 || !filter_var($member['email'], FILTER_VALIDATE_EMAIL) => 'Skriv inn en gyldig e-postadresse.',
		!preg_match('/^[0-9+() -]{0,20}$/', $member['phone']) => 'Telefonnummeret kan bare inneholde tall, mellomrom og + ( ) -.',
		// May be empty here: members from before the field was added have no address. medlem.php requires it.
		!preg_match('/^[^\p{C}]{0,200}$/u', $member['address']) => 'Skriv inn en adresse på høyst 200 tegn.',
		default => null,
	};
	return [$member, $error];
}

/** Adds a member. Returns false if the same name and email are already registered. */
function add_member(array $member, string $joined, ?int $paidYear = null): bool
{
	try {
		q('INSERT INTO members (name, email, phone, address, joined, paid_year) VALUES (?, ?, ?, ?, ?, ?)', [
			$member['name'], $member['email'], $member['phone'], $member['address'], $joined, $paidYear,
		]);
		return true;
	} catch (PDOException $e) {
		if ($e->getCode() === '23000') {
			return false;
		}
		throw $e;
	}
}

const ATTEMPT_WINDOW = 15 * 60;

/** True if $who has used up $max attempts in the last 15 minutes. */
function throttled(string $who, int $max): bool
{
	q('DELETE FROM attempts WHERE at < ?', [time() - ATTEMPT_WINDOW]);
	return q('SELECT COUNT(*) FROM attempts WHERE who = ?', [hash('sha256', $who)])->fetchColumn() >= $max;
}

function record_attempt(string $who): void
{
	q('INSERT INTO attempts (who, at) VALUES (?, ?)', [hash('sha256', $who), time()]);
}
