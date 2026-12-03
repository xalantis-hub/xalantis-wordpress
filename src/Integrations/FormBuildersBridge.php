<?php
/**
 * Bridges third-party WordPress form builders to Xalantis CRM and Service Desk.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Integrations;

use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\UrlNormalizer;

defined( 'ABSPATH' ) || exit;

/**
 * Hooks into Contact Form 7, WPForms, Elementor Forms, Gravity Forms and Fluent Forms
 * when enabled in SiteSettings, mapping submitted fields to LeadTicketIntakeService.
 */
final class FormBuildersBridge {

	private const EMAIL_ALIASES = array( 'email', 'your-email', 'e-mail', 'courriel', 'mail', 'user_email', 'email_address' );

	private const FIRST_NAME_ALIASES = array( 'first_name', 'firstname', 'first-name', 'prenom', 'your-first-name' );

	private const LAST_NAME_ALIASES = array( 'last_name', 'lastname', 'last-name', 'nom_de_famille', 'your-last-name' );

	private const FULL_NAME_ALIASES = array( 'name', 'your-name', 'full_name', 'fullname', 'full-name', 'nom', 'nom_complet' );

	private const PHONE_ALIASES = array( 'phone', 'your-phone', 'tel', 'telephone', 'mobile', 'phone_number', 'numero' );

	private const COMPANY_ALIASES = array( 'company', 'your-company', 'entreprise', 'societe', 'organization', 'organisation' );

	private const SUBJECT_ALIASES = array( 'subject', 'your-subject', 'sujet', 'objet', 'topic' );

	private const MESSAGE_ALIASES = array( 'message', 'your-message', 'comments', 'commentaire', 'description', 'body', 'details' );

	private const OPTIN_ALIASES = array( 'newsletter', 'xalantis_newsletter', 'optin', 'opt-in', 'marketing_consent' );

	/**
	 * Site settings store.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Shared CRM & Ticket intake service.
	 *
	 * @var LeadTicketIntakeService
	 */
	private LeadTicketIntakeService $intake_service;

	/**
	 * Builds the form builders bridge.
	 *
	 * @param SiteSettings            $site_settings  Site settings.
	 * @param LeadTicketIntakeService $intake_service Shared intake service.
	 */
	public function __construct( SiteSettings $site_settings, LeadTicketIntakeService $intake_service ) {
		$this->site_settings  = $site_settings;
		$this->intake_service = $intake_service;
	}

	/**
	 * Registers submission hooks for every enabled form builder.
	 */
	public function register(): void {
		if ( $this->site_settings->is_form_bridge_enabled( 'cf7' ) ) {
			add_action( 'wpcf7_mail_sent', array( $this, 'handle_cf7' ), 10, 1 );
		}

		if ( $this->site_settings->is_form_bridge_enabled( 'wpforms' ) ) {
			add_action( 'wpforms_process_complete', array( $this, 'handle_wpforms' ), 10, 4 );
		}

		if ( $this->site_settings->is_form_bridge_enabled( 'elementor' ) ) {
			add_action( 'elementor_pro/forms/new_record', array( $this, 'handle_elementor' ), 10, 1 );
		}

		if ( $this->site_settings->is_form_bridge_enabled( 'gravityforms' ) ) {
			add_action( 'gform_after_submission', array( $this, 'handle_gravity_forms' ), 10, 2 );
		}

		if ( $this->site_settings->is_form_bridge_enabled( 'fluentforms' ) ) {
			add_action( 'fluentform/submission_inserted', array( $this, 'handle_fluent_forms' ), 10, 3 );
		}
	}

	/**
	 * Handles Contact Form 7 submissions (wpcf7_mail_sent).
	 *
	 * @param mixed $contact_form WPCF7_ContactForm instance.
	 */
	public function handle_cf7( $contact_form ): void {
		$posted_data = array();

		if ( class_exists( 'WPCF7_Submission' ) && is_callable( array( 'WPCF7_Submission', 'get_instance' ) ) ) {
			$submission = call_user_func( array( 'WPCF7_Submission', 'get_instance' ) );
			if ( is_object( $submission ) && method_exists( $submission, 'get_posted_data' ) ) {
				$raw = $submission->get_posted_data();
				if ( is_array( $raw ) ) {
					$posted_data = $raw;
				}
			}
		}

		$form_title = is_object( $contact_form ) && method_exists( $contact_form, 'title' )
			? (string) $contact_form->title()
			: 'Contact Form 7';

		$this->dispatch_flat_fields( 'cf7', $form_title, $posted_data );
	}

	/**
	 * Handles WPForms submissions (wpforms_process_complete).
	 *
	 * @param mixed $fields    Sanitized entry fields array.
	 * @param mixed $entry     Raw form submission.
	 * @param mixed $form_data Form configuration array.
	 * @param mixed $entry_id  Saved entry ID.
	 */
	public function handle_wpforms( $fields, $entry, $form_data, $entry_id ): void {
		unset( $entry, $entry_id );

		if ( ! is_array( $fields ) ) {
			return;
		}

		$flat = array();
		foreach ( $fields as $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$type  = isset( $field['type'] ) && is_string( $field['type'] ) ? strtolower( $field['type'] ) : '';
			$label = isset( $field['name'] ) && is_string( $field['name'] ) ? $field['name'] : '';
			$value = $field['value'] ?? '';

			if ( 'email' === $type && ! isset( $flat['email'] ) ) {
				$flat['email'] = $value;
			} elseif ( 'name' === $type && ! isset( $flat['name'] ) ) {
				$flat['name'] = $value;
			} elseif ( 'phone' === $type && ! isset( $flat['phone'] ) ) {
				$flat['phone'] = $value;
			} elseif ( 'textarea' === $type && ! isset( $flat['message'] ) ) {
				$flat['message'] = $value;
			} elseif ( '' !== $label ) {
				$flat[ $label ] = $value;
			}
		}

		$title = is_array( $form_data ) && isset( $form_data['settings']['form_title'] ) && is_string( $form_data['settings']['form_title'] )
			? $form_data['settings']['form_title']
			: 'WPForms';

		$this->dispatch_flat_fields( 'wpforms', $title, $flat );
	}

	/**
	 * Handles Elementor Pro Forms submissions (elementor_pro/forms/new_record).
	 *
	 * @param mixed $record Elementor Form_Record object.
	 */
	public function handle_elementor( $record ): void {
		if ( ! is_object( $record ) || ! method_exists( $record, 'get' ) ) {
			return;
		}

		$raw_fields = $record->get( 'fields' );
		if ( ! is_array( $raw_fields ) ) {
			return;
		}

		$flat = array();
		foreach ( $raw_fields as $id => $field ) {
			if ( ! is_array( $field ) ) {
				continue;
			}
			$key          = is_string( $id ) && '' !== $id ? $id : ( isset( $field['title'] ) && is_string( $field['title'] ) ? $field['title'] : '' );
			$flat[ $key ] = $field['value'] ?? '';
		}

		$form_name = method_exists( $record, 'get_form_settings' ) ? (string) $record->get_form_settings( 'form_name' ) : 'Elementor Form';
		$this->dispatch_flat_fields( 'elementor', '' !== $form_name ? $form_name : 'Elementor Form', $flat );
	}

	/**
	 * Handles Gravity Forms submissions (gform_after_submission).
	 *
	 * @param mixed $entry Gravity Forms entry array.
	 * @param mixed $form  Gravity Forms form array.
	 */
	public function handle_gravity_forms( $entry, $form ): void {
		if ( ! is_array( $entry ) || ! is_array( $form ) ) {
			return;
		}

		$flat        = array();
		$form_fields = isset( $form['fields'] ) && is_array( $form['fields'] ) ? $form['fields'] : array();

		foreach ( $form_fields as $field ) {
			$field_id = is_object( $field ) && isset( $field->id ) ? (string) $field->id : ( is_array( $field ) && isset( $field['id'] ) ? (string) $field['id'] : '' );
			$type     = is_object( $field ) && isset( $field->type ) ? (string) $field->type : ( is_array( $field ) && isset( $field['type'] ) ? (string) $field['type'] : '' );
			$label    = is_object( $field ) && isset( $field->label ) ? (string) $field->label : ( is_array( $field ) && isset( $field['label'] ) ? (string) $field['label'] : $field_id );

			if ( '' === $field_id ) {
				continue;
			}

			if ( 'name' === $type ) {
				$first = isset( $entry[ $field_id . '.3' ] ) ? (string) $entry[ $field_id . '.3' ] : '';
				$last  = isset( $entry[ $field_id . '.6' ] ) ? (string) $entry[ $field_id . '.6' ] : '';
				if ( '' !== $first || '' !== $last ) {
					$flat['first_name'] = $first;
					$flat['last_name']  = $last;
					continue;
				}
			}

			$val = $entry[ $field_id ] ?? '';
			if ( 'email' === $type && ! isset( $flat['email'] ) ) {
				$flat['email'] = $val;
			} elseif ( 'phone' === $type && ! isset( $flat['phone'] ) ) {
				$flat['phone'] = $val;
			} elseif ( 'textarea' === $type && ! isset( $flat['message'] ) ) {
				$flat['message'] = $val;
			} else {
				$flat[ $label ] = $val;
			}
		}

		$title = isset( $form['title'] ) && is_string( $form['title'] ) ? $form['title'] : 'Gravity Forms';
		$this->dispatch_flat_fields( 'gravityforms', $title, $flat );
	}

	/**
	 * Handles Fluent Forms submissions (fluentform/submission_inserted).
	 *
	 * @param mixed $entry_id  Inserted submission ID.
	 * @param mixed $form_data Associative array of submitted values.
	 * @param mixed $form      Fluent Forms model object.
	 */
	public function handle_fluent_forms( $entry_id, $form_data, $form ): void {
		unset( $entry_id );

		if ( ! is_array( $form_data ) ) {
			return;
		}

		$flat = $form_data;
		if ( isset( $form_data['names'] ) && is_array( $form_data['names'] ) ) {
			$flat['first_name'] = $form_data['names']['first_name'] ?? '';
			$flat['last_name']  = $form_data['names']['last_name'] ?? '';
			unset( $flat['names'] );
		}

		$title = is_object( $form ) && isset( $form->title ) && is_string( $form->title ) ? $form->title : 'Fluent Forms';
		$this->dispatch_flat_fields( 'fluentforms', $title, $flat );
	}

	/**
	 * Normalizes an arbitrary associative field map from any form builder and submits it to Xalantis.
	 *
	 * @param string                   $builder_slug Builder identifier (cf7, wpforms, elementor, gravityforms, fluentforms).
	 * @param string                   $form_title   Human-readable form title.
	 * @param array<int|string, mixed> $raw_fields   Key-value map of submitted fields.
	 */
	public function dispatch_flat_fields( string $builder_slug, string $form_title, array $raw_fields ): bool {
		$mapped = $this->normalize_fields( $form_title, $raw_fields );

		if ( '' === $mapped['email'] ) {
			return false;
		}

		$settings = $this->site_settings->all();

		return $this->intake_service->submit(
			array(
				'destination'        => (string) $settings['form_bridges_destination'],
				'source'             => $builder_slug,
				'email'              => $mapped['email'],
				'first_name'         => $mapped['first_name'],
				'last_name'          => $mapped['last_name'],
				'name'               => $mapped['name'],
				'phone'              => $mapped['phone'],
				'company'            => $mapped['company'],
				'subject'            => $mapped['subject'],
				'message'            => $mapped['message'],
				'newsletter_consent' => $mapped['newsletter_consent'],
				'pipeline_uuid'      => (string) $settings['form_bridges_pipeline_uuid'],
				'stage_uuid'         => (string) $settings['form_bridges_stage_uuid'],
				'category_uuid'      => (string) $settings['form_bridges_ticket_category_uuid'],
				'topic_uuid'         => (string) $settings['form_bridges_newsletter_topic_uuid'],
				'source_url'         => UrlNormalizer::absolute_local_url( wp_get_referer(), home_url( '/' ) ),
			)
		);
	}

	/**
	 * Maps arbitrary field keys/labels onto canonical Xalantis CRM/Ticket fields.
	 *
	 * @param string                   $form_title Form title used as fallback subject.
	 * @param array<int|string, mixed> $raw_fields Raw associative array.
	 * @return array{email: string, first_name: string, last_name: string, name: string, phone: string, company: string, subject: string, message: string, newsletter_consent: bool}
	 */
	public function normalize_fields( string $form_title, array $raw_fields ): array {
		$result = array(
			'email'              => '',
			'first_name'         => '',
			'last_name'          => '',
			'name'               => '',
			'phone'              => '',
			'company'            => '',
			'subject'            => '',
			'message'            => '',
			'newsletter_consent' => false,
		);

		$extra_lines = array();

		foreach ( $raw_fields as $raw_key => $raw_val ) {
			if ( ! is_string( $raw_key ) || 0 === strpos( $raw_key, '_wpcf7' ) || 0 === strpos( $raw_key, '__fluent' ) ) {
				continue;
			}

			$val = $this->stringify_value( $raw_val );
			if ( '' === $val ) {
				continue;
			}

			$normalized_key = strtolower( trim( (string) preg_replace( '/[^a-zA-Z0-9_-]+/', '_', $raw_key ), '_' ) );

			if ( '' === $result['email'] && ( in_array( $normalized_key, self::EMAIL_ALIASES, true ) || false !== is_email( $val ) ) ) {
				$result['email'] = $val;
			} elseif ( '' === $result['first_name'] && in_array( $normalized_key, self::FIRST_NAME_ALIASES, true ) ) {
				$result['first_name'] = $val;
			} elseif ( '' === $result['last_name'] && in_array( $normalized_key, self::LAST_NAME_ALIASES, true ) ) {
				$result['last_name'] = $val;
			} elseif ( '' === $result['name'] && in_array( $normalized_key, self::FULL_NAME_ALIASES, true ) ) {
				$result['name'] = $val;
			} elseif ( '' === $result['phone'] && in_array( $normalized_key, self::PHONE_ALIASES, true ) ) {
				$result['phone'] = $val;
			} elseif ( '' === $result['company'] && in_array( $normalized_key, self::COMPANY_ALIASES, true ) ) {
				$result['company'] = $val;
			} elseif ( '' === $result['subject'] && in_array( $normalized_key, self::SUBJECT_ALIASES, true ) ) {
				$result['subject'] = $val;
			} elseif ( '' === $result['message'] && in_array( $normalized_key, self::MESSAGE_ALIASES, true ) ) {
				$result['message'] = $val;
			} elseif ( in_array( $normalized_key, self::OPTIN_ALIASES, true ) ) {
				$result['newsletter_consent'] = ! in_array( strtolower( $val ), array( '0', 'false', 'no', 'non' ), true );
			} else {
				$extra_lines[] = sanitize_text_field( $raw_key ) . ': ' . $val;
			}
		}

		if ( '' === $result['subject'] ) {
			$result['subject'] = $form_title;
		}

		if ( array() !== $extra_lines ) {
			$extra_block       = implode( "\n", $extra_lines );
			$result['message'] = '' !== $result['message'] ? $result['message'] . "\n\n" . $extra_block : $extra_block;
		}

		return $result;
	}

	/**
	 * Flattens scalar or array field values into a clean string.
	 *
	 * @param mixed $value Candidate field value.
	 */
	private function stringify_value( $value ): string {
		if ( is_string( $value ) || is_numeric( $value ) ) {
			return trim( sanitize_textarea_field( (string) $value ) );
		}

		if ( is_bool( $value ) ) {
			return $value ? '1' : '';
		}

		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $sub ) {
				if ( is_scalar( $sub ) ) {
					$clean = trim( sanitize_text_field( (string) $sub ) );
					if ( '' !== $clean ) {
						$parts[] = $clean;
					}
				}
			}
			return implode( ', ', $parts );
		}

		return '';
	}
}
