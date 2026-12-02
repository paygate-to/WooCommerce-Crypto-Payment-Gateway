<?php
/**
 * Plugin Name: Crypto Payment Gateway with Instant Payouts
 * Plugin URI: https://paygate.to/crypto-payment-gateway-no-kyc-instant-payouts/
 * Description: Cryptocurrency Payment Gateway with instant payouts to your wallet and without KYC hosted directly on your website.
 * Version: 1.2.4
 * Requires Plugins: woocommerce
 * Requires at least: 5.8
 * WC requires at least: 5.8
 * WC tested up to: 11.2.2
 * Requires PHP: 7.2
 * Author: PayGate.to
 * Author URI: https://paygate.to/
 * License: GPLv3
 * License URI: http://www.gnu.org/licenses/gpl-3.0.html
 */

// Exit if accessed directly.
if (!defined('ABSPATH')) {
    exit;
}

add_action('before_woocommerce_init', function() {
    if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__, true);
    }
});

add_action( 'before_woocommerce_init', function() {
    if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
    }
} );

/**
 * Register (once) the shared block-checkout client script and localise the list
 * of enabled PayGate gateways for it.
 *
 * Called from the block payment integration so WooCommerce loads it within the
 * Cart/Checkout block context only — never on the front end at large and never
 * in the block editor. Dependencies are intentionally minimal: pulling in the
 * editor runtime (wp-editor/wp-blocks) on the storefront makes WooCommerce load
 * its editor "preview cart" (sample products Beanie/Cap) and emit phantom
 * "removed from your cart" notices.
 */
function paygatedottocryptogateway_register_block_checkout_script()
{
    $handle = 'paygatedottocryptogateway-block-support';
    $path   = 'assets/js/paygatedottocryptogateway-block-checkout-support.js';

    if (wp_script_is($handle, 'registered')) {
        return;
    }

    wp_register_script(
        $handle,
        plugin_dir_url(__FILE__) . $path,
        array('wc-blocks-registry', 'wp-element'),
        filemtime(plugin_dir_path(__FILE__) . $path),
        true
    );

    $paygatedottocryptogateway_gateways_data = array();
    foreach (WC()->payment_gateways()->payment_gateways() as $gateway_id => $gateway) {
        // The dynamic individual-coin gateway has its own dedicated block script
        // (it renders a coin selector), so skip it here to avoid double-registration.
        if ('paygatedotto-crypto-payment-gateway-dynamic' === $gateway_id) {
            continue;
        }
        if (strpos($gateway_id, 'paygatedotto-crypto-payment-gateway') === 0 && 'yes' === $gateway->enabled) {
            $icon_url = method_exists($gateway, 'paygatedotto_crypto_payment_gateway_get_icon_url') ? $gateway->paygatedotto_crypto_payment_gateway_get_icon_url() : '';
            $paygatedottocryptogateway_gateways_data[] = array(
                'id'          => $gateway_id,
                'label'       => sanitize_text_field($gateway->get_title()),
                'description' => wp_kses_post($gateway->get_description()),
                'icon_url'    => sanitize_url($icon_url),
            );
        }
    }

    wp_localize_script($handle, 'paygatedottocryptogatewayData', $paygatedottocryptogateway_gateways_data);
}

/**
 * Register each PayGate gateway with the WooCommerce Cart & Checkout blocks.
 *
 * Server-side registration is required (in addition to the client-side
 * registerPaymentMethod call) so the Store API recognises the gateway as a
 * submittable payment method. Without it the block checkout sends an empty
 * payment_method and fails with "No payment method provided".
 */
add_action('woocommerce_blocks_payment_method_type_registration', function ($paygatedottocryptogateway_payment_method_registry) {
    require_once plugin_dir_path(__FILE__) . 'includes/class-paygatedotto-blocks-integration.php';

    foreach (WC()->payment_gateways()->payment_gateways() as $gateway_id => $gateway) {
        if ('paygatedotto-crypto-payment-gateway-dynamic' === $gateway_id) {
            // The dynamic individual-coin gateway uses its own block integration
            // (defined alongside the gateway) so it can render a coin selector.
            if (class_exists('PayGateDotTo_Crypto_Payment_Gateway_Dynamic_Blocks_Integration')) {
                $paygatedottocryptogateway_payment_method_registry->register(
                    new PayGateDotTo_Crypto_Payment_Gateway_Dynamic_Blocks_Integration($gateway)
                );
            }
            continue;
        }
        if (strpos($gateway_id, 'paygatedotto-crypto-payment-gateway') === 0) {
            $paygatedottocryptogateway_payment_method_registry->register(
                new PayGateDotTo_Crypto_Payment_Gateway_Blocks_Integration($gateway_id, $gateway)
            );
        }
    }
});

/**
 * Enqueue styles for the gateway on checkout page.
 */
function paygatedottocryptogateway_enqueue_styles() {
    if (is_checkout()) {
        wp_enqueue_style(
            'paygatedottocryptogateway-styles',
            plugin_dir_url(__FILE__) . 'assets/css/paygatedottocryptogateway-payment-gateway-styles.css',
            array(),
            filemtime(plugin_dir_path(__FILE__) . 'assets/css/paygatedottocryptogateway-payment-gateway-styles.css')
        );
    }
}
add_action('wp_enqueue_scripts', 'paygatedottocryptogateway_enqueue_styles');

/**
 * A store must use its own PayGate connection: the shared api.paygate.to / api.paygate.sbs
 * and the shared hosted checkout no longer accept store traffic. There is no default host;
 * a gateway without its own API endpoint and checkout domain shows a clear error at checkout.
 */
if (!defined('PAYGATEDOTTOCRYPTOGATEWAY_GUIDE_URL')) {
    define('PAYGATEDOTTOCRYPTOGATEWAY_GUIDE_URL', 'https://paygate.to/white-label-api-custom-domain-guide/');
}

/**
 * Normalise a custom domain setting to a bare host (optionally with a path).
 *
 * Strips the scheme, surrounding whitespace and trailing slashes, so admins can
 * paste either "api.example.com" or "https://api.example.com/". Returns the given
 * default (empty by default) when the value is empty or not a valid host.
 *
 * @param string $paygatedottocryptogateway_domain  Raw setting value.
 * @param string $paygatedottocryptogateway_default Fallback host.
 * @return string
 */
function paygatedottocryptogateway_sanitize_domain($paygatedottocryptogateway_domain, $paygatedottocryptogateway_default = '') {
    $paygatedottocryptogateway_domain = trim(sanitize_text_field((string) $paygatedottocryptogateway_domain));
    $paygatedottocryptogateway_domain = preg_replace('#^https?://#i', '', $paygatedottocryptogateway_domain);
    $paygatedottocryptogateway_domain = rtrim($paygatedottocryptogateway_domain, '/');

    if ('' === $paygatedottocryptogateway_domain) {
        return $paygatedottocryptogateway_default;
    }

    $paygatedottocryptogateway_host = wp_parse_url('https://' . $paygatedottocryptogateway_domain, PHP_URL_HOST);
    if (empty($paygatedottocryptogateway_host) || !preg_match('/^[A-Za-z0-9.-]+$/', $paygatedottocryptogateway_host)) {
        return $paygatedottocryptogateway_default;
    }

    return $paygatedottocryptogateway_domain;
}

/**
 * Whether a host belongs to PayGate itself (paygate.to / paygate.sbs and their subdomains).
 *
 * @param string $paygatedottocryptogateway_host Lowercase host name.
 * @return bool
 */
function paygatedottocryptogateway_is_paygate_host($paygatedottocryptogateway_host) {
    return 'paygate.to' === $paygatedottocryptogateway_host || 'paygate.sbs' === $paygatedottocryptogateway_host
        || (bool) preg_match('/\.paygate\.(to|sbs)$/', $paygatedottocryptogateway_host);
}

/**
 * The host part of a sanitised domain setting, lowercased ('' when there is none).
 *
 * @param string $paygatedottocryptogateway_domain Sanitised domain (may include a path).
 * @return string
 */
function paygatedottocryptogateway_domain_host($paygatedottocryptogateway_domain) {
    if ('' === (string) $paygatedottocryptogateway_domain) {
        return '';
    }
    $paygatedottocryptogateway_host = wp_parse_url('https://' . $paygatedottocryptogateway_domain, PHP_URL_HOST);
    return is_string($paygatedottocryptogateway_host) ? strtolower(rtrim($paygatedottocryptogateway_host, '.')) : '';
}

/**
 * The store's API endpoint: a dedicated PayGate endpoint (api-….paygate.to) or the
 * merchant's own API domain. Empty when the setting is empty, invalid, or another
 * PayGate address such as the shared api.paygate.to.
 *
 * @param string $paygatedottocryptogateway_value Raw or saved setting value.
 * @return string
 */
function paygatedottocryptogateway_valid_api_domain($paygatedottocryptogateway_value) {
    $paygatedottocryptogateway_domain = paygatedottocryptogateway_sanitize_domain($paygatedottocryptogateway_value);
    $paygatedottocryptogateway_host   = paygatedottocryptogateway_domain_host($paygatedottocryptogateway_domain);
    if ('' === $paygatedottocryptogateway_host || false === strpos($paygatedottocryptogateway_host, '.')) {
        return '';
    }
    if (preg_match('/^api-(?:[a-z0-9]{1,34}-)?[0-9a-f]{24}\.paygate\.to$/', $paygatedottocryptogateway_host)) {
        return $paygatedottocryptogateway_host;
    }
    return paygatedottocryptogateway_is_paygate_host($paygatedottocryptogateway_host) ? '' : $paygatedottocryptogateway_domain;
}

/**
 * The store's own checkout domain (connected to its worker). PayGate addresses such as
 * checkout.paygate.to are not accepted. Empty when not set or not valid.
 *
 * @param string $paygatedottocryptogateway_value Raw or saved setting value.
 * @return string
 */
function paygatedottocryptogateway_valid_checkout_domain($paygatedottocryptogateway_value) {
    $paygatedottocryptogateway_domain = paygatedottocryptogateway_sanitize_domain($paygatedottocryptogateway_value);
    $paygatedottocryptogateway_host   = paygatedottocryptogateway_domain_host($paygatedottocryptogateway_domain);
    if ('' === $paygatedottocryptogateway_host || false === strpos($paygatedottocryptogateway_host, '.') || paygatedottocryptogateway_is_paygate_host($paygatedottocryptogateway_host)) {
        return '';
    }
    return $paygatedottocryptogateway_domain;
}

/**
 * Settings-save check for the API endpoint field: keeps what the admin typed (normalised)
 * and explains why it cannot be used.
 *
 * @param string $paygatedottocryptogateway_value Posted value.
 * @return string
 */
function paygatedottocryptogateway_check_api_domain_setting($paygatedottocryptogateway_value) {
    $paygatedottocryptogateway_domain = paygatedottocryptogateway_sanitize_domain($paygatedottocryptogateway_value);
    if ('' === paygatedottocryptogateway_valid_api_domain($paygatedottocryptogateway_domain)) {
        WC_Admin_Settings::add_error(__('PayGate: the API endpoint is required. Paste your free dedicated API endpoint (api-yourshop-….paygate.to) or your own API domain. The shared api.paygate.to is no longer accepted.', 'crypto-payment-gateway'));
    }
    return $paygatedottocryptogateway_domain;
}

/**
 * Settings-save check for the checkout domain field.
 *
 * @param string $paygatedottocryptogateway_value Posted value.
 * @return string
 */
function paygatedottocryptogateway_check_checkout_domain_setting($paygatedottocryptogateway_value) {
    $paygatedottocryptogateway_domain = paygatedottocryptogateway_sanitize_domain($paygatedottocryptogateway_value);
    if ('' === paygatedottocryptogateway_valid_checkout_domain($paygatedottocryptogateway_domain)) {
        WC_Admin_Settings::add_error(__('PayGate: your own checkout domain is required for Multicoin, for example checkout.yourdomain.com. PayGate addresses such as checkout.paygate.to are no longer accepted.', 'crypto-payment-gateway'));
    }
    return $paygatedottocryptogateway_domain;
}

/**
 * The message a customer sees when a gateway is not set up with its own PayGate connection.
 *
 * @return string
 */
function paygatedottocryptogateway_not_configured_message() {
    return __('Payment error:', 'crypto-payment-gateway') . ' ' . __('This payment method is not set up yet. Please choose another payment method or contact the store.', 'crypto-payment-gateway');
}

/**
 * Read a gateway's configured API domain outside the gateway instance (e.g. in
 * the REST payment callback or the coin list helper). Empty when the gateway
 * has no valid API endpoint.
 *
 * @param string $paygatedottocryptogateway_gateway_id Gateway id.
 * @param string $paygatedottocryptogateway_option_key Settings key holding the API domain.
 * @return string
 */
function paygatedottocryptogateway_get_api_domain($paygatedottocryptogateway_gateway_id, $paygatedottocryptogateway_option_key) {
    $paygatedottocryptogateway_settings = get_option('woocommerce_' . $paygatedottocryptogateway_gateway_id . '_settings', array());
    $paygatedottocryptogateway_value    = (is_array($paygatedottocryptogateway_settings) && isset($paygatedottocryptogateway_settings[$paygatedottocryptogateway_option_key]))
        ? $paygatedottocryptogateway_settings[$paygatedottocryptogateway_option_key]
        : '';

    return paygatedottocryptogateway_valid_api_domain($paygatedottocryptogateway_value);
}

/**
 * Build a PayGate API URL on the gateway's own API endpoint ('' when there is none).
 *
 * Query values are RFC 3986 encoded via add_query_arg() and the final URL is
 * passed through esc_url_raw() before being used in wp_remote_get()/wp_remote_post().
 *
 * @param string $paygatedottocryptogateway_domain Sanitised API domain.
 * @param string $paygatedottocryptogateway_path   Endpoint path, e.g. "crypto/btc/wallet.php".
 * @param array  $paygatedottocryptogateway_args   Query arguments (unencoded).
 * @return string
 */
function paygatedottocryptogateway_api_url($paygatedottocryptogateway_domain, $paygatedottocryptogateway_path, $paygatedottocryptogateway_args = array()) {
    if ('' === (string) $paygatedottocryptogateway_domain) {
        return '';
    }

    $paygatedottocryptogateway_url = 'https://' . $paygatedottocryptogateway_domain . '/' . ltrim($paygatedottocryptogateway_path, '/');

    if (!empty($paygatedottocryptogateway_args)) {
        $paygatedottocryptogateway_url = add_query_arg(array_map('rawurlencode', array_map('strval', $paygatedottocryptogateway_args)), $paygatedottocryptogateway_url);
    }

    return esc_url_raw($paygatedottocryptogateway_url);
}

/**
 * Admin notice: an enabled PayGate gateway has no API endpoint of its own (or, for Multicoin,
 * no checkout domain of its own), so customers who choose it get an error. Shown until fixed.
 */
function paygatedottocryptogateway_endpoint_notice() {
    if (!current_user_can('manage_woocommerce')) {
        return;
    }

    $paygatedottocryptogateway_gateways = array(
        'paygatedotto-crypto-payment-gateway-dynamic'   => array('dynamic_custom_api_domain', ''),
        'paygatedotto-crypto-payment-gateway-multicoin' => array('multicoin_custom_api_domain', 'multicoin_custom_domain'),
    );
    $paygatedottocryptogateway_section = '';
    foreach ($paygatedottocryptogateway_gateways as $paygatedottocryptogateway_id => $paygatedottocryptogateway_keys) {
        $paygatedottocryptogateway_settings = get_option('woocommerce_' . $paygatedottocryptogateway_id . '_settings', array());
        if (!is_array($paygatedottocryptogateway_settings) || !isset($paygatedottocryptogateway_settings['enabled']) || 'yes' !== $paygatedottocryptogateway_settings['enabled']) {
            continue;
        }
        $paygatedottocryptogateway_api = isset($paygatedottocryptogateway_settings[$paygatedottocryptogateway_keys[0]]) ? $paygatedottocryptogateway_settings[$paygatedottocryptogateway_keys[0]] : '';
        $paygatedottocryptogateway_missing = ('' === paygatedottocryptogateway_valid_api_domain($paygatedottocryptogateway_api));
        if ('' !== $paygatedottocryptogateway_keys[1]) {
            $paygatedottocryptogateway_checkout = isset($paygatedottocryptogateway_settings[$paygatedottocryptogateway_keys[1]]) ? $paygatedottocryptogateway_settings[$paygatedottocryptogateway_keys[1]] : '';
            $paygatedottocryptogateway_missing  = $paygatedottocryptogateway_missing || ('' === paygatedottocryptogateway_valid_checkout_domain($paygatedottocryptogateway_checkout));
        }
        if ($paygatedottocryptogateway_missing) {
            $paygatedottocryptogateway_section = $paygatedottocryptogateway_id;
            break;
        }
    }
    if ('' === $paygatedottocryptogateway_section) {
        return;
    }

    $paygatedottocryptogateway_settings_url = admin_url('admin.php?page=wc-settings&tab=checkout&section=' . $paygatedottocryptogateway_section);

    echo '<div class="notice notice-error"><p><strong>' . esc_html__('PayGate: crypto payments cannot be completed until you add your own API endpoint.', 'crypto-payment-gateway') . '</strong> '
        . esc_html__('The shared api.paygate.to no longer accepts store payments, and Multicoin also needs your own checkout domain. Customers who choose PayGate at checkout see an error until this is fixed.', 'crypto-payment-gateway') . '</p><p>'
        . sprintf(
            /* translators: 1: "Get your dedicated endpoint" link, 2: "custom domain guide" link, 3: "PayGate settings" link */
            esc_html__('%1$s (about one minute), connect a checkout domain with the %2$s if you use Multicoin, then paste them into %3$s.', 'crypto-payment-gateway'),
            '<a href="' . esc_url(PAYGATEDOTTOCRYPTOGATEWAY_GUIDE_URL . '#dedicated-endpoint') . '" target="_blank" rel="noopener noreferrer">' . esc_html__('Get your dedicated endpoint', 'crypto-payment-gateway') . '</a>',
            '<a href="' . esc_url(PAYGATEDOTTOCRYPTOGATEWAY_GUIDE_URL) . '" target="_blank" rel="noopener noreferrer">' . esc_html__('custom domain guide', 'crypto-payment-gateway') . '</a>',
            '<a href="' . esc_url($paygatedottocryptogateway_settings_url) . '">' . esc_html__('PayGate settings', 'crypto-payment-gateway') . '</a>'
        )
        . '</p></div>';
}
add_action('admin_notices', 'paygatedottocryptogateway_endpoint_notice');

		include_once(plugin_dir_path(__FILE__) . 'includes/paygatedottocryptogateway-callback-signature.php'); // PayGate callback signature verification (loads before the gateways)
		include_once(plugin_dir_path(__FILE__) . 'includes/class-paygatedotto-crypto-payment-gateway-dynamic.php'); // Dynamic individual-coin gateway (replaces the per-coin files)
		include_once(plugin_dir_path(__FILE__) . 'includes/class-paygatedotto-crypto-payment-gateway-multicoin.php');

	// Conditional function that check if Checkout page use Checkout Blocks
function paygatedottocryptogateway_is_checkout_block() {
    return WC_Blocks_Utils::has_block_in_page( wc_get_page_id('checkout'), 'woocommerce/checkout' );
}

function paygatedottocryptogateway_add_notice($paygatedottocryptogateway_message, $paygatedottocryptogateway_notice_type = 'error') {
    // Check if the Checkout page is using Checkout Blocks
    if (paygatedottocryptogateway_is_checkout_block()) {
        // For blocks, throw a WooCommerce exception
        if ($paygatedottocryptogateway_notice_type === 'error') {
            throw new \WC_Data_Exception('checkout_error', esc_html($paygatedottocryptogateway_message)); 
        }
        // Handle other notice types if needed
    } else {
        // Default WooCommerce behavior
        wc_add_notice(esc_html($paygatedottocryptogateway_message), $paygatedottocryptogateway_notice_type); 
    }
}		

/**
 * Whether the given order belongs to one of this plugin's payment methods.
 */
function paygatedottocryptogateway_is_plugin_order($order)
{
    return $order instanceof WC_Order
        && strpos((string) $order->get_payment_method(), 'paygatedotto-crypto-payment-gateway') === 0;
}

/**
 * Remember which customer session placed a PayGate order.
 *
 * The payment provider confirms payment via a server-to-server callback and the
 * customer is NOT redirected back to the store (no return URL / no thank-you
 * page). So when payment completes we have no access to the buyer's session and
 * cannot clear their cart unless we recorded the session key at checkout time.
 * Runs in the customer's session for both classic and block checkout.
 */
function paygatedottocryptogateway_record_order_session($order)
{
    if (is_numeric($order)) {
        $order = wc_get_order($order);
    }
    if (! paygatedottocryptogateway_is_plugin_order($order)) {
        return;
    }
    if (function_exists('WC') && WC()->session) {
        $paygatedottocryptogateway_session_key = WC()->session->get_customer_id();
        if ($paygatedottocryptogateway_session_key) {
            $order->update_meta_data('_paygatedotto_session_key', $paygatedottocryptogateway_session_key);
            $order->save();
        }
    }
}
add_action('woocommerce_checkout_order_processed', 'paygatedottocryptogateway_record_order_session', 20, 1);
add_action('woocommerce_store_api_checkout_order_processed', 'paygatedottocryptogateway_record_order_session', 20, 1);

/**
 * Older WooCommerce versions (before 7.0) may not fire the Store API action above for
 * block checkout, so also listen to the legacy Blocks action there. It is deprecated
 * since WooCommerce Blocks 7.2.0 and logs a notice on current versions, so it is only
 * hooked on those older versions.
 */
function paygatedottocryptogateway_hook_legacy_blocks_order_processed()
{
    if (defined('WC_VERSION') && version_compare(WC_VERSION, '7.0', '<')) {
        add_action('woocommerce_blocks_checkout_order_processed', 'paygatedottocryptogateway_record_order_session', 20, 1);
    }
}
add_action('plugins_loaded', 'paygatedottocryptogateway_hook_legacy_blocks_order_processed');

/**
 * Empty the cart belonging to a specific WooCommerce session key.
 *
 * Used from the payment-confirmation callback, which runs outside the buyer's
 * session, so WC()->cart cannot be used directly. Clears the cart-related keys
 * in the stored session row and busts the session cache.
 */
function paygatedottocryptogateway_clear_session_cart($paygatedottocryptogateway_session_key)
{
    global $wpdb;

    if (empty($paygatedottocryptogateway_session_key)) {
        return;
    }

    /*
     * The table name is composed solely from $wpdb->prefix (a trusted,
     * server-controlled value) and a hard-coded string literal — no
     * user-supplied input is involved. esc_sql() is applied as an extra
     * safety layer to satisfy static-analysis tools.
     */
    $paygatedottocryptogateway_sessions_table = esc_sql( $wpdb->prefix . 'woocommerce_sessions' );

    $paygatedottocryptogateway_cache_group = defined('WC_SESSION_CACHE_GROUP') ? WC_SESSION_CACHE_GROUP : 'wc_session_id';
    $paygatedottocryptogateway_cache_key   = 'paygatedotto_sess_' . md5($paygatedottocryptogateway_session_key);

    $paygatedottocryptogateway_session_value = wp_cache_get($paygatedottocryptogateway_cache_key, $paygatedottocryptogateway_cache_group);

    if (false === $paygatedottocryptogateway_session_value) {
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $paygatedottocryptogateway_session_value = $wpdb->get_var(
            $wpdb->prepare(
                // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                "SELECT session_value FROM {$paygatedottocryptogateway_sessions_table} WHERE session_key = %s",
                $paygatedottocryptogateway_session_key
            )
        );
        wp_cache_set($paygatedottocryptogateway_cache_key, $paygatedottocryptogateway_session_value, $paygatedottocryptogateway_cache_group, 300);
    }

    if (null === $paygatedottocryptogateway_session_value || false === $paygatedottocryptogateway_session_value) {
        return;
    }

    $paygatedottocryptogateway_session_data = maybe_unserialize($paygatedottocryptogateway_session_value);
    if (! is_array($paygatedottocryptogateway_session_data)) {
        return;
    }

    // Each session value is itself serialised (see WC_Session::set()).
    $paygatedottocryptogateway_empty = maybe_serialize(array());
    foreach (array('cart', 'cart_totals', 'applied_coupons', 'coupon_discount_totals', 'coupon_discount_tax_totals', 'removed_cart_contents') as $paygatedottocryptogateway_key) {
        if (isset($paygatedottocryptogateway_session_data[$paygatedottocryptogateway_key])) {
            $paygatedottocryptogateway_session_data[$paygatedottocryptogateway_key] = $paygatedottocryptogateway_empty;
        }
    }

    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
    $wpdb->update(
        $paygatedottocryptogateway_sessions_table,
        array('session_value' => maybe_serialize($paygatedottocryptogateway_session_data)),
        array('session_key' => $paygatedottocryptogateway_session_key)
    );

    // Invalidate our cache entry and bust WooCommerce's cached copy of the session.
    wp_cache_delete($paygatedottocryptogateway_cache_key, $paygatedottocryptogateway_cache_group);
    wp_cache_delete($paygatedottocryptogateway_session_key, $paygatedottocryptogateway_cache_group);
}

/**
 * Clear the buyer's cart once a PayGate order is actually paid.
 *
 * Fires on payment_complete(), which this plugin's providers call from their
 * payment-confirmation callbacks. Works for every checkout type (classic,
 * shortcode, page builder, blocks). Unpaid/abandoned orders are never touched,
 * so an abandoned checkout keeps its cart for an easy retry.
 */
function paygatedottocryptogateway_empty_cart_on_payment_complete($order_id)
{
    $order = wc_get_order($order_id);
    if (! paygatedottocryptogateway_is_plugin_order($order)) {
        return;
    }

    // Logged-in buyers: remove the persistent cart so it is not restored later.
    $paygatedottocryptogateway_user_id = $order->get_customer_id();
    if ($paygatedottocryptogateway_user_id) {
        delete_user_meta($paygatedottocryptogateway_user_id, '_woocommerce_persistent_cart_' . get_current_blog_id());
    }

    // Clear the originating session's cart (covers guests and logged-in buyers).
    paygatedottocryptogateway_clear_session_cart($order->get_meta('_paygatedotto_session_key'));

    // If this ever runs inside the buyer's own session, clear the live cart too.
    if (function_exists('WC') && WC()->cart) {
        WC()->cart->empty_cart();
    }
}
add_action('woocommerce_payment_complete', 'paygatedottocryptogateway_empty_cart_on_payment_complete', 20, 1);

/**
 * Safety net: if a store IS configured so the buyer lands on the order-received
 * page, clear the cart there too — but only once the order is actually paid.
 *
 * This plugin keeps the buyer on the order-received page to display the payment
 * address / QR code while the order is still pending, so the cart must NOT be
 * emptied on first landing (an abandoned, unpaid checkout keeps its cart for an
 * easy retry). Once payment is confirmed the cart is cleared by
 * paygatedottocryptogateway_empty_cart_on_payment_complete(); this hook only
 * covers the case where the buyer revisits the order-received page afterwards.
 */
add_action('woocommerce_thankyou', function ($order_id) {
    if (! $order_id) {
        return;
    }
    $order = wc_get_order($order_id);
    if (! paygatedottocryptogateway_is_plugin_order($order)) {
        return;
    }
    if (! $order->is_paid()) {
        return;
    }
    if (WC()->cart && ! WC()->cart->is_empty()) {
        WC()->cart->empty_cart();
    }
});
?>