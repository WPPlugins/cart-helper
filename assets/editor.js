/*
 * Cart Helper: edytor wiadomości. Podgląd na żywo, wstawianie pól, gotowe teksty, telefon/komputer
 * i ostrzeżenie przed wyjściem z niezapisanymi zmianami. Ładowany tylko na ekranie edytora.
 */
( function ( $ ) {
	'use strict';

	var cfg = window.cartHelperEditor;
	var form = document.getElementById( 'ch-editor-form' );
	if ( ! cfg || ! form ) {
		return;
	}

	var INTRO = 'ch-text-intro';
	var area = document.getElementById( INTRO );
	var frame = document.getElementById( 'ch-preview' );
	var subject = document.getElementById( 'ch-preview-subject' );
	var status = document.getElementById( 'ch-preview-status' );
	var timer = null;
	var seq = 0;
	var dirty = false;
	var lastField = null; // Ostatnio używane pole tekstowe poza edytorem treści (cel przycisków "Wstaw").

	function visualEditor() {
		var ed = window.tinymce ? window.tinymce.get( INTRO ) : null;
		return ed && ! ed.isHidden() ? ed : null;
	}

	function introValue() {
		var ed = visualEditor();
		if ( ed ) {
			ed.save(); // Przenosi treść do pola tekstowego tak samo, jak przy zapisie formularza.
		}
		return area ? area.value : '';
	}

	function texts() {
		var out = { intro: introValue() };
		Array.prototype.forEach.call( form.querySelectorAll( '[name^="texts["]' ), function ( el ) {
			var key = el.name.slice( 6, -1 );
			if ( key !== 'intro' ) {
				out[ key ] = el.value;
			}
		} );
		return out;
	}

	function refresh() {
		var mine = ++seq;
		$.post( cfg.ajaxUrl, { action: cfg.action, nonce: cfg.nonce, variant: cfg.variant, texts: texts() } )
			.done( function ( res ) {
				if ( mine !== seq ) {
					return; // Przyszła odpowiedź na starszą wersję tekstu.
				}
				if ( ! res || ! res.success ) {
					status.textContent = cfg.i18n.previewFailed;
					return;
				}
				frame.srcdoc = res.data.html;
				subject.textContent = res.data.subject;
				status.textContent = '';
			} )
			.fail( function () {
				if ( mine === seq ) {
					status.textContent = cfg.i18n.previewFailed;
				}
			} );
	}

	function changed() {
		dirty = true;
		window.clearTimeout( timer );
		timer = window.setTimeout( refresh, 500 );
	}

	function insertInto( field, tag ) {
		var start = typeof field.selectionStart === 'number' ? field.selectionStart : field.value.length;
		var end = typeof field.selectionEnd === 'number' ? field.selectionEnd : start;
		field.value = field.value.slice( 0, start ) + tag + field.value.slice( end );
		field.focus();
		field.setSelectionRange( start + tag.length, start + tag.length );
	}

	form.addEventListener( 'input', changed );
	form.addEventListener( 'focusin', function ( e ) {
		if ( e.target.matches( 'input[type="text"], textarea' ) ) {
			lastField = e.target;
		}
	} );
	form.addEventListener( 'submit', function () {
		dirty = false;
	} );

	function bindVisual( ed ) {
		if ( ed.id !== INTRO ) {
			return;
		}
		// Porównujemy samą treść: flaga „zmieniono” edytora nie obejmuje m.in. cofnięcia do stanu początkowego.
		var last = ed.getContent();
		ed.on( 'input keyup change undo redo ExecCommand SetContent', function () {
			var now = ed.getContent();
			if ( now !== last ) {
				last = now;
				changed();
			}
		} );
		ed.on( 'focus', function () {
			lastField = null;
		} );
	}

	$( document ).on( 'tinymce-editor-init', function ( event, ed ) {
		bindVisual( ed );
	} );

	Array.prototype.forEach.call( document.querySelectorAll( '.ch-insert' ), function ( button ) {
		button.addEventListener( 'click', function () {
			var tag = button.getAttribute( 'data-tag' );
			// {link} działa tylko w treści; pozostałe pola można wstawić też np. do tematu.
			if ( lastField && lastField !== area && tag !== '{link}' ) {
				insertInto( lastField, tag );
			} else if ( visualEditor() ) {
				visualEditor().focus();
				visualEditor().insertContent( tag );
			} else {
				insertInto( area, tag );
			}
			changed();
		} );
	} );

	var preset = document.getElementById( 'ch-preset' );
	preset.addEventListener( 'change', function ( e ) {
		e.stopPropagation();
		var set = cfg.presets[ preset.value ];
		if ( set && window.confirm( cfg.i18n.confirmPreset ) ) {
			Object.keys( set ).forEach( function ( key ) {
				var el = form.querySelector( '[name="texts[' + key + ']"]' );
				if ( el ) {
					el.value = set[ key ];
				}
			} );
			var ed = window.tinymce ? window.tinymce.get( INTRO ) : null;
			if ( ed ) {
				ed.setContent( window.wp && window.wp.editor && window.wp.editor.autop ? window.wp.editor.autop( set.intro ) : set.intro );
				ed.save();
			}
			area.value = set.intro;
			changed();
		}
		preset.value = '';
	} );

	var box = document.getElementById( 'ch-preview-frame' );
	Array.prototype.forEach.call( document.querySelectorAll( '.ch-seg [data-view]' ), function ( button ) {
		button.addEventListener( 'click', function () {
			box.className = 'ch-frame ch-frame--' + button.getAttribute( 'data-view' );
			Array.prototype.forEach.call( button.parentNode.children, function ( other ) {
				other.setAttribute( 'aria-pressed', other === button ? 'true' : 'false' );
			} );
		} );
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( dirty ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );
}( window.jQuery ) );
