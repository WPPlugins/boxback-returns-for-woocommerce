/**
 * Boxback — small enhancements for the shopper's pages.
 *
 * Every one of them is optional: without this file each form still posts the
 * same fields with the same values. No dependencies, no build step.
 *
 * - Quantity: − and + buttons around the quantity select.
 * - Item cards: a click on the card picks the item (0 ↔ 1); chosen cards are
 *   marked for browsers without :has().
 * - Exchange: the "swap for" row, coupon and "Check price" show only once an
 *   exchange is picked; after "Check price" the summary is brought into view.
 * - Photo: a drop zone that names the chosen file.
 * - Store credit: a Copy button for the code.
 */
( function () {
	'use strict';

	function each( selector, root, fn ) {
		Array.prototype.forEach.call( ( root || document ).querySelectorAll( selector ), fn );
	}

	function fire( el, type ) {
		var event;

		if ( typeof Event === 'function' ) {
			event = new Event( type, { bubbles: true } );
		} else {
			event = document.createEvent( 'Event' );
			event.initEvent( type, true, false );
		}

		el.dispatchEvent( event );
	}

	/* Quantity stepper. */
	function stepper( wrap ) {
		var select = wrap.querySelector( 'select' );

		if ( ! select || wrap.classList.contains( 'is-enhanced' ) ) {
			return;
		}

		function button( label, text, delta ) {
			var b = document.createElement( 'button' );

			b.type = 'button';
			b.className = 'returnos-stepper__btn';
			b.setAttribute( 'aria-label', label );
			b.textContent = text;
			b.addEventListener( 'click', function () {
				var next = select.selectedIndex + delta;

				if ( next < 0 || next >= select.options.length ) {
					return;
				}

				select.selectedIndex = next;
				fire( select, 'change' );
			} );

			return b;
		}

		var less = button( wrap.getAttribute( 'data-returnos-less' ) || '-', '−', -1 );
		var more = button( wrap.getAttribute( 'data-returnos-more' ) || '+', '+', 1 );

		function sync() {
			less.disabled = select.selectedIndex <= 0;
			more.disabled = select.selectedIndex >= select.options.length - 1;
		}

		wrap.insertBefore( less, select );
		wrap.appendChild( more );
		wrap.classList.add( 'is-enhanced' );
		select.addEventListener( 'change', sync );
		sync();
	}

	/* Item cards. */
	function itemCard( card ) {
		var select = card.querySelector( '.returnos-item__qty select' );

		if ( ! select ) {
			return;
		}

		function sync() {
			card.classList.toggle( 'is-selected', '0' !== select.value && '' !== select.value );
		}

		select.addEventListener( 'change', sync );

		// A click on the card itself, not on one of its controls, picks it.
		card.addEventListener( 'click', function ( e ) {
			if ( e.target.closest( 'a, button, input, select, option, label, textarea, .returnos-item__swap' ) ) {
				return;
			}

			if ( select.options.length < 2 || select.selectedIndex > 0 ) {
				return;
			}

			if ( window.getSelection && String( window.getSelection() ).length ) {
				return;
			}

			select.selectedIndex = 1;
			fire( select, 'change' );
		} );

		sync();
	}

	/* The swap row follows the "What would you like?" choice. */
	function requestForm( form ) {
		var radios = form.querySelectorAll( 'input[type="radio"][name="returnos_resolution"]' );

		function sync() {
			var chosen = form.querySelector( 'input[type="radio"][name="returnos_resolution"]:checked' );

			// No choice to make: whatever the one option is, show what there is.
			form.classList.toggle( 'is-exchange', ! radios.length || ( chosen && 'exchange' === chosen.value ) );
		}

		Array.prototype.forEach.call( radios, function ( radio ) {
			radio.addEventListener( 'change', sync );
		} );

		form.classList.add( 'returnos-js' );
		sync();

		// After "Check price" the page comes back with the summary: show it.
		var quote = form.querySelector( '.returnos-quote' );

		if ( quote && quote.focus ) {
			quote.focus( { preventScroll: true } );

			if ( quote.scrollIntoView ) {
				quote.scrollIntoView( { block: 'center' } );
			}
		}
	}

	/* Photo drop zone. */
	function dropZone( zone ) {
		var input = zone.querySelector( 'input[type="file"]' );
		var name = zone.querySelector( '.returnos-drop__name' );

		if ( ! input ) {
			return;
		}

		function show() {
			if ( name ) {
				name.textContent = input.files && input.files.length ? input.files[ 0 ].name : '';
			}
		}

		function on() {
			zone.classList.add( 'is-dragover' );
		}

		function off() {
			zone.classList.remove( 'is-dragover' );
		}

		zone.classList.add( 'is-enhanced' );
		input.addEventListener( 'change', show );
		input.addEventListener( 'dragenter', on );
		input.addEventListener( 'dragover', on );
		input.addEventListener( 'dragleave', off );
		input.addEventListener( 'drop', function () {
			off();
			// The browser fills the input after this event; read it next tick.
			window.setTimeout( show, 0 );
		} );
		show();
	}

	/* Copy the store credit code. */
	function copyButton( btn ) {
		var text = btn.getAttribute( 'data-returnos-copy' ) || '';
		var label = btn.textContent;
		var done = btn.getAttribute( 'data-returnos-copied' ) || label;
		var timer = 0;

		if ( '' === text ) {
			return;
		}

		function fallback() {
			var area = document.createElement( 'textarea' );
			var ok = false;

			area.value = text;
			area.setAttribute( 'readonly', '' );
			area.style.position = 'fixed';
			area.style.opacity = '0';
			document.body.appendChild( area );
			area.select();

			try {
				ok = document.execCommand( 'copy' );
			} catch ( err ) {
				ok = false;
			}

			document.body.removeChild( area );

			return ok;
		}

		function copied() {
			btn.textContent = done;
			btn.classList.add( 'is-copied' );
			window.clearTimeout( timer );
			timer = window.setTimeout( function () {
				btn.textContent = label;
				btn.classList.remove( 'is-copied' );
			}, 2000 );
		}

		btn.addEventListener( 'click', function () {
			if ( navigator.clipboard && window.isSecureContext ) {
				navigator.clipboard.writeText( text ).then( copied, function () {
					if ( fallback() ) {
						copied();
					}
				} );
				return;
			}

			if ( fallback() ) {
				copied();
			}
		} );

		btn.hidden = false;
	}

	function init() {
		each( '.returnos-ui .returnos-stepper', document, stepper );
		each( '.returnos-ui .returnos-item', document, itemCard );
		each( '.returnos-ui .returnos-request-form', document, requestForm );
		each( '.returnos-ui .returnos-drop__zone', document, dropZone );
		each( '.returnos-ui .returnos-copy', document, copyButton );
	}

	if ( 'loading' === document.readyState ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
