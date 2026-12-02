/* DailyDine food page: highlight the side-menu item for the section in view, and close the
   phone menu after a section is picked. No dependencies. */
( function () {
	var links = Array.prototype.slice.call( document.querySelectorAll( '.ddfl-menu a[href^="#"], .ddfl-mbar-list a[href^="#"]' ) );
	if ( ! links.length ) {
		return;
	}
	var ids = [];
	links.forEach( function ( a ) {
		var id = a.getAttribute( 'href' ).slice( 1 );
		if ( id && ids.indexOf( id ) < 0 && document.getElementById( id ) ) {
			ids.push( id );
		}
	} );
	function mark( id ) {
		links.forEach( function ( a ) {
			a.classList.toggle( 'is-active', a.getAttribute( 'href' ) === '#' + id );
		} );
	}
	links.forEach( function ( a ) {
		a.addEventListener( 'click', function () {
			mark( a.getAttribute( 'href' ).slice( 1 ) );
			var d = a.closest( 'details' );
			if ( d ) {
				d.removeAttribute( 'open' );
			}
		} );
	} );
	if ( ! ( 'IntersectionObserver' in window ) ) {
		return;
	}
	var visible = {};
	var io = new IntersectionObserver( function ( entries ) {
		entries.forEach( function ( e ) {
			visible[ e.target.id ] = e.isIntersecting;
		} );
		for ( var i = 0; i < ids.length; i++ ) {
			if ( visible[ ids[ i ] ] ) {
				mark( ids[ i ] );
				break;
			}
		}
	}, { rootMargin: '-20% 0px -60% 0px' } );
	ids.forEach( function ( id ) {
		io.observe( document.getElementById( id ) );
	} );
} )();
