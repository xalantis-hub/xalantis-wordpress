/**
 * Xalantis for WordPress — Gutenberg Block Editor registrations for all 9 Xalantis dynamic blocks.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.blocks || ! wp.element || ! wp.blockEditor || ! wp.components ) {
		return;
	}

	var registerBlockType = wp.blocks.registerBlockType;
	var el = wp.element.createElement;
	var Fragment = wp.element.Fragment;
	var InspectorControls = wp.blockEditor.InspectorControls;
	var useBlockProps = wp.blockEditor.useBlockProps;
	var PanelBody = wp.components.PanelBody;
	var TextControl = wp.components.TextControl;
	var SelectControl = wp.components.SelectControl;
	var ToggleControl = wp.components.ToggleControl;
	var Placeholder = wp.components.Placeholder;
	var ServerSideRender = wp.serverSideRender;
	var __ = wp.i18n ? wp.i18n.__ : function ( s ) { return s; };

	function renderPreview( blockName, attributes, fallbackTitle, fallbackHint ) {
		if ( ServerSideRender ) {
			return el( ServerSideRender, {
				block: blockName,
				attributes: attributes,
				EmptyResponsePlaceholder: function () {
					return el(
						Placeholder,
						{ icon: 'admin-links', label: fallbackTitle },
						el( 'p', null, fallbackHint )
					);
				}
			} );
		}

		return el(
			Placeholder,
			{ icon: 'admin-links', label: fallbackTitle },
			el( 'p', null, fallbackHint )
		);
	}

	function defineXalantisBlock( config ) {
		registerBlockType( config.name, {
			apiVersion: 3,
			title: config.title,
			description: config.description,
			category: 'xalantis',
			icon: config.icon || 'businessman',
			keywords: config.keywords || [ 'xalantis' ],
			attributes: config.attributes || {},
			supports: { html: false },
			edit: function ( props ) {
				var blockProps = useBlockProps();
				return el(
					Fragment,
					null,
					el(
						InspectorControls,
						null,
						el(
							PanelBody,
							{ title: __( 'Xalantis Settings', 'xalantis' ), initialOpen: true },
							config.controls( props.attributes, props.setAttributes )
						)
					),
					el(
						'div',
						blockProps,
						renderPreview( config.name, props.attributes, config.title, config.emptyHint )
					)
				);
			},
			save: function () {
				return null;
			}
		} );
	}

	defineXalantisBlock( {
		name: 'xalantis/support-widget',
		title: __( 'Xalantis — Support Widget', 'xalantis' ),
		description: __( 'Embeds your Xalantis Service Desk support portal iframe.', 'xalantis' ),
		icon: 'sos',
		keywords: [ 'xalantis', 'support', 'helpdesk', 'ticket' ],
		emptyHint: __( 'Connect Xalantis and authorise this site origin on your Public Hub Support surface (or set a Public Hub slug).', 'xalantis' ),
		attributes: {
			title: { type: 'string', default: '' },
			width: { type: 'number', default: 380 },
			height: { type: 'number', default: 680 },
			locale: { type: 'string', default: '' }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( TextControl, {
					key: 'title',
					label: __( 'Iframe title', 'xalantis' ),
					value: attrs.title || '',
					onChange: function ( v ) { setAttrs( { title: v } ); }
				} ),
				el( TextControl, {
					key: 'width',
					type: 'number',
					label: __( 'Width (px)', 'xalantis' ),
					value: attrs.width || 380,
					onChange: function ( v ) { setAttrs( { width: parseInt( v, 10 ) || 380 } ); }
				} ),
				el( TextControl, {
					key: 'height',
					type: 'number',
					label: __( 'Height (px)', 'xalantis' ),
					value: attrs.height || 680,
					onChange: function ( v ) { setAttrs( { height: parseInt( v, 10 ) || 680 } ); }
				} ),
				el( SelectControl, {
					key: 'locale',
					label: __( 'Language', 'xalantis' ),
					value: attrs.locale || '',
					options: [
						{ label: __( 'Automatic (WordPress language)', 'xalantis' ), value: '' },
						{ label: 'Français (fr)', value: 'fr' },
						{ label: 'English (en)', value: 'en' },
						{ label: 'Español (es)', value: 'es' },
						{ label: 'Deutsch (de)', value: 'de' },
						{ label: 'Português (pt)', value: 'pt' },
						{ label: 'Italiano (it)', value: 'it' },
						{ label: 'Nederlands (nl)', value: 'nl' },
						{ label: 'العربية (ar)', value: 'ar' }
					],
					onChange: function ( v ) { setAttrs( { locale: v } ); }
				} )
			];
		}
	} );

	defineXalantisBlock( {
		name: 'xalantis/newsletter',
		title: __( 'Xalantis — Newsletter (Double Opt-in)', 'xalantis' ),
		description: __( 'Collects GDPR double opt-in newsletter sign-ups into Xalantis CRM.', 'xalantis' ),
		icon: 'email-alt',
		keywords: [ 'xalantis', 'newsletter', 'crm', 'marketing' ],
		emptyHint: __( 'Connect Xalantis with an API key granting the crm:collect scope.', 'xalantis' ),
		attributes: {
			button_label: { type: 'string', default: '' },
			topic_uuid: { type: 'string', default: '' },
			audience_uuid: { type: 'string', default: '' },
			consent_text: { type: 'string', default: '' },
			show_name: { type: 'boolean', default: false }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( TextControl, {
					key: 'button_label',
					label: __( 'Button label', 'xalantis' ),
					value: attrs.button_label || '',
					onChange: function ( v ) { setAttrs( { button_label: v } ); }
				} ),
				el( ToggleControl, {
					key: 'show_name',
					label: __( 'Ask for first and last name', 'xalantis' ),
					checked: Boolean( attrs.show_name ),
					onChange: function ( v ) { setAttrs( { show_name: Boolean( v ) } ); }
				} ),
				el( TextControl, {
					key: 'topic_uuid',
					label: __( 'Communication Topic UUID (optional)', 'xalantis' ),
					value: attrs.topic_uuid || '',
					onChange: function ( v ) { setAttrs( { topic_uuid: v } ); }
				} ),
				el( TextControl, {
					key: 'audience_uuid',
					label: __( 'Static Segment UUID (optional)', 'xalantis' ),
					value: attrs.audience_uuid || '',
					onChange: function ( v ) { setAttrs( { audience_uuid: v } ); }
				} ),
				el( TextControl, {
					key: 'consent_text',
					label: __( 'Custom GDPR consent text (optional)', 'xalantis' ),
					value: attrs.consent_text || '',
					onChange: function ( v ) { setAttrs( { consent_text: v } ); }
				} )
			];
		}
	} );

	defineXalantisBlock( {
		name: 'xalantis/contact-form',
		title: __( 'Xalantis — Contact & Support Form', 'xalantis' ),
		description: __( 'Delivers contact leads to Xalantis CRM or support requests to Service Desk.', 'xalantis' ),
		icon: 'feedback',
		keywords: [ 'xalantis', 'contact', 'lead', 'crm', 'ticket' ],
		emptyHint: __( 'Connect Xalantis with crm:write or tickets:write scope, or embed a Public Hub Lead Form.', 'xalantis' ),
		attributes: {
			mode: { type: 'string', default: 'crm' },
			form_slug: { type: 'string', default: '' },
			button_label: { type: 'string', default: '' },
			category_uuid: { type: 'string', default: '' },
			pipeline_uuid: { type: 'string', default: '' },
			stage_uuid: { type: 'string', default: '' },
			show_phone: { type: 'boolean', default: true },
			show_company: { type: 'boolean', default: true },
			newsletter_optin: { type: 'boolean', default: false }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( SelectControl, {
					key: 'mode',
					label: __( 'Destination', 'xalantis' ),
					value: attrs.mode || 'crm',
					options: [
						{ label: __( 'CRM Contact / Lead', 'xalantis' ), value: 'crm' },
						{ label: __( 'Service Desk Ticket', 'xalantis' ), value: 'ticket' },
						{ label: __( 'CRM Contact + Ticket', 'xalantis' ), value: 'both' },
						{ label: __( 'Public Hub Lead Form Embed', 'xalantis' ), value: 'lead_embed' }
					],
					onChange: function ( v ) { setAttrs( { mode: v } ); }
				} ),
				el( TextControl, {
					key: 'form_slug',
					label: __( 'Public Hub Lead Form Slug (for embed mode)', 'xalantis' ),
					value: attrs.form_slug || '',
					onChange: function ( v ) { setAttrs( { form_slug: v } ); }
				} ),
				el( TextControl, {
					key: 'button_label',
					label: __( 'Button label', 'xalantis' ),
					value: attrs.button_label || '',
					onChange: function ( v ) { setAttrs( { button_label: v } ); }
				} ),
				el( ToggleControl, {
					key: 'show_phone',
					label: __( 'Show phone field', 'xalantis' ),
					checked: attrs.show_phone !== false,
					onChange: function ( v ) { setAttrs( { show_phone: Boolean( v ) } ); }
				} ),
				el( ToggleControl, {
					key: 'show_company',
					label: __( 'Show company field', 'xalantis' ),
					checked: attrs.show_company !== false,
					onChange: function ( v ) { setAttrs( { show_company: Boolean( v ) } ); }
				} ),
				el( ToggleControl, {
					key: 'newsletter_optin',
					label: __( 'Include optional newsletter checkbox', 'xalantis' ),
					checked: Boolean( attrs.newsletter_optin ),
					onChange: function ( v ) { setAttrs( { newsletter_optin: Boolean( v ) } ); }
				} ),
				el( TextControl, {
					key: 'category_uuid',
					label: __( 'Ticket Category UUID (optional)', 'xalantis' ),
					value: attrs.category_uuid || '',
					onChange: function ( v ) { setAttrs( { category_uuid: v } ); }
				} ),
				el( TextControl, {
					key: 'pipeline_uuid',
					label: __( 'CRM Pipeline UUID (optional)', 'xalantis' ),
					value: attrs.pipeline_uuid || '',
					onChange: function ( v ) { setAttrs( { pipeline_uuid: v } ); }
				} ),
				el( TextControl, {
					key: 'stage_uuid',
					label: __( 'CRM Stage UUID (optional)', 'xalantis' ),
					value: attrs.stage_uuid || '',
					onChange: function ( v ) { setAttrs( { stage_uuid: v } ); }
				} )
			];
		}
	} );

	defineXalantisBlock( {
		name: 'xalantis/form',
		title: __( 'Xalantis — Form Embed', 'xalantis' ),
		description: __( 'Embeds a published Xalantis Form (/f/{slug}/embed).', 'xalantis' ),
		icon: 'clipboard',
		keywords: [ 'xalantis', 'form', 'survey', 'questionnaire' ],
		emptyHint: __( 'Enter the slug of a published Xalantis Form in the block settings.', 'xalantis' ),
		attributes: {
			slug: { type: 'string', default: '' },
			height: { type: 'number', default: 640 },
			title: { type: 'string', default: '' }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( TextControl, {
					key: 'slug',
					label: __( 'Form slug', 'xalantis' ),
					help: __( 'Slug from /f/{slug} in Xalantis Forms.', 'xalantis' ),
					value: attrs.slug || '',
					onChange: function ( v ) { setAttrs( { slug: v } ); }
				} ),
				el( TextControl, {
					key: 'height',
					type: 'number',
					label: __( 'Height (px)', 'xalantis' ),
					value: attrs.height || 640,
					onChange: function ( v ) { setAttrs( { height: parseInt( v, 10 ) || 640 } ); }
				} ),
				el( TextControl, {
					key: 'title',
					label: __( 'Iframe title', 'xalantis' ),
					value: attrs.title || '',
					onChange: function ( v ) { setAttrs( { title: v } ); }
				} )
			];
		}
	} );

	defineXalantisBlock( {
		name: 'xalantis/booking',
		title: __( 'Xalantis — Calendar Booking', 'xalantis' ),
		description: __( 'Embeds Xalantis appointment scheduling or CRM commercial meeting links.', 'xalantis' ),
		icon: 'calendar-alt',
		keywords: [ 'xalantis', 'booking', 'calendar', 'meeting', 'rdv' ],
		emptyHint: __( 'Configure your Public Hub slug or meeting link to display booking slots.', 'xalantis' ),
		attributes: {
			public_slug: { type: 'string', default: '' },
			meeting_slug: { type: 'string', default: '' },
			offer_uuid: { type: 'string', default: '' },
			display: { type: 'string', default: 'inline' },
			button_label: { type: 'string', default: '' },
			height: { type: 'number', default: 680 }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( SelectControl, {
					key: 'display',
					label: __( 'Display mode', 'xalantis' ),
					value: attrs.display || 'inline',
					options: [
						{ label: __( 'Inline calendar', 'xalantis' ), value: 'inline' },
						{ label: __( 'Modal CTA button', 'xalantis' ), value: 'modal' }
					],
					onChange: function ( v ) { setAttrs( { display: v } ); }
				} ),
				el( TextControl, {
					key: 'meeting_slug',
					label: __( 'CRM Meeting Link Slug (optional)', 'xalantis' ),
					value: attrs.meeting_slug || '',
					onChange: function ( v ) { setAttrs( { meeting_slug: v } ); }
				} ),
				el( TextControl, {
					key: 'offer_uuid',
					label: __( 'Booking Offer UUID (optional)', 'xalantis' ),
					value: attrs.offer_uuid || '',
					onChange: function ( v ) { setAttrs( { offer_uuid: v } ); }
				} ),
				el( TextControl, {
					key: 'button_label',
					label: __( 'Button label (modal mode)', 'xalantis' ),
					value: attrs.button_label || '',
					onChange: function ( v ) { setAttrs( { button_label: v } ); }
				} ),
				el( TextControl, {
					key: 'height',
					type: 'number',
					label: __( 'Height (px)', 'xalantis' ),
					value: attrs.height || 680,
					onChange: function ( v ) { setAttrs( { height: parseInt( v, 10 ) || 680 } ); }
				} )
			];
		}
	} );

	defineXalantisBlock( {
		name: 'xalantis/jobs',
		title: __( 'Xalantis — Job Openings (Careers)', 'xalantis' ),
		description: __( 'Displays live job offers from your Xalantis Careers feed with Schema.org JobPosting SEO.', 'xalantis' ),
		icon: 'id-alt',
		keywords: [ 'xalantis', 'jobs', 'careers', 'recruitment', 'rh' ],
		emptyHint: __( 'No published job offers found (or Public Hub Careers surface not enabled yet).', 'xalantis' ),
		attributes: {
			public_slug: { type: 'string', default: '' },
			limit: { type: 'number', default: 10 },
			department: { type: 'string', default: '' },
			schema: { type: 'boolean', default: true }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( TextControl, {
					key: 'limit',
					type: 'number',
					label: __( 'Maximum offers shown', 'xalantis' ),
					value: attrs.limit || 10,
					onChange: function ( v ) { setAttrs( { limit: parseInt( v, 10 ) || 10 } ); }
				} ),
				el( TextControl, {
					key: 'department',
					label: __( 'Filter by department (optional)', 'xalantis' ),
					value: attrs.department || '',
					onChange: function ( v ) { setAttrs( { department: v } ); }
				} ),
				el( ToggleControl, {
					key: 'schema',
					label: __( 'Output Schema.org JobPosting JSON-LD', 'xalantis' ),
					checked: attrs.schema !== false,
					onChange: function ( v ) { setAttrs( { schema: Boolean( v ) } ); }
				} )
			];
		}
	} );

	defineXalantisBlock( {
		name: 'xalantis/knowledge-base',
		title: __( 'Xalantis — Help Center & FAQ', 'xalantis' ),
		description: __( 'Renders searchable FAQ articles from your Xalantis Knowledge Base.', 'xalantis' ),
		icon: 'book-alt',
		keywords: [ 'xalantis', 'faq', 'knowledge', 'help', 'kb' ],
		emptyHint: __( 'Connect Xalantis with knowledge:read scope to render published articles.', 'xalantis' ),
		attributes: {
			category: { type: 'string', default: '' },
			limit: { type: 'number', default: 10 },
			show_search: { type: 'boolean', default: true },
			schema: { type: 'boolean', default: true }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( TextControl, {
					key: 'category',
					label: __( 'Category slug or UUID (optional)', 'xalantis' ),
					value: attrs.category || '',
					onChange: function ( v ) { setAttrs( { category: v } ); }
				} ),
				el( TextControl, {
					key: 'limit',
					type: 'number',
					label: __( 'Maximum articles', 'xalantis' ),
					value: attrs.limit || 10,
					onChange: function ( v ) { setAttrs( { limit: parseInt( v, 10 ) || 10 } ); }
				} ),
				el( ToggleControl, {
					key: 'show_search',
					label: __( 'Show live search bar', 'xalantis' ),
					checked: attrs.show_search !== false,
					onChange: function ( v ) { setAttrs( { show_search: Boolean( v ) } ); }
				} ),
				el( ToggleControl, {
					key: 'schema',
					label: __( 'Output Schema.org FAQPage JSON-LD', 'xalantis' ),
					checked: attrs.schema !== false,
					onChange: function ( v ) { setAttrs( { schema: Boolean( v ) } ); }
				} )
			];
		}
	} );

	defineXalantisBlock( {
		name: 'xalantis/status-badge',
		title: __( 'Xalantis — Service Status Badge', 'xalantis' ),
		description: __( 'Shows real-time operational status from your Xalantis Status Page.', 'xalantis' ),
		icon: 'yes-alt',
		keywords: [ 'xalantis', 'status', 'uptime', 'incident' ],
		emptyHint: __( 'Publish your Xalantis Service Desk Status surface to display the live badge.', 'xalantis' ),
		attributes: {
			public_slug: { type: 'string', default: '' }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( TextControl, {
					key: 'public_slug',
					label: __( 'Public Hub slug override (optional)', 'xalantis' ),
					value: attrs.public_slug || '',
					onChange: function ( v ) { setAttrs( { public_slug: v } ); }
				} )
			];
		}
	} );

	defineXalantisBlock( {
		name: 'xalantis/events',
		title: __( 'Xalantis — Prospect Events', 'xalantis' ),
		description: __( 'Embeds your Xalantis B2B event registration surface.', 'xalantis' ),
		icon: 'megaphone',
		keywords: [ 'xalantis', 'events', 'webinar', 'registration' ],
		emptyHint: __( 'Configure your Public Hub slug and optional event slug.', 'xalantis' ),
		attributes: {
			public_slug: { type: 'string', default: '' },
			event_slug: { type: 'string', default: '' },
			height: { type: 'number', default: 640 }
		},
		controls: function ( attrs, setAttrs ) {
			return [
				el( TextControl, {
					key: 'event_slug',
					label: __( 'Event slug (optional)', 'xalantis' ),
					value: attrs.event_slug || '',
					onChange: function ( v ) { setAttrs( { event_slug: v } ); }
				} ),
				el( TextControl, {
					key: 'height',
					type: 'number',
					label: __( 'Height (px)', 'xalantis' ),
					value: attrs.height || 640,
					onChange: function ( v ) { setAttrs( { height: parseInt( v, 10 ) || 640 } ); }
				} )
			];
		}
	} );
}( window.wp ) );
