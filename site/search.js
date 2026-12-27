// smtp.codes search
//
// Matches what someone types or pastes (a code, a provider, or a whole bounce
// message) against every response in /search.json, which build/build.php
// writes. Everything runs in the browser; nothing typed leaves the page.
//
// Scoring: each word is weighted by how rare it is across all responses
// (IDF), so "gsmtp" or "5.7.26" counts for far more than "message". A response
// scores by how much of its own weight the query covers, with a smaller share
// for how much of the query it explains, plus bonuses for the same SMTP code
// and enhanced status code. Addresses, IPs, IDs and the placeholders the data
// uses ({IP}, x.xx.xx.xx, example.com) are dropped before matching, since they
// differ in every real bounce.

(function () {
	'use strict';

	var form = document.querySelector('.search');
	if (!form) return;

	var input = form.querySelector('textarea');
	var status = form.querySelector('.search-status');
	var list = form.querySelector('.search-results');
	var more = form.querySelector('.search-more');
	var CONTRIBUTE_URL = 'https://github.com/fm/smtp-codes/blob/main/CONTRIBUTING.md';

	var MAX_RESULTS = 10;
	var MIN_SCORE = 0.12;
	// Drop results scoring under this share of the best one
	var RELATIVE_CUTOFF = 0.5;
	// A word that ends at least this many of one provider's responses, and is
	// in no one else's, marks that provider
	var SIGNATURE_MIN = 3;
	var SIGNATURE_BONUS = 0.15;

	var STOPWORDS = new Set(('a an and are as at be been by for from has have if in into is it its ' +
		'not of on or our please that the this to was were will with you your ' +
		'x xx xxx ip id example com said smtp').split(' '));

	var index = null;
	var loading = null;

	// Lower-case text with the parts that change per bounce removed
	function clean(text) {
		return text.toLowerCase()
			.replace(/https?:\/\/\S+/g, function (url) {
				// Keep the host, drop the path and query
				var host = url.replace(/^https?:\/\//, '').split(/[\/?#]/)[0];
				return ' ' + host + ' ';
			})
			.replace(/[^\s<>()\[\]]+@[^\s<>()\[\]]+/g, ' ')            // email addresses
			.replace(/\b(?:\d{1,3}|x{1,3})(?:\.(?:\d{1,3}|x{1,3})){3}\b/g, ' ') // IPv4 and x.xx.xx.xx
			.replace(/\b[0-9a-f]{0,4}(?::[0-9a-f]{0,4}){2,7}\b/g, ' ')  // IPv6
			.replace(/\{ip\}/g, ' ');
	}

	// SMTP codes in the text: basic (550) and enhanced (5.7.26)
	function codesIn(text) {
		var basic = text.match(/\b[245]\d\d\b/g) || [];
		var enhanced = text.match(/\b[245]\.\d{1,3}\.\d{1,3}\b/g) || [];
		return { basic: basic, enhanced: enhanced };
	}

	function tokenize(text) {
		var cleaned = clean(text);
		var codes = codesIn(cleaned);
		var words = cleaned.replace(/\b[245]\.\d{1,3}\.\d{1,3}\b/g, ' ')
			.split(/[^a-z0-9]+/)
			.filter(function (word) {
				if (word.length < 2 || STOPWORDS.has(word)) return false;
				// Long digit runs and mixed IDs are per-message noise
				if (/^\d{4,}$/.test(word)) return false;
				if (word.length > 12 && /\d/.test(word) && /[a-z]/.test(word)) return false;
				return true;
			});
		return { words: words, codes: codes };
	}

	function unique(items) {
		return Array.from(new Set(items));
	}

	// Neighbouring word pairs, so word order counts: "client host blocked"
	// should beat a response that only shares the same words scattered around
	function pairs(words) {
		var out = [];
		for (var i = 1; i < words.length; i++) out.push(words[i - 1] + ' ' + words[i]);
		return unique(out);
	}

	function build(data) {
		var domains = {};
		data.providers.forEach(function (provider) {
			domains[provider.id] = provider.domains || [];
		});

		var records = data.responses.map(function (r) {
			var own = tokenize(r.response);
			var extra = tokenize(r.name + ' ' + r.provider + ' ' + domains[r.provider].join(' ') + ' ' + r.description);
			return {
				data: r,
				// Words in the response itself count fully; provider names,
				// domains and the description help, but count for less
				words: unique(own.words),
				pairs: pairs(own.words),
				ending: own.words[own.words.length - 1],
				extra: unique(extra.words),
				enhanced: unique(own.codes.enhanced),
				code: String(r.code)
			};
		});

		var df = {};
		records.forEach(function (record) {
			unique(record.words.concat(record.extra)).forEach(function (word) {
				df[word] = (df[word] || 0) + 1;
			});
		});
		var total = records.length;
		function idf(word) {
			return Math.log(1 + total / (df[word] || 0.5));
		}

		// Sign-offs: a word that ends several of one provider's responses and
		// appears nowhere in anyone else's, like Gmail's "gsmtp". Seeing one in
		// a bounce says who sent it, even when another provider's text is close
		var endings = {};
		var owners = {};
		records.forEach(function (record) {
			var provider = record.data.provider;
			record.words.forEach(function (word) {
				(owners[word] = owners[word] || {})[provider] = true;
			});
			var last = record.ending;
			if (!last) return;
			var counts = endings[last] = endings[last] || {};
			counts[provider] = (counts[provider] || 0) + 1;
		});
		var signatures = {};
		Object.keys(endings).forEach(function (word) {
			var providers = Object.keys(owners[word]);
			if (providers.length === 1 && endings[word][providers[0]] >= SIGNATURE_MIN) {
				signatures[word] = providers[0];
			}
		});

		records.forEach(function (record) {
			record.weight = record.words.reduce(function (sum, word) { return sum + idf(word); }, 0) || 1;
		});

		return { records: records, idf: idf, signatures: signatures, codes: data.codes, providers: data.providers };
	}

	function load() {
		if (!loading) {
			loading = fetch(form.dataset.index)
				.then(function (response) {
					if (!response.ok) throw new Error(response.status);
					return response.json();
				})
				.then(function (data) { index = build(data); })
				.catch(function () {
					loading = null;
					status.textContent = 'Search couldn’t load. Use the lists of codes and providers below.';
				});
		}
		return loading;
	}

	function search(text) {
		var query = tokenize(text);
		var words = unique(query.words);
		var queryPairs = new Set(pairs(query.words));
		var idf = index.idf;
		var last = words[words.length - 1];
		// While typing, let the last word match as a prefix ("mimec" → mimecast)
		var typing = last && last.length >= 3 && !/\s$/.test(text);

		var signedBy = {};
		words.forEach(function (word) {
			if (index.signatures[word]) signedBy[index.signatures[word]] = true;
		});

		var queryWeight = words.reduce(function (sum, word) { return sum + idf(word); }, 0);
		var hasCodes = query.codes.basic.length + query.codes.enhanced.length > 0;
		if (!queryWeight && !hasCodes) return [];

		function has(list, word, isLast) {
			if (list.indexOf(word) !== -1) return true;
			if (isLast && typing) {
				return list.some(function (candidate) { return candidate.indexOf(word) === 0; });
			}
			return false;
		}

		var results = index.records.map(function (record) {
			var own = 0;
			var extra = 0;
			words.forEach(function (word) {
				var isLast = word === last;
				if (has(record.words, word, isLast)) own += idf(word);
				else if (has(record.extra, word, isLast)) extra += idf(word);
			});

			// How much of this response the query covers, and how much of the
			// query this response explains
			var coverage = own / record.weight;
			var explained = queryWeight ? (own + extra * 0.6) / queryWeight : 0;
			var score = coverage * 0.55 + explained * 0.45;
			if (record.pairs.length) {
				var shared = record.pairs.filter(function (pair) { return queryPairs.has(pair); }).length;
				score += 0.2 * shared / record.pairs.length;
			}

			var sameEnhanced = record.enhanced.some(function (code) { return query.codes.enhanced.indexOf(code) !== -1; });
			if (query.codes.basic.indexOf(record.code) !== -1) score += 0.15;
			if (sameEnhanced) score += 0.2;
			if (signedBy[record.data.provider]) score += SIGNATURE_BONUS;
			// The basic code alone shouldn't outrank text that actually matches
			if (!own && !extra && !sameEnhanced) score *= 0.5;

			return { record: record, score: score };
		});

		results.sort(function (a, b) { return b.score - a.score; });
		var floor = Math.max(MIN_SCORE, results.length ? results[0].score * RELATIVE_CUTOFF : 0);
		return results
			.filter(function (result) { return result.score >= floor; })
			.slice(0, MAX_RESULTS);
	}

	// Codes and providers named outright: "550", "gmail", "mimecast"
	function shortcuts(text) {
		var cleaned = text.trim().toLowerCase();
		if (!cleaned || cleaned.length > 40) return [];
		var links = [];
		index.codes.forEach(function (code) {
			if (String(code.code) === cleaned) links.push({ label: 'SMTP code ' + code.code, url: code.url });
		});
		index.providers.forEach(function (provider) {
			var names = [provider.id, provider.name.toLowerCase()].concat(provider.domains);
			if (cleaned.length >= 3 && names.some(function (name) { return name.indexOf(cleaned) === 0; })) {
				links.push({ label: provider.name, url: provider.url });
			}
		});
		return links.slice(0, 5);
	}

	function el(tag, className, text) {
		var node = document.createElement(tag);
		if (className) node.className = className;
		if (text) node.textContent = text;
		return node;
	}

	function link(url, text) {
		var a = el('a', null, text);
		a.href = url;
		return a;
	}

	// The line under the results: every response for the code in the query,
	// shown with or without results, since a close match can still be the
	// wrong one and a bounce can be worded unlike anything stored
	function renderMore(text, links, hasResults) {
		more.replaceChildren();
		var lead = hasResults ? 'Not the one? ' : '';
		var known = {};
		index.codes.forEach(function (code) { known[code.code] = code.url; });
		var shortcutUrls = links.map(function (l) { return l.url; });

		var found = unique(codesIn(clean(text)).basic);
		var listed = found.filter(function (code) { return known[code] && shortcutUrls.indexOf(known[code]) === -1; });
		var missing = found.filter(function (code) { return !known[code]; });

		if (listed.length) {
			var shown = listed.slice(0, 3);
			more.appendChild(document.createTextNode(lead + 'See every documented response for '));
			shown.forEach(function (code, i) {
				if (i) more.appendChild(document.createTextNode(i === shown.length - 1 ? ' or ' : ', '));
				more.appendChild(link(known[code], code));
			});
			more.appendChild(document.createTextNode(' →'));
			return;
		}
		// "550" on its own already got a "Go to SMTP code 550" shortcut
		if (shortcutUrls.length && !missing.length) return;

		if (missing.length) {
			more.appendChild(document.createTextNode('There are no ' + missing[0] + ' responses here yet. Browse the '));
			more.appendChild(link('#codes', 'codes'));
		}
		else {
			more.appendChild(document.createTextNode(lead + 'Browse all '));
			more.appendChild(link('#codes', 'codes'));
			more.appendChild(document.createTextNode(' and '));
			more.appendChild(link('#providers', 'providers'));
		}
		if (!hasResults || missing.length) {
			more.appendChild(document.createTextNode(', or '));
			more.appendChild(link(CONTRIBUTE_URL, 'contribute this one'));
		}
		more.appendChild(document.createTextNode('.'));
	}

	function render(text) {
		list.replaceChildren();
		if (!text.trim()) {
			status.textContent = '';
			more.replaceChildren();
			return;
		}

		var links = shortcuts(text);
		var results = search(text);

		links.forEach(function (link) {
			var item = el('li');
			var a = el('a');
			a.href = link.url;
			a.appendChild(el('span', 'result-title', 'Go to ' + link.label + ' →'));
			item.appendChild(a);
			list.appendChild(item);
		});

		results.forEach(function (result) {
			var r = result.record.data;
			var item = el('li');
			var a = el('a');
			a.href = r.url;
			a.appendChild(el('span', 'result-title', r.code + ' · ' + r.name));
			a.appendChild(el('span', 'result-response', r.response));
			if (r.description) {
				var info = r.description.length > 220 ? r.description.slice(0, 217).replace(/\s+\S*$/, '') + '…' : r.description;
				a.appendChild(el('span', 'info result-info', info));
			}
			item.appendChild(a);
			list.appendChild(item);
		});

		if (results.length) {
			status.textContent = results.length === 1 ? '1 matching response' : results.length + ' matching responses, best match first';
		}
		else if (links.length) {
			status.textContent = '';
		}
		else {
			status.textContent = 'No matching responses yet.';
		}
		renderMore(text, links, results.length > 0);
	}

	// One row until there's more to show, then grow to fit (CSS caps it)
	function fit() {
		input.style.height = 'auto';
		input.style.height = input.scrollHeight + (input.offsetHeight - input.clientHeight) + 'px';
	}

	var timer = null;
	function update() {
		clearTimeout(timer);
		timer = setTimeout(function () {
			var text = input.value;
			if (index) render(text);
			else load().then(function () { if (index) render(input.value); });
		}, 120);
	}

	input.addEventListener('focus', load, { once: true });
	input.addEventListener('input', fit);
	input.addEventListener('input', update);
	window.addEventListener('resize', fit);

	// Enter searches; Shift+Enter still adds a line for multi-line bounces
	input.addEventListener('keydown', function (event) {
		if (event.key === 'Enter' && !event.shiftKey) {
			event.preventDefault();
			update();
		}
	});

	// Allow links like /?q=550+5.7.1 (read only: pasted bounces often hold
	// addresses, so the page never writes the query into the URL)
	var q = new URLSearchParams(location.search).get('q');
	if (q) {
		input.value = q;
		fit();
		update();
	}
})();
