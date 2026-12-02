/* DailyDine food editor: tabs, repeatable rows, pickers, images, save. No dependencies besides wp.media. */
( function () {
	'use strict';
	var root = document.querySelector( '.dd-ed[data-food]' );
	if ( ! root || ! window.ddEd ) {
		return;
	}
	var D = window.ddEd;
	var dirty = false;
	var seq = 0;
	function $( sel, el ) { return ( el || root ).querySelector( sel ); }
	function $$( sel, el ) { return Array.prototype.slice.call( ( el || root ).querySelectorAll( sel ) ); }
	function markDirty() { dirty = true; msg( 'Unsaved changes', 'is-dirty' ); }
	function msg( text, cls ) {
		var m = $( '.dd-bar-msg' );
		m.className = 'dd-bar-msg ' + ( cls || '' );
		m.innerHTML = '';
		if ( typeof text === 'string' ) { m.textContent = text; } else { m.appendChild( text ); }
	}

	/* ---------------------------------------------------------------- tabs */
	function showTab( id ) {
		if ( ! $( '[data-panel="' + id + '"]' ) ) { id = 'overview'; }
		$$( '.dd-tabs a' ).forEach( function ( a ) { a.classList.toggle( 'is-active', a.dataset.tab === id ); } );
		$$( '.dd-panel' ).forEach( function ( p ) { p.hidden = p.dataset.panel !== id; } );
		try { history.replaceState( null, '', '#' + id ); } catch ( e ) {}
	}
	$$( '.dd-tabs a' ).forEach( function ( a ) {
		a.addEventListener( 'click', function ( e ) { e.preventDefault(); showTab( a.dataset.tab ); } );
	} );
	showTab( ( location.hash || '#overview' ).slice( 1 ) );

	/* ---------------------------------------------------------------- pickers (sources, topics, foods…) */
	/* writer's numbers: S9 -> SRC-000040, read live from the Sources tab */
	function smap() {
		var m = {};
		$$( '.dd-smap-row' ).forEach( function ( r ) {
			var n = $( '.dd-smap-n', r ).value.trim().toUpperCase();
			var s = $( '.dd-smap-src', r ).value.split( '|' )[ 0 ];
			if ( n && s ) { m[ n ] = s; }
		} );
		return m;
	}
	function sNumFor( src ) {
		var m = smap();
		for ( var k in m ) { if ( m[ k ] === src ) { return k; } }
		return '';
	}
	function labelFor( list, v ) {
		var items = D.lists[ list ] || [];
		for ( var i = 0; i < items.length; i++ ) { if ( items[ i ].v === v ) { return items[ i ].l; } }
		return v;
	}
	function renderChips( pk ) {
		var hidden = $( 'input[type=hidden]', pk );
		var chips = $( '.dd-chips', pk );
		pk.classList.toggle( 'has-value', !! $( 'input[type=hidden]', pk ).value.trim() );
		var list = pk.dataset.picker;
		chips.innerHTML = '';
		hidden.value.split( '|' ).map( function ( s ) { return s.trim(); } ).filter( Boolean ).forEach( function ( v ) {
			var c = document.createElement( 'span' );
			c.className = 'dd-chip';
			c.title = labelFor( list, v );
			var t = document.createElement( 'span' );
			var sn = list === 'sources' && ! pk.classList.contains( 'dd-picker--single' ) ? sNumFor( v ) : '';
			t.textContent = list === 'sources' ? ( sn ? sn + ' · ' : '' ) + v + ' · ' + labelFor( list, v ).slice( 0, 60 ) : labelFor( list, v );
			var x = document.createElement( 'button' );
			x.type = 'button'; x.textContent = '×'; x.setAttribute( 'aria-label', 'Remove ' + v );
			x.addEventListener( 'click', function () { setVals( pk, vals( pk ).filter( function ( y ) { return y !== v; } ) ); } );
			c.appendChild( t ); c.appendChild( x ); chips.appendChild( c );
		} );
	}
	function vals( pk ) { return $( 'input[type=hidden]', pk ).value.split( '|' ).map( function ( s ) { return s.trim(); } ).filter( Boolean ); }
	function setVals( pk, arr ) {
		var seen = {};
		$( 'input[type=hidden]', pk ).value = arr.filter( function ( v ) { if ( seen[ v ] ) { return false; } seen[ v ] = 1; return true; } ).join( '|' );
		renderChips( pk ); markDirty();
	}
	function pickerAdd( pk, raw ) {
		var list = pk.dataset.picker;
		raw = raw.trim();
		if ( ! raw ) { return; }
		// Several at once, as written in the writer's document: "S10, S11" or "SRC-000001 | SRC-000004".
		if ( list === 'sources' && /^\s*(S\d+|SRC-\d{6})(\s*[,;|\s]\s*(S\d+|SRC-\d{6}))+\s*$/i.test( raw ) ) {
			raw.split( /[,;|\s]+/ ).filter( Boolean ).forEach( function ( t ) { pickerAdd( pk, t ); } );
			return;
		}
		var m = raw.match( /\[([^\]]+)\]\s*$/ );
		var v = m ? m[ 1 ] : raw;
		if ( list === 'sources' ) {
			var up = v.toUpperCase();
			if ( /^S\d+$/.test( up ) && ! pk.classList.contains( 'dd-picker--single' ) ) {
				var mm = smap();
				if ( ! mm[ up ] ) { flash( pk, up + ' is not paired with a source yet. Add it under Writer\'s source numbers on the Sources tab.' ); return; }
				up = mm[ up ];
			}
			var ok = ( D.lists.sources || [] ).some( function ( s ) { return s.v === up; } );
			if ( ! ok ) { flash( pk, 'Choose a source from the list, or click New source.' ); return; }
			v = up;
		} else if ( list === 'foods' ) {
			if ( ! ( D.lists.foods || [] ).some( function ( s ) { return s.v === v; } ) ) { flash( pk, 'Choose a food from the list.' ); return; }
		} else {
			v = v.toLowerCase().replace( /[^a-z0-9_-]+/g, '-' ).replace( /^-|-$/g, '' );
		}
		if ( pk.classList.contains( 'dd-picker--single' ) ) { setVals( pk, [ v ] ); refreshChips(); return; }
		setVals( pk, vals( pk ).concat( [ v ] ) );
	}
	function refreshChips() { $$( '.dd-picker[data-picker="sources"]' ).forEach( function ( p ) { if ( p.dataset.ready ) { renderChips( p ); } } ); }
	function flash( el, text ) {
		var p = el.closest( '.dd-field' );
		var n = p && $( '.dd-note', p );
		if ( n ) { n.dataset.old = n.dataset.old || n.innerHTML; n.innerHTML = '<b class="dd-err-text"></b>'; n.firstChild.textContent = text; setTimeout( function () { n.innerHTML = n.dataset.old; }, 3000 ); }
	}
	function initPicker( pk ) {
		if ( pk.dataset.ready ) { return; }
		pk.dataset.ready = '1';
		renderChips( pk );
		var q = $( '.dd-picker-q', pk );
		q.addEventListener( 'change', function () { if ( /\[[^\]]+\]\s*$/.test( q.value ) ) { pickerAdd( pk, q.value ); q.value = ''; } } );
		q.addEventListener( 'keydown', function ( e ) { if ( e.key === 'Enter' ) { e.preventDefault(); pickerAdd( pk, q.value ); q.value = ''; } } );
		q.addEventListener( 'blur', function () { if ( /^\s*(S\d+|SRC-\d{6})([\s,;|]+(S\d+|SRC-\d{6}))*\s*$/i.test( q.value ) ) { pickerAdd( pk, q.value ); q.value = ''; } } );
		var nb = $( '.dd-new-source', pk );
		if ( nb ) { nb.addEventListener( 'click', function () { openSourceDialog( pk ); } ); }
	}

	/* ---------------------------------------------------------------- term checkboxes */
	function initTerms( box ) {
		if ( box.dataset.ready ) { return; }
		box.dataset.ready = '1';
		var hidden = box.previousElementSibling;
		function sync() {
			var none = $( '.dd-check--none input', box );
			var picked = $$( 'input[type=checkbox]', box ).filter( function ( c ) { return c.checked && c.value !== 'none'; } ).map( function ( c ) { return c.value; } );
			if ( none && none.checked && picked.length ) { none.checked = false; }
			hidden.value = ( none && none.checked ) ? 'none' : picked.join( '|' );
			markDirty();
		}
		box.addEventListener( 'change', function ( e ) {
			if ( e.target.closest( '.dd-check--none' ) && e.target.checked ) {
				$$( 'input[type=checkbox]', box ).forEach( function ( c ) { if ( c !== e.target ) { c.checked = false; } } );
			}
			sync();
		} );
		var nw = $( '.dd-term-new', box );
		nw.addEventListener( 'keydown', function ( e ) {
			if ( e.key !== 'Enter' ) { return; }
			e.preventDefault();
			var name = nw.value.trim();
			if ( ! name ) { return; }
			var slug = name.toLowerCase().replace( /[^a-z0-9]+/g, '-' ).replace( /^-|-$/g, '' );
			var l = document.createElement( 'label' );
			l.className = 'dd-check';
			l.innerHTML = '<input type="checkbox" checked> ';
			l.firstChild.value = slug;
			l.appendChild( document.createTextNode( name ) );
			box.insertBefore( l, nw );
			nw.value = '';
			sync();
		} );
	}

	/* ---------------------------------------------------------------- images */
	function initMedia( box ) {
		if ( box.dataset.ready ) { return; }
		box.dataset.ready = '1';
		var input = $( 'input', box );
		$( '.dd-media-pick', box ).addEventListener( 'click', function () {
			if ( ! window.wp || ! wp.media ) { return; }
			var frame = wp.media( { title: 'Choose an image', library: { type: 'image' }, multiple: false, button: { text: 'Use this image' } } );
			frame.on( 'select', function () {
				var a = frame.state().get( 'selection' ).first().toJSON();
				input.value = String( a.id );
				var url = ( a.sizes && a.sizes.thumbnail ) ? a.sizes.thumbnail.url : a.url;
				$( '.dd-media-thumb', box ).innerHTML = '<img alt="">';
				$( '.dd-media-thumb img', box ).src = url;
				markDirty();
			} );
			frame.open();
		} );
		$( '.dd-media-clear', box ).addEventListener( 'click', function () {
			input.value = '';
			$( '.dd-media-thumb', box ).textContent = 'No image';
			markDirty();
		} );
	}

	/* ---------------------------------------------------------------- counters */
	function initCounter( el ) {
		if ( el.dataset.ready ) { return; }
		el.dataset.ready = '1';
		var max = parseInt( el.dataset.count, 10 );
		var c = document.createElement( 'span' );
		c.className = 'dd-counter';
		el.insertAdjacentElement( 'afterend', c );
		function up() { var n = el.value.length; c.textContent = n + ' / ' + max; c.classList.toggle( 'is-over', n > max ); }
		el.addEventListener( 'input', up ); up();
	}

	function initAll( scope ) {
		$$( '.dd-picker', scope ).forEach( initPicker );
		$$( '.dd-terms', scope ).forEach( initTerms );
		$$( '.dd-media', scope ).forEach( initMedia );
		$$( '[data-count]', scope ).forEach( initCounter );
	}
	initAll( root );

	/* ---------------------------------------------------------------- rows */
	function updateCount( list ) {
		var n = $$( '.dd-rows > .dd-row:not(.is-deleted)', list ).length;
		var c = $( 'header .dd-count', list );
		if ( c ) { c.textContent = n; }
	}
	function addRow( list, values ) {
		var tpl = $( 'template', list );
		var key = 'n' + ( ++seq );
		var html = tpl.innerHTML.split( '__KEY__' ).join( key );
		var wrap = document.createElement( 'div' );
		wrap.innerHTML = html;
		var row = wrap.firstElementChild;
		$$( '[id]', row ).forEach( function ( el ) {
			var nid = el.id + '-' + key;
			var lab = row.querySelector( 'label[for="' + el.id + '"]' );
			if ( lab ) { lab.htmlFor = nid; }
			el.id = nid;
		} );
		if ( values ) {
			Object.keys( values ).forEach( function ( k ) {
				var f = row.querySelector( '[data-f="' + k + '"]' );
				if ( f ) { f.value = values[ k ]; }
			} );
			var t = $( '.dd-row-title', row );
			if ( values.headline ) { t.textContent = values.headline; }
		}
		$( '.dd-rows', list ).appendChild( row );
		initAll( row );
		updateCount( list );
		markDirty();
		return row;
	}
	root.addEventListener( 'click', function ( e ) {
		var t = e.target;
		var row = t.closest( '.dd-row' );
		var list = t.closest( '.dd-list' );
		if ( t.classList.contains( 'dd-add' ) ) {
			var r = addRow( list );
			var first = r.querySelector( 'input[type=text], textarea, select' );
			if ( first ) { first.focus(); }
		} else if ( t.classList.contains( 'dd-del' ) ) {
			e.preventDefault();
			if ( row.classList.contains( 'is-new' ) ) { row.remove(); } else { row.classList.add( 'is-deleted' ); row.open = false; }
			updateCount( list ); markDirty();
		} else if ( t.classList.contains( 'dd-undel' ) ) {
			row.classList.remove( 'is-deleted' ); updateCount( list ); markDirty();
		} else if ( t.classList.contains( 'dd-up' ) || t.classList.contains( 'dd-down' ) ) {
			e.preventDefault();
			var sib = t.classList.contains( 'dd-up' ) ? row.previousElementSibling : row.nextElementSibling;
			if ( sib ) { if ( t.classList.contains( 'dd-up' ) ) { sib.before( row ); } else { sib.after( row ); } markDirty(); }
		} else if ( t.classList.contains( 'dd-use-auto' ) ) {
			( D.auto || [] ).forEach( function ( a ) { addRow( list, { headline: a[ 0 ], summary: a[ 1 ], source_ids: a[ 2 ] || '' } ); } );
			$$( '.dd-picker', list ).forEach( renderChips );
			t.disabled = true;
		}
	} );
	root.addEventListener( 'click', function ( e ) {
		if ( e.target.classList.contains( 'dd-smap-add' ) ) { addSmapRow( '', '' ); }
		else if ( e.target.classList.contains( 'dd-smap-del' ) ) { e.target.closest( '.dd-smap-row' ).remove(); refreshChips(); markDirty(); }
	} );
	function addSmapRow( n, src ) {
		var box = $( '.dd-smap' );
		var w = document.createElement( 'div' );
		w.innerHTML = $( 'template', box ).innerHTML;
		var row = w.firstElementChild;
		if ( ! n ) {
			var max = 0;
			$$( '.dd-smap-n' ).forEach( function ( i ) { var x = parseInt( i.value.replace( /\D/g, '' ), 10 ); if ( x > max ) { max = x; } } );
			n = 'S' + ( max + 1 );
		}
		$( '.dd-smap-n', row ).value = n;
		$( '.dd-smap-src', row ).value = src || '';
		$( '.dd-smap-rows', box ).appendChild( row );
		initAll( row ); refreshChips(); markDirty();
		return row;
	}
	root.addEventListener( 'input', function ( e ) {
		if ( e.target.classList.contains( 'dd-smap-n' ) ) { refreshChips(); markDirty(); }
		if ( e.target.matches( '[data-f]' ) ) {
			markDirty();
			var row = e.target.closest( '.dd-row' );
			if ( row && /^(headline|name|form_name|measure_name|title)$/.test( e.target.dataset.f ) ) {
				$( '.dd-row-title', row ).textContent = e.target.value || 'Untitled';
			}
		}
	} );
	root.addEventListener( 'change', function ( e ) { if ( e.target.matches( '[data-f]' ) ) { markDirty(); } } );
	window.addEventListener( 'beforeunload', function ( e ) { if ( dirty ) { e.preventDefault(); e.returnValue = ''; } } );

	/* ---------------------------------------------------------------- new source dialog */
	var dlg = document.getElementById( 'dd-source-dialog' );
	var dlgTarget = null;
	function openSourceDialog( pk ) {
		dlgTarget = pk;
		$$( '[data-f]', dlg ).forEach( function ( f ) { if ( f.dataset.f !== 'tier' && f.dataset.f !== 'accessed' ) { f.value = ''; } } );
		var refIn = dlg.querySelector( '[data-f="writer_ref"]' );
		var rowN = pk.closest( '.dd-smap-row' );
		if ( refIn ) { refIn.value = rowN ? $( '.dd-smap-n', rowN ).value : ''; }
		$( '.dd-row-err', dlg ).textContent = '';
		initAll( dlg );
		if ( dlg.showModal ) { dlg.showModal(); } else { dlg.setAttribute( 'open', '' ); }
	}
	if ( dlg ) {
		$( '.dd-source-cancel', dlg ).addEventListener( 'click', function () { dlg.close(); } );
		$( '.dd-source-create', dlg ).addEventListener( 'click', function () {
			var src = {};
			$$( '[data-f]', dlg ).forEach( function ( f ) { src[ f.dataset.f ] = f.value; } );
			var fd = new FormData();
			fd.append( 'action', 'dd_editor_source' ); fd.append( 'nonce', D.nonce ); fd.append( 'source', JSON.stringify( src ) );
			fetch( D.ajax, { method: 'POST', body: fd, credentials: 'same-origin' } ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
				if ( ! res.success ) { $( '.dd-row-err', dlg ).textContent = res.data.message; return; }
				if ( ! D.lists.sources.some( function ( s ) { return s.v === res.data.id; } ) ) {
					D.lists.sources.push( { v: res.data.id, l: res.data.label } );
					var o = document.createElement( 'option' ); o.value = res.data.label + ' [' + res.data.id + ']';
					document.getElementById( 'dd-list-sources' ).appendChild( o );
				}
				var ref = ( src.writer_ref || '' ).trim().toUpperCase();
				if ( dlgTarget && dlgTarget.classList.contains( 'dd-picker--single' ) ) {
					setVals( dlgTarget, [ res.data.id ] );
					var nIn = $( '.dd-smap-n', dlgTarget.closest( '.dd-smap-row' ) );
					if ( ref && nIn ) { nIn.value = ref; }
				} else {
					if ( dlgTarget ) { setVals( dlgTarget, vals( dlgTarget ).concat( [ res.data.id ] ) ); }
					if ( ref && ! smap()[ ref ] ) { addSmapRow( ref, res.data.id ); }
				}
				refreshChips();
				dlg.close();
				msg( ( res.data.existing ? 'That URL is already source ' : 'Source added as ' ) + res.data.id + '. Save to keep the citation.', 'is-dirty' );
			} );
		} );
	}

	/* ---------------------------------------------------------------- save */
	function value( f ) {
		if ( f.dataset.switch ) { return f.checked ? 'yes' : 'no'; }
		return f.value;
	}
	function collect() {
		var food = {};
		$$( '.dd-food > input[data-f], .dd-list--food [data-f]' ).forEach( function ( f ) { food[ f.dataset.f ] = value( f ); } );
		var rows = {};
		$$( '.dd-list' ).forEach( function ( list ) {
			var pos = 0;
			$$( '.dd-rows > .dd-row', list ).forEach( function ( row ) {
				var del = row.classList.contains( 'is-deleted' );
				var r = { _line: row.dataset.key };
				$$( '[data-f]', row ).forEach( function ( f ) { r[ f.dataset.f ] = value( f ); } );
				if ( del ) { r.delete = 'yes'; } else if ( r.hasOwnProperty( 'sort_order' ) ) { r.sort_order = String( ( ++pos ) * 10 ); }
				( rows[ row.dataset.file ] = rows[ row.dataset.file ] || [] ).push( r );
			} );
		} );
		return { food: food, rows: rows, smap: smap() };
	}
	function showErrors( errs ) {
		$$( '.dd-row.has-error' ).forEach( function ( r ) { r.classList.remove( 'has-error' ); $( '.dd-row-err', r ).textContent = ''; } );
		var box = document.createElement( 'div' );
		box.innerHTML = '<b>Not saved: fix ' + errs.length + ' problem' + ( errs.length > 1 ? 's' : '' ) + '.</b> Nothing has been changed.';
		var ul = document.createElement( 'ul' );
		var firstTab = null;
		errs.forEach( function ( e ) {
			var li = document.createElement( 'li' );
			var row = e.line ? root.querySelector( '.dd-row[data-key="' + e.line + '"]' ) : null;
			var panel = row ? row.closest( '.dd-panel' ) : ( e.line === 'food' ? $( '[data-panel="overview"]' ) : null );
			var where = row ? ( $( '.dd-row-title', row ).textContent + ' (' + $( 'a[data-tab="' + panel.dataset.panel + '"]' ).textContent.replace( /\s*\d+$/, '' ) + ')' ) : ( e.file || '' );
			li.textContent = ( where ? where + ': ' : '' ) + e.message;
			if ( row ) {
				row.classList.add( 'has-error' ); row.open = true;
				var re = $( '.dd-row-err', row ); re.textContent = ( re.textContent ? re.textContent + ' ' : '' ) + e.message;
				li.className = 'dd-err-link';
				li.addEventListener( 'click', function () { showTab( panel.dataset.panel ); row.scrollIntoView( { block: 'center' } ); } );
			}
			if ( ! firstTab && panel ) { firstTab = panel.dataset.panel; }
			ul.appendChild( li );
		} );
		box.appendChild( ul );
		msg( box, 'is-error' );
		if ( firstTab ) { showTab( firstTab ); }
	}
	$( '.dd-save' ).addEventListener( 'click', function () {
		var btn = this;
		btn.disabled = true; msg( 'Saving…' );
		var fd = new FormData();
		fd.append( 'action', 'dd_editor_save' ); fd.append( 'nonce', D.nonce ); fd.append( 'payload', JSON.stringify( collect() ) );
		fetch( D.ajax, { method: 'POST', body: fd, credentials: 'same-origin' } ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
			btn.disabled = false;
			if ( res.success ) { dirty = false; msg( 'Saved. Reloading…', 'is-ok' ); location.reload(); return; }
			showErrors( ( res.data && res.data.errors ) || [ { message: 'Could not save.' } ] );
		} ).catch( function () { btn.disabled = false; msg( 'Could not reach the site. Your changes are still here; try again.', 'is-error' ); } );
	} );
	document.addEventListener( 'keydown', function ( e ) {
		if ( ( e.ctrlKey || e.metaKey ) && e.key === 's' ) { e.preventDefault(); $( '.dd-save' ).click(); }
	} );
	msg( '' );
}() );
