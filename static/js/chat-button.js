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

	/**
	 * Action channels (a <button data-upw-chat-action>, e.g. an on-page assistant added through the
	 * fw_ext_chat_channels filter) don't navigate: clicking one closes the chooser and fires a
	 * `upw-chat:action` event on document ({ detail: { action, trigger } }) for the code that owns it.
	 */
	function initActions() {
		document.addEventListener( 'click', function ( e ) {
			var btn = e.target && e.target.closest ? e.target.closest( '.upw-chat [data-upw-chat-action]' ) : null;
			if ( ! btn ) { return; }
			e.preventDefault();
			var chat = btn.closest( '.upw-chat' );
			if ( chat && chat.classList.contains( 'is-open' ) ) {
				var t = chat.querySelector( '.upw-chat-toggle' );
				if ( t ) { t.click(); }
			}
			document.dispatchEvent( new CustomEvent( 'upw-chat:action', {
				detail: { action: btn.getAttribute( 'data-upw-chat-action' ), trigger: btn }
			} ) );
		} );
	}

	function init() {
		initActions();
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
