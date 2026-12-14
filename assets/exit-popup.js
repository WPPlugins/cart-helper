/**
 * Cart Helper: okno przy wyjściu (tylko komputer z myszą).
 * Pokazuje się, gdy kursor wyjedzie górną krawędzią okna przeglądarki. Najwyżej raz na sesję karty.
 * Nie pokazuje się, gdy zgoda na checkoucie jest już zaznaczona. Zapis idzie do tego samego endpointu co checkout.
 */
(function () {
	'use strict';

	var cfg = window.cartHelperPopup;
	if (!cfg || !cfg.texts) {
		return;
	}
	// Telefon i tablet (dotyk): okna nie ma. Wyzwalacz z przewijaniem i przyciskiem "wstecz" jest tam zawodny.
	if (!window.matchMedia || !window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
		return;
	}

	var T = cfg.texts;
	var STORE_KEY = 'cartHelperPopupSeen';
	var EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]{2,}$/;
	var armedAt = Date.now() + (Number(cfg.delay) || 4000); // wp_localize_script przekazuje liczby jako tekst.
	var shown = false;
	var pending = null;
	var overlay = null;
	var lastFocus = null;

	function seenBefore() {
		try {
			return window.sessionStorage.getItem(STORE_KEY) === '1';
		} catch (e) {
			return false;
		}
	}

	function remember() {
		try {
			window.sessionStorage.setItem(STORE_KEY, '1');
		} catch (e) {
			/* Bez storage zostaje flaga w pamięci strony (shown). */
		}
	}

	// Zgoda zaznaczona na stronie (klasyczny checkout albo Blocks) = klient już zdecydował, okna nie pokazujemy.
	function consentTicked() {
		var boxes = document.querySelectorAll('#cart_helper_consent, input[type="checkbox"][id*="cart-helper-consent"]');
		for (var i = 0; i < boxes.length; i++) {
			if (boxes[i].checked) {
				return true;
			}
		}
		return false;
	}

	function el(tag, cls, text) {
		var node = document.createElement(tag);
		if (cls) {
			node.className = cls;
		}
		if (text) {
			node.textContent = text;
		}
		return node;
	}

	function closeIcon() {
		var ns = 'http://www.w3.org/2000/svg';
		var svg = document.createElementNS(ns, 'svg');
		svg.setAttribute('viewBox', '0 0 20 20');
		svg.setAttribute('width', '16');
		svg.setAttribute('height', '16');
		svg.setAttribute('aria-hidden', 'true');
		var path = document.createElementNS(ns, 'path');
		path.setAttribute('d', 'M4 4l12 12M16 4L4 16');
		path.setAttribute('fill', 'none');
		path.setAttribute('stroke', 'currentColor');
		path.setAttribute('stroke-width', '1.6');
		path.setAttribute('stroke-linecap', 'round');
		svg.appendChild(path);
		return svg;
	}

	function focusables(root) {
		return Array.prototype.slice.call(
			root.querySelectorAll('button:not([disabled]), input:not([disabled]), a[href]')
		).filter(function (n) {
			return n.offsetParent !== null;
		});
	}

	function close() {
		if (!overlay) {
			return;
		}
		document.removeEventListener('keydown', onKey, true);
		document.documentElement.classList.remove('cart-helper-popup-lock');
		var node = overlay;
		overlay = null;
		node.classList.remove('is-open');
		window.setTimeout(function () {
			if (node.parentNode) {
				node.parentNode.removeChild(node);
			}
		}, 220);
		if (lastFocus && typeof lastFocus.focus === 'function') {
			lastFocus.focus();
		}
	}

	function onKey(ev) {
		if (!overlay) {
			return;
		}
		if (ev.key === 'Escape') {
			ev.preventDefault();
			close();
			return;
		}
		if (ev.key !== 'Tab') {
			return;
		}
		var items = focusables(overlay);
		if (!items.length) {
			return;
		}
		var first = items[0];
		var last = items[items.length - 1];
		if (ev.shiftKey && document.activeElement === first) {
			ev.preventDefault();
			last.focus();
		} else if (!ev.shiftKey && document.activeElement === last) {
			ev.preventDefault();
			first.focus();
		}
	}

	function showSuccess(card, email) {
		while (card.firstChild) {
			card.removeChild(card.firstChild);
		}
		var closeBtn = el('button', 'cart-helper-popup__close');
		closeBtn.type = 'button';
		closeBtn.setAttribute('aria-label', T.close);
		closeBtn.appendChild(closeIcon());
		closeBtn.addEventListener('click', close);

		var title = el('h2', 'cart-helper-popup__title', T.doneTitle);
		title.id = 'cart-helper-popup-title';
		var text = el('p', 'cart-helper-popup__text', T.doneText);
		text.id = 'cart-helper-popup-text';
		var done = el('button', 'cart-helper-popup__submit', T.doneButton);
		done.type = 'button';
		done.addEventListener('click', close);

		card.appendChild(closeBtn);
		card.appendChild(title);
		card.appendChild(text);
		card.appendChild(done);
		done.focus();

		// Adres od razu w polu checkoutu (klasyczny), żeby klient nie wpisywał go drugi raz.
		var field = document.getElementById('billing_email');
		if (field && !field.value) {
			field.value = email;
		}
	}

	function build() {
		overlay = el('div', 'cart-helper-popup');
		overlay.setAttribute('data-cart-helper-popup', '');

		var card = el('div', 'cart-helper-popup__card');
		card.setAttribute('role', 'dialog');
		card.setAttribute('aria-modal', 'true');
		card.setAttribute('aria-labelledby', 'cart-helper-popup-title');
		card.setAttribute('aria-describedby', 'cart-helper-popup-text');

		var closeBtn = el('button', 'cart-helper-popup__close');
		closeBtn.type = 'button';
		closeBtn.setAttribute('aria-label', T.close);
		closeBtn.appendChild(closeIcon());
		closeBtn.addEventListener('click', close);

		var title = el('h2', 'cart-helper-popup__title', T.title);
		title.id = 'cart-helper-popup-title';
		var text = el('p', 'cart-helper-popup__text', T.text);
		text.id = 'cart-helper-popup-text';

		var form = el('form', 'cart-helper-popup__form');
		form.noValidate = true;

		var label = el('label', 'cart-helper-popup__label', T.emailLabel);
		label.setAttribute('for', 'cart-helper-popup-email');
		var input = el('input', 'cart-helper-popup__input');
		input.type = 'email';
		input.id = 'cart-helper-popup-email';
		input.name = 'cart-helper-popup-email';
		input.autocomplete = 'email';
		input.setAttribute('inputmode', 'email');
		input.placeholder = T.emailHint;
		var prefill = document.getElementById('billing_email');
		if (prefill && EMAIL_RE.test(prefill.value.trim())) {
			input.value = prefill.value.trim();
		}

		// Bez pola zgody zamiast checkboxa jest samo zdanie.
		var withBox = cfg.mode !== 'notice';
		var consentLabel = el(withBox ? 'label' : 'p', 'cart-helper-popup__consent');
		var check = null;
		if (withBox) {
			check = el('input');
			check.type = 'checkbox';
			check.id = 'cart-helper-popup-consent';
			consentLabel.appendChild(check);
		}
		consentLabel.appendChild(el('span', '', withBox ? cfg.consent : T.notice));

		// Pole-pułapka dla botów (człowiek go nie widzi).
		var trapBox = el('span');
		trapBox.setAttribute('aria-hidden', 'true');
		trapBox.style.cssText = 'position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden;';
		var trap = el('input');
		trap.type = 'text';
		trap.name = 'website';
		trap.tabIndex = -1;
		trap.autocomplete = 'off';
		trapBox.appendChild(trap);

		var error = el('p', 'cart-helper-popup__error');
		error.setAttribute('role', 'alert');
		error.hidden = true;

		var submit = el('button', 'cart-helper-popup__submit', T.submit);
		submit.type = 'submit';

		form.appendChild(label);
		form.appendChild(input);
		form.appendChild(consentLabel);
		form.appendChild(trapBox);
		form.appendChild(error);
		form.appendChild(submit);

		var dismiss = el('button', 'cart-helper-popup__dismiss', T.dismiss);
		dismiss.type = 'button';
		dismiss.addEventListener('click', close);

		card.appendChild(closeBtn);
		card.appendChild(title);
		card.appendChild(text);
		card.appendChild(form);
		card.appendChild(dismiss);

		if (cfg.privacyUrl) {
			var privacy = el('a', 'cart-helper-popup__privacy', T.privacy);
			privacy.href = cfg.privacyUrl;
			privacy.target = '_blank';
			privacy.rel = 'noopener';
			card.appendChild(privacy);
		}

		overlay.appendChild(card);

		overlay.addEventListener('mousedown', function (ev) {
			if (ev.target === overlay) {
				close();
			}
		});

		function fail(message) {
			error.textContent = message;
			error.hidden = false;
		}

		form.addEventListener('submit', function (ev) {
			ev.preventDefault();
			error.hidden = true;
			var email = input.value.trim();
			if (!EMAIL_RE.test(email)) {
				fail(T.errEmail);
				input.focus();
				return;
			}
			if (check && !check.checked) {
				fail(T.errConsent);
				check.focus();
				return;
			}
			submit.disabled = true;
			submit.textContent = T.sending;

			var body = new URLSearchParams();
			body.set('nonce', cfg.nonce);
			if (withBox) {
				body.set('consent', '1');
				body.set('text_ref', cfg.textRef || '');
				body.set('rev', cfg.rev || '');
				body.set('op', 'p' + Date.now().toString(36) + Math.random().toString(36).slice(2, 8));
			} else {
				body.set('notice', '1');
				body.set('shown', '1');
			}
			body.set('email', email);
			body.set('via', 'popup');
			body.set('seq', String(Date.now())); // Numer decyzji w trybie bez pola zgody, jak w capture.js.
			body.set('stamp', cfg.stamp || '');
			body.set('hp', trap.value);

			fetch(cfg.url, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (res) {
				return res.json().catch(function () {
					return { ok: false };
				});
			}).then(function (data) {
				if (data && data.ok && data.state === 'saved') {
					showSuccess(card, email);
					return;
				}
				if (data && data.rev) {
					cfg.rev = data.rev; // Koszyk albo zgoda zmieniły się od wczytania strony: następna próba przejdzie.
				}
				submit.disabled = false;
				submit.textContent = T.submit;
				fail(data && data.state === 'skipped_cart' ? T.errCart : T.errGeneric);
			}).catch(function () {
				submit.disabled = false;
				submit.textContent = T.submit;
				fail(T.errGeneric);
			});
		});

		return input;
	}

	function show() {
		if (shown || overlay || seenBefore() || consentTicked() || document.visibilityState === 'hidden') {
			return;
		}
		shown = true;
		remember();
		lastFocus = document.activeElement;
		var input = build();
		document.body.appendChild(overlay);
		document.documentElement.classList.add('cart-helper-popup-lock');
		document.addEventListener('keydown', onKey, true);
		// Dwie klatki: najpierw element w DOM, potem klasa animacji.
		window.requestAnimationFrame(function () {
			window.requestAnimationFrame(function () {
				if (overlay) {
					overlay.classList.add('is-open');
					input.focus({ preventScroll: true });
				}
			});
		});
	}

	// Wyjazd kursora górną krawędzią okna. Krótkie opóźnienie odsiewa muśnięcie krawędzi z powrotem do strony.
	document.addEventListener('mouseout', function (ev) {
		if (ev.relatedTarget || ev.clientY > 0 || shown || Date.now() < armedAt) {
			return;
		}
		window.clearTimeout(pending);
		pending = window.setTimeout(show, 250);
	});
	document.addEventListener('mouseover', function () {
		window.clearTimeout(pending);
	});
})();
