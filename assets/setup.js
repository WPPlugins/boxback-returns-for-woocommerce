/**
 * Boxback — the first-run setup, one question at a time.
 *
 * Without this file every step shows as one long form that still saves.
 */
( function () {
	'use strict';

	var root = document.querySelector( '.returnos-setup' );
	var form = root && root.querySelector( 'form[data-returnos-steps]' );

	if ( ! root ) {
		return;
	}

	// The finish screen: put the reader on its heading.
	if ( ! form ) {
		var done = root.querySelector( '.returnos-setup__title' );

		if ( done ) {
			done.focus( { preventScroll: true } );
		}
		return;
	}

	var steps = Array.prototype.slice.call( form.querySelectorAll( '[data-returnos-step]' ) );
	var total = parseInt( form.getAttribute( 'data-returnos-steps' ), 10 ) || steps.length - 1;
	var count = root.querySelector( '[data-returnos-count]' );
	var strings = window.returnosSetup || {};
	var current = 0;

	root.classList.add( 'is-enhanced' );

	function stepOf( n ) {
		var text = strings.stepOf || '%1$s / %2$s';

		return text.replace( '%1$s', String( n ) ).replace( '%2$s', String( total ) );
	}

	function show( index, back ) {
		index = Math.max( 0, Math.min( steps.length - 1, index ) );

		form.classList.toggle( 'is-back', !! back );

		steps.forEach( function ( step, i ) {
			step.classList.toggle( 'is-current', i === index );
		} );

		current = index;
		root.style.setProperty( '--ros-progress', ( ( index / total ) * 100 ) + '%' );

		if ( count ) {
			count.textContent = index > 0 ? stepOf( index ) : '';
		}

		var heading = steps[ index ].querySelector( '.returnos-setup__title' );

		if ( heading ) {
			heading.focus( { preventScroll: true } );
		}

		if ( root.getBoundingClientRect().top < 0 ) {
			root.scrollIntoView( { block: 'start' } );
		}
	}

	// A custom window needs its number before moving on.
	function valid( step ) {
		var custom = step.querySelector( 'input[value="custom"]' );
		var days = step.querySelector( 'input[type="number"]' );

		if ( ! custom || ! days ) {
			return true;
		}

		// Only "Other" asks for a number; a leftover value elsewhere never blocks.
		if ( ! custom.checked ) {
			days.required = false;
			return true;
		}

		days.required = true;

		if ( days.checkValidity() ) {
			return true;
		}

		days.reportValidity();
		return false;
	}

	function next() {
		if ( ! valid( steps[ current ] ) ) {
			return;
		}

		show( current + 1, false );
	}

	form.addEventListener( 'click', function ( event ) {
		var target = event.target;

		if ( ! target || ! target.closest ) {
			return;
		}

		if ( target.closest( '[data-returnos-next]' ) ) {
			event.preventDefault();
			next();
		} else if ( target.closest( '[data-returnos-back]' ) ) {
			event.preventDefault();
			show( current - 1, true );
		}
	} );

	// Enter in a field submits the form: before the last step that means "Continue".
	form.addEventListener( 'submit', function ( event ) {
		if ( current < steps.length - 1 ) {
			event.preventDefault();
			next();
			return;
		}

		if ( ! valid( steps[ current ] ) ) {
			event.preventDefault();
			return;
		}

		var button = form.querySelector( '.returnos-setup__step.is-current button[type="submit"]' );

		if ( button ) {
			button.disabled = true;
			button.setAttribute( 'aria-busy', 'true' );
		}
	} );

	// Parts that only matter for one answer: the custom days, the coupons note.
	function reveal() {
		form.querySelectorAll( '[data-returnos-reveals]' ).forEach( function ( input ) {
			var target = document.getElementById( input.getAttribute( 'data-returnos-reveals' ) );

			if ( target ) {
				target.hidden = ! input.checked;

				// A hidden field is not sent and never holds up the form.
				target.querySelectorAll( 'input' ).forEach( function ( field ) {
					field.disabled = ! input.checked;
				} );
			}
		} );
	}

	form.addEventListener( 'change', reveal );
	reveal();

	// Typing a number picks "Other".
	form.addEventListener( 'focusin', function ( event ) {
		var field = event.target;

		if ( field && 'returnos_setup[window_days_custom]' === field.name ) {
			var custom = form.querySelector( 'input[name="returnos_setup[window_days]"][value="custom"]' );

			if ( custom && ! custom.checked ) {
				custom.checked = true;
				reveal();
			}
		}
	} );

	// Long category lists filter as you type.
	var filter = form.querySelector( '[data-returnos-filter]' );

	if ( filter ) {
		filter.addEventListener( 'input', function () {
			var term = filter.value.trim().toLowerCase();

			form.querySelectorAll( '[data-returnos-filtered] .returnos-setup__chip' ).forEach( function ( chip ) {
				chip.hidden = '' !== term && -1 === chip.textContent.toLowerCase().indexOf( term );
			} );
		} );
	}

	show( 0, false );
}() );
