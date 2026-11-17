/**
 * ArraySubs — Elementor editor control view.
 *
 * Registers the `arraysubs_ajax_select` control: a searchable, AJAX-backed
 * Select2 that queries the ArraySubs select-options REST endpoint. Each control
 * passes its endpoint config through the `arraysubs_select` model attribute,
 * e.g. { type: 'products', query: { product_type: 'subscription' } }.
 *
 * Note: `type` is the dispatcher route; any filter (e.g. subscription-only) must
 * ride on a separate key such as `product_type` so it cannot clobber the route.
 *
 * Requests prefer wp.apiFetch (its nonce middleware is refreshed by the editor
 * heartbeat, so long sessions don't break) and fall back to jQuery.ajax.
 */
( function ( $ ) {
	'use strict';

	/**
	 * Perform a select-options request, preferring wp.apiFetch for nonce safety.
	 *
	 * @param {Object} data Query params.
	 * @return {Promise} Resolves with the parsed JSON response.
	 */
	function arraysubsRequest( data ) {
		var settings = window.ArraySubsElementor || {};

		if ( window.wp && wp.apiFetch && settings.path ) {
			return wp.apiFetch( { path: settings.path + '?' + $.param( data ) } );
		}

		return Promise.resolve(
			$.ajax( {
				url: settings.restUrl,
				dataType: 'json',
				headers: { 'X-WP-Nonce': settings.nonce },
				data: data,
			} )
		);
	}

	/**
	 * Login is required by each configured condition, including a zero spend.
	 * Feature child controls count only once a feature has been selected.
	 */
	function hasAccessConditions( settings ) {
		var fields = [
			'arraysubs_status',
			'arraysubs_products',
			'arraysubs_variations',
			'arraysubs_purchased',
			'arraysubs_roles',
			'arraysubs_feature',
		];

		if ( fields.some( function ( name ) {
			var value = settings.get( name );
			return ( Array.isArray( value ) ? value : [ value ] ).some( function ( item ) {
				return item !== undefined && item !== null && String( item ).trim() !== '';
			} );
		} ) ) {
			return true;
		}

		var lifetime = settings.get( 'arraysubs_lifetime_spent' );
		return lifetime !== undefined && lifetime !== null &&
			String( lifetime ).trim() !== '' && isFinite( Number( lifetime ) );
	}

	function hasOwn( value, key ) {
		return Object.prototype.hasOwnProperty.call( value, key );
	}

	/** Match PHP's integer version cast, including imported numeric prefixes. */
	function accessVersion( value ) {
		if ( value === null || value === undefined || value === false ) {
			return 0;
		}
		if ( typeof value === 'object' ) {
			return Object.keys( value ).length ? 1 : 0;
		}
		if ( value === true ) {
			return 1;
		}
		if ( typeof value === 'number' ) {
			if ( ! isFinite( value ) ) {
				return 0;
			}
			// JSON numbers outside PHP_INT_MAX are decoded as floats; PHP's
			// cast wraps them to a signed native integer rather than clamping.
			var modulus = BigInt( 2 ) ** BigInt( 64 );
			var integer = BigInt( Math.trunc( value ) ) % modulus;
			if ( integer >= BigInt( 2 ) ** BigInt( 63 ) ) {
				integer -= modulus;
			}
			if ( integer < -( BigInt( 2 ) ** BigInt( 63 ) ) ) {
				integer += modulus;
			}
			return Number( integer );
		}
		var prefix = String( value ).match( /^[\t\n\r\f\v ]*[+-]?(?:\d+\.?\d*|\.\d+)(?:e[+-]?\d+)?/i );
		var number = prefix ? Number( prefix[ 0 ] ) : 0;
		return isFinite( number ) ? Math.trunc( number ) : 0;
	}

	function isLegacyRaw( raw ) {
		var version = accessVersion( raw.arraysubs_access_version );
		if ( version >= 2 ) {
			return false;
		}
		if ( version === 1 ||
			[ 'arraysubs_mode', 'arraysubs_vis_show', 'arraysubs_vis_fallback' ].some( function ( key ) { return hasOwn( raw, key ); } ) ) {
			return true;
		}
		if ( hasOwn( raw, 'arraysubs_custom_message_enabled' ) || hasOwn( raw, 'arraysubs_use_default_message' ) ) {
			return false;
		}
		return Object.keys( raw ).some( function ( key ) { return key.indexOf( 'arraysubs_' ) === 0; } );
	}

	/** Capture field presence before defaults can turn an old message off. */
	function ensureAccessFormat( view ) {
		var settings = view.container.settings;
		if ( ! settings.arraySubsOriginalSettings ) {
			var source = ( window.ArraySubsElementor || {} ).savedSettings || {};
			var id = view.container.id || view.container.model.get( 'id' );
			var raw = hasOwn( source, id ) ? source[ id ] : settings.toJSON( { remove: [ 'default' ] } );
			settings.arraySubsOriginalSettings = $.extend( {}, raw );
			if ( ! hasOwn( raw, 'arraysubs_custom_message_enabled' ) && hasOwn( raw, 'arraysubs_use_default_message' ) ) {
				// Project the inverse transitional choice into today's positive
				// control without changing the effective message or access format.
				settings.set( 'arraysubs_custom_message_enabled', raw.arraysubs_use_default_message === 'yes' ? '' : 'yes', { silent: true } );
			}
			// Explicit empty/off choices must survive Elementor's default pruning.
			[ 'arraysubs_custom_message_enabled', 'arraysubs_use_default_message' ].forEach( function ( key ) {
				if ( ( hasOwn( raw, key ) || ( key === 'arraysubs_custom_message_enabled' && hasOwn( raw, 'arraysubs_use_default_message' ) ) ) && settings.controls[ key ] ) {
					settings.controls[ key ] = $.extend( {}, settings.controls[ key ], { save_default: true } );
				}
			} );
			// Identify from original fields, never a defaulted or merely nonzero
			// marker. Canonical strings also satisfy native control conditions.
			// A format the loaded element already records (a converted or an
			// earlier-prepared draft) wins over the saved map, which can lag
			// behind the document the editor shows.
			var loaded = accessVersion( settings.get( 'arraysubs_access_version' ) );
			var legacy = loaded >= 2 ? false : ( loaded === 1 || isLegacyRaw( raw ) );
			settings.set( 'arraysubs_access_version', legacy ? '1' : '2', { silent: true } );
		}
		return Number( settings.get( 'arraysubs_access_version' ) ) < 2;
	}

	/**
	 * Prepare the complete document before any ordinary save. Control views are
	 * lazy: editing a child heading must preserve its unopened ancestor's format
	 * and explicit off choices just as opening the restriction panel does.
	 */
	function prepareAccessDocument() {
		var collections = new WeakSet();
		function prepareElement( model ) {
			var settings = model.get( 'settings' );
			if ( model.get( 'elType' ) === 'container' && settings && settings.controls ) {
				ensureAccessFormat( { container: { id: model.get( 'id' ), model: model, settings: settings } } );
			}
			prepareCollection( model.get( 'elements' ) );
		}
		function prepareCollection( collection ) {
			if ( ! collection || typeof collection.each !== 'function' || collections.has( collection ) ) {
				return;
			}
			collections.add( collection );
			collection.each( prepareElement );
			collection.on( 'add', prepareElement );
			collection.on( 'reset', function () { collection.each( prepareElement ); } );
		}
		prepareCollection( elementor.elements );
	}

	function register() {
		if (
			typeof elementor === 'undefined' ||
			! elementor.modules ||
			! elementor.modules.controls ||
			! elementor.modules.controls.Select2 ||
			! elementor.modules.controls.Switcher
		) {
			return false;
		}

		var Select2View = elementor.modules.controls.Select2;
		var adminColorClass = ( window.ArraySubsElementor || {} ).adminColorClass;
		if ( adminColorClass && /^admin-color-[a-z0-9_-]+$/i.test( adminColorClass ) ) {
			document.body.classList.add( adminColorClass );
		}

		var AjaxSelectView = Select2View.extend( {
			/**
			 * Endpoint config for this control instance.
			 */
			getArraySubsConfig: function () {
				return this.model.get( 'arraysubs_select' ) || {};
			},

			/**
			 * Merge AJAX options into the base Select2 config.
			 */
			getSelect2Options: function () {
				var base = Select2View.prototype.getSelect2Options.apply( this, arguments ) || {},
					cfg = this.getArraySubsConfig();

				return $.extend( {}, base, {
					minimumInputLength: 0,
					width: '100%',
					dropdownCssClass: 'arraysubs-elementor-select-results',
					ajax: {
						delay: 250,
						data: function ( params ) {
							var data = { type: cfg.type, search: params.term || '' };
							if ( cfg.query ) {
								$.each( cfg.query, function ( key, val ) {
									data[ key ] = val;
								} );
							}
							return data;
						},
						transport: function ( params, success, failure ) {
							arraysubsRequest( params.data )
								.then( success )
								.catch( failure || function () {} );
							return { abort: function () {} };
						},
						processResults: function ( response ) {
							var rows = ( response && ( response.data || response.options ) ) || [];
							return {
								results: $.map( rows, function ( option ) {
									return { id: String( option.value ), text: option.label };
								} ),
							};
						},
						cache: true,
					},
				} );
			},

			/**
			 * After the base view is ready, backfill labels for saved values so
			 * the chips render (AJAX selects have no preloaded <option> list).
			 *
			 * The base Select2 onReady() is a deprecated no-op in Elementor 4.x,
			 * so it is intentionally not chained here.
			 */
			onReady: function () {
				this.preloadSelectedLabels();
			},

			preloadSelectedLabels: function () {
				var self = this,
					cfg = this.getArraySubsConfig(),
					value = this.getControlValue();

				value = _.isArray( value ) ? value : ( value ? [ value ] : [] );

				var missing = _.filter( value, function ( id ) {
					return id && ! self.ui.select.find( 'option' ).filter( function () {
						return this.value === String( id );
					} ).length;
				} );

				if ( ! missing.length ) {
					return;
				}

				var data = { type: cfg.type, include: missing.join( ',' ) };
				if ( cfg.query ) {
					$.each( cfg.query, function ( key, val ) {
						data[ key ] = val;
					} );
				}

				arraysubsRequest( data ).then( function ( response ) {
					if ( self.isDestroyed ) {
						return;
					}
					var selected = self.getControlValue();
					selected = ( Array.isArray( selected ) ? selected : [ selected ] ).map( String );
					var requested = missing.map( String );
					var rows = ( response && ( response.data || response.options ) ) || [];
					$.each( rows, function ( index, option ) {
						// Some routes return their full option list for an include
						// request. Only the requested, still-selected IDs belong here.
						if ( requested.indexOf( String( option.value ) ) === -1 || selected.indexOf( String( option.value ) ) === -1 ) {
							return;
						}
						if ( ! self.ui.select.find( 'option' ).filter( function () {
							return this.value === String( option.value );
						} ).length ) {
							self.ui.select.append( new Option( option.label, option.value, true, true ) );
						}
					} );
					// Refresh Select2 UI without re-saving the model.
					self.ui.select.trigger( 'change.select2' );
				} );
			},
		} );

		elementor.addControlView( 'arraysubs_ajax_select', AjaxSelectView );

		var BaseView = elementor.modules.controls.Base;
		var CompatibilityView = BaseView.extend( {
			events: { 'click [data-arraysubs-convert]': 'convertLegacy' },
			initialize: function () {
				BaseView.prototype.initialize.apply( this, arguments );
				ensureAccessFormat( this );
				this.listenTo( this.container.settings, 'change', this.refreshCompatibility );
			},
			onRender: function () {
				BaseView.prototype.onRender.apply( this, arguments );
				this.refreshCompatibility();
			},
			refreshCompatibility: function () {
				var settings = this.container.settings;
				var legacy = ensureAccessFormat( this );
				this.$el.toggleClass( 'arraysubs-compatibility-current', ! legacy );
				if ( ! legacy ) {
					return;
				}
				var text = ( window.ArraySubsElementor || {} ).compatibility || {};
				var summary = text.conditions;
				if ( settings.get( 'arraysubs_login_required' ) === 'yes' ) {
					summary = text.loginOnly;
				} else if ( settings.get( 'arraysubs_mode' ) === 'visibility' ) {
					summary = settings.get( 'arraysubs_vis_show' ) === 'logged_out' ? text.loggedOut : text.loggedIn;
				}
				this.$( '[data-arraysubs-legacy-summary]' ).text( summary || '' );
			},
			convertLegacy: function ( event ) {
				event.preventDefault();
				var settings = this.container.settings;
				if ( ! ensureAccessFormat( this ) ) {
					return;
				}
				var raw = settings.arraySubsOriginalSettings;
				var visibility = settings.get( 'arraysubs_mode' ) === 'visibility';
				var loginOnly = settings.get( 'arraysubs_login_required' ) === 'yes';
				var custom = hasOwn( raw, 'arraysubs_custom_message_enabled' )
					? raw.arraysubs_custom_message_enabled === 'yes'
					: ( ! hasOwn( raw, 'arraysubs_use_default_message' ) || raw.arraysubs_use_default_message !== 'yes' );
				var values = {
					arraysubs_access_version: '2',
					arraysubs_login_required: 'yes',
					arraysubs_custom_message_enabled: custom ? 'yes' : '',
				};
				if ( visibility ) {
					values.arraysubs_message = settings.get( 'arraysubs_vis_fallback' ) || '';
				}
				if ( visibility || loginOnly ) {
					// These conditions were dormant under the original override.
					// Keep the conversion's initial audience login-only; the author
					// can deliberately add new conditions in the visible draft.
					[ 'status', 'products', 'variations', 'purchased', 'roles' ].forEach( function ( key ) {
						values[ 'arraysubs_' + key ] = [];
					} );
					values.arraysubs_lifetime_spent = '';
					values.arraysubs_feature = '';
					values.arraysubs_feature_value = '';
					values.arraysubs_feature_match = 'has';
					values.arraysubs_feature_op = 'gte';
					values.arraysubs_aggregation = 'sum';
				}
				$e.run( 'document/elements/settings', { container: this.container, settings: values } );
				// Native controls refresh programmatic changes through this
				// notification; otherwise a switched-on editor can show an off toggle.
				settings.setExternalChange( values );
			},
		} );
		elementor.addControlView( 'arraysubs_compatibility_notice', CompatibilityView );

		var SwitcherView = elementor.modules.controls.Switcher;
		var LoginSwitcherView = SwitcherView.extend( {
			initialize: function () {
				SwitcherView.prototype.initialize.apply( this, arguments );
				this.listenTo( this.container.settings, 'change', this.syncLoginRequirement );
			},

			onRender: function () {
				SwitcherView.prototype.onRender.apply( this, arguments );
				this.syncLoginRequirement();
			},

			syncLoginRequirement: function () {
				if ( this.syncingLoginRequirement ) {
					return;
				}
				if ( ensureAccessFormat( this ) ) {
					this.applySavedValue();
					this.$( 'input[data-setting="arraysubs_login_required"]' ).prop( 'disabled', false );
					return;
				}

				var required = hasAccessConditions( this.container.settings );
				if ( required && this.getControlValue() !== 'yes' ) {
					this.syncingLoginRequirement = true;
					try {
						// Use Elementor's settings command so this is saved and can
						// participate in the editor's ordinary change tracking.
						this.setValue( 'yes' );
					} finally {
						this.syncingLoginRequirement = false;
					}
				}

				this.applySavedValue();
				this.$( 'input[data-setting="arraysubs_login_required"]' )
					.prop( 'disabled', required )
					.attr( 'aria-disabled', required ? 'true' : 'false' );
			},
		} );

		// The "Translate message" button control hands the custom message HTML to
		// the shared translate dialog (admin/elementor-translate bundle).
		elementor.channels.editor.on( 'arraysubs:translate-message', function ( view ) {
			var settings = ( view && view.container && view.container.settings ) || ( view && view.elementSettingsModel );
			var host = window.arraySubsTranslateField;
			if ( ! settings || ! host ) {
				return;
			}
			host.open( {
				text: settings.get( 'arraysubs_message' ) || '',
				format: 'autop',
				multiline: true,
				title: ( window.ArraySubsElementor || {} ).translateTitle || 'Translate custom message',
			} );
		} );

		elementor.addControlView( 'arraysubs_login_switcher', LoginSwitcherView );
		elementor.on( 'document:loaded', prepareAccessDocument );
		prepareAccessDocument();
		return true;
	}

	if ( ! register() ) {
		$( window ).on( 'elementor:init', register );
	}
} )( jQuery );
