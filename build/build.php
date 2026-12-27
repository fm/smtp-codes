<?php

// smtp.codes Build Script
//
// Turns the JSON in /data into a Neato site source (https://neato.pub/docs):
//
//   <out>/neato.yaml           written only if it doesn't already exist
//   <out>/templates/page.html  from site/template.html
//   <out>/content/*.md         one page per code, provider, plus home and contributors
//   <out>/content/404.html     hand-made 404 page
//   <out>/content/assets/      stylesheet and fonts
//   <out>/content/og/*.png     an Open Graph card for every page (see og.php)
//   <out>/content/search.json  every response in one flat list, for the home
//                              page search (site/search.js) and anyone else
//
// Usage: php build/build.php [--out=DIR]   (default: neato-out)
//
// <out> can be a clone of the site's Neato Git repo. Everything in content/ and
// templates/page.html is generated and overwritten on every run, so don't edit
// those in Neato's editor. The created, modified and uuid fields that Neato
// writes back into front matter are carried over from the previous run.

require __DIR__.'/og.php';

const SITE_URL = 'https://smtp.codes';

$root = realpath(__DIR__.'/..');

$options = getopt('', ['out:']);
$out_dir = $options['out'] ?? $root.'/neato-out';
if(!str_starts_with($out_dir, '/')) {
	$out_dir = getcwd().'/'.$out_dir;
}
$out_dir = rtrim($out_dir, '/');
$content_dir = $out_dir.'/content';
$templates_dir = $out_dir.'/templates';

// Front matter keys that Neato manages and that we keep between runs
const PRESERVED_KEYS = ['created', 'modified', 'uuid'];

function clear_directory($dir) {
	if (!is_dir($dir)) return;
	$items = array_diff(scandir($dir), ['.', '..']);
	foreach ($items as $item) {
		$path = $dir . DIRECTORY_SEPARATOR . $item;
		if (is_dir($path)) {
			clear_directory($path);
			rmdir($path);
		}
		else {
			unlink($path);
		}
	}
}

function load_json($file) {
	$json = file_get_contents($file);
	if(!json_validate($json)) {
		fwrite(STDERR, "The file $file is not valid JSON. Please correct the format and try again.\n");
		exit(1);
	}
	return json_decode($json, true);
}

// Read the Neato-managed front matter fields from every existing page
function read_preserved_front_matter($dir) {
	$preserved = [];
	if(!is_dir($dir)) return $preserved;
	$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
	foreach($files as $file) {
		if($file->getExtension() !== 'md') continue;
		$text = file_get_contents($file->getPathname());
		if(!preg_match('/\A---\r?\n(.*?)\r?\n---/s', $text, $m)) continue;
		$relative = substr($file->getPathname(), strlen($dir) + 1);
		foreach(preg_split('/\r?\n/', $m[1]) as $line) {
			if(preg_match('/^('.implode('|', PRESERVED_KEYS).'):\s*(.*)$/', $line, $kv)) {
				$preserved[$relative][$kv[1]] = $kv[2];
			}
		}
	}
	return $preserved;
}

// Quote a value for a single-line YAML front matter entry
function yaml_value($value) {
	$value = trim(preg_replace('/\s+/', ' ', $value));
	return "'".str_replace("'", "''", $value)."'";
}

// Neato fills in {anything} it recognises and warns about the rest. Escape braces
// that come from our data (like "{IP}" in some responses) so they print as-is.
function escape_drop_ins($html) {
	return preg_replace('/\{(?=[A-Za-z0-9_.:\/-]+\})/', '{\\', $html);
}

// Plain text from a description that may hold HTML (<br>, links, entities)
function search_text($html) {
	$text = preg_replace('/<br\s*\/?>/i', ' ', $html);
	$text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
	return trim(preg_replace('/\s+/', ' ', $text));
}

// "1 code", "7 codes"
function plural($count, $word) {
	return $count.' '.$word.($count === 1 ? '' : 's');
}

// A short description for the description and og:description tags: whole
// sentences up to $max characters, or the first sentence cut with … if that's
// already too long. HTML-escaped, since Neato drops it into the attribute as-is.
function meta_description($html, $max = 160) {
	$text = og_plain_text($html);
	$out = '';
	foreach(preg_split('/(?<=[.!?])\s+/', $text) as $sentence) {
		$try = $out === '' ? $sentence : $out.' '.$sentence;
		if(mb_strlen($try) > $max) break;
		$out = $try;
	}
	if($out === '') {
		$out = preg_replace('/\s+\S*$/', '', mb_substr($text, 0, $max - 1));
		$out = rtrim($out, ' ,.;:').'…';
	}
	return htmlspecialchars($out, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// Write a content page with front matter, and draw its Open Graph card.
// $name is relative to content/. $card is [label, headline, text, footer] for og_card().
function write_page($name, $title, $description, $body, $card) {
	global $content_dir, $preserved;

	$slug = basename($name, '.md');
	$path = $slug === 'index' ? '/' : '/'.$slug.'/';
	$image = 'og/'.($slug === 'index' ? 'home' : $slug).'.png';
	og_card($content_dir.'/'.$image, ...$card);

	$front_matter = [
		'title' => yaml_value($title),
		// Fills {description} in the template's description tags
		'description' => yaml_value(meta_description($description)),
		// Fill {url} and {image} in the template's og: tags
		'url' => yaml_value(SITE_URL.$path),
		'image' => yaml_value(SITE_URL.'/'.$image),
		'markdown' => 'false',
		// Named on every page so the site doesn't depend on templates.page in
		// the hosted neato.yaml, which we don't control
		'template' => 'page.html',
	];
	foreach($preserved[$name] ?? [] as $key => $value) {
		$front_matter[$key] = $value;
	}
	$text = "---\n";
	foreach($front_matter as $key => $value) {
		$text .= $key.': '.$value."\n";
	}
	$text .= "---\n".escape_drop_ins($body);
	file_put_contents($content_dir.'/'.$name, $text);
}

// Links to the cards further down the page, as [anchor id => label]
function render_jump_list($items) {
	if(count($items) === 0) return '';
	$html = '<ul class="jump-list">'."\n";
	foreach($items as $id => $label) {
		$html .= '<li><a href="#'.$id.'">'.$label.'</a></li>'."\n";
	}
	return $html.'</ul>'."\n";
}

// The list of responses for one provider on a code page, or one code on a provider page
function render_responses($responses) {
	$content = '';
	foreach($responses as $response) {
		if(isset($response['description']) && $response['description'] !== '') {
			$description = '<p class="info">'.$response['description'].'</p>';
		}
		else {
			$description = null;
		}

		if(isset($response['links']) && count($response['links']) > 0) {
			$links = '<ul>'."\n";
			foreach($response['links'] as $link) {
				$links .= '<li><a href="'.$link.'">'.$link.'</a></li>'."\n";
			}
			$links .= '</ul>'."\n";
		}
		else {
			$links = null;
		}

		if(is_null($description) && is_null($links)) {
			$content .= '<dd>'.htmlentities($response['response']).'</dd>'."\n";
		}
		else {
			$content .= '<dd><details><summary>'.htmlentities($response['response']).'</summary>'.$description.$links.'</details></dd>'."\n";
		}
	}
	return $content;
}

$start = microtime(true);
echo 'Building!'."\n";

// Load and check all data up front
$codes = [];
foreach(glob($root.'/data/codes/*.json') as $file) {
	$codes[] = load_json($file);
}
$providers = load_json($root.'/data/providers.json');
$contributors = load_json($root.'/data/contributors.json');

// Clean up each code's provider list: take names from providers.json (the
// copies in code files drift), merge repeated entries for the same provider,
// and sort by name ignoring case
$provider_names = array_column($providers, 'name', 'id');
foreach($codes as &$code_data) {
	$merged = [];
	foreach($code_data['providers'] as $entry) {
		$id = $entry['id'];
		if(!isset($provider_names[$id])) {
			fwrite(STDERR, "Warning: code {$code_data['code']} lists provider \"$id\", which isn't in providers.json\n");
		}
		if(isset($merged[$id])) {
			$merged[$id]['responses'] = array_merge($merged[$id]['responses'], $entry['responses']);
			continue;
		}
		$entry['name'] = $provider_names[$id] ?? $entry['name'];
		$merged[$id] = $entry;
	}
	uasort($merged, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));
	$code_data['providers'] = array_values($merged);
}
unset($code_data);

// Remember Neato's front matter fields, then start content/ from scratch
$preserved = read_preserved_front_matter($content_dir);
clear_directory($content_dir);
@mkdir($content_dir.'/assets', 0755, true);
@mkdir($content_dir.'/og', 0755, true);
@mkdir($templates_dir, 0755, true);
echo 'Cleared '.$content_dir."\n";

// Template
$template = file_get_contents($root.'/site/template.html');
file_put_contents($templates_dir.'/page.html', $template);

// Site config, only for a fresh folder (a cloned Neato repo already has one)
if(!file_exists($out_dir.'/neato.yaml')) {
	file_put_contents($out_dir.'/neato.yaml', <<<YAML
	site:
	  domain: smtp.codes
	  name: SMTP Codes
	  lang: en
	  timezone: UTC

	paths:
	  content: "./content"
	  templates: "./templates"
	  published: "./published"
	  cache: "./cache"

	templates:
	  page: "page.html"

	publishing:
	  clear_published_directory: false
	  parse_php: false

	YAML);
}

// Static assets
foreach(glob($root.'/site/*.{css,js,woff2}', GLOB_BRACE) as $file) {
	copy($file, $content_dir.'/assets/'.basename($file));
}
copy($root.'/site/404.html', $content_dir.'/404.html');

$all_codes = [];
$all_providers = [];
$search_records = [];

// Code pages
foreach($codes as $data) {

	$code = $data['code'];
	$all_codes[] = $code;

	$code_type = in_array(substr($code, 0, 1), ['4', '5']) ? 'Error ' : null;
	$title = 'SMTP '.$code_type.'Code '.$code;

	$content = '<h1>'.$title.'</h1>'."\n";
	$content .= '<p>'.$data['description'].'</p>'."\n";

	$content .= '<h2>Providers</h2>'."\n";
	// Short names in the list ("United Internet"); the card keeps the full name
	$short_names = array_map(fn($name) => preg_replace('/\s*\([^)]*\)$/', '', $name), array_column($data['providers'], 'name', 'id'));
	$content .= render_jump_list($short_names);

	$content .= '<dl>'."\n";
	foreach($data['providers'] as $provider) {
		$content .= '<div class="card">'."\n";
		$content .= '<dt id="'.$provider['id'].'">'.$provider['name'].'<span class="top"><a href="#">↑</a></span></dt>'."\n";
		$content .= render_responses($provider['responses']);
		$content .= '</div>'."\n";

		foreach($provider['responses'] as $response) {
			$search_records[] = [
				'code' => $code,
				'provider' => $provider['id'],
				'name' => $provider['name'],
				'response' => $response['response'],
				'description' => search_text($response['description'] ?? ''),
				'url' => '/'.$code.'/#'.$provider['id'],
			];
		}
	}
	$content .= '</dl>'."\n";

	$card = ['SMTP '.$code_type.'Code', (string) $code, og_plain_text($data['description']), plural(count($data['providers']), 'provider')];
	write_page($code.'.md', $title, $data['description'], $content, $card);
}

// Provider pages
foreach($providers as $provider) {

	$all_providers[$provider['id']] = $provider['name'];
	$title = $provider['name'];

	$content = '<h1>'.$title.'</h1>'."\n";
	$content .= '<p>'.$provider['description'].'</p>'."\n";

	if(isset($provider['links']) && count($provider['links']) > 0) {
		$content .= '<h2>Links</h2>'."\n";
		$content .= '<ul>'."\n";
		foreach($provider['links'] as $link) {
			$content .= '<li><a href="'.$link.'">'.$link.'</a></li>'."\n";
		}
		$content .= '</ul>'."\n";
	}

	if(isset($provider['domains']) && count($provider['domains']) > 0) {
		$content .= '<h2>Domains</h2>'."\n";
		$content .= '<ul>'."\n";
		foreach($provider['domains'] as $domain) {
			$content .= '<li>'.$domain.'</li>'."\n";
		}
		$content .= '</ul>'."\n";
	}

	// This provider's responses, by code
	$provider_codes = [];
	foreach($codes as $code_data) {
		foreach($code_data['providers'] as $code_provider) {
			if($code_provider['id'] == $provider['id']) {
				$provider_codes[$code_data['code']] = $code_provider['responses'];
			}
		}
	}

	$content .= '<h2>Codes</h2>'."\n";
	$content .= render_jump_list(array_combine(array_keys($provider_codes), array_keys($provider_codes)));

	if(count($provider_codes) > 0) {
		$content .= '<dl>'."\n";
		foreach($provider_codes as $code => $responses) {
			$content .= '<div class="card">'."\n";
			$content .= '<dt id="'.$code.'"><a href="/'.$code.'">'.$code.'</a><span class="top"><a href="#">↑</a></span></dt>'."\n";
			$content .= render_responses($responses);
			$content .= '</div>'."\n";
		}
		$content .= '</dl>'."\n";
	}
	else {
		$content .= '<p>There are no known response codes for this provider.</p>'."\n";
	}

	$footer = count($provider_codes) > 0 ? plural(count($provider_codes), 'code') : 'No codes yet';
	$card = ['Email Provider', $provider['name'], og_plain_text($provider['description']), $footer];
	write_page($provider['id'].'.md', $title, $provider['description'], $content, $card);
}

// Contributors page
$content = '<h1>Contributors</h1>'."\n";
$content .= '<ul>'."\n";
foreach($contributors as $contributor) {
	if($contributor['url'] !== '') {
		$content .= '<li><a href="'.$contributor['url'].'">'.$contributor['name'].'</a></li>'."\n";
	}
	else {
		$content .= '<li>'.$contributor['name'].'</li>'."\n";
	}
}
$content .= '</ul>'."\n";
$card = ['SMTP Codes', 'Contributors', 'The people who have added and corrected SMTP responses on smtp.codes.', plural(count($contributors), 'contributor')];
write_page('contributors.md', 'Contributors', 'Contributors to the SMTP Codes website', $content, $card);

// Search index: one record per response, plus the provider list so a search
// can match a provider's domains (gmail.com finds Google)
$search_providers = [];
foreach($providers as $provider) {
	$search_providers[] = [
		'id' => $provider['id'],
		'name' => $provider['name'],
		'domains' => $provider['domains'] ?? [],
		'url' => '/'.$provider['id'].'/',
	];
}
$search_json = json_encode([
	'codes' => array_map(fn($code) => ['code' => $code, 'url' => '/'.$code.'/'], $all_codes),
	'providers' => $search_providers,
	'responses' => $search_records,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
file_put_contents($content_dir.'/search.json', $search_json);

// Home page. Cache-busting versions for the search script and index, since the
// body can't use Neato's {version:} drop-in (escape_drop_ins escapes it)
$content = str_replace(
	['SEARCH_JS_VERSION', 'SEARCH_JSON_VERSION'],
	[substr(md5_file($root.'/site/search.js'), 0, 8), substr(md5($search_json), 0, 8)],
	file_get_contents($root.'/site/landing.html')
);
// The ids are link targets for the search's "browse the lists" line
$content .= '<h2 id="codes">Codes</h2>'."\n";
$content .= '<ul>'."\n";
foreach($all_codes as $code) {
	$content .= '<li><a href="/'.$code.'">'.$code.'</a>'."\n";
}
$content .= '</ul>'."\n";
$content .= '<h2 id="providers">Providers</h2>'."\n";
$content .= '<ul>'."\n";
foreach($all_providers as $provider_id => $provider_name) {
	$content .= '<li><a href="/'.$provider_id.'">'.$provider_name.'</a>'."\n";
}
$content .= '</ul>'."\n";
$card = ['Email Deliverability Reference', 'SMTP Codes', 'A collection of SMTP responses from email systems and what they mean.', plural(count($all_codes), 'code').' · '.plural(count($all_providers), 'provider')];
write_page('index.md', 'SMTP Codes', 'A collection of SMTP responses from email systems and what they mean.', $content, $card);

$end = microtime(true);
echo 'Built the Neato site in '.round(($end - $start), 3).' seconds: '.$out_dir."\n";
