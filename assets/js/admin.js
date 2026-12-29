/**
 * Site Rescuer admin screen.
 *
 * @package ExZaltedSiteRescuer
 */
( function () {
	'use strict';

	var S = window.SiteRescuer;
	if ( ! S ) {
		return;
	}
	var t = S.i18n;
	var $ = function ( s, c ) {
		return ( c || document ).querySelector( s );
	};
	var $$ = function ( s, c ) {
		return Array.prototype.slice.call( ( c || document ).querySelectorAll( s ) );
	};

	/* ------------------------------------------------------------------ api */

	// Infected sites often print junk (for example "GIF89a" from a fake image) before or
	// after every response. Read the WordPress JSON reply even when it is wrapped in junk.
	function parse( text ) {
		try {
			return JSON.parse( text );
		} catch ( e ) {}
		var start = text.indexOf( '{"success":' );
		var end = text.lastIndexOf( '}' );
		var tries = 0;
		while ( start > -1 && end > start && tries++ < 50 ) {
			try {
				return JSON.parse( text.slice( start, end + 1 ) );
			} catch ( e ) {
				end = text.lastIndexOf( '}', end - 1 );
			}
		}
		return null;
	}

	function post( action, data ) {
		var body = new FormData();
		body.append( 'action', 'site_rescuer_' + action );
		body.append( 'nonce', S.nonce );
		Object.keys( data || {} ).forEach( function ( k ) {
			body.append( k, data[ k ] );
		} );
		return fetch( S.ajax, { method: 'POST', body: body, credentials: 'same-origin' } )
			.then( function ( r ) {
				return r.text();
			} )
			.then( function ( text ) {
				var json = parse( text );
				if ( ! json ) {
					throw new Error( t.badResponse );
				}
				if ( ! json.success ) {
					throw new Error( ( json.data && json.data.message ) || t.badResponse );
				}
				return json.data;
			} );
	}

	// Public API for add-ons: window.SiteRescuer.api.post( action, data ) calls wp_ajax_site_rescuer_{action}.
	S.api = { post: post };

	function emit( name, detail ) {
		document.dispatchEvent( new CustomEvent( 'site-rescuer:' + name, { detail: detail } ) );
	}

	/* --------------------------------------------------------------- modals */

	var lastFocus = null;

	function openModal( el ) {
		lastFocus = document.activeElement;
		el.hidden = false;
		document.body.classList.add( 'sr-modal-open' );
		var f = $( 'button:not([disabled]), input, [tabindex]', el );
		if ( f ) {
			f.focus();
		}
	}

	function closeModal( el ) {
		if ( el.dataset.locked ) {
			return;
		}
		el.hidden = true;
		if ( ! $$( '.sr-modal:not([hidden])' ).length ) {
			document.body.classList.remove( 'sr-modal-open' );
		}
		if ( lastFocus ) {
			lastFocus.focus();
		}
	}

	$$( '.sr-modal' ).forEach( function ( m ) {
		m.addEventListener( 'click', function ( e ) {
			if ( e.target === m || e.target.closest( '[data-sr-close]' ) ) {
				closeModal( m );
			}
		} );
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' === e.key ) {
			$$( '.sr-modal:not([hidden])' ).forEach( closeModal );
		}
	} );

	/* ------------------------------------------------------------- progress */

	var prog = $( '#sr-progress' );
	var running = false;

	function setProgress( p ) {
		$( '.sr-bar span', prog ).style.width = p.percent + '%';
		$( '.sr-progress-label', prog ).textContent = p.label + ' · ' + p.percent + '%';
	}

	function guardLeave( on ) {
		running = on;
		window.onbeforeunload = on
			? function () {
					return t.leave;
			  }
			: null;
	}

	function runTask( kind, startData, onDone, resume ) {
		$( '#sr-progress-title' ).textContent = 'scan' === kind ? t.scanning : t.cleaning;
		$( '.sr-report', prog ).innerHTML = '';
		$( '#sr-stop' ).hidden = 'scan' !== kind;
		$( '.sr-bar span', prog ).style.width = '0%';
		$( '.sr-progress-label', prog ).textContent = t.starting;
		prog.dataset.locked = '1';
		openModal( prog );
		guardLeave( true );

		var retries = 0;
		function step() {
			if ( ! running ) {
				return;
			}
			post( kind + '_step' )
				.then( function ( p ) {
					retries = 0;
					setProgress( p );
					if ( p.finished ) {
						guardLeave( false );
						onDone( p );
					} else {
						step();
					}
				} )
				.catch( function ( err ) {
					if ( retries++ < 4 ) {
						$( '.sr-progress-label', prog ).textContent = t.retrying;
						setTimeout( step, 2500 );
					} else {
						fail( err );
					}
				} );
		}
		function fail( err ) {
			guardLeave( false );
			delete prog.dataset.locked;
			$( '.sr-progress-label', prog ).textContent = t.stopped + ' ' + err.message;
		}
		if ( resume ) {
			step();
		} else {
			post( kind + '_start', startData )
				.then( function ( p ) {
					setProgress( p );
					step();
				} )
				.catch( fail );
		}
	}

	function scan( type, resume ) {
		runTask(
			'scan',
			{ type: type },
			function ( p ) {
				emit( 'scan-finished', p );
				$( '.sr-progress-label', prog ).textContent = t.scanDone;
				window.location.href = S.results;
			},
			resume
		);
	}

	$$( '[data-sr-scan]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			scan( b.getAttribute( 'data-sr-scan' ) );
		} );
	} );

	$( '#sr-stop' ).addEventListener( 'click', function () {
		if ( ! window.confirm( t.confirmStop ) ) {
			return;
		}
		guardLeave( false );
		post( 'scan_stop' ).finally( function () {
			window.location.reload();
		} );
	} );

	if ( S.resume ) {
		var bar = $( '#sr-resume' );
		bar.hidden = false;
		$( '#sr-resume-btn' ).addEventListener( 'click', function () {
			bar.hidden = true;
			scan( 'full', true );
		} );
	}

	/* -------------------------------------------------------------- cleanup */

	var fix = $( '#sr-fix' );
	$$( '[data-sr-fix]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			openModal( fix );
		} );
	} );
	var ok = $( '#sr-backup-ok' );
	if ( ok ) {
		ok.addEventListener( 'change', function () {
			$( '#sr-fix-go' ).disabled = ! ok.checked;
		} );
		$( '#sr-fix-go' ).addEventListener( 'click', function () {
			var opts = {};
			$$( '.sr-fix-opts input', fix ).forEach( function ( i ) {
				opts[ i.name ] = i.checked ? '1' : '0';
			} );
			closeModal( fix );
			runTask( 'clean', opts, cleanDone );
		} );
	}

	function cleanDone( p ) {
		emit( 'clean-finished', p );
		delete prog.dataset.locked;
		$( '#sr-progress-title' ).textContent = t.cleanDone;
		var ul = $( '.sr-report', prog );
		( p.report || [] ).forEach( function ( m ) {
			var li = document.createElement( 'li' );
			li.className = 'is-' + m[ 0 ];
			li.textContent = m[ 1 ];
			ul.appendChild( li );
		} );
		var note = document.createElement( 'p' );
		note.className = 'sr-note';
		note.textContent = p.relogin ? t.relogin : t.rescan;
		ul.parentNode.insertBefore( note, ul.nextSibling );

		var foot = $( '.sr-modal-foot', prog );
		foot.innerHTML = '';
		var a = document.createElement( 'a' );
		a.className = 'sr-btn sr-btn-primary';
		a.href = p.relogin ? S.login : window.location.href.split( '#' )[ 0 ];
		a.textContent = p.relogin ? t.loginAgain : t.scanAgain;
		foot.appendChild( a );
		$( '.sr-progress-label', prog ).textContent = '';
	}

	/* -------------------------------------------------------------- results */

	var list = $( '.sr-issues' );
	var sev = 'all';

	function applyFilter() {
		if ( ! list ) {
			return;
		}
		var q = ( $( '#sr-search' ).value || '' ).toLowerCase();
		var cat = $( '#sr-cat' ).value;
		var shown = 0;
		$$( '.sr-issue', list ).forEach( function ( li ) {
			var show =
				( 'all' === sev || li.dataset.sev === sev ) &&
				( ! cat || li.dataset.cat === cat ) &&
				( ! q || li.textContent.toLowerCase().indexOf( q ) > -1 ) &&
				! li.classList.contains( 'is-done' );
			li.hidden = ! show;
			shown += show ? 1 : 0;
		} );
		var empty = $( '.sr-empty-filter' );
		if ( empty ) {
			empty.hidden = shown > 0;
		}
	}

	$$( '.sr-chipbtn' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			$$( '.sr-chipbtn' ).forEach( function ( x ) {
				x.classList.remove( 'is-active' );
			} );
			b.classList.add( 'is-active' );
			sev = b.dataset.sev;
			applyFilter();
		} );
	} );
	if ( $( '#sr-search' ) ) {
		$( '#sr-search' ).addEventListener( 'input', applyFilter );
		$( '#sr-cat' ).addEventListener( 'change', applyFilter );
	}

	function markDone( ids, label ) {
		ids.forEach( function ( id ) {
			var li = $( '.sr-issue[data-id="' + id + '"]' );
			if ( li ) {
				li.classList.add( 'is-done' );
				var actions = $( '.sr-issue-actions', li );
				actions.textContent = label;
				$( '.sr-pick', li ).checked = false;
				$( '.sr-pick', li ).disabled = true;
			}
		} );
	}

	function issueAction( what, ids ) {
		if ( 'quarantine' === what && ! window.confirm( t.confirmQ ) ) {
			return;
		}
		post( 'issue', { do: what, ids: ids.join( ',' ) } )
			.then( function ( d ) {
				markDone( d.done, 'ignore' === what ? t.ignored : t.quarantined );
			} )
			.catch( function ( e ) {
				window.alert( e.message );
			} );
	}

	$$( '[data-sr-act]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			issueAction( b.getAttribute( 'data-sr-act' ), [ b.closest( '.sr-issue' ).dataset.id ] );
		} );
	} );

	$$( '[data-sr-bulk]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			var ids = $$( '.sr-pick:checked' ).map( function ( c ) {
				return c.closest( '.sr-issue' ).dataset.id;
			} );
			if ( ! ids.length ) {
				window.alert( t.noneSelected );
				return;
			}
			issueAction( b.getAttribute( 'data-sr-bulk' ), ids );
		} );
	} );

	var all = $( '#sr-check-all' );
	if ( all ) {
		all.addEventListener( 'change', function () {
			$$( '.sr-issue:not([hidden]) .sr-pick:not(:disabled)' ).forEach( function ( c ) {
				c.checked = all.checked;
			} );
		} );
	}

	var un = $( '#sr-unignore' );
	if ( un ) {
		un.addEventListener( 'click', function () {
			post( 'unignore' ).then( function () {
				un.disabled = true;
				un.textContent = '✓';
			} );
		} );
	}

	/* --------------------------------------------------------------- viewer */

	var viewer = $( '#sr-viewer' );

	function showFile( data ) {
		var box = $( '.sr-code', viewer );
		$( '.sr-viewer-path', viewer ).textContent = data.path;
		box.innerHTML = '';
		var frag = document.createDocumentFragment();
		var target = null;
		data.content.split( '\n' ).forEach( function ( line, n ) {
			var row = document.createElement( 'div' );
			row.className = 'sr-code-row' + ( n + 1 === data.line ? ' is-hit' : '' );
			var num = document.createElement( 'span' );
			num.className = 'sr-code-num';
			num.textContent = n + 1;
			var code = document.createElement( 'span' );
			code.className = 'sr-code-line';
			code.textContent = line.length > 4000 ? line.slice( 0, 4000 ) + ' …' : line;
			row.appendChild( num );
			row.appendChild( code );
			frag.appendChild( row );
			if ( n + 1 === data.line ) {
				target = row;
			}
		} );
		box.appendChild( frag );
		if ( target ) {
			box.scrollTop = Math.max( 0, target.offsetTop - 80 );
		}
	}

	function view( payload ) {
		$( '.sr-code', viewer ).textContent = t.loading;
		$( '.sr-viewer-path', viewer ).textContent = '';
		openModal( viewer );
		post( 'view', payload )
			.then( showFile )
			.catch( function ( e ) {
				$( '.sr-code', viewer ).textContent = e.message;
			} );
	}

	$$( '[data-sr-view]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			view( { id: b.getAttribute( 'data-sr-view' ) } );
		} );
	} );
	$$( '[data-sr-qview]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			view( { batch: b.closest( '.sr-qitem' ).dataset.id, path: b.getAttribute( 'data-sr-qview' ) } );
		} );
	} );

	/* ----------------------------------------------------------- quarantine */

	$$( '[data-sr-q]' ).forEach( function ( b ) {
		b.addEventListener( 'click', function () {
			var what = b.getAttribute( 'data-sr-q' );
			var item = b.closest( '.sr-qitem' );
			if ( ! window.confirm( 'restore' === what ? t.confirmRestore : t.confirmDelete ) ) {
				return;
			}
			b.disabled = true;
			post( 'quarantine', { do: what, id: item.dataset.id } )
				.then( function () {
					item.remove();
				} )
				.catch( function ( e ) {
					window.alert( e.message );
					b.disabled = false;
				} );
		} );
	} );

	var emptyQ = $( '#sr-empty-q' );
	if ( emptyQ ) {
		emptyQ.addEventListener( 'click', function () {
			if ( window.confirm( t.confirmEmpty ) ) {
				post( 'quarantine', { do: 'empty' } ).then( function () {
					window.location.reload();
				} );
			}
		} );
	}

	var clearLog = $( '#sr-clear-log' );
	if ( clearLog ) {
		clearLog.addEventListener( 'click', function () {
			if ( window.confirm( t.confirmClearLog ) ) {
				post( 'clear_log' ).then( function () {
					window.location.reload();
				} );
			}
		} );
	}
} )();
