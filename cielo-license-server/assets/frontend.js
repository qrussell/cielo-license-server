/* Cielo License Server: Copy buttons on My licenses. */
( function () {
	if ( navigator.clipboard ) {
		document.querySelectorAll( '.cls-copy[hidden]' ).forEach( function ( button ) {
			button.hidden = false;
		} );
	}
	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest ? event.target.closest( '.cls-copy' ) : null;
		if ( ! button || ! navigator.clipboard ) {
			return;
		}
		event.preventDefault();
		navigator.clipboard.writeText( button.getAttribute( 'data-copy' ) ).then( function () {
			var label = button.textContent;
			button.setAttribute( 'data-copied', '' );
			button.textContent = button.getAttribute( 'data-done' );
			setTimeout( function () {
				button.removeAttribute( 'data-copied' );
				button.textContent = label;
			}, 1600 );
		} );
	} );
}() );
