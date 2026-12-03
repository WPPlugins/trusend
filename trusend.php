<?php
/**
 * Plugin Name:       TruSend Live Chat
 * Description:       The TruSend chat on your site. Connect it to TruSend with a one-time pairing code — no code to edit.
 * Version:           0.3.2
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * WC requires at least: 8.2
 * WC tested up to:   11.3
 * Author:            TruSend
 * Author URI:        https://trusend.ai
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       trusend
 *
 * The WordPress twin of shopify-app (CHA-477). Contracts: chat-api
 * docs/controllers/WordPressApiController; visitor-token and `appId` — CHA-1771.
 */

defined( 'ABSPATH' ) || exit;

const TRUSEND_VERSION = '0.3.2';

// The test contour overrides both in wp-config.php.
defined( 'TRUSEND_API_URL' ) || define( 'TRUSEND_API_URL', 'https://api.trusend.ai' );
defined( 'TRUSEND_WIDGET_URL' ) || define( 'TRUSEND_WIDGET_URL', 'https://cdn.trusend.ai/widget.js' );

// Orders are read through the WooCommerce CRUD only (wc_get_orders, get_meta), and the checkout is
// never touched. The `WC …` headers make WooCommerce hold the plugin to these declarations.
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

/**
 * POST to chat-api. Returns [HTTP status, decoded body]; status 0 when chat-api was not reached.
 */
function trusend_api( $path, $body = null, $api_key = '', $headers = array() ) {
	$args = array(
		'timeout' => 5,
		'headers' => array( 'Content-Type' => 'application/json' ) + $headers,
	);
	if ( null !== $body ) {
		$args['body'] = wp_json_encode( $body );
	}
	if ( '' !== $api_key ) {
		$args['headers']['X-TruSend-Api-Key'] = $api_key;
	}
	$response = wp_remote_post( TRUSEND_API_URL . $path, $args );
	if ( is_wp_error( $response ) ) {
		return array( 0, array() );
	}
	$decoded = json_decode( wp_remote_retrieve_body( $response ), true );
	return array( (int) wp_remote_retrieve_response_code( $response ), is_array( $decoded ) ? $decoded : array() );
}

/**
 * `appId` is null while the integration is turned off in TruSend: no chat on the site, but the key stays.
 */
function trusend_app_id_from( $config ) {
	return is_array( $config ) && isset( $config['appId'] ) && is_string( $config['appId'] ) ? $config['appId'] : '';
}

/**
 * chat-api ties the workspace to this address and takes an ASCII host only, so an IDN host goes as punycode.
 */
function trusend_site_url() {
	$url  = home_url();
	$host = (string) wp_parse_url( $url, PHP_URL_HOST );
	if ( function_exists( 'idn_to_ascii' ) && preg_match( '/[^\x00-\x7F]/', $host ) ) {
		$ascii = idn_to_ascii( $host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
		if ( $ascii ) {
			$url = str_replace( $host, $ascii, $url );
		}
	}
	return $url;
}

function trusend_settings_url() {
	return admin_url( 'options-general.php?page=trusend' );
}

function trusend_forget() {
	delete_option( 'trusend_api_key' );
	delete_option( 'trusend_app_id' );
	delete_option( 'trusend_orders_key_id' );
	wp_clear_scheduled_hook( 'trusend_refresh' );
}

/**
 * Re-reads the widget config. The portal promises the chat leaves the site once the key is
 * revoked (Disconnect, Rotate API key) or the integration is turned off.
 */
function trusend_refresh() {
	trusend_sweep_nonces();
	trusend_check( trusend_orders_ready() );
}
add_action( 'trusend_refresh', 'trusend_refresh' );

/**
 * The same check also tells chat-api whether it may look up orders here (CHA-1920). The capability
 * belongs to this exact key: after a re-pair or a rotated key chat-api waits for the new key to say so.
 *
 * @param bool $orders Whether the orders route below can answer.
 */
function trusend_check( $orders ) {
	$api_key = get_option( 'trusend_api_key' );
	if ( ! $api_key ) {
		return;
	}
	list( $status, $config ) = trusend_api( '/integrations/wp/widget-config', null, $api_key, array( 'X-TruSend-Orders-Api' => $orders ? '1' : '0' ) );
	if ( 401 === $status ) {
		trusend_forget();
		update_option( 'trusend_revoked', 1 );
	} elseif ( 200 === $status ) {
		update_option( 'trusend_app_id', trusend_app_id_from( $config ), false );
		// The decimal id chat-api signs order lookups with; empty — it does not ask.
		$key_id = $orders && isset( $config['ordersKeyId'] ) && is_string( $config['ordersKeyId'] ) ? $config['ordersKeyId'] : '';
		update_option( 'trusend_orders_key_id', $key_id, false );
	}
	// Anything else — chat-api down, mid-deploy — keeps the last good app id.
}

add_action(
	'init',
	function () {
		if ( get_option( 'trusend_api_key' ) && ! wp_next_scheduled( 'trusend_refresh' ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'hourly', 'trusend_refresh' );
		}
	}
);

/**
 * WooCommerce switched on or off, or the permalinks changed: the orders capability goes to chat-api
 * on the next request, where the plugins have settled — in this one a deactivated WooCommerce is
 * still loaded.
 */
function trusend_refresh_soon() {
	if ( get_option( 'trusend_api_key' ) ) {
		wp_schedule_single_event( time(), 'trusend_refresh' );
	}
}
add_action( 'activated_plugin', 'trusend_refresh_soon' );
add_action( 'deactivated_plugin', 'trusend_refresh_soon' );
add_action( 'permalink_structure_changed', 'trusend_refresh_soon' );

register_deactivation_hook(
	__FILE__,
	function () {
		wp_clear_scheduled_hook( 'trusend_refresh' );
		// With the plugin off nothing answers chat-api's order lookups.
		trusend_check( false );
	}
);

// ── Storefront ───────────────────────────────────────────────────────────────

/**
 * What kind of page this is, in the widget's words — Shopify's `request.page_type` (CHA-1916).
 * Null leaves it to the widget, which reads the address. The conditional tags answer false,
 * silently, before the `wp` hook; `wp_enqueue_scripts` runs well after it.
 */
function trusend_page_type() {
	// A shop set as the front page is still the home page.
	if ( is_front_page() ) {
		return 'index';
	}
	if ( function_exists( 'is_product' ) ) {
		if ( is_product() ) {
			return 'product';
		}
		if ( is_shop() || is_product_taxonomy() ) {
			return 'collection';
		}
		if ( is_cart() ) {
			return 'cart';
		}
		if ( is_checkout() ) {
			return 'checkout';
		}
		// Before is_account_page(), which is true on every endpoint of My account.
		if ( is_wc_endpoint_url( 'orders' ) || is_wc_endpoint_url( 'view-order' ) ) {
			return 'customers/order';
		}
		if ( is_account_page() ) {
			return 'customers/account';
		}
	}
	if ( is_search() ) {
		return 'search';
	}
	if ( is_404() ) {
		return '404';
	}
	if ( is_singular( 'post' ) ) {
		return 'article';
	}
	if ( is_page() ) {
		return 'page';
	}
	if ( is_home() || is_archive() ) {
		return 'blog';
	}
	return null;
}

function trusend_page() {
	$type = trusend_page_type();
	$page = null === $type ? null : array( 'type' => $type );
	if ( 'product' === $type ) {
		$product = wc_get_product( get_queried_object_id() );
		if ( $product ) {
			$page['product'] = array(
				'handle' => $product->get_slug(),
				'title'  => $product->get_name(),
			);
		}
	}
	/**
	 * Filters what the chat is told about the current page.
	 *
	 * @param array|null $page `type` and, on a product page, `product` with `handle` and `title`.
	 *                         Null lets the widget work it out from the address.
	 */
	return apply_filters( 'trusend_page', $page );
}

add_action(
	'wp_enqueue_scripts',
	function () {
		$app_id = get_option( 'trusend_app_id' );
		/**
		 * Filters whether the TruSend chat shows on the current page.
		 *
		 * @param bool $show Default true.
		 */
		if ( ! $app_id || ! apply_filters( 'trusend_show_widget', true ) ) {
			return;
		}
		$signed_in = is_user_logged_in();
		wp_enqueue_script( 'trusend-chat', plugins_url( 'assets/boot.js', __FILE__ ), array(), TRUSEND_VERSION, true );
		wp_add_inline_script(
			'trusend-chat',
			'var trusendChat = ' . wp_json_encode(
				array(
					'appId'      => $app_id,
					'page'       => trusend_page(),
					'widgetUrl'  => TRUSEND_WIDGET_URL,
					'apiUrl'     => TRUSEND_API_URL,
					'cookiePath' => COOKIEPATH,
					// Only a signed-in user asks for a token; everyone else chats anonymously.
					'tokenUrl'   => $signed_in ? rest_url( 'trusend/v1/visitor-token' ) : '',
					'nonce'      => $signed_in ? wp_create_nonce( 'wp_rest' ) : '',
				),
				// A product title is shop-manager text inside a <script>: no `<` may reach it raw.
				JSON_HEX_TAG | JSON_HEX_AMP
			) . ';',
			'before'
		);
	}
);

// ── The question line in a page: [trusend_ask] and its block (CHA-1900) ─────────

/**
 * `<nerv-ask>`: the widget this plugin already loads upgrades it, so it is just the tag. Where the
 * chat is off — not connected, turned off in TruSend, `trusend_show_widget` — there is nothing.
 * The inline min-height holds the line's place while the widget loads.
 *
 * @param array|string $atts `placeholder` (empty: the text set in TruSend) and `max_width` in px.
 */
function trusend_ask( $atts ) {
	$atts = shortcode_atts(
		array(
			'placeholder' => '',
			'max_width'   => 0,
		),
		$atts,
		'trusend_ask'
	);
	if ( ! get_option( 'trusend_app_id' ) || ! apply_filters( 'trusend_show_widget', true ) ) {
		return '';
	}
	$placeholder = trim( (string) $atts['placeholder'] );
	$max_width   = absint( $atts['max_width'] );
	return sprintf(
		'<nerv-ask%s%s style="display:block;min-height:48px"></nerv-ask>',
		'' === $placeholder ? '' : ' placeholder="' . esc_attr( $placeholder ) . '"',
		$max_width > 0 ? ' max-width="' . $max_width . 'px"' : ''
	);
}
add_shortcode( 'trusend_ask', 'trusend_ask' );

add_action(
	'init',
	function () {
		// The editor's half only: the block is rendered here, by the shortcode.
		wp_register_script(
			'trusend-ask-block',
			plugins_url( 'assets/ask-block.js', __FILE__ ),
			array( 'wp-blocks', 'wp-block-editor', 'wp-components', 'wp-element', 'wp-i18n' ),
			TRUSEND_VERSION,
			true
		);
		wp_set_script_translations( 'trusend-ask-block', 'trusend' );
		register_block_type(
			'trusend/ask',
			array(
				'api_version'     => 3,
				'editor_script'   => 'trusend-ask-block',
				'attributes'      => array(
					'placeholder' => array(
						'type'    => 'string',
						'default' => '',
					),
					'maxWidth'    => array(
						'type'    => 'number',
						'default' => 560,
					),
				),
				'render_callback' => function ( $attributes ) {
					return trusend_ask(
						array(
							'placeholder' => $attributes['placeholder'],
							'max_width'   => $attributes['maxWidth'],
						)
					);
				},
			)
		);
	}
);

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'trusend/v1',
			'/visitor-token',
			array(
				'methods'             => 'POST',
				'callback'            => 'trusend_visitor_token',
				'permission_callback' => 'is_user_logged_in',
			)
		);
	}
);

/**
 * Widget token for the signed-in user. WordPress vouches for the user, chat-api mints the token
 * against the plugin's key. `{}` — not connected, chat-api unreachable, chat turned off — leaves
 * the user anonymous, never without a chat.
 */
function trusend_visitor_token() {
	$api_key = get_option( 'trusend_api_key' );
	if ( ! $api_key ) {
		return (object) array();
	}
	$user = wp_get_current_user();
	$role = reset( $user->roles ) ?: null;
	// A new key (another workspace) or a new role mints a new token instead of reusing the cached one.
	$cache = 'trusend_token_' . $user->ID . '_' . substr( md5( $api_key . '|' . $role ), 0, 12 );
	$token = get_transient( $cache );
	if ( false !== $token ) {
		return (object) $token;
	}
	list( $status, $body ) = trusend_api(
		'/integrations/wp/visitor-token',
		array(
			'wpUserId'    => $user->ID,
			'displayName' => $user->display_name,
			'role'        => $role,
		),
		$api_key
	);
	if ( 200 !== $status || ! isset( $body['token'] ) || ! is_string( $body['token'] ) ) {
		return (object) array();
	}
	$token = array(
		'token'     => $body['token'],
		'expiresAt' => isset( $body['expiresAt'] ) ? (string) $body['expiresAt'] : '',
	);
	// One mint serves several page views. The SDK re-mints 5 minutes before `exp`, so the cache
	// lets go of a token before that — otherwise the re-mint would get the same token back.
	$ttl = strtotime( $token['expiresAt'] ) - time() - 6 * MINUTE_IN_SECONDS;
	if ( $ttl > 0 ) {
		set_transient( $cache, $token, $ttl );
	}
	return (object) $token;
}

/**
 * Signing out of WordPress signs this browser out of the chat too. The widget recognises a user
 * who opened the chat signed in on every page of the site, by an HttpOnly session cookie of the
 * TruSend API, until that session is revoked — without this, the next person at a shared computer
 * would chat as them on the public pages. Only the browser holds that cookie, so the revoke runs
 * there: this mark tells boot.js to end the session before the widget loads, and stays until the
 * revoke has gone through. A week: past that, an unused session has expired on its own.
 */
add_action(
	'wp_logout',
	function () {
		setcookie(
			'trusend_signed_out',
			'1',
			array(
				'expires'  => time() + WEEK_IN_SECONDS,
				'path'     => COOKIEPATH,
				'secure'   => is_ssl(),
				'samesite' => 'Lax',
			)
		);
	}
);

// ── WooCommerce orders for the bot (CHA-1920) ────────────────────────────────
//
// «Where is my order?»: chat-api calls POST {site}/wp-json/trusend/v1/orders/lookup, signed with this
// site's API key. Contract: chat-api docs/integrations/order-lookup-v1 (README, openapi.json, the
// golden vector). The reply is the public status only — no names, emails, addresses, items or totals.

/**
 * Whether the route can answer: WooCommerce is on and `/wp-json/` resolves, which plain permalinks
 * do not serve.
 */
function trusend_orders_ready() {
	return class_exists( 'WooCommerce' ) && '' !== (string) get_option( 'permalink_structure' );
}

add_action(
	'rest_api_init',
	function () {
		register_rest_route(
			'trusend/v1',
			'/orders/lookup',
			array(
				'methods'             => 'POST',
				'callback'            => 'trusend_orders_lookup',
				// No WordPress user here: chat-api signs the request.
				'permission_callback' => 'trusend_orders_authenticate',
			)
		);
	}
);

/**
 * The signature check of order-lookup v1, as chat-api's verify.php reference has it.
 */
function trusend_orders_signed( $secret, $timestamp, $nonce, $path_query, $body, $signature, $now ) {
	if ( ! preg_match( '/^[0-9]{1,12}$/D', $timestamp ) || abs( $now - (int) $timestamp ) > 300
		|| ! preg_match( '/^[a-zA-Z0-9-]{16,128}$/D', $nonce ) || ! preg_match( '/^[0-9a-f]{64}$/D', $signature ) ) {
		return false;
	}
	$canonical = implode( "\n", array( 'v1', $timestamp, $nonce, 'POST', $path_query, hash( 'sha256', $body ) ) );
	return hash_equals( hash_hmac( 'sha256', $canonical, $secret ), $signature );
}

function trusend_orders_authenticate( $request ) {
	$key_id = (string) get_option( 'trusend_orders_key_id' );
	$secret = (string) get_option( 'trusend_api_key' );
	// The exact bytes that were signed: WordPress only slashed them, nothing may decode them.
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
	$path_query = isset( $_SERVER['REQUEST_URI'] ) ? wp_unslash( $_SERVER['REQUEST_URI'] ) : '';
	$nonce      = (string) $request->get_header( 'X-TruSend-Nonce' );
	if ( '' === $key_id || '' === $secret || ! hash_equals( $key_id, (string) $request->get_header( 'X-TruSend-Key-Id' ) ) ) {
		return trusend_orders_denied( 'unknown key' );
	}
	$signed = trusend_orders_signed(
		$secret,
		(string) $request->get_header( 'X-TruSend-Timestamp' ),
		$nonce,
		$path_query,
		$request->get_body(),
		(string) $request->get_header( 'X-TruSend-Signature' ),
		time()
	);
	if ( ! $signed ) {
		return trusend_orders_denied( 'signature or timestamp' );
	}
	return trusend_claim_nonce( $key_id, $nonce ) ? true : trusend_orders_denied( 'replayed nonce' );
}

function trusend_orders_denied( $reason ) {
	if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
		// The reason only: never the key, the signature or the body.
		error_log( 'TruSend order lookup refused: ' . $reason ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
	}
	return new WP_Error( 'trusend_unauthorized', 'Unauthorized.', array( 'status' => 401 ) );
}

/**
 * Claims a signed request's nonce; false if it was used before. The unique option name makes the
 * insert atomic across PHP workers, without a shared object cache. Claims live ten minutes — past
 * that the timestamp check refuses the request anyway — and the hourly check sweeps them.
 */
function trusend_claim_nonce( $key_id, $nonce ) {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$claimed = $wpdb->query(
		$wpdb->prepare(
			"INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
			'trusend_nonce_' . $key_id . ':' . $nonce,
			(string) ( time() + 10 * MINUTE_IN_SECONDS )
		)
	);
	return 1 === $claimed;
}

function trusend_sweep_nonces() {
	global $wpdb;
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query(
		$wpdb->prepare(
			"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND CAST(option_value AS UNSIGNED) < %d",
			$wpdb->esc_like( 'trusend_nonce_' ) . '%',
			time()
		)
	);
}

/**
 * A signed-in buyer — `customer_id`, their WordPress user id, which chat-api takes from the user it
 * verified — gets their last three orders, or the one they name. A guest names the order and chat-api
 * adds the email they gave. «No such order» and «not yours» are the same empty list.
 */
function trusend_orders_lookup( $request ) {
	if ( ! function_exists( 'wc_get_orders' ) ) {
		return new WP_Error( 'trusend_unavailable', 'WooCommerce is not active.', array( 'status' => 503 ) );
	}
	$query = json_decode( $request->get_body(), true );
	if ( ! trusend_orders_query_valid( $query ) ) {
		return new WP_Error( 'trusend_bad_request', 'Bad request.', array( 'status' => 400 ) );
	}
	if ( isset( $query['customer_id'] ) && ! isset( $query['order_number'] ) ) {
		$orders = wc_get_orders(
			array(
				'customer_id' => (int) $query['customer_id'],
				'type'        => 'shop_order',
				'status'      => trusend_order_statuses(),
				'limit'       => 3,
				'orderby'     => 'date',
				'order'       => 'DESC',
			)
		);
	} else {
		$order = trusend_order_by_number( $query['order_number'] );
		// What WooCommerce's own order tracking form checks: the number and the billing email. An
		// order taken without an email belongs to no guest.
		$billing = $order ? strtolower( trim( $order->get_billing_email() ) ) : '';
		$owner   = isset( $query['customer_id'] )
			? $order && $order->get_customer_id() === (int) $query['customer_id']
			: '' !== $billing && $billing === strtolower( trim( $query['email'] ) );
		$orders = $owner ? array( $order ) : array();
	}
	return new WP_REST_Response( array( 'orders' => array_map( 'trusend_public_order', $orders ) ), 200 );
}

/**
 * The request body of openapi.json: only these keys, strings, and either a customer or a number
 * with an email.
 */
function trusend_orders_query_valid( $query ) {
	if ( ! is_array( $query ) || array_diff_key( $query, array_flip( array( 'customer_id', 'order_number', 'email' ) ) ) ) {
		return false;
	}
	foreach ( $query as $value ) {
		if ( ! is_string( $value ) ) {
			return false;
		}
	}
	if ( isset( $query['customer_id'] ) && ! preg_match( '/^[1-9][0-9]*$/D', $query['customer_id'] ) ) {
		return false;
	}
	if ( isset( $query['order_number'] ) && ! preg_match( '/^[^\x{0}-\x{1F}\x{7F}-\x{9F}]{1,128}$/uD', $query['order_number'] ) ) {
		return false;
	}
	if ( isset( $query['email'] ) && ( '' === trim( $query['email'] ) || strlen( $query['email'] ) > 254 ) ) {
		return false;
	}
	return isset( $query['customer_id'] ) ? ! isset( $query['email'] ) : isset( $query['order_number'], $query['email'] );
}

/**
 * Every status a buyer can see: a checkout draft is no order yet, a trashed one is gone.
 */
function trusend_order_statuses() {
	return array_diff( array_keys( wc_get_order_statuses() ), array( 'wc-checkout-draft' ) );
}

/**
 * The order a buyer names, found the way WooCommerce's order tracking form finds it: without `#`,
 * through the filter sequential-number plugins use to map their numbers to orders. The number has to
 * be the order's own, or a plugin that does not hook the filter would hand over another order by id.
 */
function trusend_order_by_number( $number ) {
	$number = trim( ltrim( trim( $number ), '#' ) );
	if ( '' === $number ) {
		return null;
	}
	// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce's own filter, applied as its order tracking form does.
	$order = wc_get_order( apply_filters( 'woocommerce_shortcode_order_tracking_order_id', $number ) );
	if ( ! $order instanceof WC_Order || 0 !== strcasecmp( (string) $order->get_order_number(), $number ) ) {
		return null;
	}
	return in_array( 'wc-' . $order->get_status(), trusend_order_statuses(), true ) ? $order : null;
}

/**
 * One order in the words the Shopify lookup uses (lowercase Shopify statuses), so the bot answers the
 * same way on both.
 */
function trusend_public_order( $order ) {
	$status  = $order->get_status();
	$created = $order->get_date_created();
	if ( 'refunded' === $status ) {
		$payment = 'refunded';
	} elseif ( $order->get_total_refunded() > 0 ) {
		$payment = 'partially_refunded';
	} elseif ( $order->is_paid() ) {
		$payment = 'paid';
	} elseif ( in_array( $status, array( 'pending', 'on-hold' ), true ) ) {
		$payment = 'pending';
	} else {
		$payment = 'failed' === $status ? 'failed' : null;
	}
	$fulfillment = array(
		'completed'  => 'fulfilled',
		'processing' => 'unfulfilled',
		'on-hold'    => 'on_hold',
	);
	if ( isset( $fulfillment[ $status ] ) ) {
		$fulfillment = $fulfillment[ $status ];
	} else {
		// A status a shipping plugin added (`shipped`, `delivered`) says more than any mapping.
		$fulfillment = in_array( $status, array( 'pending', 'failed', 'cancelled', 'refunded' ), true ) ? null : str_replace( '-', '_', $status );
	}
	return array(
		'name'              => trusend_order_field( '#' . $order->get_order_number() ),
		'createdAt'         => $created ? gmdate( 'Y-m-d\TH:i:s\Z', $created->getTimestamp() ) : null,
		'cancelled'         => 'cancelled' === $status,
		'paymentStatus'     => $payment,
		'fulfillmentStatus' => $fulfillment,
		'shipments'         => trusend_order_shipments( $order ),
	);
}

/**
 * Tracking from WooCommerce Shipment Tracking, or from any plugin that keeps the same order meta
 * (Advanced Shipment Tracking does). Woo itself has no shipments.
 */
function trusend_order_shipments( $order ) {
	$tracking = function_exists( 'wc_shipment_tracking' ) ? wc_shipment_tracking() : null;
	// The extension's formatted items carry the link it builds for its built-in carriers.
	$items = $tracking && isset( $tracking->actions ) && method_exists( $tracking->actions, 'get_tracking_items' )
		? $tracking->actions->get_tracking_items( $order->get_id(), true )
		: $order->get_meta( '_wc_shipment_tracking_items' );
	$shipments = array();
	foreach ( is_array( $items ) ? array_slice( $items, 0, 20 ) : array() as $item ) {
		$item        = (array) $item;
		$shipments[] = array(
			'status'         => null,
			'carrier'        => trusend_order_field( trusend_first_of( $item, array( 'formatted_tracking_provider', 'custom_tracking_provider', 'tracking_provider' ) ) ),
			'trackingNumber' => trusend_order_field( trusend_first_of( $item, array( 'tracking_number' ) ) ),
			'trackingUrl'    => trusend_tracking_url( trusend_first_of( $item, array( 'formatted_tracking_link', 'custom_tracking_link' ) ) ),
		);
	}
	return $shipments;
}

function trusend_first_of( $item, $keys ) {
	foreach ( $keys as $key ) {
		if ( isset( $item[ $key ] ) && is_scalar( $item[ $key ] ) && '' !== trim( (string) $item[ $key ] ) ) {
			return (string) $item[ $key ];
		}
	}
	return '';
}

/**
 * chat-api refuses the whole reply over one value past 256 characters, so a long one is cut.
 */
function trusend_order_field( $value ) {
	$value = trim( wp_strip_all_tags( (string) $value ) );
	return '' === $value ? null : mb_substr( $value, 0, 256 );
}

/**
 * A cut link leads nowhere: a long one is dropped instead.
 */
function trusend_tracking_url( $url ) {
	$url = esc_url_raw( trim( $url ), array( 'http', 'https' ) );
	return '' !== $url && strlen( $url ) <= 256 ? $url : null;
}

// ── Settings → TruSend ───────────────────────────────────────────────────────

function trusend_require_admin() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'You are not allowed to change TruSend settings.', 'trusend' ), 403 );
	}
}

add_action(
	'admin_post_trusend_connect',
	function () {
		trusend_require_admin();
		check_admin_referer( 'trusend_connect' );
		$input = isset( $_POST['trusend_code'] ) ? sanitize_text_field( wp_unslash( $_POST['trusend_code'] ) ) : '';
		$input = preg_replace( '/\s+/', '', $input );

		// A pairing code is 8 characters. Anything else is the key the portal shows after «Rotate API key».
		if ( 8 === strlen( $input ) ) {
			list( $status, $body ) = trusend_api(
				'/integrations/wp/pair',
				array(
					'pairingCode' => strtoupper( $input ),
					'siteUrl'     => trusend_site_url(),
				)
			);
			$api_key = isset( $body['apiKey'] ) ? $body['apiKey'] : '';
			$config  = isset( $body['widgetConfig'] ) ? $body['widgetConfig'] : array();
		} else {
			list( $status, $config ) = trusend_api( '/integrations/wp/widget-config', null, $input );
			$api_key                 = $input;
		}

		if ( 200 === $status && is_string( $api_key ) && '' !== $api_key ) {
			// Not autoloaded (CHA-477): the key is a secret, kept out of the
			// options cache WordPress fills on every request.
			update_option( 'trusend_api_key', $api_key, false );
			update_option( 'trusend_app_id', trusend_app_id_from( $config ), false );
			delete_option( 'trusend_revoked' );
			// A new key starts without the orders capability, whatever the old one had.
			trusend_check( trusend_orders_ready() );
			$status = 'connected';
		}
		wp_safe_redirect( add_query_arg( 'trusend', $status, trusend_settings_url() ) );
		exit;
	}
);

add_action(
	'admin_post_trusend_disconnect',
	function () {
		trusend_require_admin();
		check_admin_referer( 'trusend_disconnect' );
		trusend_forget();
		delete_option( 'trusend_revoked' );
		wp_safe_redirect( add_query_arg( 'trusend', 'disconnected', trusend_settings_url() ) );
		exit;
	}
);

add_action(
	'admin_menu',
	function () {
		$hook = add_options_page( __( 'TruSend Settings', 'trusend' ), 'TruSend', 'manage_options', 'trusend', 'trusend_settings_page' );
		// Opening the page re-checks the key: after «Rotate API key» the old one is already dead.
		add_action( 'load-' . $hook, 'trusend_refresh' );
	}
);

// Activation lands on the Plugins screen: this is the way from there to the pairing code.
add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	function ( $links ) {
		array_unshift( $links, sprintf( '<a href="%s">%s</a>', esc_url( trusend_settings_url() ), esc_html__( 'Settings', 'trusend' ) ) );
		return $links;
	}
);

add_action(
	'admin_notices',
	function () {
		if ( ! get_option( 'trusend_revoked' ) || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		printf(
			'<div class="notice notice-error"><p>%s <a href="%s">%s</a></p></div>',
			esc_html__( 'TruSend: the connection was revoked, and the chat is off your site.', 'trusend' ),
			esc_url( trusend_settings_url() ),
			esc_html__( 'Connect again', 'trusend' )
		);
	}
);

function trusend_settings_page() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only result of our own redirect.
	$result    = isset( $_GET['trusend'] ) ? sanitize_key( wp_unslash( $_GET['trusend'] ) ) : '';
	$connected = (bool) get_option( 'trusend_api_key' );
	$messages  = array(
		'connected'    => array( 'success', __( 'Connected to TruSend.', 'trusend' ) ),
		'disconnected' => array( 'success', __( 'Disconnected. The chat is off your site.', 'trusend' ) ),
		'403'          => array( 'error', __( 'This code has expired or was already used, or your TruSend workspace is connected to another site. Generate a new code in TruSend.', 'trusend' ) ),
		'401'          => array( 'error', __( 'This API key is not valid or was revoked.', 'trusend' ) ),
		/* translators: %s: this site's address. */
		'400'          => array( 'error', sprintf( __( 'TruSend did not accept this site address: %s', 'trusend' ), trusend_site_url() ) ),
	);
	?>
	<div class="wrap">
		<h1><?php esc_html_e( 'TruSend Settings', 'trusend' ); ?></h1>
		<?php
		if ( '' !== $result ) {
			/* translators: %s: HTTP status code, 0 when there was no answer. */
			$fallback            = array( 'error', sprintf( __( 'Could not reach TruSend (code %s). Try again in a minute.', 'trusend' ), $result ) );
			list( $type, $text ) = isset( $messages[ $result ] ) ? $messages[ $result ] : $fallback;
			printf( '<div class="notice notice-%s"><p>%s</p></div>', esc_attr( $type ), esc_html( $text ) );
		}
		?>
		<p>
			<?php
			if ( ! $connected ) {
				esc_html_e( 'Not connected.', 'trusend' );
			} elseif ( get_option( 'trusend_app_id' ) ) {
				esc_html_e( 'Connected. The chat is on your site.', 'trusend' );
			} else {
				esc_html_e( 'Connected, but the chat is turned off for this site in TruSend.', 'trusend' );
			}
			?>
		</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="trusend_connect">
			<?php wp_nonce_field( 'trusend_connect' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><label for="trusend_code"><?php esc_html_e( 'Pairing code or API key', 'trusend' ); ?></label></th>
					<td>
						<input name="trusend_code" id="trusend_code" type="text" class="regular-text" required autocomplete="off" spellcheck="false">
						<p class="description"><?php esc_html_e( 'In TruSend, open Integrations → WordPress and click Generate pairing code. The code works once, for 15 minutes. After Rotate API key, paste the new key here.', 'trusend' ); ?></p>
					</td>
				</tr>
			</table>
			<?php submit_button( __( 'Connect', 'trusend' ) ); ?>
		</form>
		<?php if ( $connected ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="trusend_disconnect">
				<?php wp_nonce_field( 'trusend_disconnect' ); ?>
				<p class="description"><?php esc_html_e( 'Disconnect removes the key from this site. To revoke the key, disconnect WordPress in TruSend as well.', 'trusend' ); ?></p>
				<?php submit_button( __( 'Disconnect', 'trusend' ), 'secondary' ); ?>
			</form>
		<?php endif; ?>
	</div>
	<?php
}
