<?php
// Tests sign-up and /admin against a temporary copy with the server's folders and an
// empty database: php test.php
declare(strict_types=1);

$dir = sys_get_temp_dir() . '/tunet-test-' . bin2hex(random_bytes(4));
mkdir("$dir/public_html/default/admin", 0700, true);
mkdir("$dir/private", 0700);
copy(__DIR__ . '/public/medlem.php', "$dir/public_html/default/medlem.php");
copy(__DIR__ . '/public/betaling.php', "$dir/public_html/default/betaling.php");
foreach (glob(__DIR__ . '/public/admin/*') as $file) {
	copy($file, "$dir/public_html/default/admin/" . basename($file));
}
file_put_contents("$dir/private/config.php", "<?php return ['dsn' => 'sqlite:$dir/test.sqlite', 'user' => null, 'password' => null];");
$setup = fn(string $email) => (string) shell_exec('php ' . escapeshellarg("$dir/public_html/default/admin/setup.php") . ' ' . escapeshellarg($email));
$password = trim(explode('): ', $setup('admin@example.no'))[1]);

$port = random_int(20000, 40000);
// Without opcache, which could keep using the old config.php for two seconds after the test changes it.
// Emails are written to mail.txt instead of being sent.
$server = proc_open(['php', '-d', 'opcache.enable=0', '-d', "sendmail_path=sh -c 'cat >> $dir/mail.txt' sh", '-S', "localhost:$port", '-t', "$dir/public_html/default"], [1 => ['file', "$dir/log", 'w'], 2 => ['file', "$dir/log", 'a']], $pipes);
// A stand-in for Vipps. The test decides the payment's state, and each request is written to calls.
mkdir("$dir/vipps", 0700);
file_put_contents("$dir/vipps/index.php", <<<'PHP'
<?php
$path = $_SERVER['REQUEST_URI'];
$body = json_decode(file_get_contents('php://input'), true);
$key = $_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '';
file_put_contents(__DIR__ . '/calls', json_encode([$_SERVER['REQUEST_METHOD'], $path, $key, $body]) . "\n", FILE_APPEND);
$state = trim(file_get_contents(__DIR__ . '/state'));
if ($path === '/accesstoken/get') {
	$ok = $_SERVER['HTTP_CLIENT_ID'] === 'id' && $_SERVER['HTTP_CLIENT_SECRET'] === 'secret';
	$answer = ['access_token' => 'token'];
} else {
	$ok = $state !== 'DOWN' && $_SERVER['HTTP_AUTHORIZATION'] === 'Bearer token' && $_SERVER['HTTP_MERCHANT_SERIAL_NUMBER'] === '123456'
		&& $_SERVER['HTTP_OCP_APIM_SUBSCRIPTION_KEY'] === 'key' && ($_SERVER['REQUEST_METHOD'] === 'GET' || ($key !== '' && strlen($key) <= 50));
	$captured = $body['modificationAmount']['value'] ?? 0;
	$answer = $path === '/epayment/v1/payments' ? ['redirectUrl' => 'https://vipps.example/pay', 'reference' => $body['reference']]
		: ['state' => $state, 'aggregate' => ['capturedAmount' => ['value' => $captured], 'cancelledAmount' => ['value' => 0]]];
}
http_response_code($ok ? 200 : 500);
echo json_encode($answer);
PHP);
$vippsPort = $port + 1;
$vipps = proc_open(['php', '-S', "localhost:$vippsPort", "$dir/vipps/index.php"], [1 => ['file', "$dir/vipps/log", 'w'], 2 => ['file', "$dir/vipps/log", 'a']], $vippsPipes);
register_shutdown_function(function () use ($server, $vipps, $dir) {
	proc_terminate($server);
	proc_terminate($vipps);
	array_map('unlink', glob("$dir/vipps/*"));
	rmdir("$dir/vipps");
	array_map('unlink', [...glob("$dir/public_html/default/admin/*"), "$dir/public_html/default/medlem.php", "$dir/public_html/default/betaling.php", "$dir/private/config.php", ...glob("$dir/*.*"), "$dir/log"]);
	array_map('rmdir', ["$dir/public_html/default/admin", "$dir/public_html/default", "$dir/public_html", "$dir/private", $dir]);
});
foreach ([$port, $vippsPort] as $p) {
	for ($i = 0; $i < 50 && !@fsockopen('localhost', $p); $i++) {
		usleep(100_000);
	}
}

$db = new PDO("sqlite:$dir/test.sqlite");
$one = fn(string $sql) => $db->query($sql)->fetchColumn();
$client = fn() => tap(curl_init(), [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEFILE => '', CURLOPT_HEADER => true]);
function tap(CurlHandle $curl, array $options): CurlHandle
{
	curl_setopt_array($curl, $options);
	return $curl;
}
function request(CurlHandle $curl, string $path, ?array $post = null): string
{
	global $port;
	curl_setopt($curl, CURLOPT_URL, "http://localhost:$port/$path");
	$post === null ? curl_setopt($curl, CURLOPT_HTTPGET, true) : curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => http_build_query($post)]);
	return curl_exec($curl);
}
function check(string $what, bool $ok): void
{
	echo $ok ? 'ok    ' : 'FAIL  ', $what, "\n";
	$ok || exit(1);
}
$post = function (CurlHandle $curl, array $fields) {
	preg_match('/name="csrf" value="(\w+)"/', request($curl, 'admin/'), $m);
	return request($curl, 'admin/', $fields + ['csrf' => $m[1]]);
};

// Sign-up
$visitor = $client();
$ola = ['name' => "Ola <b>O'Nordmann</b>", 'email' => 'Ola@Example.no', 'phone' => '+47 900 00 000', 'address' => 'Storgata 1 <b>, 0155 Oslo', 'time' => '3000'];
check('sign-up is accepted', str_contains(request($visitor, 'medlem.php', $ola), 'Location: ./#takk'));
check('email is stored in lower case', $one('SELECT email FROM members') === 'ola@example.no');
check('address is stored', $one('SELECT address FROM members') === $ola['address']);
$mail = fn() => (string) @file_get_contents("$dir/mail.txt");
$cards = fn() => substr_count($mail(), 'Subject: Medlemskort');
check('new member gets a card', $cards() === 1 && str_contains($mail(), 'To: ola@example.no'));
preg_match('~filename="medlemskort.pdf".*?\R\R(.*?)--~s', $mail(), $m);
$pdf = base64_decode($m[1]);
$onCard = fn(string $pdf, string $text) => str_contains($pdf, '<' . bin2hex(mb_convert_encoding($text, 'Windows-1252', 'UTF-8')) . '>');
check('card is a PDF of 89 x 51 mm', str_starts_with($pdf, '%PDF-') && str_contains($pdf, '/MediaBox [0 0 252.24 144.48]'));
check('card shows the end of the year as expiry date', $onCard($pdf, '31.12.' . date('Y')));
check('card shows name, address and member number', $onCard($pdf, $ola['name']) && $onCard($pdf, $ola['address']) && $onCard($pdf, (string) $one('SELECT id FROM members')));
preg_match('~xref\n0 \d+\n(.*?)trailer.*startxref\n(\d+)~s', $pdf, $m);
preg_match_all('/^(\d{10}) 00000 n/m', $m[1], $places);
check('the PDF index is right', substr($pdf, (int) $m[2], 4) === 'xref' && count($places[1]) === 6
	&& !array_filter($places[1], fn($place, $i) => !str_starts_with(substr($pdf, (int) $place), $i + 1 . ' 0 obj'), ARRAY_FILTER_USE_BOTH));
require __DIR__ . '/public/admin/medlemskort.php';
foreach (['Łukasz Żółć-Ødegård' => 'Lukasz Zólc-Ødegård', str_repeat('W', 100) => null] as $name => $expected) {
	$pdf = card_pdf(['name' => $name, 'address' => str_repeat('Wergelands ', 18)], 99999);
	preg_match_all('~/Regular ([\d.]+) Tf ([\d.]+) ([\d.]+) Td <(\w+)>~', $pdf, $texts, PREG_SET_ORDER);
	$outside = array_filter($texts, function ($text) {
		[, $size, $x, $y, $hex] = $text;
		$right = $x + text_width(mb_convert_encoding(hex2bin($hex), 'UTF-8', 'Windows-1252'), (float) $size);
		$baseline = 602 * CARD_PIXEL - $y;
		// Letters reach 0.72 of the size above the baseline and 0.21 below it.
		return !array_filter(CARD_BOXES, fn($box) => $x >= $box[0] * CARD_PIXEL && $right <= ($box[0] + $box[2]) * CARD_PIXEL
			&& $baseline - 0.72 * $size >= $box[1] * CARD_PIXEL && $baseline + 0.21 * $size <= ($box[1] + $box[3]) * CARD_PIXEL);
	});
	check('text stays inside the boxes: ' . mb_substr($name, 0, 20), count($texts) >= 4 && !$outside && (!$expected || $onCard($pdf, $expected)));
}
check('signing up twice gives the same answer', str_contains(request($visitor, 'medlem.php', $ola), '#takk'));
check('signing up twice stores one member', (int) $one('SELECT COUNT(*) FROM members') === 1);
check('signing up twice sends one card', $cards() === 1);
check('two people can share an email', str_contains(request($visitor, 'medlem.php', ['name' => 'Kari'] + $ola), '#takk') && (int) $one('SELECT COUNT(*) FROM members') === 2);
foreach (['no name' => ['name' => ' '], 'bad email' => ['email' => 'ola'], 'bad phone' => ['phone' => 'ring meg'], 'no address' => ['address' => ' '], 'long address' => ['address' => str_repeat('x', 201)], 'array as name' => ['name' => ['x']], 'bot field' => ['website' => 'x', 'name' => 'Bot'], 'no script' => ['time' => '', 'name' => 'Bot'], 'too fast' => ['time' => '2999', 'name' => 'Bot'], 'array as time' => ['time' => ['9999'], 'name' => 'Bot']] as $what => $change) {
	check("rejected: $what", str_contains(request($visitor, 'medlem.php', $change + $ola), '#feil'));
}
check('rejected sign-ups are not stored', (int) $one('SELECT COUNT(*) FROM members') === 2);
check('rejected sign-ups get no card', $cards() === 2);
request($visitor, 'medlem.php', ['name' => 'Masse www.spam.example', 'email' => 'offer@example.no'] + $ola);
check('no card with a link in it', $cards() === 2);
for ($i = 0; $i < 20; $i++) {
	$last = request($visitor, 'medlem.php', ['name' => "Masse $i"] + $ola);
}
check('mass sign-up is stopped', str_contains($last, '#feil'));
check('one address gets at most 5 cards', $cards() === 5);
$db->exec("DELETE FROM members WHERE name LIKE 'Masse%'");

// Login
$admin = $client();
check('list is hidden without login', !str_contains(request($admin, 'admin/'), 'ola@example.no'));
check('/admin leads to /admin/', str_contains(request($admin, 'admin'), 'Location: admin/'));
check('export is hidden without login', !str_contains(request($admin, 'admin/?export'), 'spreadsheetml'));
$post($admin, ['action' => 'delete', 'id' => 1]);
check('delete needs login', (int) $one('SELECT COUNT(*) FROM members') === 2);
check('setup cannot be run from the web', str_contains(request($admin, 'admin/setup.php'), '404'));
check('wrong password is refused', str_contains($post($admin, ['action' => 'login', 'email' => 'admin@example.no', 'password' => 'feil']), 'Feil e-post eller passord'));
check('unknown email gets the same answer', str_contains($post($admin, ['action' => 'login', 'email' => 'x@example.no', 'password' => 'feil']), 'Feil e-post eller passord'));
$login = $post($admin, ['action' => 'login', 'email' => 'Admin@example.no', 'password' => $password]);
check('right password logs in', str_contains($login, '303') && str_contains($login, 'HttpOnly') && str_contains($login, 'SameSite=Strict'));
$list = request($admin, 'admin/');
check('list shows members, escaped', str_contains($list, 'ola@example.no') && str_contains($list, 'Ola &lt;b&gt;') && !str_contains($list, 'Ola <b>'));
check('list shows the member number', str_contains($list, '<td class="number">' . $one("SELECT id FROM members WHERE name = 'Kari'") . '</td>'));
check('list shows address, escaped', str_contains($list, 'Storgata 1 &lt;b&gt;, 0155 Oslo'));

// Managing members
request($admin, 'admin/', ['action' => 'delete', 'id' => 1, 'csrf' => 'feil']);
check('forged request is refused', (int) $one('SELECT COUNT(*) FROM members') === 2);
$per = ['action' => 'save', 'name' => 'Per Ås', 'email' => 'per@example.no', 'phone' => '', 'joined' => '2026-01-31', 'paid_year' => ''];
$post($admin, $per);
$id = (int) $one("SELECT id FROM members WHERE name = 'Per Ås'");
check('member is added', $id > 0);
preg_match_all('~<a href="\?id=(\d+)">~', request($admin, 'admin/'), $m);
check('list has the newest members first', array_map('intval', $m[1]) === [2, 1, $id]);
check('same member twice is refused', str_contains($post($admin, $per), 'finnes allerede'));
check('impossible date is refused', str_contains($post($admin, ['id' => $id, 'joined' => '2026-02-31'] + $per), 'gyldig innmeldingsdato'));
$post($admin, ['id' => $id, 'name' => 'Per Å. Ås', 'phone' => '=1+1'] + $per);
check('formula as phone is refused', $one("SELECT name FROM members WHERE id = $id") === 'Per Ås');
$post($admin, ['id' => $id, 'name' => '=1+1 Ås'] + $per);
check('member is edited', $one("SELECT name FROM members WHERE id = $id") === '=1+1 Ås');
$post($admin, ['id' => $id, 'name' => '=1+1 Ås', 'address' => 'Nygata 2, 5003 Bergen'] + $per);
check('address is edited', $one("SELECT address FROM members WHERE id = $id") === 'Nygata 2, 5003 Bergen');
$post($admin, ['action' => 'paid', 'id' => $id]);
check('member is marked as paid', $one("SELECT paid_year FROM members WHERE id = $id") == date('Y'));

[, $xlsx] = explode("\r\n\r\n", request($admin, 'admin/?export'), 2);
file_put_contents("$dir/export.xlsx", $xlsx);
$zip = new ZipArchive();
check('export is a valid zip', $zip->open("$dir/export.xlsx", ZipArchive::CHECKCONS) === true);
$sheet = simplexml_load_string($zip->getFromName('xl/worksheets/sheet1.xml'));
$cells = array_map(fn($row) => (string) $row->c[1]->is->t, iterator_to_array($sheet->sheetData->row, false));
check('export has the address', str_contains($zip->getFromName('xl/worksheets/sheet1.xml'), 'Nygata 2, 5003 Bergen'));
check('export has the member number', (string) $sheet->sheetData->row[1]->c[0]->is->t === (string) $one('SELECT id FROM members ORDER BY name LIMIT 1'));
check('export has every member as text', count($cells) === 4 && in_array('=1+1 Ås', $cells, true) && in_array($ola['name'], $cells, true));

// Vipps
file_put_contents("$dir/private/config.php", "<?php return ['dsn' => 'sqlite:$dir/test.sqlite', 'user' => null, 'password' => null, 'vipps' => [
	'url' => 'http://localhost:$vippsPort', 'client_id' => 'id', 'client_secret' => 'secret', 'subscription_key' => 'key', 'msn' => '123456', 'site' => 'https://example.no/']];");
$state = fn(string $state) => file_put_contents("$dir/vipps/state", $state);
$calls = fn() => array_map(fn($line) => json_decode($line, true), file("$dir/vipps/calls"));
$created = fn() => array_values(array_filter($calls(), fn($call) => $call[1] === '/epayment/v1/payments'));
$captures = fn(string $ref) => count(array_filter($calls(), fn($call) => $call[1] === "/epayment/v1/payments/$ref/capture"));
$db->exec('DELETE FROM attempts');
$state('CREATED');
$kari = ['name' => 'Kari'] + $ola;
$paidYear = fn() => $one("SELECT paid_year FROM members WHERE name = 'Kari'");
check('sign-up leads to Vipps', str_contains(request($visitor, 'medlem.php', $kari), 'Location: https://vipps.example/pay'));
$sent = $created()[0][3];
$ref = $sent['reference'];
check('the fee is 50 kr', $sent['amount'] === ['currency' => 'NOK', 'value' => 5000]);
check('the phone number is filled in at Vipps', $sent['customer'] === ['phoneNumber' => '4790000000']);
check('Vipps sends people back to betaling.php', $sent['returnUrl'] === "https://example.no/betaling.php?ref=$ref");
check('Vipps gets a link to the terms of sale', $sent['merchantLegalLinks'] === ['termsOfSaleUrl' => 'https://example.no/salgsvilkar/']
	&& is_file(__DIR__ . '/src/pages/salgsvilkar.astro'));
check('unanswered payment is waiting', str_contains(request($visitor, "betaling.php?ref=$ref"), '#venter') && !$paidYear());
$state('ABORTED');
check('cancelled payment does not pay', str_contains(request($visitor, "betaling.php?ref=$ref"), '#avbrutt') && !$paidYear());
$state('AUTHORIZED');
check('cancelled payment stays cancelled', str_contains(request($visitor, "betaling.php?ref=$ref"), '#avbrutt') && !$paidYear());
request($visitor, 'medlem.php', $kari);
$ref = $created()[1][3]['reference'];
check('approved payment marks the member as paid', str_contains(request($visitor, "betaling.php?ref=$ref"), '#betalt') && $paidYear() == date('Y'));
check('coming back twice collects once', str_contains(request($visitor, "betaling.php?ref=$ref"), '#betalt') && $captures($ref) === 1);

foreach (['900 00 000' => '4790000000', '0047 90000000' => '4790000000', '(+46) 70-123 45 67' => '46701234567', '' => null, '123' => null, '701234567' => null] as $phone => $expected) {
	request($visitor, 'medlem.php', ['name' => 'Nils', 'phone' => (string) $phone] + $ola);
	check("phone number for Vipps: '$phone'", ($created()[count($created()) - 1][3]['customer']['phoneNumber'] ?? null) === $expected);
}
$nils = $created()[count($created()) - 1][3]['reference'];
request($admin, 'admin/');
check('opening the list collects payments from people who never came back', $captures($nils) === 1 && $one("SELECT paid_year FROM members WHERE name = 'Nils'") == date('Y'));
check('unknown reference leads to the front page', str_contains(request($visitor, 'betaling.php?ref=medlem-finnes-ikke'), "Location: ./\r\n"));
$state('DOWN');
check('sign-up survives that Vipps is down', str_contains(request($visitor, 'medlem.php', ['name' => 'Siri'] + $ola), '#takk') && $one("SELECT COUNT(*) FROM members WHERE name = 'Siri'") == 1);

$post($admin, ['action' => 'delete', 'id' => $id]);
check('member is deleted', !$one("SELECT id FROM members WHERE id = $id"));
$db->exec('DELETE FROM admins');
check('removed admin is locked out at once', !str_contains(request($admin, 'admin/'), 'ola@example.no'));

$setup('admin@example.no');
$attacker = $client();
for ($i = 0; $i < 11; $i++) {
	$last = $post($attacker, ['action' => 'login', 'email' => 'admin@example.no', 'password' => "gjett$i"]);
}
check('guessing passwords is stopped', str_contains($last, 'For mange forsøk'));
check('no PHP errors in the server log', !preg_match('/PHP (Warning|Notice|Deprecated|Fatal|Parse)/', file_get_contents("$dir/log")));
echo "All passed\n";
