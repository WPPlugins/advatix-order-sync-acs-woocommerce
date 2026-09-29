/**
 * Settings tab: show/hide the 800 Program (CCP) and Fulfillment Tags config
 * rows based on their enabling checkbox, and save via AJAX instead of a
 * native form POST to options.php.
 *
 * Saving used to be a native form POST to options.php, but that let
 * checkboxes get saved as checked on the very first save after install even
 * when the admin never checked them. Rather than chase the native-submit
 * checkbox encoding further, this builds the payload explicitly from each
 * field's current DOM state at click time: what's checked right now is
 * exactly what gets sent as '1', and everything else is simply left out —
 * no reliance on the browser's own form-encoding of checkbox state at
 * submit time.
 *
 * Expects a localized `weshipAcsSyncSettings` global (ajaxUrl, nonce, i18n) —
 * see Weship_ACS_Sync_Settings::enqueue_assets().
 */
( function () {
	'use strict';

	function bindToggle( toggleId, selector ) {
		var toggle = document.getElementById( toggleId );
		var rows   = document.querySelectorAll( selector );
		function sync() {
			rows.forEach( function ( row ) {
				row.style.display = toggle.checked ? '' : 'none';
			} );
		}
		if ( toggle ) {
			sync();
			toggle.addEventListener( 'change', sync );
		}
	}

	// Reads every "weship_acs_sync_settings[key]" field inside the form and
	// builds a plain { key: value } object. Checkboxes are included only
	// when checked (value '1'), matching how a native form POST would
	// encode them — an unchecked box is simply omitted, never sent as
	// checked or as an explicit "false".
	function serializeSettings( form ) {
		var data     = {};
		var elements = form.querySelectorAll( 'input, select, textarea' );

		elements.forEach( function ( el ) {
			var match = el.name && el.name.match( /^weship_acs_sync_settings\[(.+)\]$/ );
			if ( ! match ) {
				return;
			}
			var key = match[1];

			if ( 'checkbox' === el.type ) {
				if ( el.checked ) {
					data[ key ] = '1';
				}
			} else {
				data[ key ] = el.value;
			}
		} );

		return data;
	}

	// Repopulates the form from the settings the server actually saved.
	// Needed because a failed ACS verification discards the just-submitted
	// credential/CCP fields and keeps their previous stored values instead
	// (see Weship_ACS_Sync_Settings::process_settings()) — without this the
	// form would keep showing what the admin typed even though it wasn't
	// what got saved.
	function applySettings( form, settings ) {
		Object.keys( settings ).forEach( function ( key ) {
			var el = form.querySelector( '[name="weship_acs_sync_settings[' + key + ']"]' );
			if ( ! el ) {
				return;
			}
			if ( 'checkbox' === el.type ) {
				el.checked = 'yes' === settings[ key ];
				el.dispatchEvent( new Event( 'change' ) );
			} else {
				el.value = settings[ key ];
			}
		} );
	}

	function showNotice( container, message, isSuccess ) {
		if ( ! container || ! message ) {
			return;
		}
		var notice = document.createElement( 'div' );
		notice.className = 'notice ' + ( isSuccess ? 'notice-success' : 'notice-error' ) + ' is-dismissible';
		var text = document.createElement( 'p' );
		text.textContent = message;
		notice.appendChild( text );
		container.innerHTML = '';
		container.appendChild( notice );

		// The notice renders at the top of the page, but the Save button that
		// triggered it sits at the bottom of a long form — without this the
		// admin has no visible feedback that anything happened until they
		// scroll up themselves.
		window.scrollTo( { top: 0, behavior: 'smooth' } );
	}

	function bindAjaxSave( settings ) {
		var form = document.getElementById( 'weship-acs-sync-settings-form' );
		if ( ! form || ! settings ) {
			return;
		}

		var noticeContainer = document.getElementById( 'weship-acs-sync-settings-notice' );
		var submitButton    = form.querySelector( 'input[type="submit"], button[type="submit"]' );

		form.addEventListener( 'submit', function ( event ) {
			event.preventDefault();

			// Preserve native browser validation (required fields etc.) even
			// though this no longer submits as a real HTML form POST.
			if ( form.reportValidity && ! form.reportValidity() ) {
				return;
			}

			if ( ! submitButton || submitButton.disabled ) {
				return;
			}

			var originalLabel = 'INPUT' === submitButton.tagName ? submitButton.value : submitButton.textContent;

			function setSaving( saving ) {
				submitButton.disabled = saving;
				var label = saving ? settings.i18n.saving : originalLabel;
				if ( 'INPUT' === submitButton.tagName ) {
					submitButton.value = label;
				} else {
					submitButton.textContent = label;
				}
			}

			setSaving( true );

			var body = new URLSearchParams();
			body.set( 'action', 'weship_acs_sync_save_settings' );
			body.set( '_wpnonce', settings.nonce );

			var fields = serializeSettings( form );
			Object.keys( fields ).forEach( function ( key ) {
				body.set( 'settings[' + key + ']', fields[ key ] );
			} );

			fetch( settings.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: body.toString()
			} )
				.then( function ( response ) {
					return response.json();
				} )
				.then( function ( res ) {
					var data = ( res && res.data ) || {};
					if ( data.settings ) {
						applySettings( form, data.settings );
					}
					showNotice( noticeContainer, data.message || settings.i18n.requestFailed, !! ( res && res.success ) );
				} )
				.catch( function () {
					showNotice( noticeContainer, settings.i18n.requestFailed, false );
				} )
				.finally( function () {
					setSaving( false );
				} );
		} );
	}

	bindToggle( 'weship_acs_sync_ccp_enabled', '.weship-acs-sync-ccp-config' );
	bindToggle( 'weship_acs_sync_tags_enabled', '.weship-acs-sync-tags-config' );
	bindAjaxSave( window.weshipAcsSyncSettings || null );
} )();
