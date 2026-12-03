/* PhoneixGuard – admin interactions (vanilla JS, no credentials). */
( function () {
	'use strict';
	var i18n = window.phoneixguardAdmin || {};
	var scanI18n = i18n.scan || {};
	var tzI18n = i18n.tz || {};
	var reduceMotion = window.matchMedia && window.matchMedia( '(prefers-reduced-motion: reduce)' ).matches;

	function confirmOn( selector, message ) {
		var forms = document.querySelectorAll( selector );
		Array.prototype.forEach.call( forms, function ( form ) {
			form.addEventListener( 'submit', function ( event ) {
				if ( message && ! window.confirm( message ) ) {
					event.preventDefault();
				}
			} );
		} );
	}

	// "%s" / "%d" / "%1$s" placeholders, as in the PHP translations.
	function fmt( template ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( template || '' ).replace( /%(\d+\$)?[sd]/g, function ( m, pos ) {
			var v = pos ? args[ parseInt( pos, 10 ) - 1 ] : args[ i++ ];
			return undefined === v ? '' : String( v );
		} );
	}

	var numberFormat = window.Intl && window.Intl.NumberFormat ? new window.Intl.NumberFormat() : null;
	function num( n ) {
		n = Math.round( n );
		return numberFormat ? numberFormat.format( n ) : String( n );
	}

	function duration( seconds ) {
		seconds = Math.max( 0, Math.round( seconds ) );
		var h = Math.floor( seconds / 3600 );
		var m = Math.floor( ( seconds % 3600 ) / 60 );
		var s = seconds % 60;
		if ( h > 0 ) {
			return fmt( i18n.durHm, h, m );
		}
		if ( m > 0 ) {
			return fmt( i18n.durMs, m, s );
		}
		return fmt( i18n.durS, s );
	}

	// Time zone differences are whole minutes: "5 h 30 min", "2 h", "45 min".
	function hoursMinutes( seconds ) {
		var h = Math.floor( seconds / 3600 );
		var m = Math.round( ( seconds % 3600 ) / 60 );
		if ( h > 0 ) {
			return m ? fmt( i18n.durHm, h, m ) : fmt( i18n.durH, h );
		}
		return fmt( i18n.durM, m );
	}

	// Share of the work done: walk is measured against the previous scan's
	// file count; null means "no estimate yet" (first scan).
	function percent( st ) {
		if ( 'final' === st.phase ) {
			return 100;
		}
		if ( 'deletions' === st.phase ) {
			return 99;
		}
		if ( ! st.expected ) {
			return null;
		}
		return Math.min( 99, Math.floor( ( st.files / st.expected ) * 100 ) );
	}

	// ---- Live integrity scan -------------------------------------------------
	// Drives a running scan while the Integrity screen is open, through the
	// logged-in admin-ajax action (nonce-checked). On repeated failure it stops
	// quietly; WP-Cron continues the scan in the background.
	function liveScan() {
		var el = document.getElementById( 'sw-scan-live' );
		if ( ! el || ! window.fetch || ! window.FormData || ! window.JSON ) {
			return;
		}
		var state;
		try {
			state = JSON.parse( el.getAttribute( 'data-state' ) || '{}' );
		} catch ( e ) {
			return;
		}
		var clockSkew = ( Date.now() / 1000 ) - ( state.now || Date.now() / 1000 );
		var shown = { files: state.files || 0, dirs: state.dirs || 0, skipped: state.skipped || 0, batches: state.batches || 0 };
		var samples = [ { t: Date.now() / 1000, files: state.files || 0 } ];
		var lastUpdate = Date.now();
		var failures = 0;
		var tween = null;

		var q = function ( sel ) { return el.querySelector( sel ); };
		var bar = q( '.sw-progress__bar' );
		var pctEl = q( '.sw-scan__pct' );
		var phaseEl = q( '.sw-scan__phase' );
		var elapsedEl = q( '.sw-scan__elapsed' );
		var etaEl = q( '.sw-scan__eta' );

		function paintStats( values ) {
			Object.keys( values ).forEach( function ( k ) {
				var node = el.querySelector( '[data-sw-stat="' + k + '"]' );
				if ( node ) {
					node.textContent = num( values[ k ] );
				}
			} );
		}

		// Count up smoothly from the shown numbers to the new ones over the
		// time the previous step took, so the counter keeps moving.
		function animateTo( target, ms ) {
			if ( tween ) {
				window.cancelAnimationFrame( tween );
			}
			var from = {};
			Object.keys( target ).forEach( function ( k ) { from[ k ] = shown[ k ] || 0; } );
			if ( reduceMotion || ms <= 0 ) {
				shown = target;
				paintStats( shown );
				return;
			}
			var start = null;
			function frame( ts ) {
				if ( null === start ) {
					start = ts;
				}
				var p = Math.min( 1, ( ts - start ) / ms );
				var eased = 1 - Math.pow( 1 - p, 2 );
				var cur = {};
				Object.keys( target ).forEach( function ( k ) {
					cur[ k ] = from[ k ] + ( target[ k ] - from[ k ] ) * eased;
				} );
				shown = cur;
				paintStats( cur );
				if ( p < 1 ) {
					tween = window.requestAnimationFrame( frame );
				} else {
					shown = target;
				}
			}
			tween = window.requestAnimationFrame( frame );
		}

		function paintProgress() {
			var p = percent( state );
			el.classList.toggle( 'sw-scan--estimating', null === p );
			bar.style.width = ( null === p ? 0 : p ) + '%';
			pctEl.textContent = null === p ? '' : p + '%';
			phaseEl.textContent = ( scanI18n.phases && scanI18n.phases[ state.phase ] ) || scanI18n.phases.walk;
		}

		// Rate from the last ~2 minutes of samples (falls back to the whole scan).
		function eta() {
			if ( 'walk' !== state.phase ) {
				return scanI18n.finishing;
			}
			if ( ! state.expected ) {
				return scanI18n.firstScan;
			}
			var now = Date.now() / 1000;
			var recent = samples.filter( function ( s ) { return now - s.t <= 120; } );
			var a = recent.length > 1 ? recent[ 0 ] : { t: state.started_at + clockSkew, files: 0 };
			var b = samples[ samples.length - 1 ];
			var rate = ( b.files - a.files ) / Math.max( 1, b.t - a.t );
			if ( rate <= 0 ) {
				return scanI18n.estimating;
			}
			var left = Math.max( 0, state.expected - state.files ) / rate;
			return left < 60 ? scanI18n.lessThanMinute : fmt( scanI18n.remaining, duration( left ) );
		}

		function tick() {
			if ( state.started_at ) {
				elapsedEl.textContent = fmt( scanI18n.elapsed, duration( Date.now() / 1000 - clockSkew - state.started_at ) );
			}
		}

		function done() {
			el.classList.add( 'sw-scan--done' );
			el.classList.remove( 'sw-scan--estimating' );
			bar.style.width = '100%';
			pctEl.textContent = '100%';
			phaseEl.textContent = scanI18n.done;
			etaEl.textContent = scanI18n.loadingResults;
			var icon = q( '.sw-scan__icon' );
			if ( icon ) {
				icon.className = 'dashicons dashicons-yes-alt sw-scan__icon';
			}
			window.setTimeout( function () { window.location.reload(); }, reduceMotion ? 300 : 1600 );
		}

		function next() {
			var body = new window.FormData();
			body.append( 'action', el.getAttribute( 'data-action' ) );
			body.append( 'nonce', el.getAttribute( 'data-nonce' ) );
			window.fetch( el.getAttribute( 'data-ajax' ), { method: 'POST', credentials: 'same-origin', body: body } )
				.then( function ( r ) { return r.json(); } )
				.then( function ( res ) {
					if ( ! res || ! res.success || ! res.data ) {
						throw new Error( 'bad response' );
					}
					failures = 0;
					var gap = Date.now() - lastUpdate;
					lastUpdate = Date.now();
					state = res.data;
					clockSkew = ( Date.now() / 1000 ) - state.now;
					samples.push( { t: Date.now() / 1000, files: state.files } );
					if ( samples.length > 60 ) {
						samples.shift();
					}
					if ( 'running' !== state.status ) {
						animateTo( { files: state.files, dirs: 0, skipped: state.skipped, batches: state.batches }, 600 );
						done();
						return;
					}
					animateTo( { files: state.files, dirs: state.dirs, skipped: state.skipped, batches: state.batches }, Math.min( 6000, gap ) );
					paintProgress();
					etaEl.textContent = eta();
					window.setTimeout( next, 1000 );
				} )
				.catch( function () {
					failures++;
					if ( failures < 3 ) {
						window.setTimeout( next, 5000 );
					} else {
						etaEl.textContent = scanI18n.background;
					}
				} );
		}

		paintProgress();
		tick();
		window.setInterval( tick, 1000 );
		window.setTimeout( next, 300 );
	}

	// ---- Time zone chip --------------------------------------------------------
	function offsetLabel( seconds ) {
		if ( 0 === seconds ) {
			return 'UTC';
		}
		var abs = Math.abs( seconds );
		var h = Math.floor( abs / 3600 );
		var m = Math.floor( ( abs % 3600 ) / 60 );
		return 'UTC' + ( seconds < 0 ? '-' : '+' ) + h + ( m ? ':' + ( m < 10 ? '0' : '' ) + m : '' );
	}

	function timeZoneChip() {
		var el = document.getElementById( 'sw-tz' );
		if ( ! el || ! window.Intl || ! window.Intl.DateTimeFormat ) {
			return;
		}
		var siteOffset = parseInt( el.getAttribute( 'data-site-offset' ), 10 ) || 0;
		var opts = { hour: 'numeric', minute: '2-digit' };
		var siteFmt = new window.Intl.DateTimeFormat( undefined, Object.assign( { timeZone: 'UTC' }, opts ) );
		var youFmt = new window.Intl.DateTimeFormat( undefined, opts );
		var youZone = '';
		try {
			youZone = window.Intl.DateTimeFormat().resolvedOptions().timeZone || '';
		} catch ( e ) {}
		var siteClock = el.querySelector( '.sw-tz__site' );
		var you = el.querySelector( '.sw-tz__you' );
		var youClock = el.querySelector( '.sw-tz__you-time' );
		var youLabel = el.querySelector( '.sw-tz__you-zone' );
		var diffEl = el.querySelector( '.sw-tz__diff' );

		function paint() {
			var now = new Date();
			var youOffset = -now.getTimezoneOffset() * 60;
			siteClock.textContent = siteFmt.format( new Date( now.getTime() + siteOffset * 1000 ) );
			youClock.textContent = youFmt.format( now );
			youLabel.textContent = ( youZone ? youZone + ' · ' : '' ) + offsetLabel( youOffset );
			var diff = youOffset - siteOffset;
			if ( 0 === diff ) {
				diffEl.textContent = tzI18n.same;
				diffEl.className = 'sw-badge sw-badge--good sw-tz__diff';
			} else {
				diffEl.textContent = fmt( diff > 0 ? tzI18n.ahead : tzI18n.behind, hoursMinutes( Math.abs( diff ) ) );
				diffEl.className = 'sw-badge sw-badge--warn sw-tz__diff';
			}
			you.hidden = false;
			diffEl.hidden = false;
		}
		paint();
		window.setInterval( paint, 30000 );
	}

	document.addEventListener( 'DOMContentLoaded', function () {
		liveScan();
		timeZoneChip();
		confirmOn( '.sw-confirm-disconnect', i18n.confirmDisconnect );
		confirmOn( '.sw-confirm-baseline', i18n.confirmBaseline );
		confirmOn( '.sw-confirm-disable', i18n.confirmDisable );

		// Prevent double submission of long-running actions.
		Array.prototype.forEach.call( document.querySelectorAll( '.phoneixguard-form' ), function ( form ) {
			form.addEventListener( 'submit', function ( event ) {
				if ( event.defaultPrevented ) {
					return;
				}
				var buttons = form.querySelectorAll( '[type="submit"]' );
				window.setTimeout( function () {
					Array.prototype.forEach.call( buttons, function ( b ) {
						b.disabled = true;
					} );
				}, 0 );
			} );
		} );
	} );
}() );
