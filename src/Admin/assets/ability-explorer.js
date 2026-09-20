/* Explicit-change drafts for the native PermissionStore adapter. */
( function ( window, document ) {
	'use strict';
	function emptyDraft() { return { modules: {}, overrides: {} }; }

	function readDraft( key ) {
		try { return JSON.parse( window.sessionStorage.getItem( key ) || '{"modules":{},"overrides":{}}' ); } catch ( error ) { return emptyDraft(); }
	}
	function writeDraft( key, draft ) { try { window.sessionStorage.setItem( key, JSON.stringify( draft ) ); } catch ( error ) {} }
	function empty( draft ) { return Object.keys( draft.modules ).length === 0 && Object.keys( draft.overrides ).length === 0; }
	function payloadFor( draft ) {
		const modules = {};
		Object.keys( draft.modules ).forEach( ( module ) => { modules[ module ] = {}; Object.keys( draft.modules[ module ] ).forEach( ( operation ) => { modules[ module ][ operation ] = typeof draft.modules[ module ][ operation ] === 'string' ? draft.modules[ module ][ operation ] : draft.modules[ module ][ operation ].after; } ); } );
		const overrides = {};
		Object.keys( draft.overrides ).forEach( ( ability ) => { overrides[ ability ] = typeof draft.overrides[ ability ] === 'string' ? draft.overrides[ ability ] : draft.overrides[ ability ].after; } );
		return { modules, overrides };
	}

	function initialize( form ) {
		const scope = form.getAttribute( 'data-mycelium-draft-scope' );
		// Never fall back to an origin-wide key if a stale or altered form lacks
		// the authoritative server scope.
		if ( ! scope ) { return; }
		const key = 'mycelium-ability-permission-draft:' + scope;
		const payload = form.querySelector( '[name="mycelium_permission_changes"]' );
		const review = form.querySelector( '[data-mycelium-review]' );
		const dialog = form.querySelector( '[data-mycelium-review-dialog]' );
		const list = form.querySelector( '[data-mycelium-review-list]' );
		const feedback = form.querySelector( '[data-mycelium-feedback]' );
		let draft = readDraft( key );
		let saving = false;
		const controls = form.querySelectorAll( '[data-mycelium-module], [data-mycelium-ability]' );
		const initiallyDisabled = new Map();
		controls.forEach( ( control ) => initiallyDisabled.set( control, control.disabled ) );
		const cancel = form.querySelector( '[data-mycelium-cancel-review]' );
		const discard = form.querySelector( '[data-mycelium-discard]' );
		const save = form.querySelector( '[data-mycelium-save]' );

		function setSaving( active ) {
			saving = active;
			controls.forEach( ( control ) => { control.disabled = active || initiallyDisabled.get( control ); } );
			review.disabled = active || empty( draft );
			cancel.disabled = active;
			discard.disabled = active;
			save.disabled = active;
		}

		function update() {
			payload.value = JSON.stringify( payloadFor( draft ) );
			review.disabled = saving || empty( draft );
			writeDraft( key, draft );
		}
		function restore( control ) {
			const module = control.dataset.myceliumModule;
			const ability = control.dataset.myceliumAbility;
			if ( ability && Object.prototype.hasOwnProperty.call( draft.overrides, ability ) ) { control.value = typeof draft.overrides[ ability ] === 'string' ? draft.overrides[ ability ] : draft.overrides[ ability ].after; }
			if ( module && !ability && draft.modules[ module ] && Object.prototype.hasOwnProperty.call( draft.modules[ module ], control.dataset.myceliumOperation ) ) { const saved = draft.modules[ module ][ control.dataset.myceliumOperation ]; control.checked = ( typeof saved === 'string' ? saved : saved.after ) === '1'; }
		}
		controls.forEach( restore );
		form.addEventListener( 'change', ( event ) => {
			if ( saving ) { return; }
			const control = event.target;
			const module = control.dataset.myceliumModule;
			const ability = control.dataset.myceliumAbility;
			if ( ability ) {
				if ( control.value === control.dataset.myceliumBefore ) { delete draft.overrides[ ability ]; } else { draft.overrides[ ability ] = { before: control.dataset.myceliumBefore, after: control.value }; }
			} else if ( module && control.dataset.myceliumOperation ) {
				const value = control.checked ? '1' : '0';
				if ( value === control.dataset.myceliumBefore ) {
					if ( draft.modules[ module ] ) { delete draft.modules[ module ][ control.dataset.myceliumOperation ]; if ( Object.keys( draft.modules[ module ] ).length === 0 ) { delete draft.modules[ module ]; } }
				} else { draft.modules[ module ] = draft.modules[ module ] || {}; draft.modules[ module ][ control.dataset.myceliumOperation ] = { before: control.dataset.myceliumBefore, after: value }; }
			}
			update();
		} );
		function moduleState( value ) { return value === '1' ? 'Allowed' : value === '0' ? 'Blocked' : 'Unknown'; }
		function overrideState( value ) { return value === 'inherit' ? 'Inherit module rule' : value === 'block' ? 'Blocked' : 'Unknown'; }
		function showReview() {
			if ( saving ) { return; }
			list.textContent = '';
			const items = document.createElement( 'ul' );
			Object.keys( draft.modules ).forEach( ( module ) => Object.keys( draft.modules[ module ] ).forEach( ( operation ) => { const change = draft.modules[ module ][ operation ]; const item = document.createElement( 'li' ); item.textContent = module + ' / ' + operation + ': ' + moduleState( typeof change === 'string' ? change : change.before ) + ' → ' + moduleState( typeof change === 'string' ? change : change.after ); items.appendChild( item ); } ) );
			Object.keys( draft.overrides ).forEach( ( ability ) => { const change = draft.overrides[ ability ]; const item = document.createElement( 'li' ); item.textContent = ability + ': ' + overrideState( typeof change === 'string' ? change : change.before ) + ' → ' + overrideState( typeof change === 'string' ? change : change.after ); items.appendChild( item ); } );
			list.appendChild( items );
			if ( typeof dialog.showModal === 'function' ) { dialog.showModal(); } else { dialog.setAttribute( 'open', 'open' ); }
		}
		review.addEventListener( 'click', showReview );
		dialog.addEventListener( 'cancel', ( event ) => { if ( saving ) { event.preventDefault(); } } );
		// Native modal dialogs keep the page inert. Also guard navigation and
		// filter submission for browsers using the open-attribute fallback.
		document.addEventListener( 'click', ( event ) => {
			if ( saving && ! dialog.contains( event.target ) ) { event.preventDefault(); event.stopImmediatePropagation(); }
		}, true );
		document.addEventListener( 'submit', ( event ) => {
			if ( saving ) { event.preventDefault(); event.stopImmediatePropagation(); }
		}, true );
		form.addEventListener( 'submit', ( event ) => { event.preventDefault(); if ( ! saving && ! empty( draft ) && ! dialog.open ) { showReview(); } } );
		cancel.addEventListener( 'click', () => { if ( ! saving ) { dialog.close(); } } );
		discard.addEventListener( 'click', () => { if ( ! saving ) { draft = emptyDraft(); writeDraft( key, draft ); window.location.reload(); } } );
		save.addEventListener( 'click', async ( event ) => {
			event.preventDefault();
			if ( saving ) { return; }
			payload.value = JSON.stringify( payloadFor( draft ) );
			setSaving( true );
			try {
				const endpoint = form.getAttribute( 'action' );
				if ( ! endpoint ) { throw new Error( 'The settings could not be saved safely.' ); }
				const response = await window.fetch( endpoint, { method: 'POST', body: new window.FormData( form ), credentials: 'same-origin' } );
				const body = await response.json();
				if ( ! response.ok || ! body.success ) { throw new Error( body.data && body.data.message ? body.data.message : 'The settings were not saved.' ); }
				window.sessionStorage.removeItem( key );
				const url = new window.URL( window.location.href );
				url.searchParams.set( 'permission_result', 'saved' );
				window.location.assign( url.toString() );
			} catch ( error ) { setSaving( false ); dialog.close(); feedback.textContent = error.message || 'The settings were not saved. Your pending edits remain available.'; }
		} );
		update();
	}

	function initializeInspector( workspace ) {
		let opener = null;
		function close( panel ) {
			if ( ! panel ) { return; }
			panel.hidden = true;
			workspace.classList.remove( 'mycelium-inspector-open' );
			if ( opener && typeof opener.focus === 'function' ) { opener.focus(); }
			opener = null;
		}
		workspace.addEventListener( 'click', ( event ) => {
			const target = event.target;
			if ( target && target.matches && target.matches( '[data-mycelium-inspect]' ) ) {
				const id = target.getAttribute( 'aria-controls' );
				const panel = id ? document.getElementById( id ) : null;
				if ( ! panel ) { return; }
				workspace.querySelectorAll( '[data-mycelium-inspector]' ).forEach( ( candidate ) => { candidate.hidden = true; } );
				opener = target;
				panel.hidden = false;
				workspace.classList.add( 'mycelium-inspector-open' );
				if ( typeof panel.focus === 'function' ) { panel.focus( { preventScroll: true } ); }
				// When the grid has collapsed to one column, bring the selected
				// inspector into the reading order instead of leaving it below rows.
				if ( window.matchMedia && window.matchMedia( '(max-width: 900px)' ).matches && typeof panel.scrollIntoView === 'function' ) {
					panel.scrollIntoView( { block: 'start', behavior: 'smooth' } );
				}
			}
			if ( target && target.matches && target.matches( '[data-mycelium-inspector-close]' ) ) {
				close( target.closest( '[data-mycelium-inspector]' ) );
			}
		} );
		workspace.addEventListener( 'keydown', ( event ) => {
			if ( event.key === 'Escape' ) {
				const panel = workspace.querySelector( '[data-mycelium-inspector]:not([hidden])' );
				if ( panel ) { event.preventDefault(); close( panel ); }
			}
		} );
	}

	document.querySelectorAll( '[data-mycelium-permission-form]' ).forEach( initialize );
	document.querySelectorAll( '[data-mycelium-ability-workspace]' ).forEach( initializeInspector );
}( window, document ) );
