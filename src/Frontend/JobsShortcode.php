<?php
/**
 * Shortcode and Gutenberg block displaying live job offers from Xalantis Careers with Schema.org JobPosting SEO.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\SiteSettings;

defined( 'ABSPATH' ) || exit;

/**
 * Fetches /o/{publicSlug}/careers/feed.json (transient cached) and renders accessible job cards + JSON-LD.
 */
final class JobsShortcode {

	public const SHORTCODE_TAG = 'xalantis_jobs';

	public const BLOCK_NAME = 'xalantis/jobs';

	public const TRANSIENT_PREFIX = 'xalantis_jobs_';

	private const CACHE_TTL_SECONDS = 600;

	private const NEGATIVE_CACHE_TTL_SECONDS = 60;

	/**
	 * Connection probe.
	 *
	 * @var ConnectionProbe
	 */
	private ConnectionProbe $connection_probe;

	/**
	 * Site settings.
	 *
	 * @var SiteSettings
	 */
	private SiteSettings $site_settings;

	/**
	 * Active Xalantis base URL.
	 *
	 * @var string
	 */
	private string $api_base_url;

	/**
	 * Builds the jobs shortcode handler.
	 *
	 * @param ConnectionProbe $connection_probe Connection probe.
	 * @param SiteSettings    $site_settings    Site settings.
	 * @param string          $api_base_url     Active Xalantis base URL.
	 */
	public function __construct(
		ConnectionProbe $connection_probe,
		SiteSettings $site_settings,
		string $api_base_url = ApiBaseUrlResolver::DEFAULT_API_BASE_URL
	) {
		$this->connection_probe = $connection_probe;
		$this->site_settings    = $site_settings;
		$this->api_base_url     = rtrim( $api_base_url, '/' );
	}

	/**
	 * Registers shortcode and Gutenberg block.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_block' ) );
	}

	/**
	 * Registers the dynamic block.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$block_dir = dirname( __DIR__, 2 ) . '/blocks/jobs';

		if ( file_exists( $block_dir . '/block.json' ) ) {
			register_block_type(
				$block_dir,
				array(
					'render_callback' => array( $this, 'render' ),
				)
			);
			return;
		}

		register_block_type(
			self::BLOCK_NAME,
			array(
				'render_callback' => array( $this, 'render' ),
			)
		);
	}

	/**
	 * Renders job openings and optional Schema.org JobPosting JSON-LD.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$atts        = is_array( $attributes ) ? $attributes : array();
		$public_slug = isset( $atts['public_slug'] ) && is_string( $atts['public_slug'] ) && 1 === preg_match( SiteSettings::SLUG_PATTERN, $atts['public_slug'] )
			? $atts['public_slug']
			: $this->connection_probe->effective_public_slug( $this->site_settings->public_slug() );

		if ( '' === $public_slug ) {
			return '';
		}

		$feed = $this->fetch_feed( $public_slug );

		if ( null === $feed ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$department = isset( $atts['department'] ) && is_string( $atts['department'] )
			? strtolower( trim( sanitize_text_field( $atts['department'] ) ) )
			: '';
		$limit      = isset( $atts['limit'] ) && is_numeric( $atts['limit'] ) ? min( 50, max( 1, (int) $atts['limit'] ) ) : 10;
		$emit_ld    = ! isset( $atts['schema'] ) || ( false !== $atts['schema'] && 'false' !== $atts['schema'] && '0' !== $atts['schema'] );

		$jobs = array();
		foreach ( $feed['jobs'] as $job ) {
			if ( '' !== $department && strtolower( (string) ( $job['department'] ?? '' ) ) !== $department ) {
				continue;
			}
			$jobs[] = $job;
			if ( count( $jobs ) >= $limit ) {
				break;
			}
		}

		if ( array() === $jobs ) {
			return '<p class="xalantis-jobs-empty">' . esc_html__( 'No open positions at the moment.', 'xalantis' ) . '</p>';
		}

		ob_start();
		?>
		<div class="xalantis-jobs-list">
			<?php foreach ( $jobs as $job ) : ?>
				<article class="xalantis-job-card">
					<div class="xalantis-job-info">
						<h3 class="xalantis-job-title"><?php echo esc_html( (string) $job['title'] ); ?></h3>
						<div class="xalantis-job-meta">
							<?php if ( ! empty( $job['department'] ) ) : ?>
								<span class="xalantis-job-tag"><?php echo esc_html( (string) $job['department'] ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $job['employment_type'] ) ) : ?>
								<span class="xalantis-job-tag"><?php echo esc_html( (string) $job['employment_type'] ); ?></span>
							<?php endif; ?>
							<?php if ( ! empty( $job['location'] ) ) : ?>
								<span class="xalantis-job-tag"><?php echo esc_html( (string) $job['location'] ); ?></span>
							<?php endif; ?>
						</div>
					</div>
					<?php if ( ! empty( $job['apply_url'] ) ) : ?>
						<div class="xalantis-job-cta">
							<a class="xalantis-button" href="<?php echo esc_url( (string) $job['apply_url'] ); ?>" target="_blank" rel="noopener noreferrer">
								<?php esc_html_e( 'Apply', 'xalantis' ); ?>
							</a>
						</div>
					<?php endif; ?>
				</article>
			<?php endforeach; ?>
		</div>
		<?php
		if ( $emit_ld ) {
			$json_ld = $this->build_schema_json_ld( $feed['organization_name'], $jobs );
			if ( '' !== $json_ld ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded with JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT.
				echo '<script type="application/ld+json">' . $json_ld . '</script>';
			}
		}

		return (string) ob_get_clean();
	}

	/**
	 * Fetches and normalizes the public JSON job distribution feed.
	 *
	 * @param string $public_slug Organisation public slug.
	 * @return array{organization_name: string, jobs: array<int, array<string, string>>}|null
	 */
	private function fetch_feed( string $public_slug ): ?array {
		$cache_key = self::TRANSIENT_PREFIX . substr( md5( $this->api_base_url . '|' . $public_slug ), 0, 16 );
		$cached    = get_transient( $cache_key );

		if ( 'unavailable' === $cached ) {
			return null;
		}

		if ( is_array( $cached ) && isset( $cached['jobs'], $cached['organization_name'] ) && is_array( $cached['jobs'] ) && is_string( $cached['organization_name'] ) ) {
			return $cached;
		}

		$url      = $this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/careers/feed.json';
		$response = wp_remote_get(
			$url,
			array(
				'timeout'     => 6,
				'redirection' => 0,
				'headers'     => array( 'Accept' => 'application/json' ),
			)
		);

		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			set_transient( $cache_key, 'unavailable', self::NEGATIVE_CACHE_TTL_SECONDS );
			return null;
		}

		$decoded = json_decode( wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $decoded ) || ! isset( $decoded['jobs'] ) || ! is_array( $decoded['jobs'] ) ) {
			set_transient( $cache_key, 'unavailable', self::NEGATIVE_CACHE_TTL_SECONDS );
			return null;
		}

		$org_name = isset( $decoded['organization']['name'] ) && is_string( $decoded['organization']['name'] )
			? sanitize_text_field( $decoded['organization']['name'] )
			: '';

		$jobs = array();
		foreach ( $decoded['jobs'] as $item ) {
			if ( ! is_array( $item ) || empty( $item['title'] ) || ! is_string( $item['title'] ) ) {
				continue;
			}
			$apply_raw = isset( $item['apply_url'] ) && is_string( $item['apply_url'] )
				? $item['apply_url']
				: ( isset( $item['url'] ) && is_string( $item['url'] ) ? $item['url'] : '' );

			$jobs[] = array(
				'title'           => sanitize_text_field( $item['title'] ),
				'description'     => isset( $item['description'] ) && is_string( $item['description'] ) ? substr( sanitize_textarea_field( $item['description'] ), 0, 2000 ) : '',
				'apply_url'       => esc_url_raw( $apply_raw, array( 'http', 'https' ) ),
				'date_posted'     => isset( $item['date_posted'] ) && is_string( $item['date_posted'] ) ? sanitize_text_field( $item['date_posted'] ) : '',
				'valid_through'   => isset( $item['valid_through'] ) && is_string( $item['valid_through'] ) ? sanitize_text_field( $item['valid_through'] ) : '',
				'employment_type' => isset( $item['employment_type'] ) && is_string( $item['employment_type'] ) ? sanitize_text_field( $item['employment_type'] ) : '',
				'department'      => isset( $item['department'] ) && is_string( $item['department'] ) ? sanitize_text_field( $item['department'] ) : '',
				'location'        => isset( $item['location'] ) && is_string( $item['location'] ) ? sanitize_text_field( $item['location'] ) : '',
			);
		}

		$normalized = array(
			'organization_name' => $org_name,
			'jobs'              => $jobs,
		);

		set_transient( $cache_key, $normalized, self::CACHE_TTL_SECONDS );

		return $normalized;
	}

	/**
	 * Builds Schema.org JobPosting JSON-LD graph for search engine indexing.
	 *
	 * @param string                            $organization_name Hiring organisation name.
	 * @param array<int, array<string, string>> $jobs              Normalized job list.
	 */
	private function build_schema_json_ld( string $organization_name, array $jobs ): string {
		$graph = array();

		foreach ( $jobs as $job ) {
			$node = array(
				'@type'       => 'JobPosting',
				'title'       => $job['title'],
				'description' => '' !== $job['description'] ? $job['description'] : $job['title'],
			);

			if ( '' !== $organization_name ) {
				$node['hiringOrganization'] = array(
					'@type' => 'Organization',
					'name'  => $organization_name,
				);
			}
			if ( '' !== $job['date_posted'] ) {
				$node['datePosted'] = $job['date_posted'];
			}
			if ( '' !== $job['valid_through'] ) {
				$node['validThrough'] = $job['valid_through'];
			}
			if ( '' !== $job['employment_type'] ) {
				$node['employmentType'] = $job['employment_type'];
			}
			if ( '' !== $job['apply_url'] ) {
				$node['url'] = $job['apply_url'];
			}
			if ( '' !== $job['location'] ) {
				$node['jobLocation'] = array(
					'@type'   => 'Place',
					'address' => $job['location'],
				);
			}

			$graph[] = $node;
		}

		$encoded = wp_json_encode(
			array(
				'@context' => 'https://schema.org',
				'@graph'   => $graph,
			),
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
		);

		return is_string( $encoded ) ? $encoded : '';
	}
}
