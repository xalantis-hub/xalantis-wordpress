/**
 * Xalantis for WordPress — Cache-safe UTM attribution, AJAX forms, Live Chat triggers & Booking modal.
 */
( function () {
	'use strict';

	var COOKIE_NAME = 'xalantis_attribution';
	var TRACKED_PARAMS = [ 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid' ];

	function readAttributionCookie() {
		var match = document.cookie.match( new RegExp( '(?:^|; )' + COOKIE_NAME + '=([^;]*)' ) );
		if ( ! match ) {
			return null;
		}
		try {
			return JSON.parse( decodeURIComponent( match[ 1 ] ) );
		} catch ( err ) {
			return null;
		}
	}

	function captureMarketingAttribution() {
		if ( ! window.URLSearchParams ) {
			return;
		}
		var params = new URLSearchParams( window.location.search );
		var existing = readAttributionCookie();
		var foundParam = false;
		var data = existing && typeof existing === 'object' ? existing : {};

		for ( var i = 0; i < TRACKED_PARAMS.length; i++ ) {
			var key = TRACKED_PARAMS[ i ];
			var val = params.get( key );
			if ( val ) {
				data[ key ] = val.slice( 0, 150 );
				foundParam = true;
			}
		}

		if ( ! existing ) {
			data.landing_page = window.location.href.slice( 0, 500 );
			if ( document.referrer && document.referrer.indexOf( window.location.origin ) !== 0 ) {
				data.initial_referrer = document.referrer.slice( 0, 500 );
				foundParam = true;
			}
		}

		if ( foundParam ) {
			var maxAge = 30 * 24 * 60 * 60;
			var secure = window.location.protocol === 'https:' ? '; Secure' : '';
			document.cookie = COOKIE_NAME + '=' + encodeURIComponent( JSON.stringify( data ) ) + '; path=/; max-age=' + maxAge + '; SameSite=Lax' + secure;
		}
	}

	function bindAjaxForms() {
		var forms = document.querySelectorAll( 'form.xalantis-form[data-xalantis-rest]' );
		forms.forEach( function ( form ) {
			if ( form.dataset.xalantisBound === '1' ) {
				return;
			}
			form.dataset.xalantisBound = '1';

			form.addEventListener( 'submit', function ( event ) {
				if ( ! window.fetch ) {
					return;
				}
				event.preventDefault();

				var endpoint = form.getAttribute( 'data-xalantis-rest' );
				var feedback = form.querySelector( '.xalantis-inline-feedback' );
				var submitBtn = form.querySelector( 'button[type="submit"]' );
				var formData = new FormData( form );
				var payload = { source_url: window.location.href };

				formData.forEach( function ( value, key ) {
					payload[ key ] = value;
				} );

				if ( ! payload.xalantis_locale && document.documentElement && document.documentElement.lang ) {
					payload.xalantis_locale = document.documentElement.lang.slice( 0, 20 );
				}

				var attribution = readAttributionCookie();
				if ( attribution ) {
					payload.attribution = attribution;
				}

				form.setAttribute( 'aria-busy', 'true' );
				if ( submitBtn ) {
					submitBtn.disabled = true;
				}
				if ( feedback ) {
					feedback.hidden = true;
					feedback.classList.remove( 'is-error' );
				}

				window.fetch( endpoint, {
					method: 'POST',
					headers: {
						'Content-Type': 'application/json',
						Accept: 'application/json'
					},
					body: JSON.stringify( payload ),
					credentials: 'same-origin'
				} )
					.then( function ( response ) {
						return response.json().then( function ( body ) {
							return { ok: response.ok, body: body };
						} );
					} )
					.then( function ( result ) {
						var ok = result.ok && result.body && result.body.success === true;
						var msg = result.body && result.body.message ? result.body.message : '';
						if ( feedback && msg ) {
							feedback.textContent = msg;
							feedback.classList.toggle( 'is-error', ! ok );
							feedback.hidden = false;
						}
						if ( ok ) {
							form.reset();
						}
					} )
					.catch( function () {
						// Fallback to native HTML submission if REST API is unreachable.
						form.removeAttribute( 'data-xalantis-rest' );
						form.submit();
					} )
					.finally( function () {
						form.removeAttribute( 'aria-busy' );
						if ( submitBtn ) {
							submitBtn.disabled = false;
						}
					} );
			} );
		} );
	}

	function setLiveChatTriggersHidden( hidden ) {
		var triggers = document.querySelectorAll( '[data-xalantis-open-chat]' );
		triggers.forEach( function ( trigger ) {
			var wrap = trigger.parentElement && trigger.parentElement.classList.contains( 'xalantis-block-wrap' ) && trigger.parentElement.children.length === 1
				? trigger.parentElement
				: trigger;
			wrap.hidden = hidden;
		} );
	}

	function syncLiveChatTriggers() {
		window.addEventListener( 'xalantis:livechat:unavailable', function () {
			setLiveChatTriggersHidden( true );
		} );
		window.addEventListener( 'xalantis:livechat:ready', function () {
			setLiveChatTriggersHidden( false );
		} );
		if ( window.$xalantisChat && typeof window.$xalantisChat.getState === 'function' ) {
			var chatState = window.$xalantisChat.getState();
			if ( chatState && chatState.unavailableUntil > Date.now() ) {
				setLiveChatTriggersHidden( true );
			}
		}
	}

	function bindInteractiveTriggers() {
		document.addEventListener( 'click', function ( event ) {
			var chatTrigger = event.target.closest ? event.target.closest( '[data-xalantis-open-chat]' ) : null;
			if ( chatTrigger && window.$xalantisChat && typeof window.$xalantisChat.toggle === 'function' ) {
				event.preventDefault();
				window.$xalantisChat.toggle( true );
				return;
			}

			var modalTrigger = event.target.closest ? event.target.closest( '[data-xalantis-booking-target]' ) : null;
			if ( modalTrigger ) {
				var dialogId = modalTrigger.getAttribute( 'data-xalantis-booking-target' );
				var dialog = dialogId ? document.getElementById( dialogId ) : null;
				if ( dialog && typeof dialog.showModal === 'function' ) {
					event.preventDefault();
					var lazyFrame = dialog.querySelector( 'iframe[data-src]' );
					if ( lazyFrame ) {
						lazyFrame.setAttribute( 'src', lazyFrame.getAttribute( 'data-src' ) );
						lazyFrame.removeAttribute( 'data-src' );
					}
					dialog.showModal();
				}
				return;
			}

			var closeTrigger = event.target.closest ? event.target.closest( '[data-xalantis-dialog-close]' ) : null;
			if ( closeTrigger ) {
				var parentDialog = closeTrigger.closest( 'dialog' );
				if ( parentDialog && typeof parentDialog.close === 'function' ) {
					parentDialog.close();
				}
			}
		} );
	}

	function bindKnowledgeSearch() {
		var inputs = document.querySelectorAll( 'input[data-xalantis-kb-endpoint]' );
		inputs.forEach( function ( input ) {
			var timer = null;
			var container = input.closest( '.xalantis-kb' );
			var list = container ? container.querySelector( '.xalantis-kb-list' ) : null;
			var initialHtml = list ? list.innerHTML : '';

			input.addEventListener( 'input', function () {
				clearTimeout( timer );
				var query = input.value.trim();
				if ( ! list ) {
					return;
				}
				if ( query.length < 2 ) {
					list.innerHTML = initialHtml;
					return;
				}
				timer = setTimeout( function () {
					var endpoint = input.getAttribute( 'data-xalantis-kb-endpoint' );
					var url = endpoint + ( endpoint.indexOf( '?' ) >= 0 ? '&' : '?' ) + 'q=' + encodeURIComponent( query );
					if ( url.indexOf( 'locale=' ) < 0 && document.documentElement && document.documentElement.lang ) {
						url += '&locale=' + encodeURIComponent( document.documentElement.lang.slice( 0, 20 ) );
					}
					window.fetch( url, { headers: { Accept: 'application/json' } } )
						.then( function ( r ) { return r.ok ? r.json() : null; } )
						.then( function ( data ) {
							if ( ! data || ! Array.isArray( data.items ) ) {
								return;
							}
							list.innerHTML = '';
							if ( data.items.length === 0 ) {
								var empty = document.createElement( 'p' );
								empty.className = 'xalantis-kb-empty';
								empty.textContent = data.empty_message || 'No matching articles found.';
								list.appendChild( empty );
								return;
							}
							data.items.forEach( function ( item ) {
								var details = document.createElement( 'details' );
								details.className = 'xalantis-kb-item';
								var summary = document.createElement( 'summary' );
								summary.textContent = item.title || '';
								var body = document.createElement( 'div' );
								body.className = 'xalantis-kb-item-body';
								var excerpt = document.createElement( 'p' );
								excerpt.textContent = item.excerpt || '';
								body.appendChild( excerpt );
								if ( item.url ) {
									var link = document.createElement( 'a' );
									link.href = item.url;
									link.target = '_blank';
									link.rel = 'noopener noreferrer';
									link.textContent = data.read_more_label || 'Read full article';
									body.appendChild( link );
								}
								details.appendChild( summary );
								details.appendChild( body );
								list.appendChild( details );
							} );
						} )
						.catch( function () {} );
				}, 250 );
			} );
		} );
	}

	function init() {
		captureMarketingAttribution();
		bindAjaxForms();
		syncLiveChatTriggers();
		bindInteractiveTriggers();
		bindKnowledgeSearch();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', init );
	} else {
		init();
	}
}() );
