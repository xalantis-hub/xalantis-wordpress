<?php
/**
 * Shared application service routing form and e-commerce leads to Xalantis CRM and Service Desk.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Integrations;

use Closure;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Queue\RetryQueue;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\LocaleManager;
use Xalantis\WordPress\Support\UrlNormalizer;
use Xalantis\WordPress\Support\UtmCapture;

defined( 'ABSPATH' ) || exit;

/**
 * Single domain entry-point for creating CRM contacts/clients/deals, Service Desk tickets
 * and optional double opt-in subscriptions from native forms, third-party form builders or WooCommerce.
 */
final class LeadTicketIntakeService {

	/**
	 * Provider returning an authenticated ApiClient or null.
	 *
	 * @var Closure
	 */
	private Closure $api_client_provider;

	/**
	 * Resilient retry queue.
	 *
	 * @var RetryQueue
	 */
	private RetryQueue $retry_queue;

	/**
	 * Builds the intake service.
	 *
	 * @param Closure    $api_client_provider Returns an ApiClient when connected.
	 * @param RetryQueue $retry_queue         Retry queue for transient failures.
	 */
	public function __construct( Closure $api_client_provider, RetryQueue $retry_queue ) {
		$this->api_client_provider = $api_client_provider;
		$this->retry_queue         = $retry_queue;
	}

	/**
	 * Dispatches a normalized submission to CRM, Service Desk, or both.
	 *
	 * @param array<string, mixed> $submission Normalized submission fields.
	 * @return bool True when accepted or queued for retry, false on validation/permanent failure.
	 */
	public function submit( array $submission ): bool {
		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			return false;
		}

		$email = isset( $submission['email'] ) && is_string( $submission['email'] )
			? strtolower( trim( sanitize_email( $submission['email'] ) ) )
			: '';

		if ( '' === $email || ! is_email( $email ) ) {
			return false;
		}

		$destination    = isset( $submission['destination'] ) && is_string( $submission['destination'] ) ? $submission['destination'] : 'crm';
		$feature_source = isset( $submission['source'] ) && is_string( $submission['source'] ) && '' !== $submission['source']
			? sanitize_key( $submission['source'] )
			: 'contact_form';
		$first_name     = $this->clean_string( $submission['first_name'] ?? '', 255 );
		$last_name      = $this->clean_string( $submission['last_name'] ?? '', 255 );
		$full_name      = trim( $first_name . ' ' . $last_name );
		if ( '' === $full_name ) {
			$full_name = $this->clean_string( $submission['name'] ?? '', 255 );
			if ( '' !== $full_name && '' === $first_name ) {
				$parts      = preg_split( '/\s+/', $full_name, 2 );
				$first_name = is_array( $parts ) ? $parts[0] : $full_name;
				$last_name  = is_array( $parts ) && isset( $parts[1] ) ? $parts[1] : '';
			}
		}

		$phone       = $this->clean_string( $submission['phone'] ?? '', 50 );
		$company     = $this->clean_string( $submission['company'] ?? '', 255 );
		$subject     = $this->clean_string( $submission['subject'] ?? '', 255 );
		$message     = isset( $submission['message'] ) && is_string( $submission['message'] )
			? substr( trim( sanitize_textarea_field( $submission['message'] ) ), 0, 4500 )
			: '';
		$attribution = UtmCapture::extract( isset( $submission['attribution'] ) && is_array( $submission['attribution'] ) ? $submission['attribution'] : array() );
		$utm_summary = UtmCapture::format_summary( $attribution );
		$time_bucket = (string) floor( time() / 300 );
		$accepted    = false;

		if ( 'crm' === $destination || 'both' === $destination ) {
			$client_uuid = null;

			if ( '' !== $company ) {
				$client_idem = hash_hmac( 'sha256', 'client|' . strtolower( $company ) . '|' . $email . '|' . $time_bucket, wp_salt( 'auth' ) );
				$client_res  = $this->retry_queue->post_with_retry(
					$api_client,
					$feature_source,
					'clients',
					array(
						'name'  => $company,
						'email' => $email,
						'phone' => '' !== $phone ? $phone : null,
					),
					$client_idem
				);

				$client_data = $client_res->data();
				if ( $client_res->is_successful() && is_array( $client_data ) && ! empty( $client_data['uuid'] ) && is_string( $client_data['uuid'] ) ) {
					$client_uuid = $client_data['uuid'];
				}
			}

			$notes_parts = array();
			if ( '' !== $subject ) {
				$notes_parts[] = $subject;
			}
			if ( '' !== $message ) {
				$notes_parts[] = $message;
			}
			if ( '' !== $utm_summary ) {
				$notes_parts[] = $utm_summary;
			}

			$contact_payload = array(
				'email' => $email,
			);
			if ( '' !== $first_name ) {
				$contact_payload['first_name'] = $first_name;
			}
			if ( '' !== $last_name ) {
				$contact_payload['last_name'] = $last_name;
			}
			if ( '' !== $phone ) {
				$contact_payload['phone'] = $phone;
			}
			if ( null !== $client_uuid ) {
				$contact_payload['client_uuid'] = $client_uuid;
			}
			if ( array() !== $notes_parts ) {
				$contact_payload['notes'] = substr( implode( "\n\n", $notes_parts ), 0, 5000 );
			}

			$contact_idem = hash_hmac( 'sha256', 'contact|' . $email . '|' . $subject . '|' . $message . '|' . $time_bucket, wp_salt( 'auth' ) );
			$contact_res  = $this->retry_queue->post_with_retry( $api_client, $feature_source, 'contacts', $contact_payload, $contact_idem );

			if ( $contact_res->is_successful() || $contact_res->is_retryable() ) {
				$accepted = true;
			}

			$pipeline_uuid = $this->clean_uuid( $submission['pipeline_uuid'] ?? '' );
			$stage_uuid    = $this->clean_uuid( $submission['stage_uuid'] ?? '' );

			if ( '' !== $pipeline_uuid && '' !== $stage_uuid ) {
				$deal_title   = '' !== $subject ? $subject : ( '' !== $company ? $company : ( '' !== $full_name ? $full_name : $email ) );
				$deal_payload = array(
					'title'         => substr( $deal_title, 0, 255 ),
					'pipeline_uuid' => $pipeline_uuid,
					'stage_uuid'    => $stage_uuid,
				);
				if ( null !== $client_uuid ) {
					$deal_payload['client_uuid'] = $client_uuid;
				}
				if ( isset( $submission['deal_amount'] ) && is_numeric( $submission['deal_amount'] ) ) {
					$deal_payload['amount'] = (float) $submission['deal_amount'];
				}
				if ( array() !== $notes_parts ) {
					$deal_payload['description'] = substr( implode( "\n\n", $notes_parts ), 0, 5000 );
				}

				$deal_idem = hash_hmac( 'sha256', 'deal|' . $email . '|' . $deal_title . '|' . $time_bucket, wp_salt( 'auth' ) );
				$this->retry_queue->post_with_retry( $api_client, $feature_source, 'deals', $deal_payload, $deal_idem );
			}
		}

		if ( 'ticket' === $destination || 'both' === $destination ) {
			$ticket_subject = '' !== $subject ? $subject : __( 'Website inquiry', 'xalantis' );
			$ticket_body    = '' !== $message ? $message : $ticket_subject;
			if ( '' !== $utm_summary ) {
				$ticket_body .= "\n\n" . $utm_summary;
			}

			$ticket_payload = array(
				'subject'         => $ticket_subject,
				'description'     => $ticket_body,
				'requester_email' => $email,
				'channel'         => 'web',
			);

			if ( '' !== $full_name ) {
				$ticket_payload['requester_name'] = $full_name;
			}
			if ( '' !== $phone ) {
				$ticket_payload['requester_phone'] = $phone;
			}

			$category_uuid = $this->clean_uuid( $submission['category_uuid'] ?? '' );
			if ( '' !== $category_uuid ) {
				$ticket_payload['category_uuid'] = $category_uuid;
			}

			$priority = isset( $submission['priority'] ) && is_string( $submission['priority'] ) && in_array( $submission['priority'], array( 'low', 'medium', 'high', 'urgent' ), true )
				? $submission['priority']
				: '';
			if ( '' !== $priority ) {
				$ticket_payload['priority'] = $priority;
			}

			$ticket_idem = hash_hmac( 'sha256', 'ticket|' . $email . '|' . $ticket_subject . '|' . $ticket_body . '|' . $time_bucket, wp_salt( 'auth' ) );
			$ticket_res  = $this->retry_queue->post_with_retry( $api_client, $feature_source, 'tickets', $ticket_payload, $ticket_idem );

			if ( $ticket_res->is_successful() || $ticket_res->is_retryable() ) {
				$accepted = true;
			}
		}

		if ( ! empty( $submission['newsletter_consent'] ) ) {
			$source_url   = UrlNormalizer::absolute_local_url( $submission['source_url'] ?? '', home_url( '/' ) );
			$consent_text = $this->clean_string( $submission['newsletter_consent_text'] ?? '', 2000 );
			if ( '' === $consent_text ) {
				$consent_text = __( 'I agree to receive newsletter emails and understand that I can unsubscribe at any time.', 'xalantis' );
			}

			$explicit_locale = is_string( $submission['locale'] ?? null ) ? $submission['locale'] : '';
			$resolved_locale = LocaleManager::current_locale( $explicit_locale );

			$optin_payload = array(
				'email'   => $email,
				'source'  => 'wordpress_' . $feature_source,
				'locale'  => substr( '' !== $resolved_locale ? $resolved_locale : ( function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US' ), 0, 16 ),
				'consent' => array(
					'accepted'    => true,
					'text'        => $consent_text,
					'occurred_at' => gmdate( 'c' ),
					'source_url'  => $source_url,
				),
			);

			if ( '' !== $first_name ) {
				$optin_payload['first_name'] = $first_name;
			}
			if ( '' !== $last_name ) {
				$optin_payload['last_name'] = $last_name;
			}

			$topic_uuid = $this->clean_uuid( $submission['topic_uuid'] ?? '' );
			if ( '' !== $topic_uuid ) {
				$optin_payload['topic_uuid'] = $topic_uuid;
			}

			$optin_idem = hash_hmac( 'sha256', 'optin|' . $email . '|' . $topic_uuid . '|' . $time_bucket, wp_salt( 'auth' ) );
			$this->retry_queue->post_with_retry( $api_client, $feature_source, 'marketing/subscription-requests', $optin_payload, $optin_idem );
		}

		return $accepted;
	}

	/**
	 * Sanitizes a single-line string to a bounded length.
	 *
	 * @param mixed $raw        Raw input.
	 * @param int   $max_length Maximum length.
	 */
	private function clean_string( $raw, int $max_length ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		return substr( trim( sanitize_text_field( $raw ) ), 0, $max_length );
	}

	/**
	 * Returns a lowercase UUID string when valid, empty string otherwise.
	 *
	 * @param mixed $raw Raw UUID candidate.
	 */
	private function clean_uuid( $raw ): string {
		if ( ! is_string( $raw ) ) {
			return '';
		}

		$trimmed = strtolower( trim( $raw ) );

		return 1 === preg_match( SiteSettings::UUID_PATTERN, $trimmed ) ? $trimmed : '';
	}
}
