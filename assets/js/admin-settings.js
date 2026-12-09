/* global wfhiveSettings */
( function () {
	'use strict';

	var button = document.getElementById( 'wfhive-test-connection' );
	var result = document.getElementById( 'wfhive-test-connection-result' );

	if ( ! button || ! result || 'undefined' === typeof wfhiveSettings ) {
		return;
	}

	button.addEventListener( 'click', function () {
		var body = new FormData();
		body.append( 'action', wfhiveSettings.action );
		body.append( 'nonce', wfhiveSettings.nonce );

		button.disabled = true;
		result.textContent = wfhiveSettings.testing;
		result.style.color = '';

		fetch( wfhiveSettings.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				result.textContent = json && json.data && json.data.message ? json.data.message : wfhiveSettings.failed;
				result.style.color = json && json.success ? '#007017' : '#b32d2e';
			} )
			.catch( function () {
				result.textContent = wfhiveSettings.failed;
				result.style.color = '#b32d2e';
			} )
			.finally( function () {
				button.disabled = false;
			} );
	} );
}() );
