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

        // update price for warranty items
        add_action('woocommerce_before_calculate_totals', [$this, 'update_price'], 9999);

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
        $cart     = WC()->cart->get_cart();
        $settings = self::helloextend_get_settings();

        foreach ($cart as $cart_item_key => $cart_item) {

            // Retrieve WC_Product object from the product-id:
            $_woo_product = wc_get_product($cart_item['product_id']);

            // retrieve id or sku based on settings, and default to id if sku is empty
            $referenceId = $cart_item['product_id'];

            // add sku to cart item and label it referenceId
            $cart[$cart_item_key]['referenceId']  = $referenceId;
            $cart[$cart_item_key]['product_name'] = $_woo_product->get_name();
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

            $settings['client_secret'] = array_key_exists('helloextend_live_client_secret', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_live_client_secret'] : '';

            // Client ID
            $settings['client_id'] = array_key_exists('helloextend_live_client_id', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_live_client_id'] : '';

            // Create token variable
            $settings['token'] = get_option('helloextend_live_token') ? get_option('helloextend_live_token') : '';

            // Create token date variable
            $settings['token_date'] = get_option('helloextend_live_token_date') ? get_option('helloextend_live_token_date') : '';
        } else {
            $settings['store_id'] = array_key_exists('helloextend_sandbox_store_id', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_sandbox_store_id'] : '';

            $settings['api_host'] = 'https://api-demo.helloextend.com';

            $settings['client_secret'] = array_key_exists('helloextend_sandbox_client_secret', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_sandbox_client_secret'] : '';

            $settings['client_id'] = array_key_exists('helloextend_sandbox_client_id', $helloextend_protection_general_settings)
                ? $helloextend_protection_general_settings['helloextend_sandbox_client_id'] : '';

            // Create token variable
            $settings['token'] = get_option('helloextend_sandbox_token') ? get_option('helloextend_sandbox_token') : '';

            // Create token date variable
            $settings['token_date'] = get_option('helloextend_sandbox_token_date') ? get_option('helloextend_sandbox_token_date') : '';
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
        $quantity            = isset($_REQUEST['quantity']) ? (int) sanitize_key($_REQUEST['quantity']) : null;
        $helloextend_data    = isset($_REQUEST['extendData']) ? array_map('sanitize_text_field', wp_unslash($_REQUEST['extendData'])): null;

        if (!isset($warranty_product_id) || !isset($quantity) || !isset($helloextend_data)) {
            return;
        }

        if (!empty($helloextend_data['leadToken'])) {
            $helloextend_data['leadQuantity'] = $quantity;
        }

        // Flag the orphan-warranty normalizer off while we add the warranty by
        // itself; the covered product is added in a separate follow-up request,
        // where normalization runs normally with both items present.
        self::$is_adding_warranty = true;
        WC()->cart->add_to_cart($warranty_product_id, $quantity, 0, 0, ['extendData' => $helloextend_data]);
        self::$is_adding_warranty = false;

        //fix session issue on first add to cart
        WC()->session->set_customer_session_cookie(true);
        WC()->session->save_data();
        wp_die();
    }

    // update_price($cart_object)
    // @param $cart_object : WC_Cart, represents current cart object
    public function update_price($cart_object)
    {
        $cart_items = $cart_object->cart_contents;

        if (!empty($cart_items)) {
            foreach ($cart_items as $value) {
                if (!empty($value['extendData']) && isset($value['extendData']['price']) && is_numeric($value['extendData']['price'])
                    && isset($value['data']) && $value['data'] instanceof WC_Product) {
                    $this->stamp_plan_price($value['data'], $value['extendData']['price']);
                 }
            }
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
     * @param int|string $price_cents The Extend plan price in cents (from extendData).
     * @return void
     */
    private function stamp_plan_price($product, $price_cents)
    {
        $price = round((float) $price_cents / 100, 2);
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
            if (!empty($cart_item['extendData'])
                && isset($cart_item['extendData']['price'])
                && is_numeric($cart_item['extendData']['price'])
                && isset($cart_item['data'])
                && $cart_item['data'] instanceof WC_Product
            ) {
                $this->stamp_plan_price($cart_item['data'], $cart_item['extendData']['price']);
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
        if (!empty($values['extendData']['price'])
            && is_numeric($values['extendData']['price'])
            && isset($cart_item['data'])
            && $cart_item['data'] instanceof WC_Product
        ) {
            $this->stamp_plan_price($cart_item['data'], $values['extendData']['price']);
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
        if (!empty($cart_item['extendData'])
            && isset($cart_item['extendData']['price'])
            && is_numeric($cart_item['extendData']['price'])
        ) {
            $price    = round((float) $cart_item['extendData']['price'] / 100, 2);
            $quantity = isset($cart_item['quantity']) ? (int) $cart_item['quantity'] : 1;

            return wc_price($price * $quantity);
        }

        return $subtotal;
    }

    public function cart_item_price($price, $cart_item, $cart_item_key)
    {
        if (isset($cart_item['extendData']) && !empty($cart_item['extendData'])) {
            $price = round($cart_item['extendData']['price'] / 100, 2);
            return wc_price($price);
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
            $term = $cart_item['extendData']['term'];
            return "Extend Protection Plan - {$term} Months";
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
    public function order_item_meta($item, $cart_item_key, $cart_item)
    {
        if (isset($cart_item['extendData']) &&  !empty($cart_item['extendData'])) {
            $item->add_meta_data('_helloextend_data', $cart_item['extendData']);

            // Force the WooCommerce order line item to carry the Extend plan price.
            // The warranty product's base price is $1; the real plan price lives in
            // extendData. Cart-level set_price() is transient (see update_price /
            // restore_price_from_session) and does not reliably survive into the
            // order under coupon plugins or the block/Store API checkout, which
            // rebuild the line total from the $1 base. Stamping the line subtotal
            // and total here makes the order total authoritative for BOTH classic
            // and block checkout — this hook fires on both paths.
            if (isset($cart_item['extendData']['price']) && is_numeric($cart_item['extendData']['price'])) {
                $plan_price  = round((float) $cart_item['extendData']['price'] / 100, 2);
                $quantity    = isset($cart_item['quantity']) ? (int) $cart_item['quantity'] : $item->get_quantity();
                $line_amount = $plan_price * $quantity;

                $item->set_subtotal($line_amount);
                $item->set_total($line_amount);
            }

            $covered_id = $cart_item['extendData']['covered_product_id'];
            $term       = $cart_item['extendData']['term'];
            $title      = $cart_item['extendData']['title'];
            // $covered        = self::helloextend_get_product($covered_id);
            $covered       = wc_get_product($covered_id);
            $sku           = $cart_item['extendData']['planId'];
            $covered_title = $covered->get_name();

            $item->add_meta_data('Warranty', $title);
            $item->add_meta_data('Warranty Term', $term . ' Months');
            $item->add_meta_data('Plan Id', $sku);
            $item->add_meta_data('Covered Product', $covered_title);
            if (isset($cart_item['extendData']['leadToken'])) {
                $item->add_meta_data('Lead Token', $cart_item['extendData']['leadToken']);
            }
        }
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
            $data[]        = [
                'key'   => 'Term',
                'value' => $term . ' Months',
            ];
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
     * @since 1.0.0
     */
    public static function helloextend_get_token()
    {
        $settings = self::helloextend_get_settings();
        $client_id      = $settings['client_id'];
        $client_secret  = $settings['client_secret'];
        $token          = $settings['token'];
        $time           = $settings['token_date'];

        if ($token && ($time && (time() - $time  < 10800))) {
            return $token;
        } else {
            $url = $settings['api_host'] . '/auth/oauth/token';
            $args = array(
                'body'    => json_encode(
                    array(
                        'grant_type'    => 'client_credentials',
                        'client_id'     => $client_id,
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
                $token = null;
            } else {
                $response = json_decode($response['body']);

                if ($response->access_token) {
                    // switch settings environments
                    if ($settings['helloextend_environment'] == 'live') {
                        update_option('helloextend_live_token', $response->access_token);
                        update_option('helloextend_live_token_date', time());
                        $token = $response->access_token;
                    } else {
                        update_option('helloextend_sandbox_token', $response->access_token);
                        update_option('helloextend_sandbox_token_date', time());
                        $token = $response->access_token;
                    }
                } else {
                    $token = null;
                }
            }
        }
        return $token;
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
        // too: add-to-cart and the storefront logger both require it.
        $nonce    = wp_create_nonce('helloextend_add_to_cart');
        wp_enqueue_script('helloextend_global_post_purchase_script');
        wp_localize_script('helloextend_global_post_purchase_script', 'ExtendWooCommerce', compact('store_id', 'leadToken', 'ajaxurl', 'environment', 'cart_url', 'nonce'));
    }
}
