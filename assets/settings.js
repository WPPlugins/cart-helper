/**
 * Cart Helper, ekran "Ustawienia": okienko potwierdzenia przy wyłączaniu pola zgody i przykład zdania.
 * Serwer i tak nie wyłączy pola bez potwierdzenia (Settings::save()).
 */
(function () {
	'use strict';

	var box = document.getElementById('ch-consent-field');
	var confirmed = document.getElementById('ch-consent-off-confirm');
	var dialog = document.getElementById('ch-consent-dialog');

	if (box && confirmed && dialog && typeof dialog.showModal === 'function') {
		var cancel = function () {
			confirmed.value = '';
			box.checked = true;
			if (dialog.open) {
				dialog.close();
			}
		};
		box.addEventListener('change', function () {
			confirmed.value = '';
			// Pytamy tylko przy wyłączaniu pola, które jest teraz włączone.
			if (!box.checked && box.getAttribute('data-on') === '1') {
				dialog.showModal();
				document.getElementById('ch-consent-cancel').focus();
			}
		});
		document.getElementById('ch-consent-confirm').addEventListener('click', function () {
			confirmed.value = '1';
			dialog.close();
		});
		document.getElementById('ch-consent-cancel').addEventListener('click', cancel);
		// Klawisz Esc to też rezygnacja.
		dialog.addEventListener('cancel', function (e) {
			e.preventDefault();
			cancel();
		});
	}

	var example = document.getElementById('ch-notice-example');
	var notice = document.getElementById('ch-notice-text');
	if (example && notice) {
		example.addEventListener('click', function () {
			notice.value = example.getAttribute('data-example');
			notice.focus();
		});
	}
})();
