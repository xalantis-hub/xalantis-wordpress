<?php
/**
 * WordPress GDPR / Privacy exporter, eraser and suggested policy text.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Privacy;

use Xalantis\WordPress\Queue\RetryQueue;

defined( 'ABSPATH' ) || exit;

/**
 * Registers Xalantis with WordPress Privacy tools (Tools > Export / Erase Personal Data & Privacy Policy Guide).
 */
final class PrivacyIntegration {

	/**
	 * Retry queue containing any unsent submissions temporarily awaiting retry.
	 *
	 * @var RetryQueue
	 */
	private RetryQueue $retry_queue;

	/**
	 * Builds the privacy integration.
	 *
	 * @param RetryQueue $retry_queue Retry queue.
	 */
	public function __construct( RetryQueue $retry_queue ) {
		$this->retry_queue = $retry_queue;
	}

	/**
	 * Hooks privacy policy content and personal data exporter/eraser filters.
	 */
	public function register(): void {
		add_action( 'admin_init', array( $this, 'add_privacy_policy_content' ) );
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_eraser' ) );
	}

	/**
	 * Registers suggested privacy policy disclosure text for site administrators.
	 */
	public function add_privacy_policy_content(): void {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}

		$content = sprintf(
			'<p>%s</p><p>%s</p>',
			esc_html__( 'When you submit a contact request, support ticket, newsletter subscription or use the Live Chat widget on this site, the information you provide (such as your name, email address and message) is securely transmitted to our Xalantis workspace so our team can respond to your request or confirm your subscription.', 'xalantis' ),
			esc_html__( 'If our Xalantis workspace is temporarily unreachable, your submission may be encrypted or held briefly in a local retry queue on this website until delivery succeeds.', 'xalantis' )
		);

		wp_add_privacy_policy_content( __( 'Xalantis', 'xalantis' ), $content );
	}

	/**
	 * Registers the personal data exporter.
	 *
	 * @param array<string, array<string, mixed>> $exporters Registered exporters.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_exporter( array $exporters ): array {
		$exporters['xalantis'] = array(
			'exporter_friendly_name' => __( 'Xalantis Pending Submissions', 'xalantis' ),
			'callback'               => array( $this, 'export_personal_data' ),
		);

		return $exporters;
	}

	/**
	 * Registers the personal data eraser.
	 *
	 * @param array<string, array<string, mixed>> $erasers Registered erasers.
	 * @return array<string, array<string, mixed>>
	 */
	public function register_eraser( array $erasers ): array {
		$erasers['xalantis'] = array(
			'eraser_friendly_name' => __( 'Xalantis Pending Submissions', 'xalantis' ),
			'callback'             => array( $this, 'erase_personal_data' ),
		);

		return $erasers;
	}

	/**
	 * Exports any queued items matching the requested email address.
	 *
	 * @param string $email_address Email address being exported.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}
	 */
	public function export_personal_data( string $email_address ): array {
		$matches = $this->retry_queue->export_by_email( $email_address );
		$data    = array();

		foreach ( $matches as $index => $item ) {
			$data[] = array(
				'group_id'    => 'xalantis-retry-queue',
				'group_label' => __( 'Xalantis Pending Submissions', 'xalantis' ),
				'item_id'     => 'xalantis-queue-' . $index,
				'data'        => array(
					array(
						'name'  => __( 'Feature', 'xalantis' ),
						'value' => $item['feature'],
					),
					array(
						'name'  => __( 'Endpoint', 'xalantis' ),
						'value' => $item['path'],
					),
					array(
						'name'  => __( 'Queued at', 'xalantis' ),
						'value' => $item['queued_at'],
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erases any queued items matching the requested email address.
	 *
	 * @param string $email_address Email address being erased.
	 * @return array{items_removed: bool, items_retained: bool, messages: array<int, string>, done: bool}
	 */
	public function erase_personal_data( string $email_address ): array {
		$removed = $this->retry_queue->erase_by_email( $email_address );

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}
}
