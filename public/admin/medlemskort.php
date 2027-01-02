<?php
// The membership card that medlem.php sends to new members: a PDF in business card size (85 x 55 mm).
// Modelled on the association's own card design. All measures are in points, 72 to an inch.
declare(strict_types=1);

const CARD_SENDER = 'post@tunetformestring.no';
const CARD_WIDTH = 85 / 25.4 * 72;
const CARD_HEIGHT = 55 / 25.4 * 72;
const CARD_TEXT_LEFT = 107;
const CARD_TEXT_WIDTH = 124;
// Widths of characters in Helvetica, in thousandths of the font size. The rest are 556 or close to it.
const CHARACTER_WIDTHS = [
	222 => "'ijl‚‘’", 278 => ' !,./:;I[\]ftÌÍÎÏìíîï|', 333 => '()-`r„“”', 500 => 'Jcksvxyzšžçýÿ', 611 => 'FTZŽßø+<=>~',
	667 => '&ABEKPSVXYŠŸÀÁÂÃÄÅÈÉÊËÝÞ', 722 => 'CDHNRUwÇÐÑÙÚÛÜ', 778 => 'GOQÒÓÔÕÖØ', 833 => 'Mm', 889 => '%æ', 1015 => 'WœŒÆ@…—™‰',
];

function text_width(string $text, float $size): float
{
	static $widths;
	if (!$widths) {
		foreach (CHARACTER_WIDTHS as $width => $characters) {
			$widths = ($widths ?? []) + array_fill_keys(mb_str_split($characters), $width);
		}
	}
	return array_sum(array_map(fn($character) => $widths[$character] ?? 556, mb_str_split($text))) * $size / 1000;
}

/** Splits text into lines that fit on the card, also in the middle of very long words. */
function wrap_text(string $text, float $size): array
{
	$lines = [];
	$line = '';
	foreach (preg_split('/\s+/u', $text) as $word) {
		if ($line !== '' && text_width("$line $word", $size) > CARD_TEXT_WIDTH) {
			$lines[] = $line;
			$line = '';
		}
		$line = ltrim("$line $word");
		while (text_width($line, $size) > CARD_TEXT_WIDTH) {
			$length = mb_strlen($line) - 1;
			while (text_width(mb_substr($line, 0, $length), $size) > CARD_TEXT_WIDTH) {
				$length--;
			}
			$lines[] = mb_substr($line, 0, $length);
			$line = mb_substr($line, $length);
		}
	}
	return [...$lines, $line];
}

/**
 * Changes letters that the PDF's built-in fonts lack, such as ł, to the closest one they have.
 * ponytail: other alphabets, such as Cyrillic, become question marks; include a font file in the PDF if that is needed.
 */
function card_letters(string $text): string
{
	$from = 'ąāćčďđęěėēģįīķļłńňņőřśșťțůűųūźż';
	$to = 'aaccddeeeegiikllnnnorssttuuuuzz';
	return strtr($text, array_combine(mb_str_split($from . mb_strtoupper($from)), str_split($to . strtoupper($to))));
}

/** The card as a PDF file. */
function card_pdf(array $member, int $number): string
{
	$content = '';
	$write = function (float $y, string $text, float $size, string $font = 'Regular', string $color = '0.122 0.239 0.212') use (&$content) {
		$content .= sprintf("BT /%s %.2F Tf %s rg %.2F %.2F Td <%s> Tj ET\n", $font, $size, $color, CARD_TEXT_LEFT, CARD_HEIGHT - $y, bin2hex(mb_convert_encoding($text, 'Windows-1252', 'UTF-8')));
	};

	// Background, dividing line and logo
	$content .= sprintf("0.953 0.961 0.937 rg 0 0 %.2F %.2F re f\n", CARD_WIDTH, CARD_HEIGHT);
	$content .= sprintf("0.122 0.239 0.212 rg 97 15 0.8 %.2F re f\n", CARD_HEIGHT - 30);
	$content .= sprintf("q 78 0 0 41.6 11 %.2F cm /Logo Do Q\n", (CARD_HEIGHT - 41.6) / 2);

	$write(25, 'Medlemskort', 13, 'Bold', '0.180 0.302 0.275');
	// Long names and addresses get smaller letters, so that everything fits above the contact details.
	$size = 8.5;
	do {
		$size -= 0.5;
		$fields = [
			'Navn:' => wrap_text(card_letters($member['name']), $size),
			'Adresse:' => wrap_text(card_letters($member['address']), $size),
			'Medlemsnummer:' => [(string) $number],
		];
	} while (array_sum(array_map('count', $fields)) * $size * 1.2 > 40);
	$y = 39;
	foreach ($fields as $label => $lines) {
		$write($y, $label, 6, 'Bold');
		foreach ($lines as $line) {
			$y += $size * 1.2;
			$write($y, $line, $size);
		}
		$y += 11.5;
	}
	$write(CARD_HEIGHT - 31.5, '+47 99 55 44 90', 6);
	$write(CARD_HEIGHT - 23.5, CARD_SENDER, 6);
	$write(CARD_HEIGHT - 15.5, 'Snertingdalsvegen 1816, 2838 Snertingdal', 6);

	// A PDF can hold the compressed pixels and the colours of a simple PNG file as they are.
	$png = file_get_contents(__DIR__ . '/medlemskort-logo.png');
	$chunks = ['PLTE' => '', 'IDAT' => ''];
	for ($at = 8; $at < strlen($png); $at += 12 + $length) {
		['length' => $length, 'type' => $type] = unpack('Nlength/a4type', $png, $at);
		$chunks[$type] = ($chunks[$type] ?? '') . substr($png, $at + 8, $length);
	}
	['width' => $width, 'height' => $height, 'bits' => $bits] = unpack('Nwidth/Nheight/Cbits', $chunks['IHDR']);
	$colors = strlen($chunks['PLTE']) / 3 - 1;

	$stream = fn(string $dictionary, string $data) => "<< $dictionary /Length " . strlen($data) . " >>\nstream\n$data\nendstream";
	$font = fn(string $name) => "<< /Type /Font /Subtype /Type1 /BaseFont /$name /Encoding /WinAnsiEncoding >>";
	$objects = [
		'<< /Type /Catalog /Pages 2 0 R /Lang (nb) >>',
		'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Contents 4 0 R /Resources << /Font << /Regular 5 0 R /Bold 6 0 R >> /XObject << /Logo 7 0 R >> >> >>', CARD_WIDTH, CARD_HEIGHT),
		$stream('', $content),
		$font('Helvetica'),
		$font('Helvetica-Bold'),
		$stream("/Type /XObject /Subtype /Image /Width $width /Height $height /BitsPerComponent $bits /ColorSpace [/Indexed /DeviceRGB $colors <" . bin2hex($chunks['PLTE'])
			. ">] /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 1 /BitsPerComponent $bits /Columns $width >>", $chunks['IDAT']),
	];
	$pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
	$index = "0000000000 65535 f \n";
	foreach ($objects as $i => $object) {
		$index .= sprintf("%010d 00000 n \n", strlen($pdf));
		$pdf .= $i + 1 . " 0 obj\n$object\nendobj\n";
	}
	$count = count($objects) + 1;
	return "{$pdf}xref\n0 $count\n{$index}trailer\n<< /Size $count /Root 1 0 R >>\nstartxref\n" . strlen($pdf) . "\n%%EOF\n";
}

/** Emails the card to the member. Throws if the server does not accept the message. */
function send_card(array $member, int $number): void
{
	$text = "Velkommen som medlem i Tunet for Mestring!\n\n"
		. "Medlemskortet ditt ligger vedlagt. Det har samme størrelse som et visittkort. Vil du skrive det ut, velger du 100 % eller «Faktisk størrelse».\n\n"
		. "Vennlig hilsen\nTunet for Mestring\n+47 99 55 44 90\n" . CARD_SENDER . "\nSnertingdalsvegen 1816, 2838 Snertingdal\n";
	$part = fn(string $headers, string $content) => "$headers\r\nContent-Transfer-Encoding: base64\r\n\r\n" . chunk_split(base64_encode($content));
	$boundary = bin2hex(random_bytes(16));
	$body = "--$boundary\r\n" . $part('Content-Type: text/plain; charset=utf-8', $text)
		. "--$boundary\r\n" . $part("Content-Type: application/pdf; name=\"medlemskort.pdf\"\r\nContent-Disposition: attachment; filename=\"medlemskort.pdf\"", card_pdf($member, $number))
		. "--$boundary--\r\n";
	// -f sets the envelope sender, which SPF is checked against.
	$sent = mail($member['email'], 'Medlemskort fra Tunet for Mestring', $body, [
		'From' => 'Tunet for Mestring <' . CARD_SENDER . '>',
		'MIME-Version' => '1.0',
		'Content-Type' => "multipart/mixed; boundary=\"$boundary\"",
	], '-f' . CARD_SENDER);
	if (!$sent) {
		throw new RuntimeException('mail() did not accept the message');
	}
}
