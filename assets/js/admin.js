( function () {
	'use strict';

	var d = document;
	var modal = d.getElementById( 'wpcl-modal' );
	var openBtn = d.getElementById( 'wpcl-open-export' );
	var thr = d.getElementById( 'wpcl-threshold' );
	var status = d.getElementById( 'wpcl-threshold-status' );
	var form = d.getElementById( 'wpcl-export-form' );
	var progress = d.getElementById( 'wpcl-progress' );
	var ringFg = d.getElementById( 'wpcl-ring-fg' );
	var ringNum = d.getElementById( 'wpcl-ring-num' );
	var ringEta = d.getElementById( 'wpcl-ring-eta' );
	var pTitle = d.getElementById( 'wpcl-progress-title' );
	var pSub = d.getElementById( 'wpcl-progress-sub' );
	var pError = d.getElementById( 'wpcl-progress-error' );
	var pCurrent = d.getElementById( 'wpcl-progress-current' );
	var sortSel = d.getElementById( 'wpcl-sort' );
	var tableWarn = d.getElementById( 'wpcl-table-warn' );
	var tableWarnText = d.getElementById( 'wpcl-table-warn-text' );
	var confirmModal = d.getElementById( 'wpcl-confirm' );
	var countsEl = d.getElementById( 'wpcl-counts' );
	var confirmNote = d.getElementById( 'wpcl-confirm-note' );
	var donePanel = d.getElementById( 'wpcl-done' );
	var donePath = d.getElementById( 'wpcl-done-path' );
	var doneCopy = d.getElementById( 'wpcl-done-copy' );
	var downloadBtn = d.getElementById( 'wpcl-download-btn' );
	var removeAfter = d.getElementById( 'wpcl-remove-after' );
	var doneClose = d.getElementById( 'wpcl-done-close' );
	var doneUrl = '';

	var CIRC = 2 * Math.PI * 54;
	var filesLoaded = false;
	var exporting = false;
	var job = null;
	var secret = null;
	var polling = false;
	var pollTimer = null;
	var samples = [];
	var lastProg = -1;
	var lastChangeAt = 0;
	var freezeChoice = d.getElementById( 'wpcl-freeze-choice' );
	var modeChoice = d.getElementById( 'wpcl-mode-choice' );
	var chosenFreeze = false;
	var chosenBackground = false;
	var logPos = 0;
	var itemQueue = [];
	var currentItem = '';
	var itemTimer = null;
	var tickerOn = false;
	var totalFiles = 0;
	var startedAt = 0;
	var pendingTable = null;
	var timer;

	if ( ringFg ) {
		ringFg.style.strokeDasharray = CIRC;
		ringFg.style.strokeDashoffset = CIRC;
	}

	function all( sel ) {
		return Array.prototype.slice.call( d.querySelectorAll( sel ) );
	}

	function openModal() {
		if ( ! modal ) { return; }
		modal.hidden = false;
		d.body.classList.add( 'wpcl-modal-open' );
		if ( ! filesLoaded ) { filesLoaded = true; refreshFiles(); }
	}

	function closeModal() {
		if ( ! modal || exporting ) { return; }
		modal.hidden = true;
		d.body.classList.remove( 'wpcl-modal-open' );
	}

	if ( openBtn ) { openBtn.addEventListener( 'click', openModal ); }

	d.addEventListener( 'click', function ( e ) {
		if ( e.target.closest( '#wpcl-close' ) || ( e.target.dataset && e.target.dataset.close ) ) { closeModal(); }
	} );

	d.addEventListener( 'keydown', function ( e ) {
		if ( 'Escape' !== e.key ) { return; }
		if ( ( confirmModal && ! confirmModal.hidden ) || ( freezeChoice && ! freezeChoice.hidden ) || ( modeChoice && ! modeChoice.hidden ) ) { hideAllSteps(); return; }
		if ( tableWarn && ! tableWarn.hidden ) { closeTableWarn(); return; }
		if ( modal && ! modal.hidden ) { closeModal(); }
	} );

	// -- accordion + group collapse -----------------------------------------

	d.addEventListener( 'click', function ( e ) {
		var head = e.target.closest( '.wpcl-acc-head' );
		if ( head ) { toggleAcc( head.parentNode ); return; }
		var gt = e.target.closest( '.wpcl-group-toggle' );
		if ( gt ) { toggleGroup( gt ); }
	} );

	function toggleAcc( section ) {
		var open = section.classList.contains( 'is-open' );
		all( '.wpcl-acc' ).forEach( function ( s ) { setAcc( s, false ); } );
		setAcc( section, ! open );
	}

	function setAcc( section, open ) {
		section.classList.toggle( 'is-open', open );
		var head = section.querySelector( '.wpcl-acc-head' );
		if ( head ) { head.setAttribute( 'aria-expanded', open ? 'true' : 'false' ); }
	}

	function toggleGroup( btn ) {
		var group = btn.closest( '.wpcl-group' );
		if ( ! group ) { return; }
		var body = group.querySelector( '.wpcl-group-body' );
		var open = 'true' === btn.getAttribute( 'aria-expanded' );
		btn.setAttribute( 'aria-expanded', open ? 'false' : 'true' );
		group.classList.toggle( 'is-open', ! open );
		if ( body ) { body.hidden = open; }
	}

	// -- selection wiring ----------------------------------------------------

	d.addEventListener( 'change', function ( e ) {
		var t = e.target;
		if ( ! t.classList ) { return; }
		if ( t.classList.contains( 'wpcl-check-all' ) ) { onCheckAll( t ); }
		else if ( t.classList.contains( 'wpcl-group-check' ) ) { onGroupCheck( t ); }
		else if ( t.classList.contains( 'wpcl-plugin-check' ) ) { setPluginTables( t.dataset.slug, t.checked ); }
		else if ( t.classList.contains( 'wpcl-table-check' ) ) { onTableCheck( t ); }
		else if ( t.classList.contains( 'wpcl-data-check' ) ) { onDataCheck( t ); }
	} );

	function onCheckAll( master ) {
		var t = master.dataset.target;
		var sel = 'plugins' === t ? '.wpcl-plugin-check' : 'themes' === t ? '.wpcl-theme-check' : '.wpcl-file-check';
		all( sel ).forEach( function ( cb ) { cb.checked = master.checked; } );
		if ( 'plugins' === t ) {
			all( '.wpcl-plugin-check' ).forEach( function ( cb ) { setPluginTables( cb.dataset.slug, cb.checked ); } );
		}
	}

	function onGroupCheck( master ) {
		tablesInGroup( master.dataset.group ).forEach( function ( cb ) { cb.checked = master.checked; applyStructureState( cb ); } );
		master.indeterminate = false;
	}

	function onTableCheck( cb ) {
		applyStructureState( cb );
		updateGroupHeads();
		if ( ! cb.checked && 'plugin' === cb.dataset.ownerType && pluginCheckbox( cb.dataset.ownerSlug ) ) { openTableWarn( cb ); }
	}

	function onDataCheck( cb ) {
		updateNote( cb.closest( 'tr' ) );
	}

	function applyStructureState( cb ) {
		var tr = cb.closest( 'tr' );
		if ( ! tr ) { return; }
		var data = tr.querySelector( '.wpcl-data-check' );
		if ( data ) {
			if ( cb.checked ) { data.disabled = false; data.checked = true; }
			else { data.checked = false; data.disabled = true; }
		}
		updateNote( tr );
	}

	function updateNote( tr ) {
		if ( ! tr ) { return; }
		var data = tr.querySelector( '.wpcl-data-check' );
		var note = tr.querySelector( '.wpcl-structonly' );
		if ( note ) { note.hidden = ! ( data && ! data.disabled && ! data.checked ); }
	}

	function tablesInGroup( g ) {
		return all( '.wpcl-table-check' ).filter( function ( cb ) { return cb.dataset.group === g; } );
	}

	function tablesForPlugin( slug ) {
		return all( '.wpcl-table-check' ).filter( function ( cb ) { return 'plugin' === cb.dataset.ownerType && cb.dataset.ownerSlug === slug; } );
	}

	function pluginCheckbox( slug ) {
		return all( '.wpcl-plugin-check' ).filter( function ( cb ) { return cb.dataset.slug === slug; } )[ 0 ];
	}

	function setPluginTables( slug, checked ) {
		tablesForPlugin( slug ).forEach( function ( cb ) { cb.checked = checked; applyStructureState( cb ); } );
		updateGroupHeads();
	}

	function updateGroupHeads() {
		all( '.wpcl-group-check' ).forEach( function ( master ) {
			var kids = tablesInGroup( master.dataset.group );
			var on = kids.filter( function ( c ) { return c.checked; } ).length;
			master.checked = kids.length > 0 && on === kids.length;
			master.indeterminate = on > 0 && on < kids.length;
		} );
	}

	function openTableWarn( cb ) {
		pendingTable = cb;
		if ( tableWarnText ) {
			tableWarnText.textContent = 'Deselecting “' + cb.value + '” may break ' + ( cb.dataset.ownerName || 'its plugin' ) + ' on the imported site. What would you like to do?';
		}
		if ( tableWarn ) { tableWarn.hidden = false; }
	}

	function closeTableWarn() {
		if ( tableWarn ) { tableWarn.hidden = true; }
		pendingTable = null;
	}

	function handleTableChoice( choice ) {
		var cb = pendingTable;
		if ( cb ) {
			var slug = cb.dataset.ownerSlug;
			var pc = pluginCheckbox( slug );
			if ( 'drop-keep-data' === choice ) {
				if ( pc ) { pc.checked = false; }
				setPluginTables( slug, true );
			} else if ( 'drop-all' === choice ) {
				if ( pc ) { pc.checked = false; }
				setPluginTables( slug, false );
			}
			updateGroupHeads();
		}
		closeTableWarn();
	}

	if ( sortSel ) { sortSel.addEventListener( 'change', sortTables ); }

	function sortTables() {
		var mode = sortSel.value;
		var container = d.getElementById( 'wpcl-tables-list' );
		if ( container ) {
			var groups = Array.prototype.slice.call( container.querySelectorAll( '.wpcl-group' ) );
			groups.sort( function ( a, b ) {
				if ( 'name' === mode ) { return ( a.getAttribute( 'data-name' ) || '' ).localeCompare( b.getAttribute( 'data-name' ) || '' ); }
				return ( parseInt( b.getAttribute( 'data-rows' ), 10 ) || 0 ) - ( parseInt( a.getAttribute( 'data-rows' ), 10 ) || 0 );
			} );
			groups.forEach( function ( g ) { container.appendChild( g ); } );
		}
		all( '#wpcl-tables-list .wpcl-group table tbody' ).forEach( function ( tb ) {
			var rows = Array.prototype.slice.call( tb.querySelectorAll( 'tr' ) );
			rows.sort( function ( a, b ) {
				if ( 'name' === mode ) { return tname( a ).localeCompare( tname( b ) ); }
				return ( parseInt( b.getAttribute( 'data-rows' ), 10 ) || 0 ) - ( parseInt( a.getAttribute( 'data-rows' ), 10 ) || 0 );
			} );
			rows.forEach( function ( r ) { tb.appendChild( r ); } );
		} );
	}

	function tname( row ) {
		var c = row.querySelector( '.wpcl-tname' );
		return c ? c.textContent : '';
	}

	// -- threshold refresh ---------------------------------------------------

	if ( thr ) {
		thr.addEventListener( 'input', function () {
			clearTimeout( timer );
			timer = setTimeout( refreshFiles, 450 );
		} );
		thr.addEventListener( 'keydown', function ( e ) {
			if ( 'Enter' === e.key ) { e.preventDefault(); refreshFiles(); }
		} );
	}

	function refreshFiles() {
		if ( ! thr ) { return; }
		var val = parseInt( thr.value, 10 );
		if ( ! val || val < 1 ) { return; }
		var list = d.getElementById( 'wpcl-files-list' );
		if ( status ) { status.textContent = 'Updating…'; }

		post( { action: 'wpcl_refresh_files', nonce: wpclData.nonce, threshold: val } )
			.then( function ( res ) {
				if ( res && res.success && list ) { list.innerHTML = res.data.html; if ( 'number' === typeof res.data.total_files ) { totalFiles = res.data.total_files; } }
				if ( status ) { status.textContent = ''; }
			} )
			.catch( function () { if ( status ) { status.textContent = ''; } } );
	}

	// -- export flow ---------------------------------------------------------

	if ( form ) {
		form.addEventListener( 'submit', function ( e ) {
			e.preventDefault();
			maybeExport();
		} );
	}

	function maybeExport() {
		showConfirm();
	}

	function hideAllSteps() {
		[ confirmModal, freezeChoice, modeChoice ].forEach( function ( m ) { if ( m ) { m.hidden = true; } } );
	}

	function showConfirm() {
		renderCounts();
		hideAllSteps();
		if ( confirmModal ) { confirmModal.hidden = false; }
	}

	function showFreeze() {
		hideAllSteps();
		if ( freezeChoice ) { freezeChoice.hidden = false; }
	}

	function showMode() {
		hideAllSteps();
		if ( modeChoice ) { modeChoice.hidden = false; }
	}

	function renderCounts() {
		var tables = all( '.wpcl-table-check' );
		var tIn = tables.filter( function ( cb ) { return cb.checked; } ).length;
		var tOut = tables.length - tIn;
		var so = tables.filter( function ( cb ) {
			if ( ! cb.checked ) { return false; }
			var tr = cb.closest( 'tr' );
			var dc = tr ? tr.querySelector( '.wpcl-data-check' ) : null;
			return dc && ! dc.checked;
		} ).length;
		var skipLarge = all( '.wpcl-file-check' ).filter( function ( cb ) { return ! cb.checked; } ).length;
		var fileCount = Math.max( 0, totalFiles - skipLarge );
		var plugins = all( '.wpcl-plugin-check' );
		var pIn = plugins.filter( function ( cb ) { return cb.checked; } ).length;
		var themes = all( '.wpcl-theme-check' );
		var thIn = themes.filter( function ( cb ) { return cb.checked; } ).length;
		var tblNotes = [];
		if ( so ) { tblNotes.push( so + ' structure-only' ); }
		if ( tOut ) { tblNotes.push( 'skipping ' + tOut ); }
		var fileNote = skipLarge ? ( 'skipping ' + skipLarge + ' large file' + ( skipLarge > 1 ? 's' : '' ) ) : '';
		var rows = countRow( 'Database tables', fmtCount( tIn, tblNotes.join( ', ' ) ) );
		rows += countRow( 'Files', totalFiles > 0 ? fmtCount( fileCount, fileNote ) : '…' );
		rows += countRow( 'Plugins', fmtCount( pIn, ( plugins.length - pIn ) ? ( 'skipping ' + ( plugins.length - pIn ) ) : '' ) );
		rows += countRow( 'Themes', fmtCount( thIn, ( themes.length - thIn ) ? ( 'skipping ' + ( themes.length - thIn ) ) : '' ) );
		if ( countsEl ) { countsEl.innerHTML = rows; }
		var big = collectBig();
		var n = big.tables.length + big.files.length;
		if ( confirmNote ) {
			if ( n ) { confirmNote.hidden = false; confirmNote.textContent = 'Includes ' + n + ' large item' + ( n > 1 ? 's' : '' ) + ' that may make the export slower.'; }
			else { confirmNote.hidden = true; confirmNote.textContent = ''; }
		}
	}

	function fmtCount( n, note ) {
		var s = Number( n ).toLocaleString();
		if ( note ) { s += ' (' + note + ')'; }
		return s;
	}

	function countRow( label, val ) {
		return '<div class="wpcl-count-row"><span>' + escapeHtml( label ) + '</span><strong>' + escapeHtml( String( val ) ) + '</strong></div>';
	}

	function readSelected( id ) {
		var sel = d.querySelector( '#' + id + ' .wpcl-choice.is-selected' );
		return sel ? ( '1' === sel.getAttribute( 'data-val' ) ) : false;
	}

	function setRunNote( bg ) {
		if ( ! pSub ) { return; }
		pSub.textContent = bg ? 'You can close this tab — the export continues on the server. Come back here to download it.' : 'Keep this tab open until the export completes.';
	}

	function collectBig() {
		var thrBytes = ( parseInt( thr && thr.value, 10 ) || 10 ) * 1024 * 1024;
		var fileLimit = thrBytes * 10;
		var tables = all( '.wpcl-table-check' ).filter( function ( cb ) {
			var tr = cb.closest( 'tr' );
			var data = tr ? tr.querySelector( '.wpcl-data-check' ) : null;
			return cb.checked && data && data.checked && rowsOf( cb ) > 500000;
		} ).map( function ( cb ) {
			return { label: cb.value, val: rowsOf( cb ), disp: rowsOf( cb ).toLocaleString() + ' rows' };
		} );
		var files = all( '.wpcl-file-check' ).filter( function ( cb ) {
			return cb.checked && bytesOf( cb ) >= fileLimit;
		} ).map( function ( cb ) {
			var tr = cb.closest( 'tr' );
			return { label: tr.getAttribute( 'data-label' ) || cb.value, val: bytesOf( cb ), disp: tr.getAttribute( 'data-size' ) || '' };
		} );
		tables.sort( function ( a, b ) { return b.val - a.val; } );
		files.sort( function ( a, b ) { return b.val - a.val; } );
		return { tables: tables, files: files };
	}

	function rowsOf( cb ) {
		var tr = cb.closest( 'tr' );
		return tr ? ( parseInt( tr.getAttribute( 'data-rows' ), 10 ) || 0 ) : 0;
	}

	function bytesOf( cb ) {
		var tr = cb.closest( 'tr' );
		return tr ? ( parseInt( tr.getAttribute( 'data-bytes' ), 10 ) || 0 ) : 0;
	}

	d.addEventListener( 'click', function ( e ) {
		var choice = e.target.closest( '.wpcl-choices .wpcl-choice' );
		if ( choice && ! choice.disabled ) {
			var group = choice.parentNode;
			Array.prototype.forEach.call( group.querySelectorAll( '.wpcl-choice' ), function ( b ) { b.classList.remove( 'is-selected' ); } );
			choice.classList.add( 'is-selected' );
			var box = choice.closest( '.wpcl-sub-box' );
			var primary = box ? box.querySelector( '.wpcl-sub-actions .button-primary' ) : null;
			if ( primary ) { primary.disabled = false; }
			return;
		}
		var nav = e.target.closest( '.wpcl-sub [data-nav]' );
		if ( nav ) {
			var act = nav.getAttribute( 'data-nav' );
			if ( 'confirm-back' === act ) { hideAllSteps(); }
			else if ( 'confirm-next' === act ) { showFreeze(); }
			else if ( 'freeze-back' === act ) { showConfirm(); }
			else if ( 'freeze-next' === act ) { chosenFreeze = readSelected( 'wpcl-freeze-choice' ); showMode(); }
			else if ( 'mode-back' === act ) { showFreeze(); }
			else if ( 'mode-start' === act ) { chosenBackground = readSelected( 'wpcl-mode-choice' ); hideAllSteps(); startExport(); }
			return;
		}
		var tw = e.target.closest( '#wpcl-table-warn [data-choice]' );
		if ( tw ) { handleTableChoice( tw.getAttribute( 'data-choice' ) ); }
	} );

	function startExport() {
		if ( exporting ) { return; }
		exporting = true;
		enterProgressView( true );
		setProgress( 0 );

		var fd = new FormData( form );
		fd.append( 'action', 'wpcl_export_start' );
		fd.append( 'nonce', wpclData.nonce );
		fd.append( 'freeze', chosenFreeze ? 1 : 0 );
		fd.append( 'background', chosenBackground ? 1 : 0 );
		var coreBox = d.getElementById( 'wpcl-include-core' );
		fd.append( 'include_core', ( coreBox && coreBox.checked ) ? 1 : 0 );
		all( '.wpcl-plugin-check' ).forEach( function ( cb ) { if ( ! cb.checked ) { fd.append( 'excluded_plugins[]', cb.value ); } } );
		all( '.wpcl-theme-check' ).forEach( function ( cb ) { if ( ! cb.checked ) { fd.append( 'excluded_themes[]', cb.value ); } } );

		setRunNote( chosenBackground );

		fetch( wpclData.ajaxurl, { method: 'POST', credentials: 'same-origin', body: fd } )
			.then( toJson )
			.then( function ( res ) {
				if ( ! res || ! res.success ) { return failExport( res ); }
				job = res.data.job;
				secret = res.data.secret;
				if ( chosenBackground ) {
					beginPoll( res.data.progress || 0 );
				} else {
					window.addEventListener( 'beforeunload', beforeUnload );
					setProgress( res.data.progress || 0 );
					driveStep();
				}
			} )
			.catch( function () { failExport(); } );
	}

	function enterProgressView( fresh ) {
		if ( fresh ) { startedAt = Date.now(); samples = []; lastProg = -1; lastChangeAt = Date.now(); logPos = 0; itemQueue = []; currentItem = ''; stopTicker(); }
		if ( pError ) { pError.hidden = true; pError.textContent = ''; }
		if ( pCurrent ) { pCurrent.textContent = ''; }
		if ( ringEta ) { ringEta.textContent = ''; }
		if ( donePanel ) { donePanel.hidden = true; }
		if ( form ) { form.hidden = true; }
		if ( progress ) { progress.hidden = false; }
		if ( modal ) { modal.classList.add( 'wpcl-busy' ); }
	}

	function beginPoll( pct ) {
		exporting = true;
		startedAt = startedAt || Date.now();
		lastProg = pct;
		lastChangeAt = Date.now();
		setProgress( pct );
		polling = true;
		scheduleNextPoll( 400 );
	}

	function scheduleNextPoll( delay ) {
		if ( ! polling ) { return; }
		clearTimeout( pollTimer );
		pollTimer = setTimeout( pollStatus, delay || 10000 );
	}

	function pollStatus() {
		if ( ! polling ) { return; }
		post( { action: 'wpcl_export_status', nonce: wpclData.nonce, job: job, logpos: logPos } )
			.then( function ( res ) {
				if ( ! res || ! res.success || ! res.data || ! res.data.exists ) { return failExport( res || { data: { message: 'The export session was lost.' } } ); }
				var da = res.data;
				if ( da.error ) { return failExport( { data: { message: da.error } } ); }
				setProgress( da.progress );
				updateEta( da.progress );
				feedItems( da );
				if ( da.done ) { return completeExport( da.download_url, da.path ); }
				maybeNudge( da.progress );
				scheduleNextPoll();
			} )
			.catch( function () { scheduleNextPoll( 5000 ); } );
	}

	function maybeNudge( pct ) {
		if ( pct !== lastProg ) { lastProg = pct; lastChangeAt = Date.now(); return; }
		if ( Date.now() - lastChangeAt > 8000 ) {
			lastChangeAt = Date.now();
			post( { action: 'wpcl_export_run', job: job, secret: secret } ).catch( function () {} );
		}
	}

	function driveStep() {
		post( { action: 'wpcl_export_run', job: job, secret: secret, logpos: logPos } )
			.then( function ( res ) {
				if ( ! res || ! res.ok ) { return failExport( { data: { message: ( res && res.message ) || 'The export failed. Please try again.' } } ); }
				if ( res.busy ) { setTimeout( driveStep, 800 ); return; }
				setProgress( res.progress );
				updateEta( res.progress );
				feedItems( res );
				if ( res.done ) { completeExport( res.download_url, res.path ); } else { driveStep(); }
			} )
			.catch( function () { failExport(); } );
	}

	function refreshExports() {
		post( { action: 'wpcl_list_exports', nonce: wpclData.nonce } )
			.then( function ( res ) {
				if ( res && res.success && res.data && res.data.html ) {
					var el = d.getElementById( 'wpcl-exports' );
					if ( el ) { el.outerHTML = res.data.html; }
				}
			} )
			.catch( function () {} );
	}

	d.addEventListener( 'click', function ( e ) {
		var rz = e.target.closest( '.wpcl-exp-resume' );
		if ( rz ) {
			e.preventDefault();
			resumeExport( {
				job: rz.getAttribute( 'data-job' ),
				secret: rz.getAttribute( 'data-secret' ),
				background: '1' === rz.getAttribute( 'data-background' ),
				progress: parseInt( rz.getAttribute( 'data-progress' ), 10 ) || 0,
				done: false
			} );
			return;
		}
		var cx = e.target.closest( '.wpcl-exp-cancel' );
		if ( cx ) {
			e.preventDefault();
			if ( ! window.confirm( 'Cancel this in-progress export and delete its temporary files?' ) ) { return; }
			post( { action: 'wpcl_cancel_export', nonce: wpclData.nonce, job: cx.getAttribute( 'data-job' ) } ).then( refreshExports ).catch( refreshExports );
			return;
		}
		var dx = e.target.closest( '.wpcl-exp-delete' );
		if ( dx ) {
			e.preventDefault();
			if ( ! window.confirm( 'Delete this export file from the server?' ) ) { return; }
			post( { action: 'wpcl_delete_export', nonce: wpclData.nonce, name: dx.getAttribute( 'data-name' ) } ).then( refreshExports ).catch( refreshExports );
			return;
		}
	} );

	function completeExport( url, path ) {
		exporting = false;
		polling = false;
		clearTimeout( pollTimer );
		stopTicker();
		itemQueue = [];
		currentItem = '';
		window.removeEventListener( 'beforeunload', beforeUnload );
		if ( modal ) { modal.classList.remove( 'wpcl-busy' ); }
		setProgress( 100 );
		refreshExports();
		if ( ringEta ) { ringEta.textContent = ''; }
		if ( pCurrent ) { pCurrent.textContent = ''; }
		doneUrl = url || '';
		if ( progress ) { progress.hidden = true; }
		if ( form ) { form.hidden = true; }
		if ( donePath ) { donePath.textContent = path || ''; }
		if ( doneCopy ) { doneCopy.setAttribute( 'data-copy', path || '' ); }
		var pathWrap = donePanel ? donePanel.querySelector( '.wpcl-path-wrap' ) : null;
		if ( pathWrap ) { pathWrap.style.display = path ? '' : 'none'; }
		updateDownloadHref();
		if ( donePanel ) { donePanel.hidden = false; }
	}

	function updateDownloadHref() {
		if ( ! downloadBtn || ! doneUrl ) { return; }
		var rm = ( removeAfter && removeAfter.checked ) ? 1 : 0;
		downloadBtn.setAttribute( 'href', doneUrl + '&remove=' + rm );
	}

	function resetToForm() {
		if ( donePanel ) { donePanel.hidden = true; }
		if ( progress ) { progress.hidden = true; }
		if ( form ) { form.hidden = false; }
		if ( pTitle ) { pTitle.innerHTML = 'Exporting<span class="wpcl-dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span>'; }
	}

	if ( doneClose ) { doneClose.addEventListener( 'click', function () { resetToForm(); closeModal(); } ); }
	if ( removeAfter ) { removeAfter.addEventListener( 'change', updateDownloadHref ); }
	if ( downloadBtn ) { downloadBtn.addEventListener( 'click', updateDownloadHref ); }

	function failExport( res ) {
		exporting = false;
		polling = false;
		clearTimeout( pollTimer );
		stopTicker();
		window.removeEventListener( 'beforeunload', beforeUnload );
		if ( modal ) { modal.classList.remove( 'wpcl-busy' ); }
		if ( ringEta ) { ringEta.textContent = ''; }
		if ( pCurrent ) { pCurrent.textContent = ''; }
		refreshExports();
		var msg = ( res && res.data && res.data.message ) ? res.data.message : 'The export failed. Please try again.';
		if ( pError ) {
			pError.hidden = false;
			var links = ( job && secret ) ? ' <a href="#" id="wpcl-resume-fail">Resume</a> &middot; <a href="#" id="wpcl-retry">Start over</a>' : ' <a href="#" id="wpcl-retry">Start over</a>';
			pError.innerHTML = escapeHtml( msg ) + links;
		}
		var retry = d.getElementById( 'wpcl-retry' );
		if ( retry ) {
			retry.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				if ( progress ) { progress.hidden = true; }
				if ( form ) { form.hidden = false; }
			} );
		}
		var resumeFail = d.getElementById( 'wpcl-resume-fail' );
		if ( resumeFail ) {
			resumeFail.addEventListener( 'click', function ( e ) {
				e.preventDefault();
				resumeFailedExport();
			} );
		}
	}

	function resumeFailedExport() {
		if ( ! job || ! secret ) { return; }
		if ( pError ) { pError.hidden = true; pError.innerHTML = ''; }
		exporting = true;
		if ( form ) { form.hidden = true; }
		if ( donePanel ) { donePanel.hidden = true; }
		if ( progress ) { progress.hidden = false; }
		if ( modal ) { modal.classList.add( 'wpcl-busy' ); }
		if ( pTitle ) { pTitle.innerHTML = 'Exporting<span class="wpcl-dots" aria-hidden="true"><span>.</span><span>.</span><span>.</span></span>'; }
		var pct = ( lastProg > 0 ) ? lastProg : 0;
		if ( chosenBackground ) {
			setRunNote( true );
			post( { action: 'wpcl_export_run', job: job, secret: secret, logpos: logPos } )
				.then( function () { beginPoll( pct ); } )
				.catch( function () { beginPoll( pct ); } );
		} else {
			setRunNote( false );
			window.addEventListener( 'beforeunload', beforeUnload );
			driveStep();
		}
	}

	function setProgress( pct ) {
		pct = Math.max( 0, Math.min( 100, pct ) );
		if ( ringFg ) { ringFg.style.strokeDashoffset = CIRC * ( 1 - pct / 100 ); }
		if ( ringNum ) { ringNum.textContent = pct + '%'; }
	}

	function updateEta( pct ) {
		if ( ! ringEta ) { return; }
		samples.push( { t: Date.now(), p: pct } );
		if ( samples.length > 40 ) { samples.shift(); }
		if ( pct <= 1 || pct >= 100 ) { ringEta.textContent = ''; return; }
		var now = Date.now();
		var ref = samples[ 0 ];
		for ( var i = 0; i < samples.length; i++ ) { if ( now - samples[ i ].t <= 45000 ) { ref = samples[ i ]; break; } }
		var dt = now - ref.t;
		var dp = pct - ref.p;
		if ( dt < 5000 || dp <= 0 ) { ringEta.textContent = 'estimating…'; return; }
		var mins = Math.max( 1, Math.ceil( ( ( 100 - pct ) * dt / dp ) / 60000 ) );
		ringEta.textContent = '~' + mins + ' min left';
	}

	function fmtTime( ms ) {
		var s = Math.max( 1, Math.round( ms / 1000 ) );
		if ( s < 60 ) { return s + 's'; }
		var m = Math.floor( s / 60 );
		if ( m < 60 ) { return m + 'm ' + ( s % 60 ) + 's'; }
		return Math.floor( m / 60 ) + 'h ' + ( m % 60 ) + 'm';
	}

	function feedItems( data ) {
		if ( data && data.items && data.items.length ) { itemQueue = itemQueue.concat( data.items ); }
		currentItem = ( data && data.current ) ? data.current : '';
		if ( data && 'number' === typeof data.logpos ) { logPos = data.logpos; }
		startTicker();
	}

	function startTicker() {
		if ( tickerOn ) { return; }
		tickerOn = true;
		scheduleTick( 0 );
	}

	function stopTicker() {
		tickerOn = false;
		if ( itemTimer ) { clearTimeout( itemTimer ); itemTimer = null; }
	}

	function scheduleTick( delay ) {
		if ( ! tickerOn ) { return; }
		itemTimer = setTimeout( tick, delay );
	}

	function tick() {
		if ( ! tickerOn ) { return; }
		if ( ! pCurrent ) { scheduleTick( 300 ); return; }
		if ( ! itemQueue.length ) {
			if ( currentItem ) { pCurrent.textContent = formatItem( currentItem ); }
			scheduleTick( 300 );
			return;
		}
		var per = 1500 / itemQueue.length;
		var delay = Math.min( 500, Math.max( 60, per ) );
		var pop = ( per < 60 ) ? Math.ceil( 60 / per ) : 1;
		var item;
		for ( var i = 0; i < pop && itemQueue.length; i++ ) { item = itemQueue.shift(); }
		if ( item ) { pCurrent.textContent = formatItem( item ); }
		scheduleTick( delay );
	}

	function formatItem( s ) {
		if ( ! s ) { return ''; }
		var type = s.charAt( 0 );
		return ( 't' === type ? 'Database table — ' : 'File — ' ) + s.slice( 1 );
	}

	function beforeUnload( e ) {
		e.preventDefault();
		e.returnValue = 'An export is in progress. Leaving now will cancel it.';
		return e.returnValue;
	}

	// -- copy token ----------------------------------------------------------

	d.addEventListener( 'click', function ( e ) {
		var btn = e.target.closest( '.wpcl-copy' );
		if ( ! btn ) { return; }
		copy( btn.getAttribute( 'data-copy' ) || '', function () {
			var c = btn.parentNode ? btn.parentNode.querySelector( '.wpcl-copied' ) : null;
			if ( ! c ) { return; }
			c.textContent = 'Copied';
			setTimeout( function () { c.textContent = ''; }, 1500 );
		} );
	} );

	function copy( text, done ) {
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( done, function () { legacy( text, done ); } );
		} else {
			legacy( text, done );
		}
	}

	function legacy( text, done ) {
		var ta = d.createElement( 'textarea' );
		ta.value = text;
		ta.style.position = 'fixed';
		ta.style.opacity = '0';
		d.body.appendChild( ta );
		ta.focus();
		ta.select();
		try { d.execCommand( 'copy' ); done(); } catch ( err ) {}
		d.body.removeChild( ta );
	}

	function post( fields ) {
		var body = new URLSearchParams();
		Object.keys( fields ).forEach( function ( k ) { body.set( k, fields[ k ] ); } );
		return fetch( wpclData.ajaxurl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: body.toString()
		} ).then( toJson );
	}

	function toJson( r ) {
		return r.json().catch( function () { return { success: false, data: { message: 'The server returned an unreadable response.' } }; } );
	}

	function escapeHtml( s ) {
		return String( s ).replace( /[&<>"']/g, function ( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		} );
	}
	// -- resume an in-progress / ready export on page load -------------------

	( function initResume() {
		var ax = ( window.wpclData && wpclData.activeExport ) ? wpclData.activeExport : null;
		if ( ! ax || ! ax.job ) { return; }
		var banner = d.createElement( 'div' );
		banner.className = 'wpcl-banner';
		var wrap = d.querySelector( '.wpcl-wrap' );
		if ( wrap ) { wrap.insertBefore( banner, wrap.firstChild ); }
		if ( ax.done ) {
			banner.innerHTML = '<span>Your last export is ready to download.</span> <button type="button" class="button button-primary" id="wpcl-ready-btn">Show download</button>';
			var rb = banner.querySelector( '#wpcl-ready-btn' );
			if ( rb ) { rb.addEventListener( 'click', function () { resumeExport( ax ); } ); }
			return;
		}
		var msg = ax.background ? 'An export is running on the server (' + ( ax.progress || 0 ) + '%). You can leave this page and come back.' : 'An export was interrupted (' + ( ax.progress || 0 ) + '%).';
		var label = ax.background ? 'Show progress' : 'Resume export';
		banner.innerHTML = '<span>' + msg + '</span> <button type="button" class="button" id="wpcl-resume-btn">' + label + '</button>';
		var btn = banner.querySelector( '#wpcl-resume-btn' );
		if ( btn ) { btn.addEventListener( 'click', function () { resumeExport( ax ); } ); }
	}() );

	function resumeExport( ax ) {
		job = ax.job;
		secret = ax.secret;
		exporting = true;
		openModal();
		enterProgressView( true );
		if ( ax.done ) { completeExport( ax.download_url, ax.path ); return; }
		if ( ax.background ) {
			setRunNote( true );
			beginPoll( ax.progress || 0 );
		} else {
			setRunNote( false );
			window.addEventListener( 'beforeunload', beforeUnload );
			setProgress( ax.progress || 0 );
			driveStep();
		}
	}

}() );
