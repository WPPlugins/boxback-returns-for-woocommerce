/**
 * Boxback — merchant screens. Small, dependency-free enhancements.
 *
 * Everything works without this file: the forms post the same fields, a
 * cancel just skips its "are you sure?", and rows open through their RMA link.
 */
( function () {
	'use strict';

	var INTERACTIVE = 'a, button, input, select, textarea, label, summary, details';

	// Ticking "Include shipping" refills the amount with the full amount, and
	// unticking puts back the amount without shipping.
	document.addEventListener( 'change', function ( event ) {
		var box = event.target;

		if ( ! box || 'returnos_refund_shipping' !== box.name || ! box.form ) {
			return;
		}

		var amount = box.form.elements.returnos_amount;

		if ( amount && amount.dataset ) {
			amount.value = box.checked ? amount.dataset.full : amount.dataset.base;
		}
	} );

	// Forms that carry data-confirm ask first.
	document.addEventListener( 'submit', function ( event ) {
		var form = event.target;

		if ( ! form || ! form.getAttribute || ! form.closest( '.returnos-wrap' ) ) {
			return;
		}

		var question = form.getAttribute( 'data-confirm' );

		if ( question && ! window.confirm( question ) ) {
			event.preventDefault();
		}
	} );

	// A click anywhere on a queue row opens the request, except on its own
	// links and controls, or when the merchant is selecting text.
	document.addEventListener( 'click', function ( event ) {
		var target = event.target;

		if ( ! target || ! target.closest ) {
			return;
		}

		var row = target.closest( '.returnos-wrap tr[data-href]' );

		if ( ! row || target.closest( INTERACTIVE ) ) {
			return;
		}

		if ( window.getSelection && String( window.getSelection() ).length ) {
			return;
		}

		var href = row.getAttribute( 'data-href' );

		if ( event.metaKey || event.ctrlKey ) {
			window.open( href, '_blank', 'noopener' );
		} else {
			window.location.href = href;
		}
	} );

	// The support box selects itself, ready to copy.
	document.addEventListener( 'focusin', function ( event ) {
		var box = event.target;

		if ( box && box.hasAttribute && box.hasAttribute( 'data-returnos-select' ) ) {
			window.setTimeout( function () {
				box.select();
			}, 0 );
		}
	} );

	// Settings: say when there are unsaved changes, and ask before leaving them.
	var watched = document.querySelector( '.returnos-wrap form[data-returnos-watch]' );

	if ( watched ) {
		var bar     = watched.querySelector( '.returnos-savebar' );
		var status  = bar ? bar.querySelector( '.returnos-savebar__status' ) : null;
		var dirty   = false;
		var markDirty = function () {
			if ( dirty ) {
				return;
			}

			dirty = true;

			if ( bar && status ) {
				bar.classList.add( 'is-dirty' );
				status.textContent = status.getAttribute( 'data-returnos-dirty-text' ) || '';
			}
		};

		watched.addEventListener( 'input', function ( event ) {
			if ( ! event.target.hasAttribute( 'data-returnos-picker-search' ) ) {
				markDirty();
			}
		} );
		watched.addEventListener( 'change', function ( event ) {
			if ( ! event.target.hasAttribute( 'data-returnos-picker-search' ) ) {
				markDirty();
			}
		} );
		watched.addEventListener( 'submit', function () {
			dirty = false;

			// Empty number boxes in long lists post nothing: fewer inputs keeps a big
			// catalog under PHP's max_input_vars. An empty box means none anyway.
			watched.querySelectorAll( 'input[data-returnos-skip-empty]' ).forEach( function ( input ) {
				if ( '' === input.value.trim() ) {
					input.disabled = true;
				}
			} );
		} );

		// A field the filter hid can still fail the browser's check, which then
		// says nothing: show every row again so the message can point at it.
		watched.addEventListener(
			'invalid',
			function () {
				watched.querySelectorAll( '[data-returnos-picker-search]' ).forEach( function ( search ) {
					search.value = '';
				} );
				watched.querySelectorAll( '.returnos-chip[hidden], [data-returnos-picker-item][hidden]' ).forEach( function ( item ) {
					item.hidden = false;
				} );
			},
			true
		);
		window.addEventListener( 'beforeunload', function ( event ) {
			if ( dirty ) {
				event.preventDefault();
				event.returnValue = '';
			}
		} );
	}

	// A note that shows only while a switch elsewhere in the form is off.
	var syncNotes = function () {
		document.querySelectorAll( '.returnos-wrap [data-returnos-when-off]' ).forEach( function ( note ) {
			var form   = note.closest( 'form' );
			var source = form ? form.elements.namedItem( note.getAttribute( 'data-returnos-when-off' ) ) : null;

			if ( source && 'checked' in source ) {
				note.hidden = source.checked;
			}
		} );
	};

	document.addEventListener( 'change', syncNotes );
	syncNotes();

	// Long category lists get a filter box (hidden until this script runs).
	document.querySelectorAll( '.returnos-wrap [data-returnos-picker]' ).forEach( function ( picker ) {
		var search = picker.querySelector( '[data-returnos-picker-search]' );

		if ( ! search ) {
			return;
		}

		search.hidden = false;
		search.addEventListener( 'input', function () {
			var needle = search.value.trim().toLowerCase();

			picker.querySelectorAll( '.returnos-chip, [data-returnos-picker-item]' ).forEach( function ( item ) {
				item.hidden = '' !== needle && -1 === item.textContent.toLowerCase().indexOf( needle );
			} );
		} );
		search.addEventListener( 'keydown', function ( event ) {
			if ( 'Enter' === event.key ) {
				event.preventDefault();
			}
		} );
	} );

	// The section nav marks the card in view.
	var subnav = document.querySelector( '.returnos-wrap .returnos-subnav' );

	if ( subnav && 'IntersectionObserver' in window ) {
		var links      = subnav.querySelectorAll( 'a[href^="#"]' );
		var setCurrent = function ( id ) {
			links.forEach( function ( link ) {
				var on = link.getAttribute( 'href' ) === '#' + id;

				link.classList.toggle( 'is-current', on );

				if ( on ) {
					link.setAttribute( 'aria-current', 'true' );
				} else {
					link.removeAttribute( 'aria-current' );
				}
			} );
		};
		var observer   = new window.IntersectionObserver(
			function ( entries ) {
				entries.forEach( function ( entry ) {
					if ( entry.isIntersecting ) {
						setCurrent( entry.target.id );
					}
				} );
			},
			{ rootMargin: '-20% 0px -70% 0px' }
		);

		// A short last card never reaches the band: at the bottom, it is current.
		window.addEventListener(
			'scroll',
			function () {
				var last = links.length ? links[ links.length - 1 ] : null;

				if ( last && window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 4 ) {
					setCurrent( last.getAttribute( 'href' ).slice( 1 ) );
				}
			},
			{ passive: true }
		);

		links.forEach( function ( link ) {
			var target = document.getElementById( link.getAttribute( 'href' ).slice( 1 ) );

			if ( target ) {
				observer.observe( target );
			}
		} );
	}
}() );
