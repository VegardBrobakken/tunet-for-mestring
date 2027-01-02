<?php
// Member list for administrators. Accounts are made with setup.php.
declare(strict_types=1);
require __DIR__ . '/vipps.php';

// Without the last slash, the forms and styles on this page would point to the front page.
if (preg_match('~^[^?]*/admin(\?|$)~', $_SERVER['REQUEST_URI'])) {
	header('Location: admin/', true, 302);
	exit;
}

const IDLE_LIMIT = 60 * 60;
// Checked when the email is unknown, so the answer takes equally long either way.
const DUMMY_HASH = '$2y$12$UF/tf9wm3h/x2cQcDxAxC.jApPfxJbHQqdjOgMj0XY9sGO4pbAzuO';

header("Content-Security-Policy: default-src 'none'; style-src 'self'; script-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');

session_name('tunet_admin');
session_set_cookie_params([
	'httponly' => true,
	'samesite' => 'Strict',
	// The login only works over https, except when testing on this machine.
	'secure' => !preg_match('/^localhost(:\d+)?$/', $_SERVER['HTTP_HOST'] ?? ''),
]);
session_start(['use_strict_mode' => true, 'gc_maxlifetime' => IDLE_LIMIT]);

function e(mixed $value): string
{
	return htmlspecialchars((string) $value, ENT_QUOTES);
}

function redirect(string $message = ''): never
{
	$_SESSION['message'] = $message;
	header('Location: ./', true, 303);
	exit;
}

function csrf(): string
{
	$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
	return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '" />';
}

function valid_date(string $date): bool
{
	$parsed = DateTime::createFromFormat('!Y-m-d', $date);
	return $parsed && $parsed->format('Y-m-d') === $date && $date >= '1900-01-01';
}

/** Sends the rows as an Excel file. Every cell is text, so nothing is run as a formula. */
function send_xlsx(array $rows): never
{
	$sheet = '';
	foreach ($rows as $row) {
		$sheet .= '<row>';
		foreach ($row as $cell) {
			$sheet .= '<c t="inlineStr"><is><t xml:space="preserve">' . htmlspecialchars((string) $cell, ENT_XML1) . '</t></is></c>';
		}
		$sheet .= '</row>';
	}
	$xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>';
	$main = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';
	$types = 'application/vnd.openxmlformats-officedocument.spreadsheetml';
	$rel = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
	$packageRel = 'http://schemas.openxmlformats.org/package/2006/relationships';
	$file = tempnam(sys_get_temp_dir(), 'medlem');
	$zip = new ZipArchive();
	$zip->open($file, ZipArchive::OVERWRITE);
	$zip->addFromString('[Content_Types].xml', "$xml<Types xmlns=\"http://schemas.openxmlformats.org/package/2006/content-types\"><Default Extension=\"rels\" ContentType=\"application/vnd.openxmlformats-package.relationships+xml\"/><Default Extension=\"xml\" ContentType=\"application/xml\"/><Override PartName=\"/xl/workbook.xml\" ContentType=\"$types.sheet.main+xml\"/><Override PartName=\"/xl/worksheets/sheet1.xml\" ContentType=\"$types.worksheet+xml\"/></Types>");
	$zip->addFromString('_rels/.rels', "$xml<Relationships xmlns=\"$packageRel\"><Relationship Id=\"rId1\" Type=\"$rel/officeDocument\" Target=\"xl/workbook.xml\"/></Relationships>");
	$zip->addFromString('xl/workbook.xml', "$xml<workbook xmlns=\"$main\" xmlns:r=\"$rel\"><sheets><sheet name=\"Medlemmer\" sheetId=\"1\" r:id=\"rId1\"/></sheets></workbook>");
	$zip->addFromString('xl/_rels/workbook.xml.rels', "$xml<Relationships xmlns=\"$packageRel\"><Relationship Id=\"rId1\" Type=\"$rel/worksheet\" Target=\"worksheets/sheet1.xml\"/></Relationships>");
	$zip->addFromString('xl/worksheets/sheet1.xml', "$xml<worksheet xmlns=\"$main\"><cols><col min=\"1\" max=\"7\" width=\"28\" customWidth=\"1\"/></cols><sheetData>$sheet</sheetData></worksheet>");
	$zip->close();
	$content = file_get_contents($file);
	unlink($file);
	header('Content-Type: ' . $types . '.sheet');
	header('Content-Disposition: attachment; filename="medlemmer-' . date('Y-m-d') . '.xlsx"');
	echo $content;
	exit;
}

const LOGO = '<a class="logo" href="../" title="Til nettsiden"><img src="../tunetformestring-logo.jpg" alt="Tunet for Mestring" width="1307" height="663" /></a>';

function page_start(string $title): void
{
	?>
<!doctype html>
<html lang="nb">
	<head>
		<meta charset="utf-8" />
		<meta name="viewport" content="width=device-width, initial-scale=1" />
		<meta name="format-detection" content="telephone=no" />
		<title><?= e($title) ?> – Tunet for Mestring</title>
		<link rel="icon" type="image/svg+xml" href="../favicon.svg" />
		<link rel="stylesheet" href="admin.css" />
		<script src="admin.js" defer></script>
	</head>
	<body>
<?php
}

$year = (int) date('Y');
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
$action = $post && is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$error = null;

if ($post && !(is_string($_POST['csrf'] ?? null) && hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf']) && $_POST['csrf'] !== '')) {
	redirect('Siden hadde vært åpen for lenge. Prøv igjen.');
}

// Looked up on every request, so a removed administrator is locked out at once.
$admin = null;
if (isset($_SESSION['admin']) && time() - $_SESSION['seen'] < IDLE_LIMIT) {
	$admin = q('SELECT id, email FROM admins WHERE id = ?', [$_SESSION['admin']])->fetch() ?: null;
	$_SESSION['seen'] = time();
}

if (!$admin) {
	unset($_SESSION['admin']);
	if ($action === 'login') {
		$email = mb_strtolower(trim((string) (is_string($_POST['email'] ?? null) ? $_POST['email'] : '')));
		$password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
		$byVisitor = 'login ' . $_SERVER['REMOTE_ADDR'];
		$byEmail = 'login ' . $email;
		if (throttled($byVisitor, 10) || throttled($byEmail, 30)) {
			$error = 'For mange forsøk. Vent 15 minutter og prøv igjen.';
		} else {
			$found = q('SELECT id, password FROM admins WHERE email = ?', [$email])->fetch();
			if (password_verify($password, $found['password'] ?? DUMMY_HASH) && $found) {
				session_regenerate_id(true);
				$_SESSION = ['admin' => $found['id'], 'seen' => time()];
				redirect();
			}
			record_attempt($byVisitor);
			record_attempt($byEmail);
			$error = 'Feil e-post eller passord.';
		}
	} elseif ($post) {
		$error = 'Du er logget ut. Logg inn på nytt.';
	}
	page_start('Logg inn');
	?>
		<main class="narrow login">
			<?= LOGO ?>

			<?php if ($error ??= ($_SESSION['message'] ?? null) ?: null): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif ?>
			<form method="post" action="./">
				<?= csrf() ?>
				<label>E-post <input name="email" type="email" autocomplete="username" required autofocus /></label>
				<label>Passord <input name="password" type="password" autocomplete="current-password" required /></label>
				<button name="action" value="login">Logg inn</button>
			</form>
		</main>
	</body>
</html>
<?php
	unset($_SESSION['message']);
	exit;
}

$id = filter_var($_REQUEST['id'] ?? null, FILTER_VALIDATE_INT) ?: null;
$form = null;

if ($action === 'logout') {
	$_SESSION = [];
	session_regenerate_id(true);
	redirect('Du er logget ut.');
} elseif ($action === 'paid') {
	q('UPDATE members SET paid_year = ? WHERE id = ?', [$year, $id]);
	redirect('Kontingent er markert som betalt.');
} elseif ($action === 'delete') {
	q('DELETE FROM members WHERE id = ?', [$id]);
	redirect('Medlemmet er slettet.');
} elseif ($action === 'save') {
	[$form, $error] = clean_member($_POST);
	$form['joined'] = is_string($_POST['joined'] ?? null) ? $_POST['joined'] : '';
	$form['paid_year'] = is_string($_POST['paid_year'] ?? null) ? trim($_POST['paid_year']) : '';
	$paid = $form['paid_year'] === '' ? null : filter_var($form['paid_year'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 2000, 'max_range' => $year + 1]]);
	if (!$error && !valid_date($form['joined'])) {
		$error = 'Skriv inn en gyldig innmeldingsdato.';
	}
	if (!$error && $paid === false) {
		$error = 'Året for kontingent må være mellom 2000 og ' . ($year + 1) . ', eller tomt.';
	}
	if (!$error) {
		if ($id) {
			try {
				q('UPDATE members SET name = ?, email = ?, phone = ?, address = ?, joined = ?, paid_year = ? WHERE id = ?', [
					$form['name'], $form['email'], $form['phone'], $form['address'], $form['joined'], $paid, $id,
				]);
				$saved = true;
			} catch (PDOException $e) {
				if ($e->getCode() !== '23000') {
					throw $e;
				}
				$saved = false;
			}
		} else {
			$saved = add_member($form, $form['joined'], $paid);
		}
		if ($saved) {
			redirect('Medlemmet er lagret.');
		}
		$error = 'Et medlem med samme navn og e-post finnes allerede.';
	}
} elseif (isset($_GET['export'])) {
	$rows = [['Medlemsnummer', 'Navn', 'E-post', 'Telefon', 'Adresse', 'Innmeldt', 'Sist betalt kontingent']];
	foreach (q('SELECT id, name, email, phone, address, joined, paid_year FROM members ORDER BY name') as $member) {
		$rows[] = array_values($member);
	}
	send_xlsx($rows);
} elseif (isset($_GET['new'])) {
	$form = ['name' => '', 'email' => '', 'phone' => '', 'address' => '', 'joined' => date('Y-m-d'), 'paid_year' => ''];
} elseif ($id) {
	$form = q('SELECT * FROM members WHERE id = ?', [$id])->fetch() ?: redirect('Medlemmet finnes ikke lenger.');
}

if ($form) {
	page_start($id ? 'Endre medlem' : 'Nytt medlem');
	?>
		<main class="narrow">
			<?= LOGO ?>

			<p><a href="./">Tilbake til listen</a></p>
			<h1><?= $id ? 'Endre medlem' : 'Nytt medlem' ?></h1>
			<?php if ($id): ?><p>Medlemsnummer <?= $id ?></p><?php endif ?>
			<?php if ($error): ?><p class="error" role="alert"><?= e($error) ?></p><?php endif ?>
			<form method="post" action="./">
				<?= csrf() ?>
				<?php if ($id): ?><input type="hidden" name="id" value="<?= $id ?>" /><?php endif ?>
				<label>Navn <input name="name" maxlength="100" value="<?= e($form['name']) ?>" autocomplete="off" required /></label>
				<label>E-post <input name="email" type="email" maxlength="254" value="<?= e($form['email']) ?>" autocomplete="off" required /></label>
				<label>Telefon (valgfritt) <input name="phone" type="tel" maxlength="20" value="<?= e($form['phone']) ?>" autocomplete="off" /></label>
				<label>Adresse <input name="address" maxlength="200" value="<?= e($form['address']) ?>" autocomplete="off" /></label>
				<label>Innmeldt <input name="joined" type="date" value="<?= e($form['joined']) ?>" required /></label>
				<label>Sist betalt kontingent, år (valgfritt) <input name="paid_year" type="number" min="2000" max="<?= $year + 1 ?>" value="<?= e($form['paid_year']) ?>" /></label>
				<button name="action" value="save">Lagre</button>
			</form>
			<?php if ($id): ?>
			<details>
				<summary>Slett medlem</summary>
				<p>Medlemmet blir slettet for godt. Dette kan ikke angres.</p>
				<form method="post" action="./">
					<?= csrf() ?>
					<input type="hidden" name="id" value="<?= $id ?>" />
					<button class="danger" name="action" value="delete">Slett for godt</button>
				</form>
			</details>
			<?php endif ?>
		</main>
	</body>
</html>
<?php
	exit;
}

settle_open();
$members = q('SELECT * FROM members ORDER BY joined DESC, id DESC')->fetchAll();
$message = $_SESSION['message'] ?? '';
unset($_SESSION['message']);
page_start('Medlemmer');
?>
		<header>
			<?= LOGO ?>

			<form method="post" action="./">
				<?= csrf() ?>
				<span><?= e($admin['email']) ?></span>
				<button class="plain" name="action" value="logout">Logg ut</button>
			</form>
		</header>
		<main>
			<h1>Medlemmer <span id="count"><?= count($members) ?></span></h1>
			<?php if ($message): ?><p class="notice" role="status"><?= e($message) ?></p><?php endif ?>
			<div class="tools">
				<input id="search" type="search" placeholder="Søk i listen" aria-label="Søk i listen" autocomplete="off" />
				<a class="button" href="?new">Nytt medlem</a>
				<a class="button outline" href="?export">Last ned til Excel</a>
			</div>
			<?php if (!$members): ?>
			<p>Ingen medlemmer ennå. Nye innmeldinger fra nettsiden dukker opp her.</p>
			<?php else: ?>
			<table>
				<thead>
					<tr>
						<?php foreach (['Nr.', 'Navn', 'E-post', 'Telefon', 'Adresse', 'Innmeldt', "Kontingent $year"] as $column): ?>
						<th<?= $column === 'Innmeldt' ? ' aria-sort="descending"' : '' ?>><button type="button"><?= $column ?></button></th>
						<?php endforeach ?>
					</tr>
				</thead>
				<tbody>
					<?php foreach ($members as $member): ?>
					<tr>
						<td class="number"><?= (int) $member['id'] ?></td>
						<td><a href="?id=<?= (int) $member['id'] ?>"><?= e($member['name']) ?></a></td>
						<td><?= e($member['email']) ?></td>
						<td class="phone"><?= e($member['phone']) ?></td>
						<td><?= e($member['address']) ?></td>
						<td class="date" data-sort="<?= e($member['joined']) ?>"><?= e(date('d.m.Y', strtotime($member['joined']))) ?></td>
						<td>
							<?php if ((int) $member['paid_year'] >= $year): ?>
							Betalt
							<?php else: ?>
							<form method="post" action="./">
								<?= csrf() ?>
								<input type="hidden" name="id" value="<?= (int) $member['id'] ?>" />
								Ikke betalt
								<button class="plain" name="action" value="paid" aria-label="Marker <?= e($member['name']) ?> som betalt">Marker betalt</button>
							</form>
							<?php endif ?>
						</td>
					</tr>
					<?php endforeach ?>
				</tbody>
			</table>
			<p id="empty" hidden>Ingen treff.</p>
			<?php endif ?>
		</main>
	</body>
</html>
