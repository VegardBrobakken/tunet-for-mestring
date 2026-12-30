<?php
// Tests sign-up and /admin against a temporary copy with the server's folders and an
// empty database: php test.php
declare(strict_types=1);

$dir = sys_get_temp_dir() . '/tunet-test-' . bin2hex(random_bytes(4));
mkdir("$dir/public_html/default/admin", 0700, true);
mkdir("$dir/private", 0700);
copy(__DIR__ . '/public/medlem.php', "$dir/public_html/default/medlem.php");
foreach (glob(__DIR__ . '/public/admin/*') as $file) {
	copy($file, "$dir/public_html/default/admin/" . basename($file));
}
file_put_contents("$dir/private/config.php", "<?php return ['dsn' => 'sqlite:$dir/test.sqlite', 'user' => null, 'password' => null];");
$setup = fn(string $email) => (string) shell_exec('php ' . escapeshellarg("$dir/public_html/default/admin/setup.php") . ' ' . escapeshellarg($email));
$password = trim(explode('): ', $setup('admin@example.no'))[1]);

$port = random_int(20000, 40000);
$server = proc_open(['php', '-S', "localhost:$port", '-t', "$dir/public_html/default"], [1 => ['file', "$dir/log", 'w'], 2 => ['file', "$dir/log", 'a']], $pipes);
register_shutdown_function(function () use ($server, $dir) {
	proc_terminate($server);
	array_map('unlink', [...glob("$dir/public_html/default/admin/*"), "$dir/public_html/default/medlem.php", "$dir/private/config.php", ...glob("$dir/*.*"), "$dir/log"]);
	array_map('rmdir', ["$dir/public_html/default/admin", "$dir/public_html/default", "$dir/public_html", "$dir/private", $dir]);
});
for ($i = 0; $i < 50 && !@fsockopen('localhost', $port); $i++) {
	usleep(100_000);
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
$ola = ['name' => "Ola <b>O'Nordmann</b>", 'email' => 'Ola@Example.no', 'phone' => '+47 900 00 000', 'address' => 'Storgata 1 <b>, 0155 Oslo'];
check('sign-up is accepted', str_contains(request($visitor, 'medlem.php', $ola), 'Location: ./#takk'));
check('email is stored in lower case', $one('SELECT email FROM members') === 'ola@example.no');
check('address is stored', $one('SELECT address FROM members') === $ola['address']);
check('signing up twice gives the same answer', str_contains(request($visitor, 'medlem.php', $ola), '#takk'));
check('signing up twice stores one member', (int) $one('SELECT COUNT(*) FROM members') === 1);
check('two people can share an email', str_contains(request($visitor, 'medlem.php', ['name' => 'Kari'] + $ola), '#takk') && (int) $one('SELECT COUNT(*) FROM members') === 2);
foreach (['no name' => ['name' => ' '], 'bad email' => ['email' => 'ola'], 'bad phone' => ['phone' => 'ring meg'], 'no address' => ['address' => ' '], 'long address' => ['address' => str_repeat('x', 201)], 'array as name' => ['name' => ['x']], 'bot field' => ['website' => 'x', 'name' => 'Bot']] as $what => $change) {
	check("rejected: $what", str_contains(request($visitor, 'medlem.php', $change + $ola), '#feil'));
}
check('rejected sign-ups are not stored', (int) $one('SELECT COUNT(*) FROM members') === 2);
for ($i = 0; $i < 20; $i++) {
	$last = request($visitor, 'medlem.php', ['name' => "Masse $i"] + $ola);
}
check('mass sign-up is stopped', str_contains($last, '#feil'));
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
check('list shows address, escaped', str_contains($list, 'Storgata 1 &lt;b&gt;, 0155 Oslo'));

// Managing members
request($admin, 'admin/', ['action' => 'delete', 'id' => 1, 'csrf' => 'feil']);
check('forged request is refused', (int) $one('SELECT COUNT(*) FROM members') === 2);
$per = ['action' => 'save', 'name' => 'Per Ås', 'email' => 'per@example.no', 'phone' => '', 'joined' => '2026-01-31', 'paid_year' => ''];
$post($admin, $per);
$id = (int) $one("SELECT id FROM members WHERE name = 'Per Ås'");
check('member is added', $id > 0);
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
$cells = array_map(fn($row) => (string) $row->c[0]->is->t, iterator_to_array($sheet->sheetData->row, false));
check('export has the address', str_contains($zip->getFromName('xl/worksheets/sheet1.xml'), 'Nygata 2, 5003 Bergen'));
check('export has every member as text', count($cells) === 4 && in_array('=1+1 Ås', $cells, true) && in_array($ola['name'], $cells, true));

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
