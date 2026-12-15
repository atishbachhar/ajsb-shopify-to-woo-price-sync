/* AJSB – Shopify to Woo Price Sync: admin page. */
( function () {
	'use strict';

	var data = window.ajsbData;
	if ( ! data ) {
		return;
	}
	var t = data.i18n;

	var els = {
		syncButtons: Array.prototype.slice.call( document.querySelectorAll( '.ajsb-sync-btn' ) ),
		cancel: document.getElementById( 'ajsb-cancel' ),
		dry: document.getElementById( 'ajsb-dry-run' ),
		progress: document.getElementById( 'ajsb-progress' ),
		bar: document.querySelector( '#ajsb-progress .ajsb-bar' ),
		barFill: document.querySelector( '#ajsb-progress .ajsb-bar span' ),
		progressText: document.querySelector( '#ajsb-progress .ajsb-progress-text' ),
		alert: document.getElementById( 'ajsb-alert' ),
		report: document.getElementById( 'ajsb-report' ),
		exportLink: document.getElementById( 'ajsb-export' ),
		test: document.getElementById( 'ajsb-test' ),
		testResult: document.getElementById( 'ajsb-test-result' ),
	};

	var running = false;
	var cancelled = false;
	var liveLog = [];
	var PAGE = 200;

	/* ---------- helpers ---------- */

	function fmt( str ) {
		var args = Array.prototype.slice.call( arguments, 1 );
		var i = 0;
		return String( str ).replace( /%(\d+\$)?s/g, function ( m, pos ) {
			var idx = pos ? parseInt( pos, 10 ) - 1 : i++;
			return args[ idx ] !== undefined ? args[ idx ] : '';
		} );
	}

	function el( tag, attrs, children ) {
		var node = document.createElement( tag );
		Object.keys( attrs || {} ).forEach( function ( key ) {
			if ( key === 'text' ) {
				node.textContent = attrs[ key ];
			} else if ( key === 'className' ) {
				node.className = attrs[ key ];
			} else if ( attrs[ key ] !== null && attrs[ key ] !== undefined && attrs[ key ] !== false ) {
				node.setAttribute( key, attrs[ key ] );
			}
		} );
		( children || [] ).forEach( function ( child ) {
			if ( child ) {
				node.appendChild( typeof child === 'string' ? document.createTextNode( child ) : child );
			}
		} );
		return node;
	}

	function num( n ) {
		return Number( n || 0 ).toLocaleString();
	}

	function post( action, fields ) {
		var body = new FormData();
		body.append( 'action', action );
		body.append( 'nonce', data.nonce );
		Object.keys( fields || {} ).forEach( function ( key ) {
			body.append( key, fields[ key ] );
		} );

		return fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } ).then( function ( res ) {
			return res.json().catch( function () {
				return { success: false, data: { message: 'HTTP ' + res.status } };
			} );
		} );
	}

	function showAlert( message, type ) {
		els.alert.hidden = ! message;
		els.alert.className = 'ajsb-alert ajsb-alert-' + ( type || 'error' );
		els.alert.textContent = message || '';
	}

	function currencyWarning( shop ) {
		if ( shop && shop.currency && data.wcCurrency && shop.currency !== data.wcCurrency ) {
			return fmt( t.currencyWarn, shop.currency, data.wcCurrency );
		}
		return '';
	}

	/* ---------- progress ---------- */

	function setRunning( on, mode ) {
		running = on;
		els.syncButtons.forEach( function ( btn ) {
			btn.disabled = on;
			btn.classList.toggle( 'is-busy', on && btn.getAttribute( 'data-mode' ) === mode );
		} );
		els.dry.disabled = on;
		els.cancel.hidden = ! on;
		els.cancel.disabled = false;
		els.progress.hidden = false;
		els.progress.classList.toggle( 'is-running', on );
	}

	function updateProgress( state ) {
		var done = state.stats.variants;
		var total = state.total_variants;
		var pct = state.done ? 100 : total ? Math.min( 99, Math.round( ( done / total ) * 100 ) ) : null;

		els.bar.classList.toggle( 'is-indeterminate', pct === null );
		els.barFill.style.width = ( pct === null ? 100 : pct ) + '%';
		els.bar.setAttribute( 'aria-valuenow', pct === null ? 0 : pct );

		var text = total ? fmt( t.processed, num( done ), num( total ) ) : fmt( t.processedNoTotal, num( done ) );
		if ( pct !== null ) {
			text += ' (' + pct + '%)';
		}
		text +=
			' · ' + t.filters.updated + ': ' + num( state.stats.updated ) +
			' · ' + t.stats.unmatched + ': ' + num( state.stats.unmatched ) +
			' · ' + t.stats.errors + ': ' + num( state.stats.errors );
		els.progressText.textContent = text;
	}

	/* ---------- sync flow ---------- */

	function start( mode, force ) {
		cancelled = false;
		liveLog = [];
		filter = 'all';
		shown = PAGE;
		showAlert( '' );
		setRunning( true, mode );
		els.bar.classList.add( 'is-indeterminate' );
		els.barFill.style.width = '100%';
		els.progressText.textContent = t.connecting;

		post( 'ajsb_sync_start', { mode: mode, dry_run: els.dry.checked ? 1 : 0, force: force ? 1 : 0 } )
			.then( function ( res ) {
				if ( ! res.success ) {
					setRunning( false );
					els.progress.hidden = true;
					if ( res.data && res.data.code === 'ajsb_locked' && window.confirm( res.data.message + '\n\n' + t.forceRun ) ) {
						start( mode, true );
						return;
					}
					showAlert( ( res.data && res.data.message ) || 'Error' );
					return;
				}
				var warn = currencyWarning( res.data.shop );
				if ( warn ) {
					showAlert( warn, 'warning' );
				}
				renderReport( liveReport( res.data ) );
				updateProgress( res.data );
				step( res.data.run_id, 0 );
			} )
			.catch( function ( err ) {
				setRunning( false );
				showAlert( fmt( t.netError, err.message ) );
			} );
	}

	function step( runId, retries ) {
		if ( cancelled ) {
			return;
		}
		post( 'ajsb_sync_step', { run_id: runId } )
			.then( function ( res ) {
				if ( cancelled ) {
					return;
				}
				if ( ! res.success ) {
					finish( res.data && res.data.report, ( res.data && res.data.message ) || 'Error' );
					return;
				}
				liveLog = liveLog.concat( res.data.entries || [] );
				updateProgress( res.data );

				if ( res.data.done ) {
					finish( res.data.report );
				} else {
					renderReport( liveReport( res.data ) );
					step( runId, 0 );
				}
			} )
			.catch( function ( err ) {
				// The server keeps the cursor, so retrying a step never skips or repeats a page.
				if ( retries < 2 && ! cancelled ) {
					window.setTimeout( function () {
						step( runId, retries + 1 );
					}, 3000 );
					return;
				}
				finish( null, fmt( t.netError, err.message ) );
			} );
	}

	function finish( report, errorMessage ) {
		setRunning( false );
		if ( errorMessage ) {
			showAlert( errorMessage );
		}
		if ( report ) {
			data.report = report;
			var last = document.querySelector( '[data-last="' + report.mode + '"]' );
			if ( last ) {
				var suffix = [];
				if ( report.status !== 'completed' ) {
					suffix.push( report.status );
				}
				if ( report.dry_run ) {
					suffix.push( t.dryRunBadge.toLowerCase() );
				}
				last.textContent = report.finished_h + ( suffix.length ? ' (' + suffix.join( ' ' ) + ')' : '' );
			}
			els.exportLink.hidden = false;
			renderReport( report );
		}
	}

	function liveReport( state ) {
		return {
			status: 'running',
			mode: state.mode,
			mode_label: state.mode_label,
			fields: state.fields,
			dry_run: state.dry_run,
			shop: state.shop,
			stats: state.stats,
			log: liveLog,
			live: true,
		};
	}

	els.syncButtons.forEach( function ( btn ) {
		btn.addEventListener( 'click', function () {
			var mode = btn.getAttribute( 'data-mode' );
			if ( running ) {
				return;
			}
			if ( window.confirm( els.dry.checked ? t.confirmDry : t.confirm[ mode ] ) ) {
				start( mode, false );
			}
		} );
	} );

	els.cancel.addEventListener( 'click', function () {
		cancelled = true;
		els.cancel.disabled = true;
		els.progressText.textContent = t.cancelling;
		post( 'ajsb_sync_cancel', {} ).then( function ( res ) {
			finish( res.success && res.data ? res.data.report : null, res.success ? '' : res.data && res.data.message );
		} );
	} );

	window.addEventListener( 'beforeunload', function ( e ) {
		if ( running ) {
			e.preventDefault();
			e.returnValue = t.leave;
			return t.leave;
		}
	} );

	/* ---------- connection test ---------- */

	if ( els.test ) {
		els.test.addEventListener( 'click', function () {
			els.testResult.className = 'ajsb-test-result';
			els.testResult.textContent = t.testing;
			post( 'ajsb_test_connection', {} )
				.then( function ( res ) {
					if ( res.success ) {
						var msg = '✓ ' + res.data.name + ' (' + res.data.domain + ', ' + res.data.currency + ')';
						var warn = currencyWarning( res.data );
						els.testResult.className = 'ajsb-test-result ' + ( warn ? 'is-warning' : 'is-ok' );
						els.testResult.textContent = warn ? msg + ' — ' + warn : msg;
					} else {
						els.testResult.className = 'ajsb-test-result is-error';
						els.testResult.textContent = ( res.data && res.data.message ) || 'Error';
					}
				} )
				.catch( function ( err ) {
					els.testResult.className = 'ajsb-test-result is-error';
					els.testResult.textContent = fmt( t.netError, err.message );
				} );
		} );
	}

	/* ---------- report ---------- */

	var filter = 'all';
	var shown = PAGE;

	function renderReport( report ) {
		els.report.textContent = '';

		if ( ! report ) {
			els.report.appendChild( el( 'p', { className: 'ajsb-empty', text: t.noReport } ) );
			return;
		}

		var stats = report.stats || {};
		var status = report.status || 'completed';

		// Status line.
		var meta = el( 'div', { className: 'ajsb-meta' }, [
			report.mode_label ? el( 'strong', { text: report.mode_label } ) : null,
			el( 'span', { className: 'ajsb-badge ajsb-badge-' + status, text: t.status[ status ] || status } ),
			report.dry_run ? el( 'span', { className: 'ajsb-badge ajsb-badge-dry', text: t.dryRunBadge } ) : null,
			report.finished_h ? el( 'span', { text: report.user_name ? fmt( t.byOn, report.finished_h, report.user_name ) : report.finished_h } ) : null,
			report.shop && report.shop.domain ? el( 'span', { className: 'ajsb-muted', text: report.shop.domain } ) : null,
		] );
		els.report.appendChild( meta );

		if ( report.message && ! report.live ) {
			els.report.appendChild( el( 'p', { className: 'ajsb-report-msg', text: report.message } ) );
		}

		// Summary tiles.
		var tiles = el( 'div', { className: 'ajsb-tiles' } );
		var fields = report.fields || [ 'price' ];
		var keys = [ 'shopify_products', 'variants', 'updated_products' ];
		fields.forEach( function ( f ) {
			keys.push( f + '_updated' );
		} );
		keys = keys.concat( [ 'unchanged', 'unmatched', 'skipped', 'errors' ] );

		keys.forEach( function ( key ) {
			if ( key === 'skipped' && ! stats.skipped ) {
				return;
			}
			var value = stats[ key ] || 0;
			var tone = key === 'errors' && value ? ' is-bad' : key === 'unmatched' && value ? ' is-warn' : key.indexOf( 'updated' ) !== -1 && value ? ' is-good' : '';
			tiles.appendChild(
				el( 'div', { className: 'ajsb-tile' + tone }, [
					el( 'span', { className: 'ajsb-tile-value', text: num( value ) } ),
					el( 'span', { className: 'ajsb-tile-label', text: t.stats[ key ] } ),
				] )
			);
		} );
		els.report.appendChild( tiles );

		renderLog( report );
	}

	function renderLog( report ) {
		var log = report.log || [];
		var counts = { all: log.length };
		log.forEach( function ( e ) {
			counts[ e.status ] = ( counts[ e.status ] || 0 ) + 1;
		} );

		var wrap = el( 'div', { className: 'ajsb-log' } );

		var bar = el( 'div', { className: 'ajsb-filters', role: 'group' } );
		[ 'all', 'updated', 'unmatched', 'error', 'skipped', 'unchanged' ].forEach( function ( key ) {
			if ( key !== 'all' && ! counts[ key ] ) {
				return;
			}
			var btn = el( 'button', {
				type: 'button',
				className: 'button' + ( filter === key ? ' is-active' : '' ),
				'aria-pressed': filter === key ? 'true' : 'false',
				text: t.filters[ key ] + ' (' + num( counts[ key ] || 0 ) + ')',
			} );
			btn.addEventListener( 'click', function () {
				filter = key;
				shown = PAGE;
				renderReport( report );
			} );
			bar.appendChild( btn );
		} );
		wrap.appendChild( bar );

		var rows = filter === 'all' ? log : log.filter( function ( e ) {
			return e.status === filter;
		} );

		if ( ! rows.length ) {
			wrap.appendChild( el( 'p', { className: 'ajsb-empty', text: t.noEntries } ) );
			els.report.appendChild( wrap );
			return;
		}

		var c = t.cols;
		var thead = el( 'thead', {}, [
			el( 'tr', {}, [ c.status, c.shopify, c.sku, c.wc, c.method, c.changes, c.message ].map( function ( h ) {
				return el( 'th', { scope: 'col', text: h } );
			} ) ),
		] );
		var tbody = el( 'tbody' );

		rows.slice( 0, shown ).forEach( function ( e ) {
			var wc = e.wc_id
				? el( 'a', { href: e.wc_edit, target: '_blank', rel: 'noopener', text: e.wc_name + ' #' + e.wc_id } )
				: el( 'span', { className: 'ajsb-muted', text: '—' } );

			tbody.appendChild(
				el( 'tr', { className: 'is-' + e.status }, [
					el( 'td', {}, [ el( 'span', { className: 'ajsb-pill ajsb-pill-' + e.status, text: t.filters[ e.status ] || e.status } ) ] ),
					el( 'td', {}, [
						el( 'span', { text: e.product || '—' } ),
						e.variant ? el( 'span', { className: 'ajsb-sub', text: e.variant } ) : null,
					] ),
					el( 'td', { className: 'ajsb-code', text: e.sku || '—' } ),
					el( 'td', {}, [ wc ] ),
					el( 'td', { text: e.method || '—' } ),
					el(
						'td',
						{ className: 'ajsb-changes' },
						e.changes && e.changes.length
							? e.changes.map( function ( ch ) {
								return el( 'span', { className: 'ajsb-change', text: ch } );
							} )
							: [ el( 'span', { className: 'ajsb-muted', text: '—' } ) ]
					),
					el( 'td', { className: 'ajsb-msg', text: e.message } ),
				] )
			);
		} );

		wrap.appendChild( el( 'div', { className: 'ajsb-table-wrap' }, [ el( 'table', { className: 'widefat striped ajsb-table' }, [ thead, tbody ] ) ] ) );

		if ( rows.length > shown ) {
			var more = el( 'button', { type: 'button', className: 'button ajsb-more', text: fmt( t.showMore, num( Math.min( PAGE, rows.length - shown ) ) ) } );
			more.addEventListener( 'click', function () {
				shown += PAGE;
				renderReport( report );
			} );
			wrap.appendChild( more );
		}

		if ( report.log_truncated ) {
			wrap.appendChild( el( 'p', { className: 'ajsb-muted', text: t.truncated } ) );
		}

		els.report.appendChild( wrap );
	}

	renderReport( data.report );
} )();
