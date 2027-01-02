<?php
// The membership card that medlem.php sends to new members: a PDF with the design from medlemskort.png
// and the member's details written in its white boxes. Font sizes are in points, 72 to an inch.
declare(strict_types=1);

const CARD_SENDER = 'post@tunetformestring.no';
// The design is 1051 x 602 pixels at 300 pixels per inch, which is a business card of 89 x 51 mm.
const CARD_PIXEL = 72 / 300;
// The white boxes in the design, in pixels: left, top, width, height. Measure them again if the design changes.
const CARD_BOXES = [
	'name' => [104, 99, 509, 58],
	'address' => [104, 214, 509, 92],
	'number' => [104, 393, 239, 57],
	'expires' => [376, 393, 237, 57],
];
const CARD_LINE = 1.15; // line height, as a part of the font size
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

/** Splits text into lines of at most $width points, also in the middle of very long words. */
function wrap_text(string $text, float $size, float $width): array
{
	$lines = [];
	$line = '';
	foreach (preg_split('/\s+/u', $text) as $word) {
		if ($line !== '' && text_width("$line $word", $size) > $width) {
			$lines[] = $line;
			$line = '';
		}
		$line = ltrim("$line $word");
		while (text_width($line, $size) > $width) {
			$length = mb_strlen($line) - 1;
			while (text_width(mb_substr($line, 0, $length), $size) > $width) {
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
	// The compressed pixels of a plain PNG file can be put in the PDF as they are.
	$png = file_get_contents(__DIR__ . '/medlemskort.png');
	['width' => $width, 'height' => $height, 'format' => $format] = unpack('Nwidth/Nheight/a5format', $png, 16);
	if ($format !== "\x08\x02\0\0\0") {
		throw new RuntimeException('medlemskort.png must be an 8-bit RGB file without transparency or interlacing');
	}
	$pixels = '';
	for ($at = 8; $at < strlen($png); $at += 12 + $length) {
		['length' => $length, 'type' => $type] = unpack('Nlength/a4type', $png, $at);
		$pixels .= $type === 'IDAT' ? substr($png, $at + 8, $length) : '';
	}
	$pageWidth = $width * CARD_PIXEL;
	$pageHeight = $height * CARD_PIXEL;

	$content = sprintf("q %.2F 0 0 %.2F 0 0 cm /Design Do Q\n0.122 0.239 0.212 rg\n", $pageWidth, $pageHeight);
	$values = [
		'name' => card_letters($member['name']),
		'address' => card_letters($member['address']),
		'number' => (string) $number,
		// The fee is for a calendar year, see paid_year in the member list.
		'expires' => '31.12.' . date('Y'),
	];
	foreach ($values as $box => $text) {
		[$left, $top, $boxWidth, $boxHeight] = array_map(fn($pixels) => $pixels * CARD_PIXEL, CARD_BOXES[$box]);
		// Long text gets smaller letters, so that it stays inside the box.
		$size = 9.5;
		do {
			$size -= 0.5;
			$lines = wrap_text($text, $size, $boxWidth - 6);
			$textHeight = count($lines) * $size * CARD_LINE;
		} while ($textHeight > $boxHeight - 2);
		// The first line's baseline, with the text in the middle of the box. Capital letters are 0.72 of the font size.
		$y = $top + ($boxHeight - $textHeight) / 2 + $size * (CARD_LINE + 0.72) / 2;
		foreach ($lines as $line) {
			$content .= sprintf("BT /Regular %.2F Tf %.2F %.2F Td <%s> Tj ET\n", $size, $left + 3, $pageHeight - $y, bin2hex(mb_convert_encoding($line, 'Windows-1252', 'UTF-8')));
			$y += $size * CARD_LINE;
		}
	}

	$stream = fn(string $dictionary, string $data) => "<< $dictionary /Length " . strlen($data) . " >>\nstream\n$data\nendstream";
	$objects = [
		'<< /Type /Catalog /Pages 2 0 R /Lang (nb) >>',
		'<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
		sprintf('<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2F %.2F] /Contents 4 0 R /Resources << /Font << /Regular 5 0 R >> /XObject << /Design 6 0 R >> >> >>', $pageWidth, $pageHeight),
		$stream('', $content),
		'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>',
		$stream("/Type /XObject /Subtype /Image /Width $width /Height $height /BitsPerComponent 8 /ColorSpace /DeviceRGB /Filter /FlateDecode /DecodeParms << /Predictor 15 /Colors 3 /BitsPerComponent 8 /Columns $width >>", $pixels),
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
