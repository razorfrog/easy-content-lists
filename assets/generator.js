/**
 * Easy Content Lists shortcode generator: builds the shortcode as options change, copies it,
 * and loads a live preview.
 */
( function () {
	'use strict';

	var data = window.rflistsGenerator;
	var form = document.getElementById( 'ecl-generator' );
	if ( ! data || ! form ) {
		return;
	}

	var output = document.getElementById( 'ecl-shortcode' );
	var copyButton = document.getElementById( 'ecl-copy' );
	var copyStatus = document.getElementById( 'ecl-copy-status' );
	var preview = document.getElementById( 'ecl-preview' );
	var sections = form.querySelectorAll( '.ecl-section' );
	var timer = null;
	var request = 0;

	function currentType() {
		var checked = form.querySelector( 'input[name="ecl-type"]:checked' );
		return checked ? checked.value : 'pages';
	}

	function currentSection() {
		return form.querySelector( '.ecl-section[data-type="' + currentType() + '"]' );
	}

	// Shortcode attribute values can't hold double quotes or square brackets.
	function clean( value ) {
		return String( value ).replace( /["\[\]]/g, '' ).trim();
	}

	function cleanIds( value ) {
		return String( value ).split( /[\s,]+/ ).filter( function ( id ) {
			return /^\d+$/.test( id );
		} ).join( ',' );
	}

	/**
	 * Reads one field: returns its value, or null when it is at the shortcode's default.
	 */
	function readField( el ) {
		var kind = el.getAttribute( 'data-kind' );
		var def = el.getAttribute( 'data-default' ) || '';
		var value;

		if ( 'group' === kind ) {
			if ( el.hidden ) {
				return null;
			}
			value = Array.prototype.map.call( el.querySelectorAll( 'input[type="checkbox"]:checked' ), function ( box ) {
				return box.value;
			} ).join( ',' );
		} else if ( 'message' === kind ) {
			var choice = el.querySelector( 'input[type="radio"]:checked' );
			if ( ! choice || 'default' === choice.value ) {
				return null;
			}
			if ( 'none' === choice.value ) {
				return '';
			}
			value = clean( el.querySelector( '.ecl-message-text' ).value );
			return '' === value ? null : value;
		} else if ( 'bool' === kind ) {
			value = el.checked ? 'true' : 'false';
		} else if ( 'ids' === kind ) {
			value = cleanIds( el.value );
		} else {
			value = clean( el.value );
		}

		return value === def ? null : value;
	}

	function collect() {
		var atts = {};
		var section = currentSection();
		if ( ! section ) {
			return atts;
		}
		section.querySelectorAll( '[data-attr]' ).forEach( function ( el ) {
			var value = readField( el );
			if ( null !== value ) {
				atts[ el.getAttribute( 'data-attr' ) ] = value;
			}
		} );

		// The posts list ignores a taxonomy without terms, and terms without a taxonomy.
		if ( 'posts' === currentType() && ( ! atts.taxonomy || ! atts.terms ) ) {
			delete atts.taxonomy;
			delete atts.terms;
		}
		return atts;
	}

	function buildShortcode( atts ) {
		var parts = [ data.shortcodes[ currentType() ] ];
		Object.keys( atts ).forEach( function ( name ) {
			parts.push( name + '="' + atts[ name ] + '"' );
		} );
		return '[' + parts.join( ' ' ) + ']';
	}

	function loadPreview( atts ) {
		var body = new FormData();
		var id = ++request;
		body.append( 'action', 'rflists_preview' );
		body.append( 'nonce', data.nonce );
		body.append( 'type', currentType() );
		Object.keys( atts ).forEach( function ( name ) {
			body.append( 'atts[' + name + ']', atts[ name ] );
		} );
		preview.setAttribute( 'aria-busy', 'true' );

		fetch( data.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body } )
			.then( function ( response ) {
				return response.json();
			} )
			.then( function ( json ) {
				if ( id !== request ) {
					return;
				}
				if ( ! json || ! json.success ) {
					throw new Error( 'preview' );
				}
				preview.innerHTML = json.data.html || '<p class="description">' + escapeHtml( data.i18n.empty ) + '</p>';
			} )
			.catch( function () {
				if ( id === request ) {
					preview.innerHTML = '<p class="description">' + escapeHtml( data.i18n.previewFail ) + '</p>';
				}
			} )
			.then( function () {
				if ( id === request ) {
					preview.removeAttribute( 'aria-busy' );
				}
			} );
	}

	function escapeHtml( text ) {
		var div = document.createElement( 'div' );
		div.textContent = text;
		return div.innerHTML;
	}

	function update() {
		var atts = collect();
		output.value = buildShortcode( atts );
		copyStatus.textContent = '';
		clearTimeout( timer );
		timer = setTimeout( function () {
			loadPreview( atts );
		}, 300 );
	}

	function showSection() {
		var type = currentType();
		sections.forEach( function ( section ) {
			section.hidden = section.getAttribute( 'data-type' ) !== type;
		} );
	}

	/* Posts: taxonomies that fit the post type, and their terms. */
	var postType = document.getElementById( 'ecl-posts-post_type' );
	var taxSelect = document.getElementById( 'ecl-posts-taxonomy' );
	var termsField = form.querySelector( '[data-terms]' );

	function fillTaxonomies() {
		var type = postType.value;
		var keep = taxSelect.value;
		while ( taxSelect.options.length > 1 ) {
			taxSelect.remove( 1 );
		}
		Object.keys( data.taxonomies ).forEach( function ( name ) {
			var tax = data.taxonomies[ name ];
			if ( -1 !== tax.types.indexOf( type ) ) {
				taxSelect.add( new Option( tax.label, name, false, name === keep ) );
			}
		} );
		fillTerms();
	}

	function fillTerms() {
		var tax = data.taxonomies[ taxSelect.value ];
		var list = termsField.querySelector( '.ecl-checklist' );
		var hint = termsField.querySelector( '.ecl-terms-hint' );
		list.textContent = '';
		termsField.hidden = ! tax;
		if ( ! tax ) {
			return;
		}
		tax.terms.forEach( function ( term ) {
			var label = document.createElement( 'label' );
			var box = document.createElement( 'input' );
			box.type = 'checkbox';
			box.value = term.slug;
			label.appendChild( box );
			label.appendChild( document.createTextNode( ' ' + term.name ) );
			list.appendChild( label );
		} );
		hint.textContent = tax.terms.length ? data.i18n.pickTerms : data.i18n.noTerms;
	}

	if ( postType && taxSelect && termsField ) {
		postType.addEventListener( 'change', fillTaxonomies );
		taxSelect.addEventListener( 'change', fillTerms );
		fillTaxonomies();
	}

	/* "When the list is empty": the message box is only usable with "Show this message". */
	function syncMessages() {
		form.querySelectorAll( '.ecl-message' ).forEach( function ( field ) {
			var choice = field.querySelector( 'input[type="radio"]:checked' );
			field.querySelector( '.ecl-message-text' ).disabled = ! choice || 'custom' !== choice.value;
		} );
	}

	form.addEventListener( 'change', function ( event ) {
		if ( 'ecl-type' === event.target.name ) {
			showSection();
		}
		syncMessages();
		update();
	} );
	form.addEventListener( 'input', update );

	copyButton.addEventListener( 'click', function () {
		var done = function () {
			copyStatus.textContent = data.i18n.copied;
		};
		// The older way works where the clipboard API is blocked (some browsers and embedded views).
		var fallback = function () {
			var copied = false;
			output.focus();
			output.select();
			try {
				copied = document.execCommand( 'copy' );
			} catch ( e ) {}
			copyStatus.textContent = copied ? data.i18n.copied : data.i18n.copyFailed;
		};
		if ( navigator.clipboard && window.isSecureContext ) {
			navigator.clipboard.writeText( output.value ).then( done, fallback );
			return;
		}
		fallback();
	} );

	output.addEventListener( 'focus', function () {
		output.select();
	} );

	showSection();
	syncMessages();
	update();
}() );
