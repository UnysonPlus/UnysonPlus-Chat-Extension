/**
 * UnysonPlus Chat extension — the Inbox (the Chat admin menu item).
 *
 * Left: the conversations ("Visitor 12 · 112.198.x.x", last message, unread count), filtered by
 * status and search. Right: the open conversation, its visitor details and a reply box. Both refresh
 * every 5 s while the tab is visible (which also tells visitors that someone is online).
 */
( function () {
	'use strict';

	var cfg = window.upwChatInbox;
	var root = document.getElementById( 'upw-chat-inbox' );
	if ( ! cfg || ! root ) {
		return;
	}
	var l = cfg.l10n || {};

	var state = { status: 'all', search: '', current: cfg.thread || 0, threads: [], last: 0, ipShown: {} };
	var timer = null;
	var searchTimer = null;
	var sending = false;

	/* ---------------- helpers ---------------- */

	function el( tag, cls, text ) {
		var n = document.createElement( tag );
		if ( cls ) { n.className = cls; }
		if ( text != null ) { n.textContent = text; }
		return n;
	}

	function api( method, path, body ) {
		var opts = { method: method, credentials: 'same-origin', headers: { 'X-WP-Nonce': cfg.nonce, 'Accept': 'application/json' } };
		if ( body ) {
			opts.headers[ 'Content-Type' ] = 'application/json';
			opts.body = JSON.stringify( body );
		}
		return fetch( cfg.rest + path, opts ).then( function ( r ) {
			return r.json().catch( function () { return {}; } ).then( function ( d ) {
				if ( ! r.ok ) { throw new Error( ( d && d.message ) || l.error ); }
				return d;
			} );
		} );
	}

	function ago( iso ) {
		var t = new Date( iso ).getTime();
		if ( ! t ) { return ''; }
		var s = Math.max( 0, ( Date.now() - t ) / 1000 );
		var rtf = window.Intl && Intl.RelativeTimeFormat ? new Intl.RelativeTimeFormat( undefined, { numeric: 'auto', style: 'short' } ) : null;
		if ( ! rtf ) { return new Date( t ).toLocaleString(); }
		if ( s < 60 ) { return rtf.format( 0, 'second' ); }
		if ( s < 3600 ) { return rtf.format( -Math.round( s / 60 ), 'minute' ); }
		if ( s < 86400 ) { return rtf.format( -Math.round( s / 3600 ), 'hour' ); }
		if ( s < 604800 ) { return rtf.format( -Math.round( s / 86400 ), 'day' ); }
		return new Date( t ).toLocaleDateString();
	}

	function stamp( iso ) {
		var d = new Date( iso );
		return isNaN( d.getTime() ) ? '' : d.toLocaleString( [], { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' } );
	}

	function browserName( ua ) {
		ua = ua || '';
		var b = /Edg\//.test( ua ) ? 'Edge' : /OPR\//.test( ua ) ? 'Opera' : /Firefox\//.test( ua ) ? 'Firefox' : /Chrome\//.test( ua ) ? 'Chrome' : /Safari\//.test( ua ) ? 'Safari' : '';
		var os = /iPhone|iPad/.test( ua ) ? 'iOS' : /Android/.test( ua ) ? 'Android' : /Windows/.test( ua ) ? 'Windows' : /Mac OS X/.test( ua ) ? 'macOS' : /Linux/.test( ua ) ? 'Linux' : '';
		return [ b, os ].filter( Boolean ).join( ' · ' ) || ua.slice( 0, 60 );
	}

	/* ---------------- layout ---------------- */

	root.innerHTML = '';
	if ( ! cfg.liveOn ) {
		var warn = el( 'div', 'notice notice-warning inline upw-inbox__off' );
		var p = el( 'p', '', l.liveOff + ' ' );
		if ( cfg.settings ) {
			var a = el( 'a', '', l.turnOn );
			a.href = cfg.settings;
			p.appendChild( a );
		}
		warn.appendChild( p );
		root.appendChild( warn );
	}

	var shell = el( 'div', 'upw-inbox__shell' );
	var side = el( 'aside', 'upw-inbox__side' );
	var filters = el( 'div', 'upw-inbox__filters' );
	var seg = el( 'div', 'upw-inbox__seg' );
	[ 'all', 'open', 'closed' ].forEach( function ( s ) {
		var b = el( 'button', s === state.status ? 'is-active' : '', l[ s ] );
		b.type = 'button';
		b.addEventListener( 'click', function () {
			state.status = s;
			Array.prototype.forEach.call( seg.children, function ( c ) { c.classList.toggle( 'is-active', c === b ); } );
			loadThreads();
		} );
		seg.appendChild( b );
	} );
	var search = el( 'input', 'upw-inbox__search' );
	search.type = 'search';
	search.placeholder = l.search;
	search.setAttribute( 'aria-label', l.search );
	search.addEventListener( 'input', function () {
		clearTimeout( searchTimer );
		searchTimer = setTimeout( function () {
			state.search = search.value;
			loadThreads();
		}, 300 );
	} );
	filters.appendChild( seg );
	filters.appendChild( search );
	var list = el( 'ul', 'upw-inbox__list' );
	list.setAttribute( 'role', 'list' );
	side.appendChild( filters );
	side.appendChild( list );

	var main = el( 'section', 'upw-inbox__main' );
	shell.appendChild( side );
	shell.appendChild( main );
	root.appendChild( shell );

	/* ---------------- list ---------------- */

	function renderList() {
		list.innerHTML = '';
		if ( ! state.threads.length ) {
			list.appendChild( el( 'li', 'upw-inbox__empty', state.search || state.status !== 'all' ? l.noMatch : l.empty ) );
			return;
		}
		state.threads.forEach( function ( t ) {
			var li = el( 'li' );
			var b = el( 'button', 'upw-inbox__item' + ( t.id === state.current ? ' is-current' : '' ) + ( t.unread ? ' is-unread' : '' ) + ( t.status === 'closed' ? ' is-closed' : '' ) );
			b.type = 'button';
			var top = el( 'span', 'upw-inbox__item-top' );
			var who = el( 'span', 'upw-inbox__who', t.label );
			if ( t.visitor_here ) {
				var dot = el( 'span', 'upw-inbox__here' );
				dot.title = l.here;
				who.appendChild( dot );
			}
			top.appendChild( who );
			top.appendChild( el( 'span', 'upw-inbox__when', ago( t.last_at ) ) );
			b.appendChild( top );
			var sub = el( 'span', 'upw-inbox__item-sub' );
			sub.appendChild( el( 'span', 'upw-inbox__ip', [ t.ip_masked, t.email ].filter( Boolean ).join( ' · ' ) ) );
			b.appendChild( sub );
			var last = el( 'span', 'upw-inbox__last', ( t.last_sender === 'agent' ? l.you + ': ' : '' ) + ( t.last_body || '' ) );
			b.appendChild( last );
			if ( t.unread ) {
				b.appendChild( el( 'span', 'upw-inbox__unread', String( t.unread ) ) );
			}
			b.addEventListener( 'click', function () { openThread( t.id ); } );
			li.appendChild( b );
			list.appendChild( li );
		} );
	}

	function loadThreads() {
		var q = 'threads?status=' + encodeURIComponent( state.status ) + '&search=' + encodeURIComponent( state.search );
		return api( 'GET', q ).then( function ( d ) {
			state.threads = d.threads || [];
			renderList();
			updateTitle( d.unread || 0 );
		} ).catch( function () {} );
	}

	var baseTitle = document.title;
	function updateTitle( n ) {
		document.title = ( n > 0 ? '(' + n + ') ' : '' ) + baseTitle;
	}

	/* ---------------- conversation ---------------- */

	var view = null;

	function placeholder() {
		main.innerHTML = '';
		main.appendChild( el( 'p', 'upw-inbox__pick', l.pick ) );
		view = null;
	}

	function openThread( id ) {
		state.current = id;
		state.last = 0;
		if ( window.history && history.replaceState ) {
			var u = new URL( window.location.href );
			u.searchParams.set( 'thread', id );
			history.replaceState( null, '', u.toString() );
		}
		main.innerHTML = '';
		view = buildView();
		renderList();
		return loadThread( true );
	}

	function buildView() {
		var v = {};
		v.head = el( 'header', 'upw-inbox__head' );
		v.title = el( 'h2', 'upw-inbox__title' );
		v.presence = el( 'span', 'upw-inbox__presence' );
		var titleRow = el( 'div', 'upw-inbox__title-row' );
		titleRow.appendChild( v.title );
		titleRow.appendChild( v.presence );
		v.actions = el( 'div', 'upw-inbox__actions' );
		v.toggle = el( 'button', 'button' );
		v.toggle.type = 'button';
		v.del = el( 'button', 'button-link button-link-delete', l.delete );
		v.del.type = 'button';
		v.actions.appendChild( v.toggle );
		v.actions.appendChild( v.del );
		v.head.appendChild( titleRow );
		v.head.appendChild( v.actions );
		v.meta = el( 'dl', 'upw-inbox__meta' );
		v.log = el( 'div', 'upw-inbox__log' );
		v.log.setAttribute( 'role', 'log' );
		v.log.setAttribute( 'aria-live', 'polite' );
		v.hint = el( 'p', 'upw-inbox__hint' );
		v.hint.hidden = true;
		v.form = el( 'form', 'upw-inbox__form' );
		v.input = el( 'textarea', 'upw-inbox__input' );
		v.input.rows = 3;
		v.input.placeholder = l.reply;
		v.input.setAttribute( 'aria-label', l.reply );
		v.input.maxLength = 2000;
		var row = el( 'div', 'upw-inbox__form-row' );
		row.appendChild( el( 'span', 'upw-inbox__kbd', l.enterHint ) );
		v.send = el( 'button', 'button button-primary', l.send );
		v.send.type = 'submit';
		row.appendChild( v.send );
		v.form.appendChild( v.input );
		v.form.appendChild( row );

		v.toggle.addEventListener( 'click', function () {
			var next = v.thread && v.thread.status === 'closed' ? 'open' : 'closed';
			api( 'POST', 'thread/' + state.current + '/status', { status: next } ).then( function () {
				v.thread.status = next;
				paintHead( v.thread );
				loadThreads();
			} );
		} );
		v.del.addEventListener( 'click', function () {
			if ( ! window.confirm( l.confirmDel ) ) { return; }
			api( 'DELETE', 'thread/' + state.current ).then( function () {
				state.current = 0;
				placeholder();
				loadThreads();
			} );
		} );
		v.form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			reply();
		} );
		v.input.addEventListener( 'keydown', function ( e ) {
			if ( e.key === 'Enter' && ! e.shiftKey && ! e.isComposing ) {
				e.preventDefault();
				reply();
			}
		} );

		main.appendChild( v.head );
		main.appendChild( v.meta );
		main.appendChild( v.log );
		main.appendChild( v.hint );
		main.appendChild( v.form );
		return v;
	}

	function metaRow( dt, dd ) {
		view.meta.appendChild( el( 'dt', '', dt ) );
		var d = el( 'dd' );
		if ( typeof dd === 'string' ) { d.textContent = dd; } else { d.appendChild( dd ); }
		view.meta.appendChild( d );
	}

	function paintHead( t ) {
		view.thread = t;
		view.title.textContent = t.label;
		view.presence.textContent = t.visitor_here ? l.here : l.away;
		view.presence.className = 'upw-inbox__presence' + ( t.visitor_here ? ' is-here' : '' );
		view.toggle.textContent = t.status === 'closed' ? l.reopen : l.close;

		view.meta.innerHTML = '';
		if ( t.email ) {
			var mail = el( 'a', '', t.email );
			mail.href = 'mailto:' + t.email;
			metaRow( l.email, mail );
		}
		if ( t.ip ) {
			var ipWrap = el( 'span' );
			var ipText = el( 'code', '', state.ipShown[ t.id ] ? t.ip : t.ip_masked );
			ipWrap.appendChild( ipText );
			if ( ! state.ipShown[ t.id ] && t.ip !== t.ip_masked ) {
				var show = el( 'button', 'button-link upw-inbox__showip', l.showIp );
				show.type = 'button';
				show.addEventListener( 'click', function () {
					state.ipShown[ t.id ] = true;
					ipText.textContent = t.ip;
					show.remove();
				} );
				ipWrap.appendChild( document.createTextNode( ' ' ) );
				ipWrap.appendChild( show );
			}
			metaRow( l.ip, ipWrap );
		}
		if ( t.page_url ) {
			var a = el( 'a', '', t.page_title || t.page_url );
			a.href = t.page_url;
			a.target = '_blank';
			a.rel = 'noopener noreferrer';
			metaRow( l.onPage, a );
		}
		if ( t.user_agent ) { metaRow( l.browser, browserName( t.user_agent ) ); }
		metaRow( l.started, stamp( t.created_at ) );

		if ( ! t.visitor_here ) {
			view.hint.textContent = t.email ? l.emailNote : l.noEmailNote;
			view.hint.hidden = false;
		} else {
			view.hint.hidden = true;
		}
	}

	function addMessages( msgs ) {
		var near = view.log.scrollHeight - view.log.scrollTop - view.log.clientHeight < 80;
		( msgs || [] ).forEach( function ( m ) {
			if ( m.id <= state.last ) { return; }
			state.last = m.id;
			if ( m.sender === 'system' ) {
				view.log.appendChild( el( 'div', 'upw-inbox__note', m.body ) );
				return;
			}
			var row = el( 'div', 'upw-inbox__msg upw-inbox__msg--' + m.sender );
			row.appendChild( el( 'div', 'upw-inbox__bubble', m.body ) );
			var who = m.sender === 'agent' ? ( m.author || l.you ) : l.visitor;
			row.appendChild( el( 'div', 'upw-inbox__stamp', who + ' · ' + stamp( m.time ) ) );
			view.log.appendChild( row );
		} );
		if ( near || ( msgs && msgs.length ) ) { view.log.scrollTop = view.log.scrollHeight; }
	}

	function loadThread( first ) {
		if ( ! state.current || ! view ) { return Promise.resolve(); }
		var id = state.current;
		return api( 'GET', 'thread/' + id + '?after=' + state.last ).then( function ( d ) {
			if ( id !== state.current || ! view ) { return; }
			paintHead( d.thread );
			addMessages( d.messages );
			// Opening a conversation marks it read: clear its badge in the list straight away.
			state.threads.forEach( function ( t ) {
				if ( t.id === id && t.unread ) {
					t.unread = 0;
					renderList();
				}
			} );
			if ( first ) { view.input.focus(); }
		} ).catch( function ( e ) {
			if ( first ) {
				main.innerHTML = '';
				main.appendChild( el( 'p', 'upw-inbox__pick', e.message ) );
				view = null;
			}
		} );
	}

	function reply() {
		if ( sending || ! view ) { return; }
		var text = view.input.value.replace( /^\s+|\s+$/g, '' );
		if ( ! text ) { return; }
		sending = true;
		view.send.disabled = true;
		api( 'POST', 'thread/' + state.current + '/reply', { message: text } ).then( function ( d ) {
			view.input.value = '';
			if ( d.emailed ) {
				view.hint.textContent = l.emailed;
				view.hint.hidden = false;
			}
			return loadThread( false ).then( loadThreads );
		} ).catch( function ( e ) {
			window.alert( e.message );
		} ).then( function () {
			sending = false;
			if ( view ) {
				view.send.disabled = false;
				view.input.focus();
			}
		} );
	}

	/* ---------------- refresh loop ---------------- */

	function tick() {
		clearTimeout( timer );
		timer = setTimeout( function () {
			if ( document.hidden ) { tick(); return; }
			Promise.all( [ loadThreads(), loadThread( false ) ] ).then( tick, tick );
		}, 5000 );
	}
	document.addEventListener( 'visibilitychange', function () {
		if ( ! document.hidden ) {
			loadThreads();
			loadThread( false );
		}
	} );

	loadThreads().then( function () {
		if ( state.current ) {
			openThread( state.current );
		} else {
			placeholder();
		}
		tick();
	} );
}() );
