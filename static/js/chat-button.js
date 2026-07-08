/**
 * UnysonPlus Chat extension — floating chat button (multi-channel launcher).
 *
 * Only the MULTI-channel variant needs JS: it toggles the channel chooser panel
 * open/closed. The single-channel variant is a plain deep-link <a> and needs nothing.
 *
 * Behaviour: click the launcher to open/close; click a channel or anywhere outside,
 * or press Escape, to close. The panel is un-hidden on first open so it stays out of
 * the accessibility tree while collapsed. It also joins the theme's floating-button
 * stack (--stack-position) when a scroll-to-top / dark-mode button shares its corner —
 * that stacking runs in the theme's layout.js; this file only handles the chooser.
 */
(function () {
	'use strict';

	function init() {
		var chat = document.querySelector( '.upw-chat--multi' );
		if ( ! chat ) { return; }

		var toggle = chat.querySelector( '.upw-chat-toggle' );
		var panel  = chat.querySelector( '.upw-chat-panel' );
		if ( ! toggle || ! panel ) { return; }

		function open() {
			panel.hidden = false;
			window.requestAnimationFrame( function () {
				chat.classList.add( 'is-open' );
				toggle.setAttribute( 'aria-expanded', 'true' );
			} );
		}

		function close() {
			chat.classList.remove( 'is-open' );
			toggle.setAttribute( 'aria-expanded', 'false' );
			window.setTimeout( function () {
				if ( ! chat.classList.contains( 'is-open' ) ) { panel.hidden = true; }
			}, 250 );
		}

		toggle.addEventListener( 'click', function ( e ) {
			e.preventDefault();
			if ( chat.classList.contains( 'is-open' ) ) { close(); } else { open(); }
		} );

		document.addEventListener( 'click', function ( e ) {
			if ( chat.classList.contains( 'is-open' ) && ! chat.contains( e.target ) ) {
				close();
			}
		} );

		document.addEventListener( 'keydown', function ( e ) {
			if ( ( e.key === 'Escape' || e.keyCode === 27 ) && chat.classList.contains( 'is-open' ) ) {
				close();
				toggle.focus();
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
})();
