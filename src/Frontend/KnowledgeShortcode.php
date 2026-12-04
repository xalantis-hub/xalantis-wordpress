<?php
/**
 * Shortcode, Gutenberg block and search proxy for Xalantis Knowledge Base / Help Center.
 *
 * @package Xalantis
 */

namespace Xalantis\WordPress\Frontend;

use Closure;
use WP_REST_Request;
use WP_REST_Response;
use Xalantis\WordPress\Connection\ConnectionProbe;
use Xalantis\WordPress\Http\ApiClient;
use Xalantis\WordPress\Settings\ApiBaseUrlResolver;
use Xalantis\WordPress\Settings\SiteSettings;
use Xalantis\WordPress\Support\ClientIpRateLimiter;
use Xalantis\WordPress\Support\LocaleManager;

defined( 'ABSPATH' ) || exit;

/**
 * Renders FAQ/Help Center articles via GET /api/v1/knowledge and proxies live search
 * via GET /wp-json/xalantis/v1/kb/search without exposing the API key to visitors.
 */
final class KnowledgeShortcode {

	public const SHORTCODE_TAG = 'xalantis_kb';

	public const BLOCK_NAME = 'xalantis/knowledge-base';

	public const REST_NAMESPACE = 'xalantis/v1';

	public const REST_SEARCH_ROUTE = '/kb/search';

	public const TRANSIENT_PREFIX = 'xalantis_kb_';

	private const CACHE_TTL_SECONDS = 600;

	/**
	 * Provider returning an ApiClient or null.
	 *
	 * @var Closure
	 */
	private Closure $api_client_provider;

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
	 * Rate limiter for live search endpoint.
	 *
	 * @var ClientIpRateLimiter
	 */
	private ClientIpRateLimiter $rate_limiter;

	/**
	 * Builds the Knowledge Base handler.
	 *
	 * @param Closure                  $api_client_provider Returns an ApiClient when connected.
	 * @param ConnectionProbe          $connection_probe    Connection probe.
	 * @param SiteSettings             $site_settings       Site settings.
	 * @param string                   $api_base_url        Active Xalantis base URL.
	 * @param ClientIpRateLimiter|null $rate_limiter        Optional IP rate limiter.
	 */
	public function __construct(
		Closure $api_client_provider,
		ConnectionProbe $connection_probe,
		SiteSettings $site_settings,
		string $api_base_url = ApiBaseUrlResolver::DEFAULT_API_BASE_URL,
		?ClientIpRateLimiter $rate_limiter = null
	) {
		$this->api_client_provider = $api_client_provider;
		$this->connection_probe    = $connection_probe;
		$this->site_settings       = $site_settings;
		$this->api_base_url        = rtrim( $api_base_url, '/' );
		$this->rate_limiter        = $rate_limiter ?? new ClientIpRateLimiter();
	}

	/**
	 * Registers shortcode, block and public search proxy route.
	 */
	public function register(): void {
		add_shortcode( self::SHORTCODE_TAG, array( $this, 'render' ) );
		add_action( 'init', array( $this, 'register_block' ) );
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Registers the Gutenberg block.
	 */
	public function register_block(): void {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}

		$block_dir = dirname( __DIR__, 2 ) . '/blocks/knowledge-base';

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
	 * Registers GET /wp-json/xalantis/v1/kb/search.
	 */
	public function register_rest_routes(): void {
		if ( ! function_exists( 'register_rest_route' ) ) {
			return;
		}

		register_rest_route(
			self::REST_NAMESPACE,
			self::REST_SEARCH_ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'handle_rest_search' ),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Renders the FAQ accordion, optional live search bar and optional FAQPage JSON-LD.
	 *
	 * @param array<string, mixed>|string $attributes Shortcode or block attributes.
	 */
	public function render( $attributes = array() ): string {
		$api_client = ( $this->api_client_provider )();

		if ( ! $api_client instanceof ApiClient ) {
			return '';
		}

		$atts     = is_array( $attributes ) ? $attributes : array();
		$category = isset( $atts['category'] ) && is_string( $atts['category'] )
			? sanitize_key( $atts['category'] )
			: '';
		$limit    = isset( $atts['limit'] ) && is_numeric( $atts['limit'] ) ? min( 50, max( 1, (int) $atts['limit'] ) ) : 10;

		$articles = $this->fetch_articles( $api_client, $category, $limit );

		if ( array() === $articles ) {
			return '';
		}

		if ( function_exists( 'wp_enqueue_style' ) ) {
			wp_enqueue_style( FrontendAssets::STYLE_HANDLE );
		}

		$show_search = ! isset( $atts['show_search'] ) || ( false !== $atts['show_search'] && 'false' !== $atts['show_search'] && '0' !== $atts['show_search'] );
		$emit_schema = ! isset( $atts['schema'] ) || ( false !== $atts['schema'] && 'false' !== $atts['schema'] && '0' !== $atts['schema'] );

		if ( $show_search && function_exists( 'wp_enqueue_script' ) ) {
			wp_enqueue_script( FrontendAssets::SCRIPT_HANDLE );
		}

		$search_endpoint = function_exists( 'rest_url' ) ? rest_url( self::REST_NAMESPACE . self::REST_SEARCH_ROUTE ) : '';
		if ( '' !== $search_endpoint ) {
			$query_args = array();
			if ( '' !== $category ) {
				$query_args['category'] = $category;
			}
			$active_locale = LocaleManager::current_locale();
			if ( '' !== $active_locale ) {
				$query_args['locale'] = $active_locale;
			}
			if ( array() !== $query_args ) {
				$search_endpoint .= '?' . http_build_query( $query_args, '', '&', PHP_QUERY_RFC3986 );
			}
		}

		ob_start();
		?>
		<div class="xalantis-kb">
			<?php if ( $show_search && '' !== $search_endpoint ) : ?>
				<div class="xalantis-kb-search">
					<input
						type="search"
						class="xalantis-kb-search-input"
						placeholder="<?php esc_attr_e( 'Search help articles…', 'xalantis' ); ?>"
						aria-label="<?php esc_attr_e( 'Search help articles', 'xalantis' ); ?>"
						data-xalantis-kb-endpoint="<?php echo esc_url( $search_endpoint ); ?>"
					/>
				</div>
			<?php endif; ?>
			<div class="xalantis-kb-list">
				<?php foreach ( $articles as $article ) : ?>
					<details class="xalantis-kb-item">
						<summary><?php echo esc_html( $article['title'] ); ?></summary>
						<div class="xalantis-kb-item-body">
							<?php if ( '' !== $article['excerpt'] ) : ?>
								<p><?php echo esc_html( $article['excerpt'] ); ?></p>
							<?php endif; ?>
							<?php if ( '' !== $article['url'] ) : ?>
								<p>
									<a href="<?php echo esc_url( $article['url'] ); ?>" target="_blank" rel="noopener noreferrer">
										<?php esc_html_e( 'Read full article', 'xalantis' ); ?>
									</a>
								</p>
							<?php endif; ?>
						</div>
					</details>
				<?php endforeach; ?>
			</div>
		</div>
		<?php
		if ( $emit_schema ) {
			$faq_schema = $this->build_faq_schema_data( $articles );
			if ( null !== $faq_schema ) {
				echo '<script type="application/ld+json">' . wp_json_encode( $faq_schema, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT ) . '</script>';
			}
		}

		return (string) ob_get_clean();
	}

	/**
	 * Proxies live search queries to GET /api/v1/knowledge/search.
	 *
	 * @param WP_REST_Request $request Incoming REST request.
	 */
	public function handle_rest_search( WP_REST_Request $request ): WP_REST_Response {
		if ( ! $this->rate_limiter->allow( 'kb_search', 30, 60 ) ) {
			return new WP_REST_Response( array( 'items' => array() ), 429 );
		}

		$raw_q = $request->get_param( 'q' );
		$query = is_string( $raw_q ) ? substr( trim( sanitize_text_field( $raw_q ) ), 0, 120 ) : '';

		if ( strlen( $query ) < 2 ) {
			return new WP_REST_Response( array( 'items' => array() ), 200 );
		}

		$api_client = ( $this->api_client_provider )();
		if ( ! $api_client instanceof ApiClient ) {
			return new WP_REST_Response( array( 'items' => array() ), 503 );
		}

		$raw_cat          = $request->get_param( 'category' );
		$category         = is_string( $raw_cat ) ? sanitize_key( $raw_cat ) : '';
		$raw_locale       = $request->get_param( 'locale' );
		$requested_locale = is_string( $raw_locale ) ? $raw_locale : '';

		$params = array(
			'query' => $query,
			'limit' => 10,
		);
		if ( '' !== $category ) {
			$params['category_slug'] = $category;
		}

		$result = $api_client->get( 'knowledge/search', $params );
		$items  = $result->is_successful() ? $this->normalize_articles( $result->data() ) : array();

		return LocaleManager::with_locale(
			$requested_locale,
			static function () use ( $items ): WP_REST_Response {
				return new WP_REST_Response(
					array(
						'items'           => $items,
						'empty_message'   => __( 'No matching articles found.', 'xalantis' ),
						'read_more_label' => __( 'Read full article', 'xalantis' ),
					),
					200
				);
			}
		);
	}

	/**
	 * Fetches and caches initial public Knowledge Base articles.
	 *
	 * @param ApiClient $api_client Authenticated API client.
	 * @param string    $category   Optional category slug.
	 * @param int       $limit      Max articles.
	 * @return array<int, array{title: string, excerpt: string, url: string}>
	 */
	private function fetch_articles( ApiClient $api_client, string $category, int $limit ): array {
		$cache_key = self::TRANSIENT_PREFIX . substr( md5( $this->api_base_url . '|' . $category . '|' . $limit ), 0, 16 );
		$cached    = get_transient( $cache_key );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$params = array( 'per_page' => $limit );
		if ( '' !== $category ) {
			$params['category_slug'] = $category;
		}

		$result = $api_client->get( 'knowledge', $params );
		if ( ! $result->is_successful() ) {
			return array();
		}

		$articles = $this->normalize_articles( $result->data() );
		set_transient( $cache_key, $articles, self::CACHE_TTL_SECONDS );

		return $articles;
	}

	/**
	 * Normalizes API payload items into safe {title, excerpt, url} tuples.
	 *
	 * @param mixed $data Decoded "data" member of /knowledge or /knowledge/search.
	 * @return array<int, array{title: string, excerpt: string, url: string}>
	 */
	private function normalize_articles( $data ): array {
		if ( ! is_array( $data ) ) {
			return array();
		}

		$rows        = isset( $data['items'] ) && is_array( $data['items'] ) ? $data['items'] : $data;
		$public_slug = $this->connection_probe->effective_public_slug( $this->site_settings->public_slug() );
		$articles    = array();

		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) || empty( $row['title'] ) || ! is_string( $row['title'] ) ) {
				continue;
			}

			$slug = isset( $row['slug'] ) && is_string( $row['slug'] ) ? sanitize_key( $row['slug'] ) : '';
			$url  = '';
			if ( '' !== $slug ) {
				$url = '' !== $public_slug
					? $this->api_base_url . '/o/' . rawurlencode( $public_slug ) . '/kb/' . rawurlencode( $slug )
					: $this->api_base_url . '/kb/' . rawurlencode( $slug );
			}

			$articles[] = array(
				'title'   => sanitize_text_field( $row['title'] ),
				'excerpt' => isset( $row['excerpt'] ) && is_string( $row['excerpt'] ) ? sanitize_textarea_field( $row['excerpt'] ) : '',
				'url'     => $url,
			);
		}

		return $articles;
	}

	/**
	 * Builds Schema.org FAQPage JSON-LD structure.
	 *
	 * @param array<int, array{title: string, excerpt: string, url: string}> $articles Normalized articles.
	 * @return array<string, mixed>|null
	 */
	private function build_faq_schema_data( array $articles ): ?array {
		$entities = array();

		foreach ( $articles as $article ) {
			if ( '' === $article['excerpt'] ) {
				continue;
			}

			$entities[] = array(
				'@type'          => 'Question',
				'name'           => $article['title'],
				'acceptedAnswer' => array(
					'@type' => 'Answer',
					'text'  => $article['excerpt'],
				),
			);
		}

		if ( array() === $entities ) {
			return null;
		}

		return array(
			'@context'   => 'https://schema.org',
			'@type'      => 'FAQPage',
			'mainEntity' => $entities,
		);
	}
}
