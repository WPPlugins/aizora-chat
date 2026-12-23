<?php
/**
 * Plugin Name:       Aizora Chat
 * Description:       Connects your site to your Aizora AI agent and shows its chat widget.
 * Version:           1.4.2
 * Requires at least: 5.8
 * Requires PHP:      7.4
 * Author:            Aizora
 * Author URI:        https://aizora.cc
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       aizora-chat
 * Domain Path:       /languages
 *
 * @package Aizora_Chat
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // No direct access.
}

define( 'AIZORA_CHAT_VERSION', '1.4.2' );
define( 'AIZORA_CHAT_FILE', __FILE__ );

if ( ! defined( 'AIZORA_APP_URL' ) ) {
	// Base URL of the Aizora app. Override in wp-config.php for staging/local.
	define( 'AIZORA_APP_URL', 'https://agent.aizora.cc' );
}

/**
 * Main plugin controller.
 */
final class Aizora_Chat {

	const OPT_KEY    = 'aizora_connection_key';
	const OPT_AGENT  = 'aizora_agent_id';
	const OPT_CLIENT = 'aizora_client_id';
	const OPT_NAME   = 'aizora_agent_name';
	const OPT_STATUS = 'aizora_status';

	// Admin page: a top-level menu entry (since 1.3.1, was under Réglages).
	const PAGE_SLUG = 'aizora-chat';
	const PAGE_HOOK = 'toplevel_page_aizora-chat';
	// Opens the review form of the WordPress.org directory.
	const REVIEW_URL = 'https://wordpress.org/support/plugin/aizora-chat/reviews/#new-post';
	// Aizora "Z" mark, one colour: WordPress repaints it with the admin colour scheme.
	const MENU_ICON = 'data:image/svg+xml;base64,PHN2ZyB4bWxucz0iaHR0cDovL3d3dy53My5vcmcvMjAwMC9zdmciIHZpZXdCb3g9IjY2LjU0IDgyIDg2IDg2IiB3aWR0aD0iMjAiIGhlaWdodD0iMjAiPjxwYXRoIGZpbGw9ImJsYWNrIiBkPSJNMTUxLjE5LDE1My43M3YtNS42MmMwLS41OC0uNDctMS4wNi0xLjA2LTEuMDZoLTIxLjg2Yy03LjU1LDAtMTEuNzYtOC43MS03LjA4LTE0LjYzbDI4LjY1LTM2LjJjLjU1LS42OS4wNS0xLjcxLS44My0xLjcxaC04LjkyYy0uMzIsMC0uNjEuMTQtLjgyLjM4bC00Ny45LDU4LjE2Yy0uNTcuNjktLjA4LDEuNzMuODIsMS43M2g1Ny45NWMuNTgsMCwxLjA2LS40NywxLjA2LTEuMDZaIi8+PHBhdGggZmlsbD0iYmxhY2siIGQ9Ik02Ny44OSw5NS41N3Y1LjYyYzAsLjU4LjQ3LDEuMDYsMS4wNiwxLjA2aDIxLjg2YzcuNTUsMCwxMS43Niw4LjcxLDcuMDgsMTQuNjNsLTI4LjY1LDM2LjJjLS41NS42OS0uMDUsMS43MS44MywxLjcxaDguOTJjLjMyLDAsLjYxLS4xNC44Mi0uMzhsNDcuOS01OC4xNmMuNTctLjY5LjA4LTEuNzMtLjgyLTEuNzNoLTU3Ljk1Yy0uNTgsMC0xLjA2LjQ3LTEuMDYsMS4wNloiLz48L3N2Zz4=';

	// One-click connection (1.4.0): per-user transients, never in the URL.
	const CONNECT_TRANSIENT = 'aizora_connect_';
	const CONNECT_TTL       = 600;
	const NOTICE_TRANSIENT  = 'aizora_notice_';

	// Front-end status cache (seconds) — bounds how fast a dashboard-side disconnect
	// propagates to the public site without calling Aizora on every page load.
	const TRANSIENT     = 'aizora_status_cache';
	const TRANSIENT_TTL = 600;
	// One visitor at a time re-checks the status (atomic option), with a short
	// timeout: page loads never pile up behind a slow Aizora answer.
	const STATUS_LOCK         = 'aizora_status_lock';
	const STATUS_LOCK_TTL     = 30;
	const FRONT_CHECK_TIMEOUT = 3;

	// Order tracking (WooCommerce): signed requests only, replay window, attempt limits.
	const SIGNATURE_WINDOW     = 300;
	const MAX_FAILS_PER_ORDER  = 5;
	const MAX_LOOKUPS_PER_HOUR = 60;

	/**
	 * Register WordPress hooks.
	 */
	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'register_settings_page' ) );
		add_action( 'admin_menu', array( __CLASS__, 'redirect_legacy_page' ), 999 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'enqueue_admin_assets' ) );
		add_action( 'load-' . self::PAGE_HOOK, array( __CLASS__, 'handle_page_load' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'enqueue_widget' ) );
		add_filter( 'script_loader_tag', array( __CLASS__, 'widget_script_tag' ), 10, 2 );
		add_action( 'rest_api_init', array( __CLASS__, 'register_rest_routes' ) );
		add_filter(
			'plugin_action_links_' . plugin_basename( AIZORA_CHAT_FILE ),
			array( __CLASS__, 'settings_link' )
		);
		add_filter( 'plugin_row_meta', array( __CLASS__, 'review_link' ), 10, 2 );
	}

	/**
	 * Add the Aizora Chat page as a top-level entry of the admin menu, near the
	 * bottom (after Réglages).
	 */
	public static function register_settings_page() {
		add_menu_page(
			__( 'Aizora Chat', 'aizora-chat' ),
			__( 'Aizora Chat', 'aizora-chat' ),
			'manage_options',
			self::PAGE_SLUG,
			array( __CLASS__, 'render_settings_page' ),
			self::MENU_ICON,
			81
		);
	}

	/**
	 * URL of the plugin's admin page.
	 *
	 * @return string
	 */
	public static function page_url() {
		return admin_url( 'admin.php?page=' . self::PAGE_SLUG );
	}

	/**
	 * The page lived under Réglages until 1.3.0: send old links and bookmarks
	 * (options-general.php?page=aizora-chat) to the new page. Runs on admin_menu,
	 * before WordPress checks access to the requested page.
	 */
	public static function redirect_legacy_page() {
		global $pagenow;
		if ( 'options-general.php' !== $pagenow || ! isset( $_GET['page'] ) || self::PAGE_SLUG !== $_GET['page'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only routing.
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Add a "Réglages" link on the Plugins list row.
	 *
	 * @param array $links Existing action links.
	 * @return array
	 */
	public static function settings_link( $links ) {
		$url     = self::page_url();
		$links[] = '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'aizora-chat' ) . '</a>';
		return $links;
	}

	/**
	 * Add a "Leave a review" link after "View details" on the Plugins list row.
	 *
	 * @param array  $links Existing meta links of the row.
	 * @param string $file  Plugin file of the row.
	 * @return array
	 */
	public static function review_link( $links, $file ) {
		if ( plugin_basename( AIZORA_CHAT_FILE ) === $file ) {
			$links[] = '<a href="' . esc_url( self::REVIEW_URL ) . '" target="_blank" rel="noopener">' . esc_html__( 'Leave a review', 'aizora-chat' ) . '</a>';
		}
		return $links;
	}

	/**
	 * Enqueue admin CSS only on our settings page.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public static function enqueue_admin_assets( $hook ) {
		if ( self::PAGE_HOOK !== $hook ) {
			return;
		}
		wp_enqueue_style(
			'aizora-chat-admin',
			plugins_url( 'assets/admin.css', AIZORA_CHAT_FILE ),
			array(),
			AIZORA_CHAT_VERSION
		);
	}

	/**
	 * Before the page is output (load-{hook}): start the one-click connection,
	 * finish it when Aizora sends the admin back, or disconnect. Each ends with a
	 * redirect, so the page itself never shows a code or a state in its URL.
	 */
	public static function handle_page_load() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// "Connecter à Aizora" and "Changer d'agent".
		if ( isset( $_POST['aizora_connect'] ) ) {
			check_admin_referer( 'aizora_action' );
			self::start_connect();
		}

		// Disconnect: Aizora revokes the key (and refuses the widget on this site,
		// even on pages cached elsewhere), then everything local is wiped and the
		// page caches are emptied so the bubble is gone at once.
		if ( isset( $_POST['aizora_disconnect'] ) ) {
			check_admin_referer( 'aizora_action' );
			self::remote_disconnect( (string) get_option( self::OPT_KEY, '' ) );
			self::clear_local();
			$purged = self::purge_page_caches();
			self::set_notice(
				'success',
				empty( $purged )
					? __( 'Site disconnected: the chat bubble has been removed from your site. No known page cache was found; if you use a CDN, clear its cache too.', 'aizora-chat' )
					/* translators: %s: list of cache plugins that were emptied. */
					: sprintf( __( 'Site disconnected: the chat bubble has been removed from your site and the caches have been cleared (%s).', 'aizora-chat' ), implode( ', ', $purged ) )
			);
			wp_safe_redirect( self::page_url() );
			exit;
		}

		// Back from Aizora (authorised or cancelled).
		if ( isset( $_GET['aizora_cb'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- protected by the state stored for this user.
			self::finish_connect();
		}
	}

	/**
	 * Send the admin to Aizora to authorise this site (OAuth-like, with PKCE).
	 * The state and the code_verifier stay on this server, in a transient of the
	 * current user, for 10 minutes; Aizora only sees the challenge.
	 */
	private static function start_connect() {
		$return_url = add_query_arg( 'aizora_cb', '1', self::page_url() );
		$scheme     = (string) wp_parse_url( $return_url, PHP_URL_SCHEME );
		$host       = (string) wp_parse_url( $return_url, PHP_URL_HOST );
		if ( 'https' !== $scheme && ! self::is_local_host( $host ) ) {
			self::set_notice( 'error', __( 'Connecting to Aizora requires your admin to use HTTPS. Turn on HTTPS for your site, then try again.', 'aizora-chat' ) );
			wp_safe_redirect( self::page_url() );
			exit;
		}

		try {
			$state    = bin2hex( random_bytes( 32 ) );
			$verifier = self::base64url( random_bytes( 64 ) );
		} catch ( Exception $e ) {
			self::set_notice( 'error', __( 'The connection could not be prepared on this server. Please try again.', 'aizora-chat' ) );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		set_transient(
			self::CONNECT_TRANSIENT . get_current_user_id(),
			array(
				'state'    => $state,
				'verifier' => $verifier,
			),
			self::CONNECT_TTL
		);

		$params = array(
			'site_url'       => home_url(),
			'site_name'      => wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES ),
			'return_url'     => $return_url,
			'state'          => $state,
			'code_challenge' => self::base64url( hash( 'sha256', $verifier, true ) ),
			'version'        => AIZORA_CHAT_VERSION,
			'woocommerce'    => self::has_woocommerce() ? '1' : '0',
			'lang'           => self::ui_lang(),
		);
		$url = AIZORA_APP_URL . '/connect/wordpress?' . http_build_query( $params, '', '&', PHP_QUERY_RFC3986 );

		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'allow_app_host' ) );
		wp_safe_redirect( $url );
		exit;
	}

	/**
	 * Let wp_safe_redirect() go to the Aizora app (and nowhere else).
	 *
	 * @param array $hosts Allowed hosts.
	 * @return array
	 */
	public static function allow_app_host( $hosts ) {
		$app = wp_parse_url( AIZORA_APP_URL, PHP_URL_HOST );
		if ( $app ) {
			$hosts[] = $app;
		}
		return $hosts;
	}

	/**
	 * Aizora sent the admin back: check the state of this user's request (single
	 * use), then trade the code server to server for the connection key.
	 */
	private static function finish_connect() {
		$transient = self::CONNECT_TRANSIENT . get_current_user_id();
		$saved     = get_transient( $transient );
		delete_transient( $transient );

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- the state below is the CSRF check.
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : '';
		$code  = isset( $_GET['code'] ) ? sanitize_text_field( wp_unslash( $_GET['code'] ) ) : '';
		$error = isset( $_GET['error'] ) ? sanitize_key( wp_unslash( $_GET['error'] ) ) : '';
		// phpcs:enable

		if ( ! is_array( $saved ) || empty( $saved['state'] ) || empty( $saved['verifier'] ) || '' === $state || ! hash_equals( (string) $saved['state'], $state ) ) {
			self::set_notice( 'error', __( 'This connection request has expired or is not valid. Click “Connect to Aizora” again.', 'aizora-chat' ) );
		} elseif ( '' !== $error || '' === $code ) {
			self::set_notice( 'info', __( 'Connection cancelled. Nothing was changed.', 'aizora-chat' ) );
		} else {
			$result = self::exchange_code( $code, (string) $saved['verifier'] );
			if ( is_wp_error( $result ) ) {
				self::set_notice( 'error', $result->get_error_message() );
			} else {
				update_option( self::OPT_KEY, $result['key'], false );
				update_option( self::OPT_AGENT, $result['agent_id'] );
				update_option( self::OPT_CLIENT, $result['client_id'] );
				update_option( self::OPT_NAME, $result['agent_name'] );
				update_option( self::OPT_STATUS, 'connected' );
				// Aizora just accepted the connection: the public site queues the
				// widget at once, without asking Aizora again first.
				set_transient( self::TRANSIENT, '1', self::TRANSIENT_TTL );
				delete_option( self::STATUS_LOCK );
				// Cached pages and optimized CSS/JS were built without the widget
				// (or with the previous agent): empty them so the bubble shows now.
				$purged = self::purge_page_caches();
				self::set_notice(
					'success',
					empty( $purged )
						/* translators: %s: connected agent name. */
						? sprintf( __( 'Connected to the agent “%s”. The chat bubble now shows on your site. No known page cache was found; if you use a CDN, clear its cache too.', 'aizora-chat' ), $result['agent_name'] )
						/* translators: 1: connected agent name, 2: list of cache plugins that were emptied. */
						: sprintf( __( 'Connected to the agent “%1$s”. The chat bubble now shows on your site and the caches have been cleared (%2$s).', 'aizora-chat' ), $result['agent_name'], implode( ', ', $purged ) )
				);
			}
		}

		wp_safe_redirect( self::page_url() );
		exit;
	}

	/**
	 * Trade the one-time code (and the PKCE verifier) for the connection key.
	 *
	 * @param string $code     One-time code sent back by Aizora.
	 * @param string $verifier PKCE code_verifier kept on this server.
	 * @return array|WP_Error array{key,agent_id,client_id,agent_name} or error.
	 */
	private static function exchange_code( $code, $verifier ) {
		$response = wp_remote_post(
			AIZORA_APP_URL . '/api/integrations/wordpress/token',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'code'           => $code,
						'code_verifier'  => $verifier,
						'site_url'       => home_url(),
						'woocommerce'    => self::has_woocommerce(),
						'plugin_version' => AIZORA_CHAT_VERSION,
					)
				),
			)
		);

		if ( is_wp_error( $response ) ) {
			return new WP_Error(
				'aizora_http',
				/* translators: %s: HTTP error detail. */
				sprintf( __( 'Aizora could not be reached: %s', 'aizora-chat' ), $response->get_error_message() )
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$body   = json_decode( wp_remote_retrieve_body( $response ), true );
		$body   = is_array( $body ) ? $body : array();

		$ok = 200 === $status
			&& ! empty( $body['key'] ) && is_string( $body['key'] ) && strlen( $body['key'] ) <= 200
			&& ! empty( $body['agent_id'] ) && ! empty( $body['client_id'] );
		if ( $ok ) {
			return array(
				'key'        => $body['key'],
				'agent_id'   => sanitize_text_field( (string) $body['agent_id'] ),
				'client_id'  => sanitize_text_field( (string) $body['client_id'] ),
				'agent_name' => sanitize_text_field( isset( $body['agent_name'] ) ? (string) $body['agent_name'] : '' ),
			);
		}

		$reason = isset( $body['code'] ) ? (string) $body['code'] : '';
		switch ( $reason ) {
			case 'expired':
			case 'used':
			case 'invalid':
				$message = __( 'The connection code has expired. Click “Connect to Aizora” again.', 'aizora-chat' );
				break;
			case 'other_account':
				$message = __( 'This site is already linked to another Aizora account. Disconnect it from that account, then try again.', 'aizora-chat' );
				break;
			case 'plan':
				$message = __( 'The WordPress integration is not included in your Aizora plan.', 'aizora-chat' );
				break;
			case 'rate_limited':
				$message = __( 'Too many attempts. Please try again in a few minutes.', 'aizora-chat' );
				break;
			default:
				$message = __( 'Aizora refused the connection. Please try again.', 'aizora-chat' );
		}
		return new WP_Error( 'aizora_token', $message );
	}

	/**
	 * Remember a message for the next display of the page (this user, 1 minute).
	 *
	 * @param string $type    success, error or info.
	 * @param string $message Message (escaped on output).
	 */
	private static function set_notice( $type, $message ) {
		set_transient(
			self::NOTICE_TRANSIENT . get_current_user_id(),
			array(
				'type'    => $type,
				'message' => $message,
			),
			60
		);
	}

	/**
	 * Read and forget the pending message.
	 *
	 * @return array|null
	 */
	private static function take_notice() {
		$key    = self::NOTICE_TRANSIENT . get_current_user_id();
		$notice = get_transient( $key );
		delete_transient( $key );
		return is_array( $notice ) ? $notice : null;
	}

	/**
	 * Interface language passed to Aizora (fr or en).
	 *
	 * @return string
	 */
	private static function ui_lang() {
		return 0 === strpos( (string) get_user_locale(), 'fr' ) ? 'fr' : 'en';
	}

	/**
	 * Whether a host is a local development address (http allowed there).
	 *
	 * @param string $host Host name.
	 * @return bool
	 */
	private static function is_local_host( $host ) {
		$host = strtolower( (string) $host );
		return 'localhost' === $host || '127.0.0.1' === $host || '[::1]' === $host || '.localhost' === substr( $host, -10 );
	}

	/**
	 * base64url without padding (RFC 7636).
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private static function base64url( $bytes ) {
		return rtrim( strtr( base64_encode( $bytes ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- PKCE encoding.
	}

	/**
	 * Render the plugin page: a standard WordPress header (other plugins' notices
	 * go under it, not inside the card), then one card.
	 */
	public static function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		$notice = self::take_notice();

		// Self-heal: reflect a disconnect performed from the Aizora dashboard.
		if ( 'connected' === get_option( self::OPT_STATUS, 'disconnected' ) ) {
			$remote = self::verify_status( (string) get_option( self::OPT_KEY, '' ) );
			if ( null !== $remote && empty( $remote['connected'] ) ) {
				self::clear_local();
				self::purge_page_caches();
				if ( empty( $notice ) ) {
					$notice = array(
						'type'    => 'info',
						'message' => __( 'This site was disconnected from the Aizora dashboard.', 'aizora-chat' ),
					);
				}
			} elseif ( null !== $remote ) {
				set_transient( self::TRANSIENT, '1', self::TRANSIENT_TTL );
			}
		}

		$connected = ( 'connected' === get_option( self::OPT_STATUS, 'disconnected' ) );
		$agent     = (string) get_option( self::OPT_NAME, '' );
		$agent_id  = (string) get_option( self::OPT_AGENT, '' );
		$site_host = preg_replace( '/^www\./', '', (string) wp_parse_url( home_url(), PHP_URL_HOST ) );
		$dashboard = AIZORA_APP_URL . '/dashboard/integration/wordpress' . ( '' !== $agent_id ? '?agentId=' . rawurlencode( $agent_id ) : '' );
		?>
		<div class="wrap aizora-wrap">
			<h1 class="aizora-title">
				<svg class="aizora-z" viewBox="93 93 314 314" width="28" height="28" aria-hidden="true" focusable="false"><path fill="currentColor" d="M406.63,359.36v-21.14c0-2.19-1.78-3.97-3.97-3.97h-82.22c-28.39,0-44.24-32.76-26.62-55.02l107.72-136.11c2.06-2.6.21-6.44-3.12-6.44h-33.55c-1.19,0-2.31.53-3.07,1.45l-180.12,218.72c-2.13,2.59-.29,6.5,3.07,6.5h217.91c2.19,0,3.97-1.78,3.97-3.97Z"/><path fill="currentColor" d="M93.37,140.64v21.14c0,2.19,1.78,3.97,3.97,3.97h82.22c28.39,0,44.24,32.76,26.62,55.02l-107.72,136.11c-2.06,2.6-.21,6.44,3.12,6.44h33.55c1.19,0,2.31-.53,3.07-1.45l180.12-218.72c2.13-2.59.29-6.5-3.07-6.5H97.35c-2.19,0-3.97,1.78-3.97,3.97Z"/></svg>
				<?php esc_html_e( 'Aizora Chat', 'aizora-chat' ); ?>
				<span class="aizora-pill <?php echo $connected ? 'is-on' : 'is-off'; ?>">
					<span class="aizora-dot" aria-hidden="true"></span>
					<?php echo $connected ? esc_html__( 'Connected', 'aizora-chat' ) : esc_html__( 'Not connected', 'aizora-chat' ); ?>
				</span>
			</h1>
			<hr class="wp-header-end">

			<?php self::render_notice( $notice ); ?>

			<div class="aizora-card">
				<?php if ( $connected ) : ?>
					<p class="aizora-eyebrow"><span class="aizora-eyebrow-mark" aria-hidden="true"></span><?php esc_html_e( 'Agent shown on this site', 'aizora-chat' ); ?></p>
					<h2 class="aizora-card-title"><?php echo esc_html( '' !== $agent ? $agent : __( 'Aizora agent', 'aizora-chat' ) ); ?></h2>
					<p class="aizora-sub"><?php echo esc_html( $site_host ); ?></p>

					<ul class="aizora-facts">
						<li><?php esc_html_e( 'The chat widget shows on the public pages of the site, except the WooCommerce checkout and customer account pages.', 'aizora-chat' ); ?></li>
						<?php if ( self::has_woocommerce() ) : ?>
							<li><?php esc_html_e( 'WooCommerce order tracking: the agent gives the status of an order only when the visitor provides its number and billing email. You can turn it off in the Aizora dashboard.', 'aizora-chat' ); ?></li>
						<?php endif; ?>
					</ul>

					<div class="aizora-actions">
						<a class="aizora-btn aizora-btn--primary" href="<?php echo esc_url( $dashboard ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Open the dashboard', 'aizora-chat' ); ?></a>
						<form method="post" action="<?php echo esc_url( self::page_url() ); ?>">
							<?php wp_nonce_field( 'aizora_action' ); ?>
							<button type="submit" name="aizora_connect" class="aizora-btn aizora-btn--line"><?php esc_html_e( 'Change agent', 'aizora-chat' ); ?></button>
						</form>
						<form method="post" action="<?php echo esc_url( self::page_url() ); ?>" class="aizora-disconnect">
							<?php wp_nonce_field( 'aizora_action' ); ?>
							<button type="submit" name="aizora_disconnect" class="aizora-link-quiet" onclick="return confirm('<?php echo esc_js( __( 'Disconnect this site? The chat bubble is removed right away and the page caches are cleared.', 'aizora-chat' ) ); ?>');"><?php esc_html_e( 'Disconnect', 'aizora-chat' ); ?></button>
						</form>
					</div>
					<p class="aizora-foot">
						<?php esc_html_e( 'What do you think of Aizora Chat?', 'aizora-chat' ); ?>
						<a href="<?php echo esc_url( self::REVIEW_URL ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Leave a review', 'aizora-chat' ); ?></a>
					</p>
				<?php else : ?>
					<p class="aizora-eyebrow"><span class="aizora-eyebrow-mark" aria-hidden="true"></span><?php esc_html_e( 'Connection', 'aizora-chat' ); ?></p>
					<h2 class="aizora-card-title"><?php esc_html_e( 'Connect your site to Aizora', 'aizora-chat' ); ?></h2>
					<p class="aizora-sub"><?php esc_html_e( 'You choose the agent to show from your Aizora account. No key to copy: the connection is exchanged securely between your site and Aizora.', 'aizora-chat' ); ?></p>
					<form method="post" action="<?php echo esc_url( self::page_url() ); ?>" class="aizora-actions">
						<?php wp_nonce_field( 'aizora_action' ); ?>
						<button type="submit" name="aizora_connect" class="aizora-btn aizora-btn--primary aizora-btn--lg"><?php esc_html_e( 'Connect to Aizora', 'aizora-chat' ); ?></button>
					</form>
					<p class="aizora-foot">
						<?php esc_html_e( 'No account yet?', 'aizora-chat' ); ?>
						<a href="<?php echo esc_url( AIZORA_APP_URL . '/register?lang=' . self::ui_lang() ); ?>" target="_blank" rel="noopener"><?php esc_html_e( 'Create an account', 'aizora-chat' ); ?></a>
					</p>
				<?php endif; ?>
			</div>
		</div>
		<?php
	}

	/**
	 * Render a WordPress notice (escaped). Placed right under the header.
	 *
	 * @param array|null $notice array{type:string,message:string}.
	 */
	private static function render_notice( $notice ) {
		if ( empty( $notice ) ) {
			return;
		}
		$classes = array(
			'success' => 'notice-success',
			'error'   => 'notice-error',
			'info'    => 'notice-info',
		);
		$class = isset( $classes[ $notice['type'] ] ) ? $classes[ $notice['type'] ] : 'notice-info';
		printf(
			'<div class="notice %1$s is-dismissible"><p>%2$s</p></div>',
			esc_attr( $class ),
			esc_html( $notice['message'] )
		);
	}

	/**
	 * Clear all local connection state (used by disconnect and self-heal).
	 */
	private static function clear_local() {
		delete_option( self::OPT_KEY );
		delete_option( self::OPT_AGENT );
		delete_option( self::OPT_CLIENT );
		delete_option( self::OPT_NAME );
		update_option( self::OPT_STATUS, 'disconnected' );
		// Status cache of the public site: without it, enqueue_widget() reads the
		// option above and never queues the script again.
		delete_transient( self::TRANSIENT );
		delete_option( self::STATUS_LOCK );
		if ( is_user_logged_in() ) {
			delete_transient( self::CONNECT_TRANSIENT . get_current_user_id() );
		}
	}

	/**
	 * Empty the page caches of the known cache plugins and their optimized
	 * (minified, combined) CSS/JS, each only when the plugin is active, then
	 * the object cache. Runs on connect, change of agent and disconnect, so
	 * no cached page or optimized file keeps the old state of the widget.
	 * Other caches can hook `aizora_chat_purge_caches`.
	 *
	 * Must run before any output: LiteSpeed skips its CSS/JS purge once
	 * headers are sent (both callers redirect afterwards).
	 *
	 * @return string[] Names of the caches emptied.
	 */
	private static function purge_page_caches() {
		$done = array();
		$run  = function ( $name, $callback ) use ( &$done ) {
			try {
				call_user_func( $callback );
				$done[] = $name;
			} catch ( Throwable $e ) {
				// A cache plugin failing must never block the connection.
				unset( $e );
			}
		};

		// LiteSpeed Cache (Hostinger and most LiteSpeed hosts): purge_all also
		// deletes the optimized CSS/JS (minified, combined) and local resources.
		if ( has_action( 'litespeed_purge_all' ) || defined( 'LSCWP_V' ) ) {
			$run( 'LiteSpeed Cache', function () { do_action( 'litespeed_purge_all' ); } ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own purge hook.
		}
		// WP Rocket: pages, then minified / combined CSS and JS.
		if ( function_exists( 'rocket_clean_domain' ) ) {
			$run(
				'WP Rocket',
				function () {
					rocket_clean_domain();
					if ( function_exists( 'rocket_clean_minify' ) ) {
						rocket_clean_minify();
					}
				}
			);
		}
		// W3 Total Cache: every cache, minify included.
		if ( function_exists( 'w3tc_flush_all' ) ) {
			$run( 'W3 Total Cache', 'w3tc_flush_all' );
		}
		if ( function_exists( 'wp_cache_clear_cache' ) ) {
			$run( 'WP Super Cache', 'wp_cache_clear_cache' );
		}
		// WP Fastest Cache: true = minified CSS/JS too.
		if ( function_exists( 'wpfc_clear_all_cache' ) ) {
			$run( 'WP Fastest Cache', function () { wpfc_clear_all_cache( true ); } );
		} elseif ( has_action( 'wpfc_clear_all_cache' ) ) {
			$run( 'WP Fastest Cache', function () { do_action( 'wpfc_clear_all_cache', true ); } ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own purge hook.
		}
		// SiteGround Optimizer: everything (combined / minified assets too) when available.
		if ( function_exists( 'sg_cachepress_purge_everything' ) ) {
			$run( 'SiteGround Optimizer', 'sg_cachepress_purge_everything' );
		} elseif ( function_exists( 'sg_cachepress_purge_cache' ) ) {
			$run( 'SiteGround Optimizer', 'sg_cachepress_purge_cache' );
		}
		// Breeze: all its caches, minification included.
		if ( has_action( 'breeze_clear_all_cache' ) ) {
			$run( 'Breeze', function () { do_action( 'breeze_clear_all_cache' ); } ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own purge hook.
		}
		if ( has_action( 'cache_enabler_clear_complete_cache' ) ) {
			$run( 'Cache Enabler', function () { do_action( 'cache_enabler_clear_complete_cache' ); } ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own purge hook.
		}
		// Autoptimize: its optimized CSS/JS.
		if ( class_exists( 'autoptimizeCache' ) && method_exists( 'autoptimizeCache', 'clearall' ) ) {
			$run( 'Autoptimize', array( 'autoptimizeCache', 'clearall' ) );
		}
		// Hummingbird: page cache, then asset optimization (minify).
		if ( has_action( 'wphb_clear_page_cache' ) || class_exists( '\Hummingbird\Core\Utils' ) ) {
			$run(
				'Hummingbird',
				function () {
					do_action( 'wphb_clear_page_cache' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own purge hook.
					if ( class_exists( '\Hummingbird\Core\Utils' ) && method_exists( '\Hummingbird\Core\Utils', 'get_module' ) ) {
						$minify = \Hummingbird\Core\Utils::get_module( 'minify' );
						if ( is_object( $minify ) && method_exists( $minify, 'clear_cache' ) ) {
							$minify->clear_cache( false );
						}
					}
				}
			);
		}
		if ( has_action( 'rt_nginx_helper_purge_all' ) ) {
			$run( 'Nginx Helper', function () { do_action( 'rt_nginx_helper_purge_all' ); } ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- the cache plugin's own purge hook.
		}

		wp_cache_flush();

		/**
		 * Empty other caches after a disconnect, and add their names to the list
		 * shown to the administrator.
		 *
		 * @param string[] $done Names of the caches already emptied.
		 */
		$done = apply_filters( 'aizora_chat_purge_caches', $done );
		return array_values( array_unique( array_filter( array_map( 'strval', (array) $done ) ) ) );
	}

	/**
	 * Tell Aizora this site is disconnecting (best-effort).
	 *
	 * @param string $key Connection key.
	 */
	private static function remote_disconnect( $key ) {
		if ( empty( $key ) ) {
			return;
		}
		wp_remote_post(
			AIZORA_APP_URL . '/api/integrations/wordpress/disconnect',
			array(
				'timeout' => 8,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( array( 'key' => $key ) ),
			)
		);
	}

	/**
	 * Ask Aizora whether this key is still connected.
	 *
	 * @param string $key     Connection key.
	 * @param int    $timeout Seconds to wait for Aizora.
	 * @return array|null Decoded body, or null on network/HTTP error.
	 */
	private static function verify_status( $key, $timeout = 8 ) {
		if ( empty( $key ) ) {
			return array( 'connected' => false );
		}
		$response = wp_remote_post(
			AIZORA_APP_URL . '/api/integrations/wordpress/status',
			array(
				'timeout' => $timeout,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode(
					array(
						'key'            => $key,
						'woocommerce'    => self::has_woocommerce(),
						'plugin_version' => AIZORA_CHAT_VERSION,
					)
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			return null;
		}
		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$body = json_decode( wp_remote_retrieve_body( $response ), true );
		return is_array( $body ) ? $body : null;
	}

	/**
	 * Whether the widget should be injected, using a short-lived cache so a
	 * dashboard-side disconnect propagates to the public site within TRANSIENT_TTL.
	 *
	 * @return bool
	 */
	private static function is_connected_cached() {
		if ( 'connected' !== get_option( self::OPT_STATUS, 'disconnected' ) ) {
			return false;
		}
		$cached = get_transient( self::TRANSIENT );
		if ( false !== $cached ) {
			return '1' === $cached;
		}
		// Another page load is already asking Aizora: keep the widget meanwhile.
		if ( ! self::acquire_status_lock() ) {
			return true;
		}
		$remote = self::verify_status( (string) get_option( self::OPT_KEY, '' ), self::FRONT_CHECK_TIMEOUT );
		delete_option( self::STATUS_LOCK );
		if ( null === $remote ) {
			// Network error — fail open (keep the widget), retry soon.
			set_transient( self::TRANSIENT, '1', 120 );
			return true;
		}
		if ( empty( $remote['connected'] ) ) {
			// Disconnected from the dashboard: wipe and empty the page caches once,
			// so cached pages stop carrying the widget (Aizora refuses it meanwhile).
			self::clear_local();
			self::purge_page_caches();
			return false;
		}
		set_transient( self::TRANSIENT, '1', self::TRANSIENT_TTL );
		return true;
	}

	/**
	 * Take the status-check lock (add_option is atomic: the row is unique).
	 * A lock older than STATUS_LOCK_TTL is considered stale and taken over.
	 *
	 * @return bool
	 */
	private static function acquire_status_lock() {
		if ( add_option( self::STATUS_LOCK, time(), '', false ) ) {
			return true;
		}
		$since = (int) get_option( self::STATUS_LOCK, 0 );
		if ( $since > 0 && time() - $since < self::STATUS_LOCK_TTL ) {
			return false;
		}
		delete_option( self::STATUS_LOCK );
		return add_option( self::STATUS_LOCK, time(), '', false );
	}

	/**
	 * Whether the widget belongs on the current page. Not on WooCommerce
	 * checkout or customer-account pages (payment and personal data stay free of
	 * third-party scripts). Sites can change it with the `aizora_chat_show_widget`
	 * filter.
	 *
	 * @return bool
	 */
	private static function widget_allowed_here() {
		$sensitive = ( function_exists( 'is_checkout' ) && is_checkout() )
			|| ( function_exists( 'is_account_page' ) && is_account_page() );
		/**
		 * Filter whether the Aizora widget is shown on the current page.
		 *
		 * @param bool $show      Default: false on checkout and account pages, true elsewhere.
		 * @param bool $sensitive Whether the page is a WooCommerce checkout or account page.
		 */
		return (bool) apply_filters( 'aizora_chat_show_widget', ! $sensitive, $sensitive );
	}

	/**
	 * Enqueue the Aizora widget on public pages when connected (deferred, in the
	 * footer). widget.js finds its own tag through document.currentScript, which
	 * deferred scripts keep.
	 */
	public static function enqueue_widget() {
		if ( is_admin() || ! self::widget_allowed_here() || ! self::is_connected_cached() ) {
			return;
		}
		if ( '' === (string) get_option( self::OPT_AGENT, '' ) ) {
			return;
		}
		wp_enqueue_script(
			'aizora-chat-widget',
			AIZORA_APP_URL . '/widget.js',
			array(),
			null, // No ?ver=: the app serves the current widget.
			array(
				'in_footer' => true,
				'strategy'  => 'defer',
			)
		);
	}

	/**
	 * Add the agent ids to the widget's <script> tag (escaped).
	 *
	 * @param string $tag    Script tag HTML.
	 * @param string $handle Script handle.
	 * @return string
	 */
	public static function widget_script_tag( $tag, $handle ) {
		if ( 'aizora-chat-widget' !== $handle ) {
			return $tag;
		}
		$attrs = sprintf(
			' data-client-id="%1$s" data-agent-id="%2$s"',
			esc_attr( (string) get_option( self::OPT_CLIENT, '' ) ),
			esc_attr( (string) get_option( self::OPT_AGENT, '' ) )
		);
		return preg_replace( '/<script\b/', '<script' . $attrs, $tag, 1 );
	}

	/* ------------------------------------------------------------------
	 * WooCommerce order tracking
	 * ------------------------------------------------------------------ */

	/**
	 * Whether WooCommerce is active on this site.
	 *
	 * @return bool
	 */
	private static function has_woocommerce() {
		return class_exists( 'WooCommerce' ) && function_exists( 'wc_get_order' );
	}

	/**
	 * Register the signed order-status endpoint (aizora/v1/order-status).
	 */
	public static function register_rest_routes() {
		if ( ! self::has_woocommerce() ) {
			return;
		}
		register_rest_route(
			'aizora/v1',
			'/order-status',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'rest_order_status' ),
				'permission_callback' => array( __CLASS__, 'verify_signature' ),
			)
		);
	}

	/**
	 * Only Aizora can call the endpoint: HMAC-SHA256 of "{timestamp}.{raw body}"
	 * keyed with the SHA-256 (hex) of the connection key, within a 5-minute window.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public static function verify_signature( $request ) {
		$denied = new WP_Error( 'aizora_forbidden', 'Forbidden', array( 'status' => 401 ) );
		if ( 'connected' !== get_option( self::OPT_STATUS, 'disconnected' ) ) {
			return $denied;
		}
		$key = (string) get_option( self::OPT_KEY, '' );
		if ( '' === $key ) {
			return $denied;
		}
		$timestamp = (string) $request->get_header( 'x_aizora_timestamp' );
		$signature = (string) $request->get_header( 'x_aizora_signature' );
		if ( ! ctype_digit( $timestamp ) || abs( time() - (int) $timestamp ) > self::SIGNATURE_WINDOW ) {
			return $denied;
		}
		$expected = 'sha256=' . hash_hmac( 'sha256', $timestamp . '.' . $request->get_body(), hash( 'sha256', $key ) );
		if ( ! hash_equals( $expected, $signature ) ) {
			return $denied;
		}
		return true;
	}

	/**
	 * Increment an hourly counter transient and return the new value.
	 *
	 * @param string $name Transient name.
	 * @return int
	 */
	private static function bump( $name ) {
		$count = (int) get_transient( $name ) + 1;
		set_transient( $name, $count, HOUR_IN_SECONDS );
		return $count;
	}

	/**
	 * Order status for a visitor, only when the order number AND the billing
	 * e-mail match. Any mismatch returns the same {found:false} answer.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public static function rest_order_status( $request ) {
		$params = json_decode( $request->get_body(), true );
		$number = isset( $params['order_number'] ) ? ltrim( trim( (string) $params['order_number'] ), '#' ) : '';
		$email  = isset( $params['email'] ) ? strtolower( trim( (string) $params['email'] ) ) : '';

		$not_found = new WP_REST_Response( array( 'found' => false ), 200 );
		if ( '' === $number || strlen( $number ) > 40 || ! is_email( $email ) ) {
			return $not_found;
		}

		if ( (int) get_transient( 'aizora_ot_global' ) >= self::MAX_LOOKUPS_PER_HOUR ) {
			return new WP_REST_Response( array( 'found' => false, 'limited' => true ), 200 );
		}
		self::bump( 'aizora_ot_global' );

		// Same lookup as WooCommerce's own [woocommerce_order_tracking] shortcode,
		// so sequential-order-number extensions keep working.
		$order_id = apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $number ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, same lookup as its tracking shortcode.

		// Failures are counted per ORDER, whatever way the number is written
		// ("0123", "123.0", "1.23e2" all reach order 123): one key per resolved id.
		$canonical = is_numeric( $order_id )
			? 'id:' . absint( $order_id )
			: 'n:' . preg_replace( '/[^a-z0-9]/', '', strtolower( $number ) );
		$fail_key  = 'aizora_ot_fail_' . md5( $canonical );
		if ( (int) get_transient( $fail_key ) >= self::MAX_FAILS_PER_ORDER ) {
			return new WP_REST_Response( array( 'found' => false, 'limited' => true ), 200 );
		}

		$order = is_numeric( $order_id ) ? wc_get_order( absint( $order_id ) ) : false;

		$billing = $order ? strtolower( (string) $order->get_billing_email() ) : '';
		$status  = $order ? $order->get_status() : '';
		$match   = $order
			&& '' !== $billing
			&& hash_equals( $billing, $email )
			&& ! in_array( $status, array( 'checkout-draft', 'auto-draft', 'trash' ), true );

		if ( ! $match ) {
			self::bump( $fail_key );
			return $not_found;
		}

		$items = array();
		foreach ( array_slice( $order->get_items(), 0, 10 ) as $item ) {
			$items[] = array(
				'name'     => wp_strip_all_tags( $item->get_name() ),
				'quantity' => (int) $item->get_quantity(),
			);
		}

		$date = function ( $value ) {
			return $value ? $value->date( 'c' ) : null;
		};

		$data = array(
			'found'           => true,
			'order_number'    => (string) $order->get_order_number(),
			'status'          => $status,
			'status_label'    => wc_get_order_status_name( $status ),
			'created_at'      => $date( $order->get_date_created() ),
			'paid_at'         => $date( $order->get_date_paid() ),
			'completed_at'    => $date( $order->get_date_completed() ),
			'items'           => $items,
			'item_count'      => (int) $order->get_item_count(),
			'total'           => html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ), ENT_QUOTES, 'UTF-8' ),
			'shipping_method' => wp_strip_all_tags( (string) $order->get_shipping_method() ),
			'tracking'        => self::order_tracking( $order ),
		);

		return new WP_REST_Response( $data, 200 );
	}

	/**
	 * Shipment tracking numbers, when a tracking extension stores them
	 * (WooCommerce Shipment Tracking / Advanced Shipment Tracking meta), or
	 * from the `aizora_chat_order_tracking` filter for other extensions.
	 *
	 * @param WC_Order $order Order.
	 * @return array
	 */
	private static function order_tracking( $order ) {
		$out  = array();
		$meta = $order->get_meta( '_wc_shipment_tracking_items', true );
		if ( is_array( $meta ) ) {
			foreach ( array_slice( $meta, 0, 5 ) as $row ) {
				if ( empty( $row['tracking_number'] ) ) {
					continue;
				}
				$provider = ! empty( $row['custom_tracking_provider'] ) ? $row['custom_tracking_provider'] : ( isset( $row['tracking_provider'] ) ? $row['tracking_provider'] : '' );
				$out[]    = array(
					'provider' => sanitize_text_field( (string) $provider ),
					'number'   => sanitize_text_field( (string) $row['tracking_number'] ),
					'url'      => isset( $row['custom_tracking_link'] ) ? esc_url_raw( (string) $row['custom_tracking_link'] ) : '',
				);
			}
		}
		/**
		 * Filter the tracking entries returned to the Aizora agent.
		 *
		 * @param array    $out   Entries {provider, number, url}.
		 * @param WC_Order $order Order.
		 */
		return apply_filters( 'aizora_chat_order_tracking', $out, $order );
	}
}

Aizora_Chat::init();

