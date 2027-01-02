<?php
// Creates the tables, and adds an admin or gives an existing one a new password:
//   php setup.php person@example.no
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
	http_response_code(404);
	exit;
}
require __DIR__ . '/lib.php';

$mysql = db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
$auto = $mysql ? 'AUTO_INCREMENT' : '';
$options = $mysql ? 'DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_danish_ci' : ''; // sorts æ, ø, å last

q("CREATE TABLE IF NOT EXISTS members (
	id INTEGER PRIMARY KEY $auto,
	name VARCHAR(100) NOT NULL,
	email VARCHAR(254) NOT NULL,
	phone VARCHAR(20) NOT NULL,
	address VARCHAR(200) NOT NULL DEFAULT '',
	joined DATE NOT NULL,
	paid_year INTEGER NULL,
	UNIQUE (email, name)
) $options");
q("CREATE TABLE IF NOT EXISTS admins (
	id INTEGER PRIMARY KEY $auto,
	email VARCHAR(254) NOT NULL UNIQUE,
	password VARCHAR(255) NOT NULL
) $options");
// One row for each Vipps payment of the membership fee. The amount is in øre.
q("CREATE TABLE IF NOT EXISTS payments (
	reference VARCHAR(64) PRIMARY KEY,
	member_id INTEGER NOT NULL,
	amount INTEGER NOT NULL,
	status VARCHAR(10) NOT NULL,
	created INTEGER NOT NULL
) $options");
q("CREATE TABLE IF NOT EXISTS attempts (who CHAR(64) NOT NULL, at INTEGER NOT NULL) $options");

$email = mb_strtolower(trim($argv[1] ?? ''));
if ($email === '') {
	exit("Tables are ready. Add an admin with: php setup.php person@example.no\n");
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
	fwrite(STDERR, "Not a valid email address.\n");
	exit(1);
}

$password = implode('-', str_split(bin2hex(random_bytes(10)), 5));
$hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
if (q('SELECT id FROM admins WHERE email = ?', [$email])->fetch()) {
	q('UPDATE admins SET password = ? WHERE email = ?', [$hash, $email]);
} else {
	q('INSERT INTO admins (email, password) VALUES (?, ?)', [$email, $hash]);
}
echo "Password for $email (shown only now): $password\n";
