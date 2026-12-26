( function () {
	'use strict';

	var alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

	function generatedCode() {
		var values = new Uint32Array( 8 );
		window.crypto.getRandomValues( values );
		return Array.from( values, function ( value ) {
			return alphabet.charAt( value % alphabet.length );
		} ).join( '' );
	}

	document.addEventListener( 'click', function ( event ) {
		var button = event.target.closest( '.skhal-generate-code' );
		if ( ! button ) { return; }
		var field = document.getElementById( button.getAttribute( 'data-target' ) );
		if ( ! field ) { return; }
		field.value = generatedCode();
		field.focus();
		field.select();
	} );
}() );
