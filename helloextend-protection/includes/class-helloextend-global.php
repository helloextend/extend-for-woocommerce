<?php

/**
 * Extend for WooCommerce Global Class
 *
 * @since      1.0.0
 * @package    HelloExtend_Protection
 * @author     Extend, Inc.
 * @subpackage HelloExtend_Protection/includes
 * @link       https://extend.com
 */

// Prevent direct access to the file
if (! defined('ABSPATH') ) {
    exit;
}

require_once __DIR__ . '/class-helloextend-protection-crypto.php';
require_once __DIR__ . '/class-helloextend-protection-plan-pricing.php';

class HelloExtend_Protection_Global
{

    /**
     * The ID of this plugin.
     *
     * @since  1.0.0
     * @access private
     * @var    string $helloextend_protection The ID of this plugin.
     */
    private $helloextend_protection;

    /**
     * The version of this plugin.
     *
     * @since  1.0.0
     * @access private
     * @var    string $version The current version of this plugin.
     */
    private $version;

    /**
     * Parent plugin class
     *
     * @since 1.0.0
     * @var   HelloExtend_Protection
     */
    protected $plugin = null;

    /**
     * True while we are adding the Extend warranty to the cart on its own.
     *
     * The warranty is added in its own AJAX request, before the covered product
     * is added (the native add-to-cart fires in a separate, follow-up request).
     * During that window the cart contains a warranty with no covered product,
     * which the cart normalizer treats as an orphan and removes. This flag lets
     * the normalizer skip that removal while the warranty add is in progress.
     *
     * @var bool
     */
    public static $is_adding_warranty = false;

    /**
     * True during a checkout submission (legacy or Store API), when plans are
     * checked with Extend without the response cache.
     *
     * @var bool
     */
    private static $is_checkout_submission = false;

    /**
     * Constructor
     *
     * @since 1.0.0
     * @param HelloExtend_Protection $plugin Main plugin object
     */
    public function __construct($helloextend_protection, $version)
    {

        $this->helloextend_protection   = $helloextend_protection;
        $this->version                  = $version;
        $this->hooks();
    }

    /**
     * Initiate our hooks
     *
     * @since 1.0.0
     */
    public function hooks()
    {
        // add to cart for users without permissions
        add_action('wp_ajax_nopriv_add_to_cart_helloextend', [$this, 'helloextend_add_to_cart'], 10);

        // add to cart for users with permissions
        add_action('wp_ajax_add_to_cart_helloextend', [$this, 'helloextend_add_to_cart'], 10);

        // get cart for users without permissions
        add_action('wp_ajax_nopriv_get_cart_helloextend', [$this, 'helloextend_get_cart'], 10);

        // get cart for users with permissions
        add_action('wp_ajax_get_cart_helloextend', [$this, 'helloextend_get_cart'], 10);

        // change mini cart item price for warranty items
        add_filter('woocommerce_cart_item_price', [$this, 'cart_item_price'], 10, 3);

        // change cart item names for warranty items
        add_filter('woocommerce_cart_item_name', [$this, 'cart_item_name'], 10, 3);

        // change order item names for warranty items
        add_filter('woocommerce_order_item_name', [$this, 'order_item_name'], 10, 3);

        // set product and term data
        add_filter('woocommerce_get_item_data', [$this, 'checkout_details'], 10, 2);

        // add properties to warranty products
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'order_item_meta'], 10, 3);

        // update price for warranty items (drops lines without a server-verified plan)
        add_action('woocommerce_before_calculate_totals', [$this, 'update_price'], 9999);

        // The warranty product may only enter the cart through
        // helloextend_add_to_cart(), which prices the plan on the server. This
        // closes ?add-to-cart=, the Store API add-item route and any other
        // generic add path.
        add_filter('woocommerce_add_to_cart_validation', [$this, 'block_direct_warranty_add'], 10, 2);

        // Re-check every plan with Extend on cart/checkout validation. Runs on
        // the cart page, the legacy checkout (WC_Checkout::check_cart_items) and
        // the Store API (CartController::validate_cart) for block Cart/Checkout.
        // Priority 20, after the cart normalizer (10) has settled quantities, so
        // a merged line is trimmed back before its quantity is judged.
        add_action('woocommerce_check_cart_items', [$this, 'revalidate_cart_plans'], 20);

        // Mark checkout submissions so the cart check above asks Extend afresh.
        // Both checkouts validate the cart before payment, including a retry
        // that reuses a pending/failed order without rebuilding its lines.
        add_action('woocommerce_before_checkout_process', [$this, 'mark_checkout_submission']);
        add_filter('rest_request_before_callbacks', [$this, 'mark_store_api_checkout_submission'], 10, 3);

        // Stamp the plan price the moment the cart line is rehydrated from session,
        // before any coupon/totals logic reads it. Makes the price authoritative for
        // the whole request rather than only during woocommerce_before_calculate_totals.
        add_filter('woocommerce_get_cart_item_from_session', [$this, 'restore_price_from_session'], 20, 2);

        // Re-assert the plan price once the whole session cart is loaded. The block
        // Cart/Checkout render from the Store API, which reads each line's product
        // price directly; this guarantees the plan price is on the WC_Product for
        // the entire request, even if a coupon plugin rehydrated the $1 base after
        // the per-item restore above.
        add_action('woocommerce_cart_loaded_from_session', [$this, 'apply_plan_prices_to_cart'], 20);

        // Re-assert again AFTER totals are calculated. The block Cart/Checkout Store
        // API reads each line's product price (prices.price -> get_price()) when it
        // serializes the cart response, which happens after calculate_totals(). Extra
        // recalc cycles (e.g. Advanced Coupons) can leave the product re-hydrated at
        // its $1 base by then, so stamping the plan price here is what the block
        // order summary's per-item price ends up displaying.
        add_action('woocommerce_after_calculate_totals', [$this, 'apply_plan_prices_to_cart'], 9999);

        // Force the displayed line subtotal to reflect the plan price, so extra
        // calculate_totals() cycles from coupon plugins can't render the $1 base.
        add_filter('woocommerce_cart_item_subtotal', [$this, 'cart_item_subtotal'], 9999, 3);

        // Initialize global ExtendWooCommerce
        add_action('wp_head', [$this, 'helloextend_init_global']);

    }

    /**
     * Get Cart Extend
     *
     * @since  1.0.0
     * @return void
     */
    public static function helloextend_get_cart()
    {
        // Same-origin callers only: the cart scripts send the storefront nonce
        // localized as ExtendWooCommerce.nonce. Without it, any page could make
        // the shopper's browser request this endpoint.
        if (!check_ajax_referer('helloextend_add_to_cart', 'nonce', false)) {
            wp_send_json_error('Invalid nonce', 403);
        }

        $cart     = WC()->cart->get_cart();
        $settings = self::helloextend_get_settings();

        foreach ($cart as $cart_item_key => $cart_item) {

            // Retrieve WC_Product object from the product-id:
            $_woo_product = wc_get_product($cart_item['product_id']);

            // retrieve id or sku based on settings, and default to id if sku is empty
            $referenceId = $cart_item['product_id'];

            // add sku to cart item and label it referenceId
            $cart[$cart_item_key]['referenceId']  = $referenceId;
            $cart[$cart_item_key]['product_name'] = $_woo_product ? $_woo_product->get_name() : '';
        }

        echo wp_json_encode($cart, JSON_PRETTY_PRINT);
        wp_die();
    }

    /**
     * Retrieves the Extend for WooCommerce settings.
     *
     * @since  1.0.0
     * @return array The extended WooCommerce settings.
     */
    public static function helloextend_get_settings()
    {
        static $settings;

        $helloextend_protection_general_settings             = (array) get_option('helloextend_protection_for_woocommerce_general_settings');
        $helloextend_protection_product_protection_settings  = (array) get_option('helloextend_protection_for_woocommerce_product_protection_settings');
        $helloextend_protection_shipping_protection_settings = (array) get_option('helloextend_protection_for_woocommerce_shipping_protection_settings');

        $settings['enable_helloextend'] = array_key_exists('enable_helloextend', $helloextend_protection_general_settings)
            ? $helloextend_protection_general_settings['enable_helloextend'] : 1;

            
        $settings['enable_helloextend_pp'] = array_key_exists('enable_helloextend_pp', $helloextend_protection_product_protection_settings)
                ? $helloextend_protection_product_protection_settings['enable_helloextend_pp'] : 0;

        $settings['helloextend_enable_cart_offers'] = array_key_exists('helloextend_enable_cart_offers', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_enable_cart_offers'] : 0;

        $settings['helloextend_enable_cart_balancing'] = array_key_exists('helloextend_enable_cart_balancing', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_enable_cart_balancing'] : 0;

        $settings['helloextend_enable_pdp_offers'] = array_key_exists('helloextend_enable_pdp_offers', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_enable_pdp_offers'] : 0;

        $settings['helloextend_enable_modal_offers'] = array_key_exists('helloextend_enable_modal_offers', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_enable_modal_offers'] : 0;

        $settings['helloextend_pdp_offer_location'] = array_key_exists('helloextend_pdp_offer_location', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_pdp_offer_location']
            : 'woocommerce_before_add_to_cart_button';

        $settings['helloextend_pdp_offer_location_other'] = array_key_exists('helloextend_pdp_offer_location_other', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_pdp_offer_location_other'] : '';

        $settings['helloextend_atc_button_selector'] = array_key_exists('helloextend_atc_button_selector', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_atc_button_selector'] : 'button.single_add_to_cart_button';

        // resolve the "other" selection to the custom hook, falling back to the default
        // when no custom hook was entered. Any other selection is used as-is.
        if ($settings['helloextend_pdp_offer_location'] === 'other') {
            $settings['helloextend_pdp_offer_location'] = $settings['helloextend_pdp_offer_location_other'] !== ''
                ? $settings['helloextend_pdp_offer_location_other']
                : 'woocommerce_before_add_to_cart_button';
        }

        /* Contract Creation Settings */
        $settings['helloextend_product_protection_contract_create'] = array_key_exists('helloextend_product_protection_contract_create', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_product_protection_contract_create'] : 0;

        $settings['helloextend_product_protection_contract_create_event'] = array_key_exists('helloextend_product_protection_contract_create_event', $helloextend_protection_product_protection_settings)
            ? $helloextend_protection_product_protection_settings['helloextend_product_protection_contract_create_event'] : 'Fulfillment';

        // Order statuses (without the "wc-" prefix) that fulfill contracts and activate shipping protection
        $settings['helloextend_contract_fulfillment_statuses'] = !empty($helloextend_protection_product_protection_settings['helloextend_contract_fulfillment_statuses'])
            ? (array) $helloextend_protection_product_protection_settings['helloextend_contract_fulfillment_statuses'] : array('completed');

        $settings['helloextend_environment'] = array_key_exists('helloextend_environment', $helloextend_protection_general_settings)
            ? $helloextend_protection_general_settings['helloextend_environment'] : 'sandbox';

        $settings['enable_helloextend_debug'] = array_key_exists('enable_helloextend_debug', $helloextend_protection_general_settings)
            ? $helloextend_protection_general_settings['enable_helloextend_debug'] : 0;

		$settings['enable_helloextend_log'] = array_key_exists('enable_helloextend_log', $helloextend_protection_general_settings)
		    ? $helloextend_protection_general_settings['enable_helloextend_log'] : 0;

        /* shipping protection */
        if ($helloextend_protection_shipping_protection_settings) {
            $settings['enable_helloextend_sp'] = array_key_exists('enable_helloextend_sp', $helloextend_protection_shipping_protection_settings)
                ? $helloextend_protection_shipping_protection_settings['enable_helloextend_sp'] : 0;

            $settings['helloextend_sp_add_sku'] = array_key_exists('helloextend_sp_add_sku', $helloextend_protection_shipping_protection_settings)
                ? $helloextend_protection_shipping_protection_settings['helloextend_sp_add_sku'] : 0;

            $settings['helloextend_sp_offer_location'] = array_key_exists('helloextend_sp_offer_location', $helloextend_protection_shipping_protection_settings)
                ? $helloextend_protection_shipping_protection_settings['helloextend_sp_offer_location']
                : 'woocommerce_review_order_before_payment';

            $settings['helloextend_sp_offer_location_other'] = array_key_exists('helloextend_sp_offer_location_other', $helloextend_protection_shipping_protection_settings)
                ? $helloextend_protection_shipping_protection_settings['helloextend_sp_offer_location_other'] : '';

            // resolve the "other" selection to the custom hook, falling back to the default
            // when no custom hook was entered. Any other selection is used as-is.
            if ($settings['helloextend_sp_offer_location'] === 'other') {
                $settings['helloextend_sp_offer_location'] = $settings['helloextend_sp_offer_location_other'] !== ''
                    ? $settings['helloextend_sp_offer_location_other']
                    : 'woocommerce_review_order_before_payment';
            }
        }

        /* Set variables depending on environment */
        if ($settings['helloextend_environment'] == 'live') {
            $settings['store_id'] = array_key_exists('helloextend_live_store_id', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_live_store_id'] : '';

            $settings['api_host'] = 'https://api.helloextend.com';

            // Client ID. The client secret and access token are deliberately not
            // part of the shared settings; only helloextend_get_token() reads them.
            $settings['client_id'] = array_key_exists('helloextend_live_client_id', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_live_client_id'] : '';
        } else {
            $settings['store_id'] = array_key_exists('helloextend_sandbox_store_id', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_sandbox_store_id'] : '';

            $settings['api_host'] = 'https://api-demo.helloextend.com';

            // Client ID. The client secret and access token are deliberately not
            // part of the shared settings; only helloextend_get_token() reads them.
            $settings['client_id'] = array_key_exists('helloextend_sandbox_client_id', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_sandbox_client_id'] : '';
        }

        $settings['sdk_url']             = 'https://sdk.helloextend.com/extend-sdk-client/v1/extend-sdk-client.min.js';

        $settings['warranty_product_id'] = array_key_exists('warranty_product_id', $settings)
            ? $settings['warranty_product_id'] : helloextend_product_protection_id();


        return $settings;
    }

    public static function helloextend_add_to_cart()
    {
        if (!isset($_REQUEST['nonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_REQUEST['nonce'])), 'helloextend_add_to_cart')) {
            wp_send_json_error('Invalid nonce', 403);
            wp_die();
        }
        // Use the cached lookup rather than wc_get_product_id_by_sku() (a postmeta
        // join on every add-to-cart); returns null when no live product exists.
        $warranty_product_id = helloextend_product_protection_id();
        $raw_quantity        = isset($_REQUEST['quantity']) && is_scalar($_REQUEST['quantity']) ? trim((string) wp_unslash($_REQUEST['quantity'])) : '';
        // Whole numbers only: "1.5" or "2e1" must be rejected, not truncated.
        $quantity            = ctype_digit($raw_quantity) && strlen($raw_quantity) <= 3 ? (int) $raw_quantity : null;
        $raw_data            = isset($_REQUEST['extendData']) && is_array($_REQUEST['extendData'])
            ? array_map('sanitize_text_field', wp_unslash($_REQUEST['extendData'])) : null;

        if (!isset($warranty_product_id) || !isset($raw_data)) {
            wp_send_json_error('Missing plan data', 400);
            wp_die();
        }

        if (!isset($quantity) || $quantity < 1 || $quantity > 999) {
            wp_send_json_error('Invalid quantity', 400);
            wp_die();
        }

        // Only identifiers are taken from the browser. extendData.price (and
        // any other pricing field) is ignored: the price comes from Extend.
        $request = array(
            'planId'             => isset($raw_data['planId']) ? $raw_data['planId'] : '',
            'covered_product_id' => isset($raw_data['covered_product_id']) ? $raw_data['covered_product_id'] : '',
            'offerPlanId'        => isset($raw_data['offerPlanId']) ? $raw_data['offerPlanId'] : '',
            'leadToken'          => isset($raw_data['leadToken']) ? $raw_data['leadToken'] : '',
        );

        // A lead's limit covers every line for that lead, so check the total the
        // cart would hold after this add. A second add past the limit is refused
        // here, before it can merge into or sit beside the existing line.
        $check_quantity = $quantity;
        if ($request['leadToken'] !== '') {
            $check_quantity += self::lead_quantity_in_cart(WC()->cart->get_cart_contents(), $request['leadToken']);
        }

        $plan = HelloExtend_Protection_Plan_Pricing::resolve($request, $check_quantity);

        if (is_wp_error($plan)) {
            HelloExtend_Protection_Logger::helloextend_log_error(
                'Add to cart rejected for plan ' . $request['planId'] . ' / product ' . $request['covered_product_id'] . ': ' . $plan->get_error_message()
            );
            $status = HelloExtend_Protection_Plan_Pricing::is_definitive($plan) ? 422 : 503;
            wp_send_json_error('The protection plan could not be added.', $status);
            wp_die();
        }

        $cart_item_data = self::build_cart_item_data($plan, $quantity);

        // Flag the orphan-warranty normalizer off while we add the warranty by
        // itself; the covered product is added in a separate follow-up request,
        // where normalization runs normally with both items present.
        self::$is_adding_warranty = true;
        try {
            WC()->cart->add_to_cart($warranty_product_id, $quantity, 0, 0, $cart_item_data);
        } finally {
            self::$is_adding_warranty = false;
        }

        //fix session issue on first add to cart
        WC()->session->set_customer_session_cookie(true);
        WC()->session->save_data();
        wp_die();
    }

    /**
     * Build the cart item data for a verified plan.
     *
     * extendData keeps the keys the rest of the plugin (and its JS) reads, but
     * every value in it is the server's: price, term and title all belong to
     * the plan Extend returned for this planId. Nothing the browser sent besides
     * the identifiers is kept, so a label can never describe a different plan
     * than the one priced. When Extend omits a term or title, they are left
     * blank rather than taken from the request.
     *
     * @param array $plan     Verified plan from HelloExtend_Protection_Plan_Pricing::resolve().
     * @param int   $quantity Plan quantity.
     * @return array
     */
    private static function build_cart_item_data($plan, $quantity)
    {
        $term  = $plan['term'] !== null ? $plan['term'] : '';
        $title = $plan['title'] !== '' ? $plan['title'] : 'Extend Protection Plan';

        $extend_data = array(
            'planId'             => $plan['planId'],
            'covered_product_id' => $plan['covered_product_id'],
            'price'              => $plan['price'],
            'term'               => $term,
            'title'              => $title,
        );

        if (!empty($plan['offerPlanId'])) {
            $extend_data['offerPlanId'] = $plan['offerPlanId'];
        }

        if (!empty($plan['leadToken'])) {
            $extend_data['leadToken']    = $plan['leadToken'];
            $extend_data['leadQuantity'] = $quantity;
        }

        return array(
            'extendData'                                    => $extend_data,
            HelloExtend_Protection_Plan_Pricing::VERIFIED_KEY => array(
                'planId'             => $plan['planId'],
                'covered_product_id' => $plan['covered_product_id'],
                'price'              => $plan['price'],
                'term'               => $term,
                'leadToken'          => $plan['leadToken'],
                'leadQuantity'       => $plan['leadQuantity'],
            ),
        );
    }

    /**
     * Whether a cart item is the Extend product protection product.
     *
     * @param array $cart_item Cart item.
     * @return bool
     */
    private static function is_warranty_line($cart_item)
    {
        $warranty_product_id = helloextend_product_protection_id();

        return $warranty_product_id && isset($cart_item['product_id']) && (int) $cart_item['product_id'] === (int) $warranty_product_id;
    }

    /**
     * Units of a lead's plans already in the cart, across every line.
     *
     * Reads the lead token from the verified record, not from extendData.
     *
     * @param array  $contents   Cart contents.
     * @param string $lead_token Lead token.
     * @return int
     */
    private static function lead_quantity_in_cart($contents, $lead_token)
    {
        $total = 0;

        foreach ($contents as $cart_item) {
            $verified = isset($cart_item[HelloExtend_Protection_Plan_Pricing::VERIFIED_KEY]) ? $cart_item[HelloExtend_Protection_Plan_Pricing::VERIFIED_KEY] : null;
            if (self::is_warranty_line($cart_item) && is_array($verified)
                && !empty($verified['leadToken']) && (string) $verified['leadToken'] === (string) $lead_token
            ) {
                $total += (int) $cart_item['quantity'];
            }
        }

        return $total;
    }

    /**
     * Quantity to check a cart line with: the whole lead's total for a lead
     * plan, the line's own quantity otherwise.
     *
     * @param array $contents  Cart contents.
     * @param array $cart_item The line being checked.
     * @return int
     */
    private static function check_quantity_for_line($contents, $cart_item)
    {
        $verified = isset($cart_item[HelloExtend_Protection_Plan_Pricing::VERIFIED_KEY]) ? $cart_item[HelloExtend_Protection_Plan_Pricing::VERIFIED_KEY] : array();

        if (!empty($verified['leadToken'])) {
            return self::lead_quantity_in_cart($contents, $verified['leadToken']);
        }

        return (int) $cart_item['quantity'];
    }

    /**
     * Whether this request is a checkout submission (legacy or Store API).
     *
     * @return bool
     */
    public static function is_checkout_submission()
    {
        return self::$is_checkout_submission;
    }

    /**
     * Flag a legacy checkout submission.
     *
     * @return void
     */
    public function mark_checkout_submission()
    {
        self::$is_checkout_submission = true;
    }

    /**
     * Flag a Store API (block) checkout submission.
     *
     * @param mixed           $response Response so far (passed through).
     * @param array           $handler  Route handler.
     * @param WP_REST_Request $request  Request.
     * @return mixed
     */
    public function mark_store_api_checkout_submission($response, $handler, $request)
    {
        if ($request instanceof WP_REST_Request
            && $request->get_method() === 'POST'
            && preg_match('#^/wc/store(/v\d+)?/checkout/?$#', $request->get_route())
        ) {
            self::$is_checkout_submission = true;
        }

        return $response;
    }

    /**
     * Refuse adding the warranty product through any path but our own handler.
     *
     * @param bool $passed     Validation result so far.
     * @param int  $product_id Product being added.
     * @return bool
     */
    public function block_direct_warranty_add($passed, $product_id)
    {
        $warranty_product_id = helloextend_product_protection_id();

        if ($warranty_product_id && (int) $product_id === (int) $warranty_product_id && !self::$is_adding_warranty) {
            wc_add_notice(__('Extend protection plans can only be added from a product offer.', 'helloextend-protection'), 'error');
            return false;
        }

        return $passed;
    }

    /**
     * Remove cart lines without touching cart hooks.
     *
     * set_cart_contents() fires no remove/quantity actions, so this is safe
     * inside woocommerce_before_calculate_totals without re-entering the cart
     * normalizer or calculate_totals().
     *
     * @param WC_Cart $cart Cart.
     * @param array   $keys Cart item keys to drop.
     * @return void
     */
    private function drop_cart_lines($cart, $keys)
    {
        if (empty($keys)) {
            return;
        }

        $contents = $cart->get_cart_contents();
        foreach ($keys as $key) {
            unset($contents[$key]);
        }
        $cart->set_cart_contents($contents);
    }

    /**
     * Re-check every warranty line with Extend.
     *
     * Hooked to woocommerce_check_cart_items, which the cart page, the legacy
     * checkout and the Store API checkout all run before an order is placed.
     * A plan Extend no longer offers is removed; a plan whose price changed is
     * repriced and the shopper is told, which also stops the checkout so the
     * customer pays the price they saw.
     *
     * Extend is only asked on a checkout submission, and then without the
     * cross-request cache, so a retry that reuses an order (whose lines
     * WooCommerce does not rebuild) still gets a fresh answer before payment.
     * Ordinary cart views trust the price Extend confirmed at add-to-cart,
     * which is kept in the server-side session: calling Extend on every view
     * would cost a request per page load. Lines without a confirmed price are
     * removed by update_price() whenever totals run.
     *
     * Lead plans are checked against the lead's total across all its lines.
     *
     * @return void
     */
    public function revalidate_cart_plans()
    {
        if (!function_exists('WC') || !WC()->cart instanceof WC_Cart) {
            return;
        }

        if (!self::$is_checkout_submission) {
            return;
        }

        $cart     = WC()->cart;
        $contents = $cart->get_cart_contents();
        $drop     = array();
        $changed  = false;

        foreach ($contents as $key => $cart_item) {
            if (!self::is_warranty_line($cart_item)) {
                continue;
            }

            $current = HelloExtend_Protection_Plan_Pricing::get_verified_price($cart_item);
            if ($current === null) {
                $drop[] = $key;
                continue;
            }

            $plan = HelloExtend_Protection_Plan_Pricing::resolve(
                HelloExtend_Protection_Plan_Pricing::recheck_request($cart_item),
                self::check_quantity_for_line($contents, $cart_item),
                true
            );

            if (is_wp_error($plan)) {
                if (HelloExtend_Protection_Plan_Pricing::is_definitive($plan)) {
                    $drop[] = $key;
                }
                // Extend unreachable: keep the price Extend confirmed at add time.
                continue;
            }

            if ($plan['price'] !== $current) {
                $contents[$key][HelloExtend_Protection_Plan_Pricing::VERIFIED_KEY]['price'] = $plan['price'];
                $contents[$key]['extendData']['price'] = $plan['price'];
                $changed = true;
            }
        }

        foreach ($drop as $key) {
            unset($contents[$key]);
        }

        if ($drop || $changed) {
            $cart->set_cart_contents($contents);
            $cart->calculate_totals();
        }

        if ($drop) {
            wc_add_notice(__('A protection plan in your cart is no longer available and was removed. Please review your cart.', 'helloextend-protection'), 'error');
        } elseif ($changed) {
            wc_add_notice(__('The price of a protection plan in your cart has changed. Please review your cart.', 'helloextend-protection'), 'error');
        }
    }

    // update_price($cart_object)
    // @param $cart_object : WC_Cart, represents current cart object
    //
    // Prices every warranty line from the server-verified plan record, never
    // from extendData. A warranty line without one (a session from before this
    // check existed, or a line that reached the cart some other way) is
    // removed, so it can never be charged at the base or a tampered price.
    public function update_price($cart_object)
    {
        if (!$cart_object instanceof WC_Cart) {
            return;
        }

        $drop = array();

        foreach ($cart_object->get_cart_contents() as $key => $value) {
            if (!self::is_warranty_line($value)) {
                continue;
            }

            $price = HelloExtend_Protection_Plan_Pricing::get_verified_price($value);

            if ($price === null || !isset($value['data']) || !$value['data'] instanceof WC_Product) {
                $drop[] = $key;
                continue;
            }

            $this->stamp_plan_price($value['data'], $price);
        }

        if ($drop) {
            $this->drop_cart_lines($cart_object, $drop);
            HelloExtend_Protection_Logger::helloextend_log_error('Removed ' . count($drop) . ' unverified protection plan line(s) from the cart.');
        }
    }

    /**
     * Stamp the Extend plan price onto a warranty product object.
     *
     * Sets BOTH the active price and the regular price (and clears any sale price).
     * The warranty product's stored base is $1/$1; setting only the active price
     * leaves regular_price at $1, which the block Cart/Checkout Store API surfaces
     * as prices.regular_price and can render as the visible "individual price"
     * (a price-above-regular state). Aligning all three removes that ambiguity.
     *
     * @param WC_Product $product     The warranty product object on the cart line.
     * @param int        $price_cents The server-verified Extend plan price in cents.
     * @return void
     */
    private function stamp_plan_price($product, $price_cents)
    {
        $price = round((int) $price_cents / 100, 2);
        $product->set_regular_price($price);
        $product->set_sale_price('');
        $product->set_price($price);
    }

    /**
     * Re-assert the Extend plan price on every warranty line once the whole
     * session cart has loaded. Runs before the block Cart/Checkout serialize the
     * cart via the Store API (which reads each line's product price directly), so
     * the plan price — not the $1 base — is what those blocks display.
     *
     * @param WC_Cart|mixed $cart The cart passed by the hook. Falls back to the
     *                            global cart when the hook does not pass one.
     * @return void
     */
    public function apply_plan_prices_to_cart($cart = null)
    {
        if (!$cart instanceof WC_Cart) {
            $cart = (function_exists('WC') && WC()->cart instanceof WC_Cart) ? WC()->cart : null;
        }

        if (!$cart instanceof WC_Cart) {
            return;
        }

        foreach ($cart->get_cart() as $cart_item) {
            $price = HelloExtend_Protection_Plan_Pricing::get_verified_price($cart_item);
            if ($price !== null
                && isset($cart_item['data'])
                && $cart_item['data'] instanceof WC_Product
            ) {
                $this->stamp_plan_price($cart_item['data'], $price);
            }
        }
    }
    /**
     * Re-apply the Extend plan price when a warranty line is restored from the
     * session. Runs before coupon/dynamic-pricing logic reads the price, so the
     * WC_Product carries the plan price from the very start of every request.
     *
     * @param array $cart_item The cart item being rebuilt from session.
     * @param array $values    The persisted session values for this line.
     * @return array
     */
    public function restore_price_from_session($cart_item, $values)
    {
        $price = HelloExtend_Protection_Plan_Pricing::get_verified_price($values);
        if ($price !== null
            && isset($cart_item['data'])
            && $cart_item['data'] instanceof WC_Product
        ) {
            $this->stamp_plan_price($cart_item['data'], $price);
        }

        return $cart_item;
    }

    /**
     * Force the cart/mini-cart line SUBTOTAL to reflect the Extend plan price.
     * Mirrors cart_item_price() (which only covers the unit-price column).
     *
     * @param string $subtotal      Default subtotal HTML.
     * @param array  $cart_item     Current cart item.
     * @param string $cart_item_key Cart item key.
     * @return string
     */
    public function cart_item_subtotal($subtotal, $cart_item, $cart_item_key)
    {
        $cents = HelloExtend_Protection_Plan_Pricing::get_verified_price($cart_item);
        if ($cents !== null) {
            $price    = round($cents / 100, 2);
            $quantity = isset($cart_item['quantity']) ? (int) $cart_item['quantity'] : 1;

            return wc_price($price * $quantity);
        }

        return $subtotal;
    }

    public function cart_item_price($price, $cart_item, $cart_item_key)
    {
        $cents = HelloExtend_Protection_Plan_Pricing::get_verified_price($cart_item);
        if ($cents !== null) {
            return wc_price(round($cents / 100, 2));
        }
        return $price;
    }

    // cart_item_name($name, $cart_item, $cart_item_key)
    // @param $name : current items name
    // @param $cart_item : current cart item
    // @param $cart_item_key : unique key for cart item
    // @return $name or new title for warranties
    public function cart_item_name($name, $cart_item, $cart_item_key)
    {

        if (isset($cart_item['extendData']) && !empty($cart_item['extendData'])) {
            $term = isset($cart_item['extendData']['term']) ? absint($cart_item['extendData']['term']) : 0;
            return $term ? "Extend Protection Plan - {$term} Months" : 'Extend Protection Plan';
        }

        return $name;
    }

    // order_item_name($name, $cart_item, $cart_item_key)
    // @param $name : current items name
    // @param $cart_item : current cart item
    // @param $cart_item_key : unique key
    // @return $name or Extend Protection Plan for warranties
    public function order_item_name($name, $cart_item, $cart_item_key)
    {

        $meta = $cart_item->get_meta('_helloextend_data');
        if ($meta) {
            return $meta['title'];
        }

        return $name;
    }

    // order_item_meta($item, $cart_item_key, $cart_item)
    // @param $item : WC_Order_Item, represents order lineItem
    // @param $cart_item_key : cart item unique key
    // @param $cart_item : current cart item
    // This function transfers data from cart items, to order items
    //
    // Fires on both the legacy checkout and the Store API (block) checkout.
    // Throwing here stops the order from being created.
    public function order_item_meta($item, $cart_item_key, $cart_item)
    {
        if (self::is_warranty_line($cart_item)) {
            $verified_price = HelloExtend_Protection_Plan_Pricing::get_verified_price($cart_item);
            if ($verified_price === null) {
                throw new Exception(esc_html__('A protection plan in your cart could not be verified. Please remove it and add it again.', 'helloextend-protection'));
            }

            // Ask Extend again, bypassing the cache, so the order is priced from
            // Extend's current answer. If Extend is unreachable, the price it
            // confirmed at add-to-cart time stands; if it says the plan is not
            // valid, or the price moved, the order is stopped rather than
            // charged at a price the customer did not see.
            $contents = (function_exists('WC') && WC()->cart instanceof WC_Cart) ? WC()->cart->get_cart_contents() : array($cart_item_key => $cart_item);
            $plan     = HelloExtend_Protection_Plan_Pricing::resolve(
                HelloExtend_Protection_Plan_Pricing::recheck_request($cart_item),
                self::check_quantity_for_line($contents, $cart_item),
                true
            );
            if (is_wp_error($plan)) {
                if (HelloExtend_Protection_Plan_Pricing::is_definitive($plan)) {
                    HelloExtend_Protection_Logger::helloextend_log_error('Order blocked: protection plan failed verification: ' . $plan->get_error_message());
                    // Take the line out so a later attempt cannot fall back to
                    // its stored price if Extend happens to be unreachable then.
                    $this->remove_cart_line($cart_item_key);
                    throw new Exception(esc_html__('A protection plan in your cart is no longer available. Please review your cart.', 'helloextend-protection'));
                }
            } elseif ($plan['price'] !== $verified_price) {
                $this->reprice_cart_line($cart_item_key, $plan['price']);
                throw new Exception(esc_html__('The price of a protection plan in your cart has changed. Please review your cart.', 'helloextend-protection'));
            }

            $extend_data          = $cart_item['extendData'];
            $extend_data['price'] = $verified_price;
            $item->add_meta_data('_helloextend_data', $extend_data);

            // Force the WooCommerce order line item to carry the Extend plan price.
            // The warranty product's base price is $1. Cart-level set_price() is
            // transient (see update_price / restore_price_from_session) and does
            // not reliably survive into the order under coupon plugins or the
            // block/Store API checkout, which rebuild the line total from the $1
            // base. Stamping the line subtotal and total here makes the order
            // line authoritative for BOTH classic and block checkout.
            $plan_price  = round($verified_price / 100, 2);
            $quantity    = isset($cart_item['quantity']) ? (int) $cart_item['quantity'] : $item->get_quantity();
            $line_amount = $plan_price * $quantity;

            $item->set_subtotal($line_amount);
            $item->set_total($line_amount);

            $covered_id = $cart_item['extendData']['covered_product_id'];
            $term       = $cart_item['extendData']['term'];
            $title      = $cart_item['extendData']['title'];
            // $covered        = self::helloextend_get_product($covered_id);
            $covered       = wc_get_product($covered_id);
            $sku           = $cart_item['extendData']['planId'];
            $covered_title = $covered->get_name();

            $item->add_meta_data('Warranty', $title);
            if (absint($term)) {
                $item->add_meta_data('Warranty Term', absint($term) . ' Months');
            }
            $item->add_meta_data('Plan Id', $sku);
            $item->add_meta_data('Covered Product', $covered_title);
            if (isset($cart_item['extendData']['leadToken'])) {
                $item->add_meta_data('Lead Token', $cart_item['extendData']['leadToken']);
            }
        }
    }

    /**
     * Remove a cart line and recalculate.
     *
     * @param string $cart_item_key Cart item key.
     * @return void
     */
    private function remove_cart_line($cart_item_key)
    {
        if (!function_exists('WC') || !WC()->cart instanceof WC_Cart) {
            return;
        }

        $this->drop_cart_lines(WC()->cart, array($cart_item_key));
        WC()->cart->calculate_totals();
    }

    /**
     * Store a new Extend price on a cart line and recalculate.
     *
     * @param string $cart_item_key Cart item key.
     * @param int    $price         New verified price in cents.
     * @return void
     */
    private function reprice_cart_line($cart_item_key, $price)
    {
        if (!function_exists('WC') || !WC()->cart instanceof WC_Cart) {
            return;
        }

        $contents = WC()->cart->get_cart_contents();
        if (!isset($contents[$cart_item_key])) {
            return;
        }

        $contents[$cart_item_key][HelloExtend_Protection_Plan_Pricing::VERIFIED_KEY]['price'] = $price;
        $contents[$cart_item_key]['extendData']['price'] = $price;
        WC()->cart->set_cart_contents($contents);
        WC()->cart->calculate_totals();
    }

    // checkout_details($data, $cart_item)
    // @param $data : order item data
    // @param $cart_item : current cart item
    // @return $data : returns modified item data
    public function checkout_details($data, $cart_item)
    {

        // is_cart()/is_checkout() are page conditionals: they are true during the
        // initial (server-side) render of the classic and block Cart/Checkout, but
        // FALSE on the Store API (REST) requests the block Cart/Checkout fires to
        // refresh the cart afterwards. Without allowing the Store API context, this
        // filter returns no item_data on that refresh and the block drops the
        // "Product"/"Term" metadata (wc-block-components-product-metadata) a moment
        // after load. WC()->is_rest_api_request() covers the Store API request.
        $is_rest_request = function_exists('WC')
            && method_exists(WC(), 'is_rest_api_request')
            && WC()->is_rest_api_request();

        if (!is_cart() && !is_checkout() && !$is_rest_request) {
            return $data;
        }

        if (isset($cart_item['extendData']) && !empty($cart_item['extendData'])) {
            $covered_id = $cart_item['extendData']['covered_product_id'];
            $term       = $cart_item['extendData']['term'];
            // $covered        = self::helloextend_get_product($covered_id);
            $covered       = wc_get_product($covered_id);
            $sku           = $cart_item['extendData']['planId'];
            $covered_title = $covered->get_name();
            $data[]        = [
                'key'   => 'Product',
                'value' => $covered_title,
            ];
            if (absint($term)) {
                $data[] = [
                    'key'   => 'Term',
                    'value' => absint($term) . ' Months',
                ];
            }
        }

        return $data;
    }

    public function helloextend_init_global()
    {
        if (is_admin()) {
            return;
        }

        $settings       = self::helloextend_get_settings();
        $environment    = $settings['helloextend_environment'];
        $store_id       = $settings['store_id'];
        $environment    = ($environment == 'live') ? $environment : 'demo';
        $helloextend_enabled = array_key_exists('enable_helloextend', $settings) ? $settings['enable_helloextend'] : 0;
        $ajaxurl        = admin_url('admin-ajax.php');
		$debug_log_enabled = array_key_exists('enable_helloextend_debug', $settings) ? $settings['enable_helloextend_debug'] : 0;
	    $log_enabled 	= array_key_exists('enable_helloextend_log', $settings) ? $settings['enable_helloextend_log'] : 0;
        // One storefront nonce for every storefront AJAX action: add-to-cart,
        // the cart fetch and the logger. They are all printed on the same
        // pages for the same shopper, so separate nonces would add nothing.
        $nonce          =  wp_create_nonce('helloextend_add_to_cart');

		if ($store_id){
			if ($helloextend_enabled == '1') {
				wp_enqueue_script('helloextend_script');
				wp_enqueue_script('helloextend_global_script');
				wp_localize_script('helloextend_global_script', 'ExtendWooCommerce', compact('store_id', 'ajaxurl', 'environment', 'nonce', 'debug_log_enabled', 'log_enabled'));

				// Get the leadToken from URL parameters
				$lead_token = $this->get_lead_token_from_url();
				if ($lead_token) {
					// next step: Run Post Purchase logic to handle lead Token
					$this->helloextend_post_purchase($lead_token, $store_id, $environment, $ajaxurl);
				}
			}
		} else {
			HelloExtend_Protection_Logger::helloextend_log_error('Store Id is missing');
		}
    }

    /*
    *  retrieve product based on id, depending on if identifier is sku or id
    */
    public function helloextend_get_product($product_identifier)
    {
        if (is_int($product_identifier)) {
            $get_product = wc_get_product($product_identifier);
        } else {
            $get_product = wc_get_product(wc_get_product_id_by_sku($product_identifier));
        }
        return $get_product;
    }

    /**
     * Get Oauth 2 token using Client ID and Client Secret
     * If token timestamp is over 3 hours, generate a new token
     *
     * The client secret and the cached token are stored encrypted with a key
     * derived from the environment's Store ID (see HelloExtend_Protection_Crypto)
     * and are only decrypted here, never placed in the shared settings array.
     *
     * @since 1.0.0
     */
    public static function helloextend_get_token()
    {
        $settings = self::helloextend_get_settings();
        $env      = $settings['helloextend_environment'] == 'live' ? 'live' : 'sandbox';
        $store_id = $settings['store_id'];
        $general  = (array) get_option('helloextend_protection_for_woocommerce_general_settings');

        // A cached token that no longer decrypts (e.g. the Store ID changed) is
        // treated as missing, so a fresh one is requested below.
        $token = HelloExtend_Protection_Crypto::decrypt(get_option('helloextend_' . $env . '_token', ''), $store_id);
        $time  = get_option('helloextend_' . $env . '_token_date');

        if ($token && ($time && (time() - $time  < 10800))) {
            return $token;
        }

        $client_secret = HelloExtend_Protection_Crypto::decrypt(
            isset($general['helloextend_' . $env . '_client_secret']) ? $general['helloextend_' . $env . '_client_secret'] : '',
            $store_id
        );

        if ($client_secret === false) {
            HelloExtend_Protection_Logger::helloextend_log_error(
                'Error retrieving token: the saved ' . $env . ' client secret could not be decrypted. '
                . 'Re-enter the client secret in Extend > Settings > General.'
            );
            return null;
        }

        $url = $settings['api_host'] . '/auth/oauth/token';
        $args = array(
            'body'    => json_encode(
                array(
                    'grant_type'    => 'client_credentials',
                    'client_id'     => $settings['client_id'],
                    'client_secret' => $client_secret,
                    'client_assertion' => 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'
                )
            ),
            'headers' => array(
                'Content-Type' => 'application/json',
                'Accept'       => 'application/json; version=latest'
            ),
            'timeout' => 15,
        );

        $response = wp_remote_post($url, $args);

        if (is_wp_error($response)) {
            HelloExtend_Protection_Logger::helloextend_log_error('Error retrieving token: ' . $response->get_error_message());
            return null;
        }

        $response = json_decode($response['body']);

        if (empty($response->access_token)) {
            return null;
        }

        update_option('helloextend_' . $env . '_token', HelloExtend_Protection_Crypto::encrypt($response->access_token, $store_id));
        update_option('helloextend_' . $env . '_token_date', time());

        return $response->access_token;
    }

        /**
     * Gets the first category that isn't ignored
     * @param array $categories Categories attached to the product
     * @param array $ignored_categories Categories marked as ignored in admin
     * @return string The category name
     * 
     * @since 1.0.0
     */
    public static function helloextend_get_first_valid_category($categories): string {
        $ignored_categories = (array) get_option('helloextend_protection_for_woocommerce_ignored_categories');

        if (empty($categories) || !is_array($categories)) {
            return 'Uncategorized'; // or any safe fallback
        }

        if (is_null($ignored_categories) || count($ignored_categories) == 0) {
            return $categories[0]->name ?? 'Uncategorized';
        }

        foreach ($categories as $category) {
            if (!in_array($category->term_id, $ignored_categories)) {
                return $category->name ?? 'Uncategorized';
            }
        }

        return $categories[0]->name ?? 'Uncategorized';
    }

    /**
     * Get leadToken from URL parameters
     *
     * @return string|null The leadToken value or null if not found
     */
    private function get_lead_token_from_url() {
        // Check if leadToken exists in GET parameters
        if (isset($_GET['leadToken']) && !empty($_GET['leadToken'])) {
            // Sanitize the input
            return sanitize_text_field($_GET['leadToken']);
        }

        return null;
    }

    /**
     * Get the Post Purchase Logic if the lead token is passed
     *
     * @since 1.0.0
     */
    private function helloextend_post_purchase($leadToken, $store_id, $environment, $ajaxurl)
    {
        $cart_url = wc_get_cart_url();
        // This replaces the ExtendWooCommerce object, so it must carry the nonce
        // too: add-to-cart, the cart fetch and the storefront logger require it.
        $nonce    = wp_create_nonce('helloextend_add_to_cart');
        wp_enqueue_script('helloextend_global_post_purchase_script');
        wp_localize_script('helloextend_global_post_purchase_script', 'ExtendWooCommerce', compact('store_id', 'leadToken', 'ajaxurl', 'environment', 'cart_url', 'nonce'));
    }
}
