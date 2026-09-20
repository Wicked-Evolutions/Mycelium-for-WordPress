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
			const mount = root.querySelector ? root.querySelector( '#abilities-kl-app' ) : null;
			if ( mount ) {
				mount.classList.toggle( 'light-theme', value === 'light' );
			}
		}

		try {
			window.localStorage.setItem( storageKey, value );
		} catch ( error ) {
			// Storage can be unavailable in hardened admin browser contexts.
		}
	}

	function initializeStickyNavigation( root ) {
		const header = root.querySelector( '.mycelium-shell-header' );
		const contextNavigation = root.querySelector( '.mycelium-ability-subnav' );
		if ( ! header ) {
			return;
		}

		const measure = () => {
			root.style.setProperty( '--mycelium-shell-header-height', `${ Math.ceil( header.getBoundingClientRect().height ) }px` );
			// Vue owns its contextual row's height across route changes.
			if ( contextNavigation ) {
				root.style.setProperty( '--mycelium-shell-context-height', `${ Math.ceil( contextNavigation.getBoundingClientRect().height ) }px` );
			}
		};

		measure();
		if ( 'ResizeObserver' in window ) {
			const observer = new window.ResizeObserver( measure );
			observer.observe( header );
			if ( contextNavigation ) {
				observer.observe( contextNavigation );
			}
			return;
		}

		window.addEventListener( 'resize', measure );
	}

	function initialize() {
		document.querySelectorAll( '.mycelium-admin-shell' ).forEach( ( root ) => {
			apply( root, read() );
			initializeStickyNavigation( root );
			const mount = root.querySelector ? root.querySelector( '[data-mycelium-default-dashboard="true"]' ) : null;
			if ( mount && window.location && ! window.location.hash ) {
				window.location.hash = '/dashboard';
			}
		} );
	}

	if ( document.addEventListener ) {
		document.addEventListener( 'change', ( event ) => {
			const select = event.target.closest( '[data-mycelium-page-size]' );
			if ( ! select ) { return; }
			const destination = select.value;
			select.value = select.getAttribute( 'data-current-url' );
			// Existing save/draft link guards can cancel departure safely.
			const link = document.createElement( 'a' );
			link.href = destination;
			link.hidden = true;
			select.parentElement.appendChild( link );
			link.click();
			link.remove();
		} );
		document.addEventListener( 'click', ( event ) => {
			const toggle = event.target.closest( '[data-mycelium-theme-toggle]' );
			if ( ! toggle ) {
				return;
			}
			const root = toggle.closest( '.mycelium-admin-shell' );
			apply( root, read() === 'dark' ? 'light' : 'dark' );
		} );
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
