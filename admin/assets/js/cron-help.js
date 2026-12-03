/**
 * PhoneixGuard: cron instructions popup (open/close and copy buttons).
 */
( function () {
	'use strict';

	var i18n = window.phoneixguardCronHelp || { copied: 'Copied', copy: 'Copy' };

	function copyText( text, button ) {
		var done = function () {
			button.textContent = i18n.copied;
			window.setTimeout( function () {
				button.textContent = i18n.copy;
			}, 1500 );
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( text ).then( done );
			return;
		}
		var area = document.createElement( 'textarea' );
		area.value = text;
		area.setAttribute( 'readonly', '' );
		area.style.position = 'fixed';
		area.style.opacity = '0';
		document.body.appendChild( area );
		area.select();
		try {
			document.execCommand( 'copy' );
			done();
		} catch ( e ) {
			// Nothing else to try; the text is visible to copy by hand.
		}
		document.body.removeChild( area );
	}

	document.addEventListener( 'click', function ( event ) {
		var opener = event.target.closest( '[data-phoneixguard-open]' );
		if ( opener ) {
			var dialog = document.getElementById( opener.getAttribute( 'data-phoneixguard-open' ) );
			if ( dialog && typeof dialog.showModal === 'function' ) {
				dialog.showModal();
			} else if ( dialog ) {
				dialog.setAttribute( 'open', '' ); // Very old browsers: show inline.
			}
			return;
		}
		var closer = event.target.closest( '[data-phoneixguard-close]' );
		if ( closer ) {
			closer.closest( 'dialog' ).close();
			return;
		}
		var copy = event.target.closest( '[data-phoneixguard-copy]' );
		if ( copy ) {
			copyText( copy.getAttribute( 'data-phoneixguard-copy' ), copy );
			return;
		}
		// A click on the backdrop (outside the dialog box) closes it.
		if ( event.target.tagName === 'DIALOG' && event.target.classList.contains( 'phoneixguard-dialog' ) ) {
			var box = event.target.getBoundingClientRect();
			var inside = event.clientX >= box.left && event.clientX <= box.right && event.clientY >= box.top && event.clientY <= box.bottom;
			if ( ! inside ) {
				event.target.close();
			}
		}
	} );
}() );
