/* Shared Mycelium admin-shell preference and layout helpers. */
( function ( window, document ) {
	'use strict';

	const storageKey = 'abilities-kl-theme';
	const narrowWidth = 760;

	function read() {
		try {
			return window.localStorage.getItem( storageKey ) === 'light' ? 'light' : 'dark';
		} catch ( error ) {
			return 'dark';
		}
	}

	function apply( root, theme ) {
		const value = theme === 'light' ? 'light' : 'dark';
		if ( root ) {
			root.dataset.theme = value;
		}

		try {
			window.localStorage.setItem( storageKey, value );
		} catch ( error ) {
			// Storage can be unavailable in hardened admin browser contexts.
		}
	}

	function initialize() {
		document.querySelectorAll( '.mycelium-admin-shell' ).forEach( ( root ) => apply( root, read() ) );
	}

	/* Fixture-only callers can request a safe representative mode. Production
	 * Chat remains disabled; CSS independently prevents a retained pinned mode
	 * from overflowing at this width. */
	function modeForWidth( requestedMode, width ) {
		return requestedMode === 'pinned' && width < narrowWidth ? 'floating' : requestedMode;
	}

	window.MyceliumAdminShellTheme = { apply, read, storageKey };
	window.MyceliumAdminShellLayout = { modeForWidth, narrowWidth };

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initialize, { once: true } );
	} else {
		initialize();
	}
}( window, document ) );
