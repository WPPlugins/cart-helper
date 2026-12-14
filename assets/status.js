/**
 * Ekran Status: przycisk "Kopiuj raport diagnostyczny".
 * `navigator.clipboard` działa tylko po HTTPS, więc jest też starsza metoda; gdy obie zawiodą,
 * tekst zostaje zaznaczony do ręcznego skopiowania.
 */
( function () {
	'use strict';

	var button = document.getElementById( 'cart-helper-copy-report' );
	var report = document.getElementById( 'cart-helper-report' );
	var result = document.getElementById( 'cart-helper-copy-result' );
	if ( ! button || ! report || ! result ) {
		return;
	}

	function show( ok ) {
		result.textContent = button.getAttribute( ok ? 'data-copied' : 'data-failed' );
	}

	function copySelected() {
		report.focus();
		report.select();
		var ok = false;
		try {
			ok = document.execCommand( 'copy' );
		} catch ( e ) {
			ok = false;
		}
		show( ok );
	}

	button.addEventListener( 'click', function () {
		if ( window.isSecureContext && navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( report.value ).then( function () {
				show( true );
			}, copySelected );
			return;
		}
		copySelected();
	} );
}() );
