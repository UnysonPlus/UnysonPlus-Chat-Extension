/**
 * UnysonPlus Chat extension — live chat window (visitor side).
 *
 * The button opens a chat window. The first message starts a conversation; the server returns a
 * secret token that this browser keeps (localStorage), so the conversation carries on across pages
 * and visits. New replies are fetched by polling: every 4 s while the window is open, every 30 s
 * while it is closed (to badge the button), every 60 s while the tab is hidden.
 *
 * When nobody on the team has the inbox open (or no reply comes within 2 minutes), the window asks
 * for an email address so the reply can be emailed too — per the "Ask for an email address" setting.
 */
( function () {
	'use strict';

	var cfg = window.upwLiveChat;
	var wrap = document.querySelector( '.upw-chat--live' );
	if ( ! cfg || ! wrap ) {
		return;
	}
	var l = cfg.l10n || {};
	var KEY = 'upwLiveChat.v1';

	var panel = wrap.querySelector( '.upw-live' );
	var toggle = wrap.querySelector( '.upw-live-toggle' );
	var badge = wrap.querySelector( '.upw-live-toggle__badge' );
	var log = wrap.querySelector( '.upw-live__log' );
	var form = wrap.querySelector( '.upw-live__form' );
	var input = wrap.querySelector( '.upw-live__input' );
	var send = wrap.querySelector( '.upw-live__send' );
	var hp = wrap.querySelector( '.upw-live__hp' );
	var closeBtn = wrap.querySelector( '.upw-live__close' );

	var state = load();
	var shown = {};
	var rendered = 0; // highest message id drawn in this page's window
	var openedAt = 0;
	var timer = null;
	var replyWait = null;
	var busy = false;
	var greeted = false;
	var emailCard = null;

	/* ---------------- storage ---------------- */

	function load() {
		try {
			var s = JSON.parse( window.localStorage.getItem( KEY ) || '{}' );
			return { token: s.token || '', last: s.last || 0, seen: s.seen || 0, emailDone: !! s.emailDone };
		} catch ( e ) {
			return { token: '', last: 0, seen: 0, emailDone: false };
		}
	}

	function save() {
		try {
			window.localStorage.setItem( KEY, JSON.stringify( state ) );
		} catch ( e ) { /* private mode: the conversation lasts for this page only */ }
	}

	/* ---------------- rendering ---------------- */

	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) { n.className = cls; }
		if ( text != null ) { n.textContent = text; }
		return n;
	}

	function timeOf( iso ) {
		var d = iso ? new Date( iso ) : new Date();
		if ( isNaN( d.getTime() ) ) { return ''; }
		return d.toLocaleTimeString( [], { hour: 'numeric', minute: '2-digit' } );
	}

	function scrollDown() {
		log.scrollTop = log.scrollHeight;
	}

	function bubble( sender, body, iso, author ) {
		var row = el( 'div', 'upw-live__msg upw-live__msg--' + sender );
		row.appendChild( el( 'div', 'upw-live__bubble', body ) );
		var meta = [];
		if ( sender === 'agent' && author ) { meta.push( author ); }
		meta.push( timeOf( iso ) );
		row.appendChild( el( 'div', 'upw-live__meta', meta.join( ' · ' ) ) );
		log.appendChild( row );
		scrollDown();
		return row;
	}

	function note( text, cls ) {
		var n = el( 'div', 'upw-live__note' + ( cls ? ' ' + cls : '' ), text );
		log.appendChild( n );
		scrollDown();
		return n;
	}

	function greet() {
		if ( greeted || ! cfg.greeting ) { return; }
		greeted = true;
		var g = bubble( 'agent', cfg.greeting, null );
		g.classList.add( 'upw-live__msg--greeting' );
		g.removeChild( g.querySelector( '.upw-live__meta' ) );
	}

	function render( messages ) {
		var gotAgent = false;
		( messages || [] ).forEach( function ( m ) {
			if ( shown[ m.id ] ) { return; }
			shown[ m.id ] = true;
			bubble( m.sender === 'agent' ? 'agent' : 'visitor', m.body, m.time, m.author );
			if ( m.id > state.last ) { state.last = m.id; }
			if ( m.id > rendered ) { rendered = m.id; }
			if ( m.sender === 'agent' ) { gotAgent = true; }
		} );
		if ( gotAgent && replyWait ) {
			clearTimeout( replyWait );
			replyWait = null;
		}
		save();
		return gotAgent;
	}

	function setBadge( n ) {
		if ( n > 0 ) {
			badge.textContent = n > 9 ? '9+' : String( n );
			badge.hidden = false;
		} else {
			badge.hidden = true;
		}
	}

	/* ---------------- network ---------------- */

	function request( method, url, body ) {
		var opts = { method: method, credentials: 'omit', headers: { 'Accept': 'application/json' } };
		if ( body ) {
			opts.headers[ 'Content-Type' ] = 'application/json';
			opts.body = JSON.stringify( body );
		}
		return fetch( url, opts ).then( function ( r ) {
			return r.json().catch( function () { return {}; } ).then( function ( data ) {
				if ( ! r.ok ) {
					var err = new Error( ( data && data.message ) || l.error );
					err.status = r.status;
					throw err;
				}
				return data;
			} );
		} );
	}

	function pollUrl() {
		return cfg.pollUrl + ( cfg.pollUrl.indexOf( '?' ) > -1 ? '&' : '?' ) +
			'token=' + encodeURIComponent( state.token ) + '&after=' + ( isOpen() ? rendered : state.seen );
	}

	function poll() {
		if ( ! state.token ) { return Promise.resolve(); }
		return request( 'GET', pollUrl() ).then( function ( res ) {
			if ( isOpen() ) {
				render( res.messages );
				state.seen = state.last;
				save();
				setBadge( 0 );
			} else {
				var unread = 0;
				( res.messages || [] ).forEach( function ( m ) {
					if ( m.sender === 'agent' ) { unread++; }
				} );
				save();
				setBadge( unread );
			}
		} ).catch( function ( err ) {
			if ( err && err.status === 404 ) {
				// The conversation was deleted or expired: start fresh next time.
				state = { token: '', last: 0, seen: 0, emailDone: false };
				save();
			}
		} );
	}

	function schedule() {
		clearTimeout( timer );
		if ( ! state.token ) { return; }
		var wait = document.hidden ? 60000 : ( isOpen() ? 4000 : 30000 );
		timer = setTimeout( function () {
			poll().then( schedule );
		}, wait );
	}

	/* ---------------- email capture ---------------- */

	function maybeAskEmail( res, force ) {
		if ( emailCard || state.emailDone || ( res && res.has_email ) ) { return; }
		var mode = cfg.askEmail || 'away';
		if ( mode === 'never' ) { return; }
		if ( ! force && mode === 'away' && res && res.agents_online ) { return; }
		emailCard = el( 'form', 'upw-live__email' );
		emailCard.setAttribute( 'novalidate', '' );
		emailCard.appendChild( el( 'p', 'upw-live__email-text', l.emailAsk ) );
		var email = el( 'input', 'upw-live__field' );
		email.type = 'email';
		email.required = true;
		email.autocomplete = 'email';
		email.placeholder = l.emailLabel;
		email.setAttribute( 'aria-label', l.emailLabel );
		var name = el( 'input', 'upw-live__field' );
		name.type = 'text';
		name.autocomplete = 'name';
		name.placeholder = l.nameLabel;
		name.setAttribute( 'aria-label', l.nameLabel );
		var err = el( 'p', 'upw-live__email-error' );
		err.hidden = true;
		var row = el( 'div', 'upw-live__email-actions' );
		var ok = el( 'button', 'upw-live__email-save', l.emailSave );
		ok.type = 'submit';
		var skip = el( 'button', 'upw-live__email-skip', l.emailSkip );
		skip.type = 'button';
		row.appendChild( ok );
		row.appendChild( skip );
		emailCard.appendChild( email );
		emailCard.appendChild( name );
		emailCard.appendChild( err );
		emailCard.appendChild( row );
		log.appendChild( emailCard );
		scrollDown();

		skip.addEventListener( 'click', function () {
			state.emailDone = true;
			save();
			emailCard.remove();
			input.focus();
		} );
		emailCard.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			var v = email.value.replace( /^\s+|\s+$/g, '' );
			if ( ! /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test( v ) ) {
				err.textContent = l.emailInvalid;
				err.hidden = false;
				email.focus();
				return;
			}
			ok.disabled = true;
			request( 'POST', cfg.contactUrl, { token: state.token, email: v, name: name.value, after: state.last } )
				.then( function () {
					state.emailDone = true;
					save();
					emailCard.remove();
					note( l.emailThanks, 'upw-live__note--ok' );
					input.focus();
				} )
				.catch( function ( e2 ) {
					ok.disabled = false;
					err.textContent = ( e2 && e2.message ) || l.error;
					err.hidden = false;
				} );
		} );
	}

	/* ---------------- sending ---------------- */

	function grow() {
		input.style.height = 'auto';
		input.style.height = Math.min( input.scrollHeight, 120 ) + 'px';
	}

	function submit() {
		var text = input.value.replace( /^\s+|\s+$/g, '' );
		if ( ! text || busy ) { return; }
		busy = true;
		send.disabled = true;
		var pending = bubble( 'visitor', text, null );
		pending.classList.add( 'is-pending' );
		input.value = '';
		grow();

		request( 'POST', cfg.sendUrl, {
			token: state.token,
			message: text,
			after: rendered,
			page_url: window.location.href,
			page_title: document.title,
			hp: hp ? hp.value : '',
			t: Date.now() - openedAt
		} ).then( function ( res ) {
			pending.remove();
			if ( res.token ) {
				state.token = res.token;
			}
			render( res.messages );
			state.seen = state.last;
			save();
			maybeAskEmail( res, false );
			if ( ! replyWait && ! state.emailDone && ( cfg.askEmail || 'away' ) === 'away' ) {
				replyWait = setTimeout( function () {
					replyWait = null;
					maybeAskEmail( null, true );
				}, 120000 );
			}
			schedule();
		} ).catch( function ( err ) {
			pending.classList.remove( 'is-pending' );
			pending.classList.add( 'is-failed' );
			note( ( err && err.message ) || l.error, 'upw-live__note--error' );
			if ( ! input.value ) {
				input.value = text;
				grow();
			}
		} ).then( function () {
			busy = false;
			send.disabled = false;
			input.focus();
		} );
	}

	/* ---------------- open / close ---------------- */

	function isOpen() {
		return wrap.classList.contains( 'is-open' );
	}

	function open() {
		if ( ! openedAt ) { openedAt = Date.now(); }
		panel.hidden = false;
		document.documentElement.classList.add( 'upw-live-open' );
		window.requestAnimationFrame( function () {
			wrap.classList.add( 'is-open' );
			toggle.setAttribute( 'aria-expanded', 'true' );
		} );
		greet();
		setBadge( 0 );
		poll().then( function () {
			state.seen = state.last;
			save();
			schedule();
		} );
		setTimeout( function () { input.focus(); }, 60 );
	}

	function close() {
		wrap.classList.remove( 'is-open' );
		toggle.setAttribute( 'aria-expanded', 'false' );
		document.documentElement.classList.remove( 'upw-live-open' );
		setTimeout( function () {
			if ( ! isOpen() ) { panel.hidden = true; }
		}, 220 );
		schedule();
	}

	toggle.addEventListener( 'click', function ( e ) {
		e.preventDefault();
		if ( isOpen() ) { close(); } else { open(); }
	} );
	closeBtn.addEventListener( 'click', function () {
		close();
		toggle.focus();
	} );
	panel.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Escape' ) {
			close();
			toggle.focus();
		}
	} );
	form.addEventListener( 'submit', function ( e ) {
		e.preventDefault();
		submit();
	} );
	input.addEventListener( 'keydown', function ( e ) {
		if ( e.key === 'Enter' && ! e.shiftKey && ! e.isComposing ) {
			e.preventDefault();
			submit();
		}
	} );
	input.addEventListener( 'input', grow );
	document.addEventListener( 'visibilitychange', schedule );

	// A returning visitor with a conversation: check for replies and badge the button.
	if ( state.token ) {
		poll().then( schedule );
	}
}() );
