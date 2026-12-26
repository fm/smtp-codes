<?php

// Open Graph cards for smtp.codes: 1200×630 PNGs drawn with GD, in the site's
// black-and-white style with a dotted, rounded frame like the .card boxes.
// Uses JetBrains Mono (SIL Open Font License, see build/fonts/OFL.txt).

const OG_WIDTH = 1200;
const OG_HEIGHT = 630;
const OG_MARGIN = 80;

function og_font($weight) {
	return __DIR__.'/fonts/JetBrainsMono-'.$weight.'.ttf';
}

function og_text_width($size, $font, $text) {
	$box = imagettfbbox($size, 0, $font, $text);
	return $box[2] - $box[0];
}

// Turn HTML from the data files into one line of plain text
function og_plain_text($html) {
	$text = str_replace(['<br>', '<br/>', '<br />'], ' ', $html);
	$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	return trim(preg_replace('/\s+/', ' ', $text));
}

// Wrap text to a width, keeping at most $max_lines and ending with … if cut
function og_wrap($text, $size, $font, $width, $max_lines) {
	$lines = [];
	$line = '';
	$words = explode(' ', $text);
	foreach($words as $i => $word) {
		$try = $line === '' ? $word : $line.' '.$word;
		if(og_text_width($size, $font, $try) <= $width) {
			$line = $try;
			continue;
		}
		$lines[] = $line;
		$line = $word;
		if(count($lines) === $max_lines) {
			// Out of room: shorten the last line until the ellipsis fits
			$last = array_pop($lines);
			while($last !== '' && og_text_width($size, $font, $last.'…') > $width) {
				$last = preg_replace('/\s*\S+$/', '', $last);
			}
			$lines[] = rtrim($last, ' ,.;:').'…';
			return $lines;
		}
	}
	if($line !== '') $lines[] = $line;
	return $lines;
}

// Like og_wrap, but when the text doesn't fit, end at the last whole sentence
// that does instead of cutting mid-sentence. Falls back to … only when even
// the first sentence is too long.
function og_wrap_sentences($text, $size, $font, $width, $max_lines) {
	$lines = og_wrap($text, $size, $font, $width, $max_lines);
	if(!str_ends_with(end($lines), '…')) {
		return $lines;
	}
	$sentences = preg_split('/(?<=[.!?])\s+/', $text);
	for($n = count($sentences) - 1; $n > 0; $n--) {
		$shorter = og_wrap(implode(' ', array_slice($sentences, 0, $n)), $size, $font, $width, $max_lines);
		if(!str_ends_with(end($shorter), '…')) {
			return $shorter;
		}
	}
	return $lines;
}

// A dotted rounded rectangle, made of small dots spaced along its outline
function og_dotted_frame($img, $color, $x1, $y1, $x2, $y2, $radius, $spacing, $dot) {
	$points = [];
	$straight = function($ax, $ay, $bx, $by) use (&$points, $spacing) {
		$length = hypot($bx - $ax, $by - $ay);
		$steps = max(1, (int) round($length / $spacing));
		for($i = 0; $i < $steps; $i++) {
			$points[] = [$ax + ($bx - $ax) * $i / $steps, $ay + ($by - $ay) * $i / $steps];
		}
	};
	$arc = function($cx, $cy, $from) use (&$points, $spacing, $radius) {
		$steps = max(1, (int) round((M_PI / 2 * $radius) / $spacing));
		for($i = 0; $i < $steps; $i++) {
			$a = deg2rad($from + 90 * $i / $steps);
			$points[] = [$cx + cos($a) * $radius, $cy + sin($a) * $radius];
		}
	};
	$straight($x1 + $radius, $y1, $x2 - $radius, $y1);
	$arc($x2 - $radius, $y1 + $radius, 270);
	$straight($x2, $y1 + $radius, $x2, $y2 - $radius);
	$arc($x2 - $radius, $y2 - $radius, 0);
	$straight($x2 - $radius, $y2, $x1 + $radius, $y2);
	$arc($x1 + $radius, $y2 - $radius, 90);
	$straight($x1, $y2 - $radius, $x1, $y1 + $radius);
	$arc($x1 + $radius, $y1 + $radius, 180);
	foreach($points as [$x, $y]) {
		imagefilledellipse($img, (int) round($x), (int) round($y), $dot, $dot, $color);
	}
}

// Draw one card and save it as a PNG.
//   $label     small line at the top, like "SMTP Error Code"
//   $headline  the big text, like "550" or "Google"
//   $text      a description, wrapped and cut to fit
//   $footer    small text at the bottom right, like "13 providers"
function og_card($file, $label, $headline, $text, $footer) {
	$img = imagecreatetruecolor(OG_WIDTH, OG_HEIGHT);
	$black = imagecolorallocate($img, 0, 0, 0);
	$white = imagecolorallocate($img, 255, 255, 255);
	$grey = imagecolorallocate($img, 160, 160, 160);
	imagefill($img, 0, 0, $black);

	$regular = og_font('Regular');
	$bold = og_font('Bold');
	$inner = OG_WIDTH - OG_MARGIN * 2;

	og_dotted_frame($img, $white, 40, 40, OG_WIDTH - 40, OG_HEIGHT - 40, 24, 12, 4);

	// Label
	$y = OG_MARGIN + 28;
	imagettftext($img, 26, 0, OG_MARGIN, $y, $grey, $regular, mb_strtoupper($label));

	// Headline, as big as fits on one line. If it doesn't fit even at the
	// smallest size, drop a trailing "(…)", then cut it with …
	$min = 64;
	$size = 120;
	while($size > $min && og_text_width($size, $bold, $headline) > $inner) {
		$size -= 4;
	}
	if(og_text_width($size, $bold, $headline) > $inner) {
		$headline = trim(preg_replace('/\s*\([^)]*\)$/', '', $headline));
		while($size < 120 && og_text_width($size + 4, $bold, $headline) <= $inner) {
			$size += 4;
		}
		while(mb_strlen($headline) > 1 && og_text_width($size, $bold, $headline) > $inner) {
			$headline = rtrim(mb_substr($headline, 0, -2)).'…';
		}
	}
	$y += 24 + $size;
	imagettftext($img, $size, 0, OG_MARGIN - 6, $y, $white, $bold, $headline);

	// Description
	$y += 42;
	$text_size = 26;
	foreach(og_wrap_sentences($text, $text_size, $regular, $inner, 4) as $line) {
		$y += 44;
		imagettftext($img, $text_size, 0, OG_MARGIN, $y, $white, $regular, $line);
	}

	// Footer
	$footer_y = OG_HEIGHT - OG_MARGIN;
	imagettftext($img, 26, 0, OG_MARGIN, $footer_y, $white, $bold, 'smtp.codes');
	if($footer !== '') {
		$width = og_text_width(26, $regular, $footer);
		imagettftext($img, 26, 0, OG_WIDTH - OG_MARGIN - $width, $footer_y, $grey, $regular, $footer);
	}

	imagepng($img, $file, 9);
}
