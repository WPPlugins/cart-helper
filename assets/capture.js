/**
 * Cart Helper: przechwytywanie checkoutu.
 * Wysyła e-mail i stan zgody; koszyk i identyfikator ustala serwer.
 * Z polem zgody (oba checkouty): zgodę udziela i odbiera tylko to zgłoszenie. Bez kliknięcia w tej karcie nic nie
 * wysyła (poza informacją o wycofaniu). Każde kliknięcie ma własny numer (`op`) i wersję stanu zgody z serwera
 * (`rev`), którą karta znała w chwili kliknięcia i której potem nie podmieniamy; zegar przeglądarki nie decyduje
 * o niczym. Dopóki własne odznaczenie czeka na odpowiedź, kliknięcia w pole są pomijane (bez `disabled`, które
 * zabierałoby fokus klawiatury).
 * Bez pola zgody: klasyczny checkout wysyła adres po wyjściu z pola e-mail; w Checkout Blocks zapis robi
 * serwer, a ten skrypt tylko pokazuje zdanie sklepu (jeśli je ustawiono) i obsługuje "Nie, dziękuję".
 */
(function () {
	'use strict';

	var cfg = window.cartHelperCapture;
	var box = document.getElementById('cart_helper_consent');
	if (!cfg) {
		return;
	}

	var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;

	function post(fields) {
		var body = new URLSearchParams();
		body.set('nonce', cfg.nonce);
		Object.keys(fields).forEach(function (name) {
			// Funkcja liczy wartość w chwili wysyłki (żądanie mogło czekać w kolejce).
			body.set(name, typeof fields[name] === 'function' ? fields[name]() : fields[name]);
		});
		return fetch(cfg.url, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
			keepalive: true
		}).then(function (res) {
			return res.json().catch(function () {
				return null;
			}).then(function (data) {
				// Nową wersję bierzemy tylko po własnym odwołaniu albo odrzuceniu, nigdy po zwykłym zapisie.
				if (data && data.rev && (fields.consent === '0' || data.state === 'stale_rev' || data.state === 'unconfirmed')) {
					rev = data.rev;
				}
				return { status: res.status, data: data };
			});
		});
	}

	var rev = cfg.rev || ''; // Wersja stanu zgody znana tej karcie.

	function newTick() {
		return { op: newOp(), rev: rev };
	}

	function newOp() {
		return Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
	}

	var lastSeq = 0;

	// Numer decyzji: rośnie także między przeładowaniami strony. Serwer odrzuca starsze niż ostatnio przyjęta.
	function nextSeq() {
		lastSeq = Math.max(Date.now(), lastSeq + 1);
		return lastSeq;
	}

	var TIMEOUT = 15000;
	var STOP_RETRIES = [2000, 5000, 15000]; // Ponowienia wycofania i "Nie, dziękuję".
	var queue = Promise.resolve();

	// Żądania idą po kolei: równoległe nadpisują sobie sesję WooCommerce. Zawieszone nie blokuje kolejki na zawsze.
	function enqueue(fields) {
		var run = queue.then(function () {
			return new Promise(function (resolve, reject) {
				var limit = setTimeout(function () {
					reject(new Error('timeout'));
				}, TIMEOUT);
				post(fields).then(function (res) {
					clearTimeout(limit);
					resolve(res);
				}, function (error) {
					clearTimeout(limit);
					reject(error);
				});
			});
		});
		queue = run.catch(function () {});
		return run;
	}

	/**
	 * Wycofanie albo sprzeciw. Uznane dopiero po potwierdzeniu serwera; po porażce ponawiane.
	 * `stillWanted` pozwala porzucić ponowienia, gdy klient w międzyczasie zdecydował inaczej. `answered`
	 * (opcjonalne) dostaje znać po każdej próbie, udanej albo nie.
	 */
	function sendStop(fields, doneStates, stillWanted, done, failed, answered) {
		var attempt = 0;
		var seq = nextSeq();
		function again() {
			if (!stillWanted()) {
				return;
			}
			if (attempt >= STOP_RETRIES.length) {
				failed();
				return;
			}
			setTimeout(function () {
				if (stillWanted()) {
					go();
				}
			}, STOP_RETRIES[attempt++]);
		}
		function go() {
			fields.seq = String(seq);
			enqueue(fields).then(function (res) {
				heard();
				var data = res.data;
				if (res.status === 200 && data && data.ok && doneStates.indexOf(data.state) !== -1) {
					if (!stillWanted()) {
						return; // Spóźniona odpowiedź: klient zdecydował już inaczej, więc nie ruszamy nowszego stanu.
					}
					done();
					return;
				}
				if (data && data.state === 'stale') {
					// Serwer ma wyższy numer (np. zegar komputera się cofnął): przeskocz go i wyślij jeszcze raz.
					lastSeq = Math.max(lastSeq, Number(data.seq) || 0);
					seq = nextSeq();
				}
				again();
			}).catch(function () {
				heard();
				again();
			});
		}
		function heard() {
			if (answered) {
				answered();
			}
		}
		go();
		// Do wysłania przy wychodzeniu ze strony, gdy potwierdzenie jeszcze nie przyszło.
		return function () {
			fields.seq = String(seq);
			post(fields).catch(function () {});
		};
	}

	// Komunikat o niezapisanej decyzji pod wskazanym elementem; pusty tekst go usuwa.
	function showProblem(after, text) {
		var node = document.getElementById('cart_helper_problem');
		if (!text) {
			if (node) {
				node.parentNode.removeChild(node);
			}
			return;
		}
		if (!node) {
			if (!after || !after.parentNode) {
				return;
			}
			node = document.createElement('p');
			node.id = 'cart_helper_problem';
			node.className = 'cart-helper-problem';
			node.setAttribute('role', 'alert');
			node.style.cssText = 'display:block;width:100%;clear:both;color:#b32d2e;';
			after.parentNode.insertBefore(node, after.nextSibling);
		}
		node.textContent = text;
	}

	activityPing();

	// Wypełnianie formularza to też aktywność: najwyżej jeden sygnał na dwie minuty, tylko po działaniu klienta
	// w formularzu zamówienia i tylko gdy zapis może istnieć (zaznaczona zgoda, a bez pola zgody wpisany adres).
	function activityPing() {
		var EVERY = 120000;
		var last = Date.now();
		function mayBeSaved() {
			if (cfg.mode !== 'notice') {
				var tick = box || document.querySelector('input[type="checkbox"][id*="cart-helper-consent"]');
				return !!tick && tick.checked;
			}
			var field = document.getElementById('billing_email') || document.querySelector('.wc-block-checkout input[type="email"]');
			return !!field && EMAIL_RE.test(field.value.trim());
		}
		function note(e) {
			var target = e.target;
			if (!e.isTrusted || Date.now() - last < EVERY || !target || !target.closest || !target.closest('form.checkout, .wc-block-checkout') || !mayBeSaved()) {
				return;
			}
			last = Date.now();
			enqueue({ activity: '1' }).catch(function () {});
		}
		['input', 'change', 'click', 'keydown'].forEach(function (type) {
			document.addEventListener(type, note, true);
		});
	}

	if (cfg.mode === 'notice') {
		withoutCheckbox();
		return;
	}
	if (!box) {
		blocksPrivacyLink();
		blocksConsent();
		return;
	}

	// Checkout Blocks: o zgodzie mówimy serwerowi sami, razem z adresem z tej karty. Pole, które Blocks wysyła
	// przez Store API, niczego nie udziela i niczego nie odbiera.
	function blocksConsent() {
		if (!document.querySelector('.wp-block-woocommerce-checkout')) {
			return;
		}
		var tick = null;    // Kliknięcie w TEJ karcie.
		var bound = '';     // Adres, którego dotyczy zaznaczenie: pierwszy poprawny od chwili kliknięcia.
		var told = '';
		var episode = 0;    // Rośnie z każdą decyzją; starsze ponowienia wtedy odpadają.
		var flush = null;
		var own = false;    // Trwa odznaczanie przez skrypt.
		var waiting = false; // Odznaczenie czeka na odpowiedź serwera.

		// Przed Reactem (faza przechwytywania): ani pole, ani formularz nie widzą tego kliknięcia.
		document.addEventListener('click', function (e) {
			var field = e.target;
			if (waiting && !own && field && field.type === 'checkbox' && String(field.id).indexOf('cart-helper-consent') !== -1) {
				e.preventDefault();
				e.stopPropagation();
			}
		}, true);

		function tickBox() {
			return document.querySelector('input[type="checkbox"][id*="cart-helper-consent"]');
		}
		function address() {
			var input = document.querySelector('.wc-block-checkout input[type="email"]');
			return input ? input.value.trim() : '';
		}
		function problem(text) {
			var field = tickBox();
			showProblem(field ? field.closest('.wc-block-components-checkbox') || field.parentNode : null, text);
		}
		function forgetTick() {
			tick = null;
			bound = '';
			told = '';
		}

		// Odznaczenie albo (`changed`) inny lub usunięty adres. Mówimy o tym od razu, z ponowieniami.
		function stop(changed) {
			var mine = ++episode;
			var fields = { consent: '0', op: newOp(), email: '' };
			if (changed) {
				fields.changed = '1';
			}
			problem('');
			lock(true);
			flush = sendStop(fields, ['withdrawn', 'voided', 'no_record', 'noop'], function () {
				return mine === episode; // Po ponownym zaznaczeniu nie ponawiamy.
			}, function () {
				flush = null;
			}, function () {
				problem(cfg.withdrawFailed);
			}, function () {
				lock(false);
			});
		}

		// Ponowne zaznaczenie dopiero po odpowiedzi na odznaczenie: wtedy karta zna już nową wersję.
		function lock(on) {
			waiting = on;
			var field = tickBox();
			if (field) {
				field.setAttribute('aria-disabled', on ? 'true' : 'false');
			}
		}

		// Odznacza pole w formularzu. To nie jest decyzja klienta, a po `click()` przeglądarka zgłasza zmianę jak
		// prawdziwą (isTrusted), więc na ten czas wyłączamy nasz nasłuch: inaczej odwołałby zgodę z innej karty.
		function uncheck() {
			var field = tickBox();
			forgetTick();
			if (field && field.checked) {
				own = true;
				field.click();
				own = false;
			}
		}

		function report() {
			var email = address();
			if (!tick || !EMAIL_RE.test(email)) {
				return;
			}
			bound = bound || email.toLowerCase();
			if (email.toLowerCase() !== bound || email === told) {
				return;
			}
			told = email;
			var mine = tick;
			function current() {
				return tick === mine && told === email;
			}
			function again() {
				if (current()) {
					told = '';
				}
			}
			enqueue({ consent: '1', email: email, op: mine.op, rev: mine.rev, src: 'blocks', stamp: cfg.stamp || '', hp: '' }).then(function (res) {
				var data = res.data;
				if (!current()) {
					return;
				}
				if (data && (data.state === 'stale_rev' || data.state === 'unconfirmed')) {
					uncheck(); // To kliknięcie się nie liczy: klient widzi puste pole i może zaznaczyć ponownie.
				} else if (data && data.state === 'too_fast') {
					told = '';
					setTimeout(report, 2500);
				} else if (res.status !== 200 || !data || !data.ok) {
					again();
				}
			}).catch(again);
		}

		document.addEventListener('change', function (e) {
			var field = e.target;
			if (own || !e.isTrusted || !field || field.type !== 'checkbox' || String(field.id).indexOf('cart-helper-consent') === -1) {
				return;
			}
			forgetTick();
			if (field.checked) {
				episode++;
				flush = null;
				tick = newTick();
				problem('');
				report();
			} else {
				stop(false);
			}
		}, true);

		// Pole zaznaczone już po wczytaniu strony (serwer pamięta zgodę): pilnujemy adresu, który wtedy w nim był.
		document.addEventListener('focusin', function (e) {
			var field = tickBox();
			var email = address();
			if (e.target && e.target.type === 'email' && !bound && field && field.checked && EMAIL_RE.test(email)) {
				bound = email.toLowerCase();
			}
		});

		// Adres wpisany albo poprawiony po zaznaczeniu. Blocks nie wysyła na serwer pustego ani błędnego adresu.
		document.addEventListener('focusout', function (e) {
			if (!e.target || e.target.type !== 'email') {
				return;
			}
			setTimeout(function () {
				var field = tickBox();
				var email = address();
				if (field && field.checked && (bound ? email.toLowerCase() !== bound : !tick && !EMAIL_RE.test(email))) {
					// Inny albo usunięty adres: zgoda go nie dotyczy, klient musi zaznaczyć jeszcze raz.
					uncheck(); // Przed `stop()`, bo ten na chwilę wyłącza pole.
					stop(true);
					return;
				}
				report();
			}, 300);
		});

		window.addEventListener('pagehide', function () {
			if (flush) {
				flush();
			}
		});
	}

	var timer = null;
	var lastSent = '';
	var serverMayHold = false; // Wysłaliśmy zapis i serwer nie potwierdził jeszcze jego usunięcia.
	var decision = 0;          // Rośnie z każdym nowym zapisem i wycofaniem; starsze ponowienia wtedy odpadają.
	var ticked = null;         // Kliknięcie zgody w TEJ karcie.
	var tickedFor = '';        // Adres, którego dotyczy to kliknięcie; '' = jeszcze nie wpisany.

	var flushStop = null;      // Niepotwierdzone wycofanie.
	var waiting = false;       // Odznaczenie czeka na odpowiedź serwera.

	function lock(on) {
		waiting = on;
		box.setAttribute('aria-disabled', on ? 'true' : 'false');
	}

	box.addEventListener('click', function (e) {
		if (waiting) {
			e.preventDefault();
		}
	});

	function emailField() {
		return document.getElementById('billing_email');
	}

	// Pierwszy poprawny adres od chwili kliknięcia (albo ten, który już stał w polu).
	function bindTick() {
		var field = emailField();
		var email = field ? field.value.trim() : '';
		if (ticked && !tickedFor && EMAIL_RE.test(email)) {
			tickedFor = email.toLowerCase();
		}
	}

	function typing() {
		return !!emailField() && document.activeElement === emailField();
	}

	function problem(text) {
		showProblem(document.getElementById('cart_helper_consent_field'), text);
	}

	// Zaznaczenie przestało obowiązywać: odznaczamy, żeby klient mógł je potwierdzić. Nie w trakcie pisania adresu.
	function drop() {
		ticked.dead = true;
		if (!typing()) {
			box.checked = false;
			ticked = null;
			tickedFor = '';
		}
	}

	function save(email) {
		if (email === lastSent) {
			return;
		}
		lastSent = email;
		serverMayHold = true;
		flushStop = null;
		var mine = ++decision;
		var tick = ticked;
		problem('');
		var trap = document.getElementById('cart_helper_hp');
		enqueue({ consent: '1', email: email, op: tick.op, rev: tick.rev, src: 'classic', text_ref: box.getAttribute('data-ch-text') || '', hp: trap ? trap.value : '', stamp: cfg.stamp || '' }).then(function (res) {
			if (mine !== decision) {
				return;
			}
			var data = res.data;
			if (data && (data.state === 'unconfirmed' || data.state === 'stale_rev')) {
				lastSent = '';
				serverMayHold = false;
				if (ticked === tick) {
					drop();
				}
			} else if (data && data.state === 'too_fast') {
				// Serwer odrzucił zapis jako zbyt szybki (strona dopiero się wczytała): ponów po chwili.
				lastSent = '';
				setTimeout(evaluate, 2500);
			} else if (res.status !== 200 || !data || !data.ok) {
				lastSent = ''; // Następna zmiana w formularzu ponowi zapis.
			}
		}).catch(function () {
			if (mine === decision) {
				lastSent = '';
			}
		});
	}

	// unticked: klient odznaczył zgodę; w przeciwnym razie usunął albo zmienił adres.
	function stop(unticked) {
		var kind = unticked ? 'withdraw' : 'changed';
		if (lastSent === kind) {
			return;
		}
		lastSent = kind;
		var mine = ++decision;
		problem('');
		lock(true); // Do odpowiedzi serwera: potem karta zna nową wersję i można zaznaczyć ponownie.
		var fields = { consent: '0', op: newOp(), email: '' };
		if (!unticked) {
			fields.changed = '1';
		}
		flushStop = sendStop(fields, ['withdrawn', 'voided', 'no_record', 'noop'], function () {
			return mine === decision;
		}, function () {
			serverMayHold = false;
			flushStop = null;
			problem('');
		}, function () {
			lastSent = ''; // Następna zmiana w formularzu spróbuje jeszcze raz.
			if (unticked) {
				problem(cfg.withdrawFailed);
			}
		}, function () {
			lock(false);
		});
	}

	function evaluate() {
		var field = emailField();
		var email = field ? field.value.trim() : '';
		if (!box.checked) {
			if (serverMayHold) {
				stop(true);
			}
			return;
		}
		if (!ticked) {
			return; // Pole przywrócone przez przeglądarkę to nie kliknięcie.
		}
		if (ticked.dead) {
			drop();
			return;
		}
		if (tickedFor && email.toLowerCase() !== tickedFor) {
			// Inny albo usunięty adres: zgoda go nie dotyczy.
			if (serverMayHold) {
				stop(false);
			}
			drop();
			return;
		}
		if (!EMAIL_RE.test(email)) {
			return;
		}
		// Zaznaczone przed wpisaniem adresu: czekamy, aż klient skończy pisać, żeby nie związać urwanego adresu.
		if (!tickedFor && typing()) {
			return;
		}
		bindTick();
		save(email);
	}

	window.addEventListener('pagehide', function () {
		if (flushStop) {
			flushStop();
		}
	});

	function schedule() {
		clearTimeout(timer);
		timer = setTimeout(evaluate, cfg.debounce || 1200);
	}

	// Wycofanie zgody od razu, bez czekania na debounce.
	box.addEventListener('change', function () {
		clearTimeout(timer);
		ticked = box.checked ? newTick() : null;
		tickedFor = '';
		bindTick();
		if (box.checked) {
			lastSent = ''; // Nowe zaznaczenie wysyłamy także dla tego samego adresu.
			schedule();
		} else {
			// Po przeładowaniu strony nie wiemy, co ma serwer: odznaczenie przez klienta zawsze wysyłamy.
			serverMayHold = true;
			evaluate();
		}
	});

	// Pole e-mail jest odtwarzane przez WooCommerce, więc nasłuchujemy na dokumencie.
	document.addEventListener('input', function (e) {
		if (e.target && e.target.id === 'billing_email') {
			schedule();
		}
	});
	document.addEventListener('change', function (e) {
		if (e.target && e.target.id === 'billing_email') {
			bindTick(); // Klient skończył wpisywać adres.
			schedule();
		}
	});

	// Zmiana koszyka/dostawy odświeża checkout: zapisz nowy stan, ale ten sam e-mail nie dubluje żądań.
	if (window.jQuery) {
		window.jQuery(document.body).on('updated_checkout', function () {
			if (box.checked) {
				lastSent = ''; // Koszyk mógł się zmienić, serwer zaktualizuje rekord (ten sam klucz).
				schedule();
			}
		});
	}

	// Etykieta pola w Checkout Blocks to sam tekst, więc link dokładamy obok. React przerysowuje formularz.
	function blocksPrivacyLink() {
		if (!cfg.privacyUrl || !document.querySelector('.wp-block-woocommerce-checkout')) {
			return;
		}
		function insert() {
			var field = document.querySelector('input[id*="cart-helper-consent"]');
			if (!field || document.getElementById('cart_helper_privacy')) {
				return;
			}
			var wrap = field.closest('.wc-block-components-checkbox') || field.parentNode;
			var line = privacyLine();
			line.id = 'cart_helper_privacy';
			wrap.parentNode.insertBefore(line, wrap.nextSibling);
		}
		new MutationObserver(insert).observe(document.body, { childList: true, subtree: true });
		insert();
	}

	function privacyLine() {
		var line = document.createElement('p');
		line.className = 'cart-helper-privacy';
		var small = document.createElement('small');
		var link = document.createElement('a');
		link.href = cfg.privacyUrl;
		link.target = '_blank';
		link.rel = 'noopener';
		link.style.textDecoration = 'underline';
		link.textContent = cfg.privacy;
		small.appendChild(link);
		line.appendChild(small);
		return line;
	}

	function withoutCheckbox() {
		var sent = '';     // Ostatnio wysłany adres.
		var declined = false;
		var wait = null;
		var seenSent = false;

		function input() {
			return document.getElementById('billing_email') || document.querySelector('.wc-block-checkout input[type="email"]');
		}

		function value() {
			var field = input();
			return field ? field.value.trim() : '';
		}

		// Czy zdanie sklepu jest na stronie i da się je zobaczyć (gdy nie ustawiono zdania, nie ma czego pokazywać).
		function noticeShown() {
			var node = document.getElementById('cart_helper_notice');
			return !!node && node.getClientRects().length > 0 && window.getComputedStyle(node).visibility !== 'hidden';
		}

		var held = false; // Serwer może trzymać adres: wysłaliśmy go albo był w polu (np. po przeładowaniu).
		var episode = 0;
		var flushForget = null;

		// Poprawny adres w polu: dalsze ponowienia unieważniania są nieaktualne.
		function keep() {
			held = true;
			episode++;
			flushForget = null;
		}

		// Adres usunięty albo zepsuty: mówimy serwerowi, że zapisany przestał obowiązywać.
		function forget() {
			if (!held || declined) {
				return;
			}
			held = false;
			sent = '';
			var mine = ++episode;
			function current() {
				return mine === episode && !declined;
			}
			flushForget = sendStop({ consent: '0', email: '', changed: '1' }, ['voided', 'no_record'], current, function () {
				flushForget = null;
			}, function () {
				held = true; // Następne wyjście z pola spróbuje jeszcze raz.
			});
		}

		window.addEventListener('pagehide', function () {
			// Strona zamykana, zanim minęło opóźnienie po wyjściu z pola: usunięty adres zgłaszamy teraz.
			if (input() && !EMAIL_RE.test(value())) {
				forget();
			}
			if (flushForget) {
				flushForget();
			}
		});

		// Adres obecny w polu, zanim klient zacznie go zmieniać.
		document.addEventListener('focusin', function (e) {
			if (e.target && (e.target.id === 'billing_email' || e.target.type === 'email') && EMAIL_RE.test(value())) {
				held = true;
			}
		});

		function save() {
			var email = value();
			if (!EMAIL_RE.test(email)) {
				forget();
				return;
			}
			if (declined || email === sent || (cfg.notice && !noticeShown())) {
				return;
			}
			keep();
			sent = email;
			var trap = document.getElementById('cart_helper_hp');
			enqueue({ notice: '1', email: email, shown: noticeShown() ? '1' : '', hp: trap ? trap.value : '', stamp: cfg.stamp || '', seq: String(nextSeq()) }).then(function (res) {
				var data = res.data;
				if (declined) {
					return;
				}
				if (data && data.state === 'too_fast') {
					sent = '';
					setTimeout(save, 2500);
				} else if (data && data.state === 'stale') {
					lastSeq = Math.max(lastSeq, Number(data.seq) || 0);
					sent = '';
					setTimeout(save, 500);
				} else if (res.status !== 200 || !data || !data.ok) {
					sent = '';
				}
			}).catch(function () {
				sent = '';
			});
		}

		function saveSoon() {
			clearTimeout(wait);
			wait = setTimeout(save, 300);
		}

		var declining = false;
		var flushDecline = null;

		window.addEventListener('pagehide', function () {
			if (flushDecline) {
				flushDecline();
			}
		});

		document.addEventListener('click', function (e) {
			if (!e.target || e.target.id !== 'cart_helper_no_thanks') {
				return;
			}
			e.preventDefault();
			if (declining) {
				return;
			}
			declining = true;
			declined = true; // Od tej chwili nic nie zapisujemy, także gdy serwer jeszcze nie odpowiedział.
			clearTimeout(wait);
			var link = e.target;
			var line = link.closest ? link.closest('.cart-helper-notice') : null;
			showProblem(line, '');
			flushDecline = sendStop({ optout: '1', email: EMAIL_RE.test(value()) ? value() : '' }, ['declined'], function () {
				return true;
			}, function () {
				flushDecline = null;
				var node = document.getElementById('cart_helper_notice');
				if (node) {
					node.textContent = cfg.declined;
				}
			}, function () {
				declining = false; // Link zostaje: kolejne kliknięcie spróbuje jeszcze raz.
				showProblem(line, cfg.declineFailed);
			});
		});

		// Klasyczny checkout: zapis dopiero po wyjściu z pola, nie w trakcie pisania.
		if (!document.querySelector('.wp-block-woocommerce-checkout')) {
			document.addEventListener('focusout', function (e) {
				if (e.target && e.target.id === 'billing_email') {
					saveSoon();
				}
			});
			document.addEventListener('change', function (e) {
				if (e.target && e.target.id === 'billing_email') {
					saveSoon();
				}
			});
			if (window.jQuery) {
				window.jQuery(document.body).on('updated_checkout', function () {
					if (sent) {
						sent = ''; // Koszyk mógł się zmienić.
						saveSoon();
					}
				});
			}
			return;
		}

		// Checkout Blocks nie wysyła na serwer pustego ani błędnego adresu, więc o jego usunięciu mówimy sami.
		document.addEventListener('focusout', function (e) {
			if (e.target && e.target.type === 'email') {
				setTimeout(function () {
					if (EMAIL_RE.test(value())) {
						keep();
					} else {
						forget();
					}
				}, 300);
			}
		});

		// Dalej tylko zdanie sklepu. React przerysowuje formularz, więc pilnujemy, żeby zostało.
		if (!cfg.notice) {
			return;
		}
		function insert() {
			var field = input();
			if (!field || document.getElementById('cart_helper_notice')) {
				return;
			}
			var wrap = field.closest('.wc-block-components-text-input') || field.parentNode;
			var line = document.createElement('p');
			line.className = 'cart-helper-notice';
			var span = document.createElement('span');
			span.id = 'cart_helper_notice';
			span.appendChild(document.createTextNode(cfg.notice + ' '));
			var decline = document.createElement('button');
			decline.type = 'button';
			decline.id = 'cart_helper_no_thanks';
			decline.style.cssText = cfg.noThanksStyle;
			decline.textContent = cfg.noThanks;
			span.appendChild(decline);
			if (declined) {
				span.textContent = cfg.declined;
			}
			line.appendChild(span);
			if (cfg.privacyUrl) {
				var privacy = privacyLine();
				while (privacy.firstChild) {
					line.appendChild(document.createTextNode(' '));
					line.appendChild(privacy.firstChild);
				}
			}
			wrap.parentNode.insertBefore(line, wrap.nextSibling);
			if (!seenSent && noticeShown()) {
				seenSent = true;
				enqueue({ seen: '1' }).catch(function () {
					seenSent = false;
				});
			}
		}
		new MutationObserver(insert).observe(document.body, { childList: true, subtree: true });
		insert();
	}
})();
