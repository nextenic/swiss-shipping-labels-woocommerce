/* Remembers per user that the Plugins screen setup notice was dismissed. */
document.addEventListener( 'click', function ( event ) {
	var notice = event.target.closest( '.swisslabels-setup-notice' );
	if ( ! notice || ! event.target.classList.contains( 'notice-dismiss' ) ) {
		return;
	}
	fetch( window.ajaxurl, {
		method: 'POST',
		credentials: 'same-origin',
		body: new URLSearchParams( { action: 'swisslabels_dismiss_notice', _ajax_nonce: notice.dataset.nonce } )
	} );
} );
