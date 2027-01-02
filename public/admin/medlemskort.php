<?php
// The membership card that medlem.php sends to new members. Modelled on the association's own card design.
declare(strict_types=1);

const CARD_SENDER = 'post@tunetformestring.no';

/** The card as HTML. Tables and inline styles, because email programs ignore most other layout. */
function card_html(array $member, int $number, string $logo): string
{
	$name = htmlspecialchars($member['name'], ENT_QUOTES);
	$address = htmlspecialchars($member['address'], ENT_QUOTES);
	$sender = CARD_SENDER;
	return <<<HTML
	<!doctype html>
	<html lang="nb">
	<head>
	<meta charset="utf-8">
	<meta name="viewport" content="width=device-width, initial-scale=1">
	<meta name="color-scheme" content="light only">
	<title>Medlemskort</title>
	</head>
	<body style="margin:0;padding:8px;background:#ffffff;color:#1b2623;font:16px/1.5 'Avenir Next',Avenir,'Segoe UI',Arial,sans-serif">
	<p style="margin:0 0 16px">Velkommen som medlem i Tunet for Mestring! Her er medlemskortet ditt.</p>
	<table role="presentation" width="100%" cellpadding="0" cellspacing="0" bgcolor="#f3f5ef" style="max-width:600px;background:#f3f5ef;color:#1f3d36;table-layout:fixed">
	<tr><td width="40%" height="32" style="font-size:0;line-height:0">&nbsp;</td><td></td></tr>
	<tr>
	<td align="center" valign="middle" style="padding:0 10px;border-right:2px solid #1f3d36">
	<img src="$logo" alt="Tunet for Mestring" width="240" style="display:block;width:100%;max-width:240px;height:auto">
	</td>
	<td valign="top" style="padding:0 8px 0 14px;font:14px/1.4 'Avenir Next',Avenir,'Segoe UI',Arial,sans-serif;color:#1f3d36;word-wrap:break-word;overflow-wrap:break-word">
	<p style="margin:0 0 12px;font-size:24px;line-height:1.2;font-weight:bold;color:#2e4d46">Medlemskort</p>
	<p style="margin:0 0 8px"><strong>Navn:</strong><br>$name</p>
	<p style="margin:0 0 8px"><strong>Adresse:</strong><br>$address</p>
	<p style="margin:0 0 24px"><strong>Medlemsnummer:</strong><br>$number</p>
	<p style="margin:0;font-size:12px;line-height:1.6">
	<a href="tel:+4799554490" style="color:#1f3d36;text-decoration:none">+47 99 55 44 90</a><br>
	<a href="mailto:$sender" style="color:#1f3d36;text-decoration:none">$sender</a><br>
	Snertingdalsvegen 1816, 2838&nbsp;Snertingdal</p>
	</td>
	</tr>
	<tr><td colspan="2" height="32" style="font-size:0;line-height:0">&nbsp;</td></tr>
	</table>
	</body>
	</html>
	HTML;
}

/** Emails the card to the member. Throws if the server does not accept the message. */
function send_card(array $member, int $number): void
{
	$text = "Velkommen som medlem i Tunet for Mestring! Her er medlemskortet ditt.\n\nMEDLEMSKORT\nMedlemsnummer: $number\nNavn: {$member['name']}\nAdresse: {$member['address']}\n\n"
		. "Tunet for Mestring\n+47 99 55 44 90\n" . CARD_SENDER . "\nSnertingdalsvegen 1816, 2838 Snertingdal\n";
	$part = fn(string $headers, string $content) => "$headers\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($content));
	$outer = bin2hex(random_bytes(16));
	$inner = bin2hex(random_bytes(16));
	// The logo is part of the message, because many email programs block images from websites.
	$body = "--$outer\r\n" . $part('Content-Type: text/plain; charset=utf-8', $text)
		. "--$outer\r\nContent-Type: multipart/related; boundary=\"$inner\"\r\n\r\n"
		. "--$inner\r\n" . $part('Content-Type: text/html; charset=utf-8', card_html($member, $number, 'cid:logo@tunetformestring.no'))
		. "--$inner\r\n" . $part("Content-Type: image/png\r\nContent-ID: <logo@tunetformestring.no>\r\nContent-Disposition: inline; filename=\"logo.png\"", file_get_contents(__DIR__ . '/medlemskort-logo.png'))
		. "--$inner--\r\n--$outer--\r\n";
	// -f sets the envelope sender, which SPF is checked against.
	$sent = mail($member['email'], 'Medlemskort fra Tunet for Mestring', $body, [
		'From' => 'Tunet for Mestring <' . CARD_SENDER . '>',
		'MIME-Version' => '1.0',
		'Content-Type' => "multipart/alternative; boundary=\"$outer\"",
	], '-f' . CARD_SENDER);
	if (!$sent) {
		throw new RuntimeException('mail() did not accept the message');
	}
}
