/**
 * Month links on the calendar view ("« Previous month" / "Next month »" in
 * the archive and page templates). A plain link reloads the page and jumps
 * to the top, so the reader has to scroll back down to the calendar. This
 * fetches the target month, swaps only the calendar and its nav in place,
 * and updates the address with pushState so Back and Forward still work.
 *
 * If anything fails, the link's normal navigation still runs.
 */

const NAV_LINK = '.wpd-month-nav a[data-wpd-month][data-wpd-year]';

async function showMonth( href, pushState ) {
	let doc;
	try {
		const response = await fetch( href, { credentials: 'same-origin' } );
		if ( ! response.ok ) {
			throw new Error( 'HTTP ' + response.status );
		}
		doc = new DOMParser().parseFromString( await response.text(), 'text/html' );
	} catch ( e ) {
		window.location.href = href;
		return;
	}

	const currentCalendar = document.querySelector( '.wpd-calendar' );
	const freshCalendar = doc.querySelector( '.wpd-calendar' );
	if ( ! currentCalendar || ! freshCalendar ) {
		window.location.href = href;
		return;
	}
	currentCalendar.replaceWith( freshCalendar );

	const currentNav = document.querySelector( '.wpd-month-nav' );
	const freshNav = doc.querySelector( '.wpd-month-nav' );
	if ( currentNav && freshNav ) {
		currentNav.replaceWith( freshNav );
	}

	if ( pushState ) {
		window.history.pushState( {}, '', href );
	}
}

document.addEventListener( 'click', ( event ) => {
	// Leave modified clicks (new tab/window) and already-handled clicks alone.
	if ( event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey ) {
		return;
	}
	const target = event.target instanceof Element ? event.target : null;
	const link = target && target.closest( NAV_LINK );
	if ( ! link ) {
		return;
	}
	event.preventDefault();
	showMonth( link.href, true );
} );

window.addEventListener( 'popstate', () => {
	showMonth( window.location.href, false );
} );
