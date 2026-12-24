/* Licenses > Settings and Licenses > Setup: tabs, the sections of a product card,
   "Find a setting", and a warning before unsaved changes are lost. */
( function () {
	'use strict';
	var text = window.clsAdmin || {};
	var nav = document.querySelector( '.cls-tabs' );
	if ( ! nav ) {
		return;
	}
	var wrap = nav.closest( '.wrap' );

	function all( selector, root ) {
		return Array.prototype.slice.call( ( root || wrap ).querySelectorAll( selector ) );
	}

	/* ---------- Tabs ---------- */

	function names( panel ) {
		return panel.getAttribute( 'data-cls-panel' ).split( ' ' );
	}

	function show( tab, push ) {
		var link = nav.querySelector( '[data-cls-tab="' + tab + '"]' );
		if ( ! link ) {
			return;
		}
		var before = nav.querySelector( '.nav-tab-active' );
		all( '[data-cls-tab]', nav ).forEach( function ( a ) {
			a.classList.toggle( 'nav-tab-active', a === link );
			if ( a === link ) {
				a.setAttribute( 'aria-current', 'page' );
			} else {
				a.removeAttribute( 'aria-current' );
			}
		} );
		all( '[data-cls-panel]' ).forEach( function ( panel ) {
			panel.hidden = names( panel ).indexOf( tab ) < 0;
		} );
		// Saving comes back to this tab.
		all( 'input[name="cls_tab"]' ).forEach( function ( field ) {
			field.value = tab;
		} );
		if ( push && before !== link ) {
			window.history.pushState( null, '', link.href );
		}
	}

	nav.addEventListener( 'click', function ( e ) {
		var link = e.target.closest( '[data-cls-tab]' );
		if ( link && ! e.metaKey && ! e.ctrlKey && ! e.shiftKey ) {
			e.preventDefault();
			show( link.getAttribute( 'data-cls-tab' ), true );
		}
	} );

	/* ---------- Sections of a product card ---------- */

	function title( el ) {
		// The words of a heading or legend, without its help link.
		return Array.prototype.map.call( el.childNodes, function ( node ) {
			return 3 === node.nodeType || ! node.classList.contains( 'cls-help-link' ) ? node.textContent : '';
		} ).join( '' ).replace( /\s+/g, ' ' ).trim();
	}

	function pick( group ) {
		all( ':scope > .cls-group', group.parentNode ).forEach( function ( other, i ) {
			other.hidden = other !== group;
			var button = group.parentNode.querySelector( '.cls-group-tabs' ).children[ i ];
			button.setAttribute( 'aria-pressed', other === group ? 'true' : 'false' );
		} );
	}

	all( '.cls-card-body' ).forEach( function ( body ) {
		var groups = all( ':scope > .cls-group', body );
		if ( groups.length < 2 ) {
			return;
		}
		var row = document.createElement( 'div' );
		row.className = 'cls-group-tabs';
		row.setAttribute( 'role', 'group' );
		row.setAttribute( 'aria-label', text.sections );
		groups.forEach( function ( group ) {
			var button = document.createElement( 'button' );
			button.type = 'button';
			button.textContent = title( group.querySelector( 'legend' ) );
			button.addEventListener( 'click', function () {
				pick( group );
			} );
			row.appendChild( button );
		} );
		body.insertBefore( row, groups[ 0 ] );
		pick( groups[ 0 ] );
	} );

	/* ---------- Show whatever is hidden around an element ---------- */

	function reveal( el, push ) {
		var panel = el.closest( '[data-cls-panel]' );
		if ( panel && panel.hidden ) {
			show( names( panel )[ 0 ], push );
		}
		var group = el.closest( '.cls-card-body > .cls-group' );
		if ( group && group.hidden ) {
			pick( group );
		}
		for ( var box = el.closest( 'details' ); box; box = box.parentNode.closest( 'details' ) ) {
			box.open = true;
		}
	}

	// An address with a section (#cls-plans) opens the tab that has it; older links have no tab.
	function follow() {
		var id = window.location.hash.slice( 1 );
		var el = id && document.getElementById( id );
		if ( el && wrap.contains( el ) ) {
			reveal( el );
			el.scrollIntoView();
		}
	}
	window.addEventListener( 'hashchange', follow );
	window.addEventListener( 'popstate', function () {
		show( new URLSearchParams( window.location.search ).get( 'tab' ) || nav.querySelector( '[data-cls-tab]' ).getAttribute( 'data-cls-tab' ) );
		follow();
	} );
	follow();

	// Saving with a field that needs fixing: show the first one, wherever it is.
	var fixing = false;
	document.addEventListener( 'invalid', function ( e ) {
		if ( ! fixing && wrap.contains( e.target ) ) {
			fixing = true;
			reveal( e.target, true );
			window.setTimeout( function () {
				fixing = false;
			}, 0 );
		}
	}, true );

	/* ---------- Unsaved changes ---------- */

	var changed = [];
	function mark( e ) {
		var form = e.target.form;
		if ( ! form || ! form.hasAttribute( 'data-cls-watch' ) || changed.indexOf( form ) >= 0 ) {
			return;
		}
		changed.push( form );
		all( '.cls-unsaved', form ).forEach( function ( note ) {
			note.textContent = text.unsaved;
		} );
	}
	wrap.addEventListener( 'input', mark );
	wrap.addEventListener( 'change', mark );
	wrap.addEventListener( 'submit', function ( e ) {
		// This form is being saved; another one with changes still warns.
		changed = changed.filter( function ( form ) {
			return form !== e.target;
		} );
	} );
	window.addEventListener( 'beforeunload', function ( e ) {
		if ( changed.length ) {
			e.preventDefault();
			e.returnValue = '';
		}
	} );

	/* ---------- Find a setting ---------- */

	var finder = wrap.querySelector( '.cls-find' );
	if ( ! finder ) {
		return;
	}
	var box = finder.querySelector( 'input' );
	var list = finder.querySelector( '.cls-find-results' );
	var count = document.getElementById( 'cls-find-count' );
	var index = null;
	var LIMIT = 12;
	finder.hidden = false;

	function build() {
		index = [];
		all( '[data-cls-panel] h2, [data-cls-panel] h3, [data-cls-panel] legend, [data-cls-panel] th, .cls-label' ).forEach( function ( el ) {
			var card = el.closest( '.cls-card' );
			if ( el.closest( 'thead' ) || el.closest( '.cls-tab-intro' ) || ( card && card.classList.contains( 'cls-card-new' ) ) ) {
				return;
			}
			var label = title( el );
			if ( ! label ) {
				return;
			}
			var where = [ title( nav.querySelector( '[data-cls-tab="' + names( el.closest( '[data-cls-panel]' ) )[ 0 ] + '"]' ) ) ];
			var name = card && card.querySelector( '.cls-card-title' );
			var group = el.closest( '.cls-group' );
			if ( name ) {
				where.push( title( name ) );
			}
			if ( group && 'LEGEND' !== el.tagName ) {
				where.push( title( group.querySelector( 'legend' ) ) );
			}
			var around = el.closest( '.cls-field, tr' );
			index.push( {
				label: label,
				where: where.join( ' › ' ),
				more: around ? around.textContent : '',
				el: el
			} );
		} );
		JSON.parse( finder.getAttribute( 'data-cls-elsewhere' ) ).forEach( function ( item ) {
			index.push( { label: item[ 0 ], where: item[ 1 ], url: item[ 2 ], more: item[ 3 ] } );
		} );
		index.forEach( function ( item ) {
			item.low = item.label.toLowerCase();
			item.path = item.low + ' ' + item.where.toLowerCase();
			item.deep = item.path + ' ' + item.more.toLowerCase();
		} );
	}

	// 0: the label starts with it, 1: in the label, 2: with where it is, 3: in its description.
	function rank( item, words ) {
		function has( where ) {
			return words.every( function ( word ) {
				return where.indexOf( word ) >= 0;
			} );
		}
		if ( 0 === item.low.indexOf( words.join( ' ' ) ) ) {
			return 0;
		}
		return has( item.low ) ? 1 : has( item.path ) ? 2 : has( item.deep ) ? 3 : 9;
	}

	function go( item ) {
		close();
		reveal( item.el, true );
		var at = item.el.closest( '.cls-field, tr' ) || item.el;
		at.scrollIntoView( { block: 'center' } );
		var field = at === item.el ? null : at.querySelector( 'input:not([type="hidden"]), select, textarea' );
		if ( field ) {
			field.focus( { preventScroll: true } );
		}
		at.classList.remove( 'cls-found' );
		void at.offsetWidth; // Starts the highlight again when it is the same place.
		at.classList.add( 'cls-found' );
	}

	function close() {
		list.hidden = true;
		list.textContent = '';
		count.textContent = '';
	}

	function search() {
		var words = box.value.toLowerCase().split( /\s+/ ).filter( Boolean );
		close();
		if ( ! words.length ) {
			return;
		}
		if ( ! index ) {
			build();
		}
		var found = index.map( function ( item, i ) {
			return { item: item, rank: rank( item, words ), i: i };
		} ).filter( function ( hit ) {
			return hit.rank < 9;
		} ).sort( function ( a, b ) {
			return a.rank - b.rank || a.i - b.i;
		} );
		found.slice( 0, LIMIT ).forEach( function ( hit ) {
			var row = document.createElement( hit.item.url ? 'a' : 'button' );
			var label = document.createElement( 'strong' );
			var where = document.createElement( 'span' );
			label.textContent = hit.item.label;
			where.textContent = hit.item.where;
			row.appendChild( label );
			row.appendChild( where );
			if ( hit.item.url ) {
				row.href = hit.item.url;
			} else {
				row.type = 'button';
				row.addEventListener( 'click', function () {
					go( hit.item );
				} );
			}
			list.appendChild( row );
		} );
		if ( ! found.length || found.length > LIMIT ) {
			var note = document.createElement( 'p' );
			note.textContent = found.length ? text.more.replace( '%d', found.length - LIMIT ) : text.none;
			list.appendChild( note );
		}
		count.textContent = found.length ? text.found.replace( '%d', found.length ) : text.none;
		list.hidden = false;
	}

	box.addEventListener( 'input', search );
	box.addEventListener( 'focus', search );
	finder.addEventListener( 'keydown', function ( e ) {
		var rows = all( 'a, button', list );
		var at = rows.indexOf( document.activeElement );
		if ( 'Escape' === e.key ) {
			close();
			box.focus();
			close(); // Focus searches again.
		} else if ( 'Enter' === e.key && e.target === box ) {
			e.preventDefault();
			if ( rows[ 0 ] ) {
				rows[ 0 ].click();
			}
		} else if ( ( 'ArrowDown' === e.key || 'ArrowUp' === e.key ) && rows.length ) {
			e.preventDefault();
			var next = at + ( 'ArrowDown' === e.key ? 1 : -1 );
			( rows[ next ] || ( next < 0 ? box : rows[ rows.length - 1 ] ) ).focus();
		}
	} );
	document.addEventListener( 'click', function ( e ) {
		if ( ! finder.contains( e.target ) ) {
			close();
		}
	} );
}() );
