( function () {
	'use strict';

	document.querySelectorAll( '.wpcl-check-all' ).forEach( function ( master ) {
		master.addEventListener( 'change', function () {
			var selector = 'tables' === master.dataset.target ? '.wpcl-table-check' : '.wpcl-file-check';
			document.querySelectorAll( selector ).forEach( function ( box ) {
				box.checked = master.checked;
			} );
		} );
	} );
}() );
