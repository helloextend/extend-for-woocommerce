<?php

/**
 * Extend For WooCommerce Product Integration.
 *
 * @since   1.0.0
 * @package HelloExtend_Protection
 *
 * @package    HelloExtend_Protection
 * @subpackage HelloExtend_Protection/admin
 */

// Prevent direct access to the file
if (! defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-helloextend-protection-sp-pricing.php';

/**
 * The Shipping Protection functionality of the plugin.
 *
 * Adds helloextend-shipping-offer div to the checkout area
 * Enqueues the necessary JS
 * Renders Extend checkout shipping protection offers
 *
 * @package HelloExtend_Protection
 * @author  Extend, Inc.
 */

class HelloExtend_Protection_Shipping
{

    private const HELLOEXTEND_SP_LABEL          = 'Extend Shipping Protection';
    private const HELLOEXTEND_SP_PROTECTION_SKU = 'HELLOEXTEND_SP_SKU';

    /**
     * True while the plugin itself adds the shipping protection product
     * (SKU mode). Any other add of that product is refused.
     *
     * @var bool
     */
    public static $is_adding_sp_product = false;
    
    /**
     * The ID of this plugin.
     *
     * @since  1.0.0
     * @access private
     * @var    string $helloextend_protection The ID of this plugin.
     */
    private string $helloextend_protection;

    /**
     * The version of this plugin.
     *
     * @since  1.0.0
     * @access private
     * @var    string $version The current version of this plugin.
     */
    private string $version;
    private array $settings;

    public function __construct()
    {

        $this->settings = HelloExtend_Protection_Global::helloextend_get_settings();
        $this->hooks();
    }

    /**
     * Initiate our hooks.
     *
     * @since 0.0.0
     */
    public function hooks()
    {

        // checkout offer element - default should be woocommerce_review_order_before_payment
        add_action( $this->settings['helloextend_sp_offer_location'], [$this, 'render'], 10, 2 );

        add_action( 'woocommerce_shipstation_export_order_xml', [$this, 'add_sku_to_shipstation'], 10, 1 );

        if (did_action('woocommerce_blocks_loaded')) {
            $this->extend_store_api_schema();
        } else {
            add_action('woocommerce_blocks_loaded', [$this, 'extend_store_api_schema']);
        }

        add_action('woocommerce_cart_calculate_fees', [$this, 'set_sp_fee']);

        // Server-side pricing guards (see HelloExtend_Protection_SP_Pricing).
        // SKU mode: price the shipping protection line per cart from the
        // verified quote, never from the shared product's stored price.
        add_filter('woocommerce_get_cart_item_from_session', [$this, 'stamp_sp_line_from_session'], 20, 2);
        add_action('woocommerce_before_calculate_totals', [$this, 'stamp_sp_lines'], 9999);
        add_action('woocommerce_after_calculate_totals', [$this, 'stamp_sp_lines'], 9999);

        // The shipping protection product only enters the cart through the
        // plugin, after a server-side quote.
        add_filter('woocommerce_add_to_cart_validation', [$this, 'block_direct_sp_add'], 10, 2);

        // Re-check the quote on cart/checkout validation, after the cart
        // normalizer, and with Extend afresh on a checkout submission.
        add_action('woocommerce_check_cart_items', [$this, 'revalidate_sp'], 20);

        // Last check as the order is built (classic and Store API checkout):
        // the charged amount must be the verified premium, and the order
        // records the verified quote id.
        add_action('woocommerce_checkout_create_order_fee_item', [$this, 'verify_sp_fee_item'], 10, 4);
        add_action('woocommerce_checkout_create_order_line_item', [$this, 'verify_sp_line_item'], 10, 4);
    }

    /**
     * Extend WooCommerce Store API to support shipping protection.
     * 
     * @since 1.3
     */
    /*
     * Public because hooks() also registers this as a woocommerce_blocks_loaded
     * callback. WordPress invokes callbacks from outside the class, so a private
     * method fatals there — and only the did_action() branch, which calls it
     * internally, would keep working.
     */
    public function extend_store_api_schema()
    {
        woocommerce_store_api_register_update_callback([
            'namespace' => 'helloextend/shipping-protection',
            'callback' => function ($data) {
                if (!isset($data['action'])) return;

                if ($data['action'] == 'add') {
                    // The payload is client-supplied; its quote is ignored.
                    // The server quotes the cart itself.
                    $this->add_sp_to_cart();
                } else if ($data['action'] == 'remove') {
                    $this->remove_sp_from_cart();
                }
            }
        ]);
    }

    /**
     * This method adds to xml export an SKU tag in order to identify
     * Extend Protection to ShipStation integration
     *
     * @param  $order_xml
     * @return mixed
     */
    public function add_sku_to_shipstation($order_xml)
    {

        if ($order_xml instanceof DOMElement) {

            $items = $order_xml->getElementsByTagName('Items');

            foreach ($items as $itemNode) {
                foreach ($itemNode->getElementsByTagName('Item') as $item) {
                    foreach ($item->getElementsByTagName('Name') as $name) {
                        if (trim($name->nodeValue) === self::HELLOEXTEND_SP_LABEL) {
                            $this->xml_append($item, 'SKU', self::HELLOEXTEND_SP_PROTECTION_SKU);
                        }
                    }
                }
            }
        }

        return $order_xml;
    }

    public function render()
    {

        // add offer element
        $helloextend_enabled       = $this->settings['enable_helloextend'];
        $enable_helloextend_sp     = $this->settings['enable_helloextend_sp'];
        $helloextend_sp_add_sku    = $this->settings['helloextend_sp_add_sku'];
        $env                       = $this->settings['helloextend_environment'];
        $cart_items                = WC()->cart->get_cart();
        $ajax_url                  = admin_url('admin-ajax.php');
        $update_order_review_nonce = wp_create_nonce('update_order_review');

        // Same builder the server quotes with, so the offer shown matches the
        // premium charged.
        $items = json_encode(HelloExtend_Protection_SP_Pricing::build_items(WC()->cart));

        if ($this->settings['enable_helloextend_debug'] == 1) {
            // phpcs:disable WordPress.PHP.DevelopmentFunctions
            HelloExtend_Protection_Logger::helloextend_log_debug('DEBUG : Shipping Protection Cart Item Payload :' . print_r($items, true));
            // phpcs:enable
        }

        if ($enable_helloextend_sp == 1 && $helloextend_enabled == 1) {
            wp_enqueue_script('helloextend_script');
            wp_enqueue_script('helloextend_shipping_integration_script');
            wp_localize_script(
                'helloextend_shipping_integration_script',
                'ExtendShippingIntegration',
                compact('env', 'items', 'helloextend_enabled',  'enable_helloextend_sp', 'helloextend_sp_add_sku', 'ajax_url', 'update_order_review_nonce')
            );
            echo '<tr><td colspan="2"><div id="helloextend-shipping-offer" style="height: 120px;"></div></td></tr>';
        } else {
            // make sure to remove any SP session value
            WC()->session->set('shipping_fee_remove', true);
            WC()->session->set('shipping_fee', false);
            WC()->session->set('shipping_fee_value', null);
            WC()->session->set('shipping_quote_id', null);
        }
    }

    /**
     * Store API add SP to cart.
     *
     * The browser's quote is ignored: its premium and id are shopper-
     * controlled. The server quotes the cart it holds and charges that.
     *
     * @since 1.3
     */
    public function add_sp_to_cart()
    {
        $quote = HelloExtend_Protection_SP_Pricing::enable();

        if (is_wp_error($quote)) {
            HelloExtend_Protection_Logger::helloextend_log_error('SP not added: ' . $quote->get_error_message());
            if (helloextend_sp_add_as_sku()) {
                helloextend_remove_shipping_protection_product_from_cart();
            }
            WC()->cart->calculate_totals();
            if (class_exists('Automattic\\WooCommerce\\StoreApi\\Exceptions\\RouteException')) {
                throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException(
                    'helloextend_sp_unavailable',
                    esc_html__('Shipping protection could not be added. Please try again.', 'helloextend-protection'),
                    HelloExtend_Protection_Plan_Pricing::is_definitive($quote) ? 422 : 503
                );
            }
            return;
        }

        if (helloextend_sp_add_as_sku() && !self::add_sp_product()) {
            HelloExtend_Protection_SP_Pricing::clear();
            HelloExtend_Protection_Logger::helloextend_log_error('Could not add SP to cart due to Cart error');
        }

        WC()->cart->calculate_totals();
    }

    /**
     * Put the shipping protection product in the cart once (SKU mode).
     *
     * Its price is not stored on the product: stamp_sp_lines() prices the
     * line per cart from the verified quote.
     *
     * @return bool Whether the product is in the cart.
     */
    public static function add_sp_product()
    {
        $product_id = helloextend_get_or_create_shipping_protection_product();
        if (!$product_id) {
            HelloExtend_Protection_Logger::helloextend_log_error('Could not create or retrieve shipping protection product');
            return false;
        }

        foreach (WC()->cart->get_cart() as $item) {
            if ((int) $item['product_id'] === (int) $product_id) {
                return true;
            }
        }

        self::$is_adding_sp_product = true;
        try {
            return (bool) WC()->cart->add_to_cart($product_id, 1);
        } finally {
            self::$is_adding_sp_product = false;
        }
    }

    /**
     * Refuse adding the shipping protection product any other way.
     *
     * @param bool $passed     Validation result so far.
     * @param int  $product_id Product being added.
     * @return bool
     */
    public function block_direct_sp_add($passed, $product_id)
    {
        if (!self::$is_adding_sp_product && HelloExtend_Protection_SP_Pricing::is_sp_product($product_id)) {
            wc_add_notice(__('Shipping protection can only be added from the checkout offer.', 'helloextend-protection'), 'error');
            return false;
        }

        return $passed;
    }

    /**
     * Price shipping protection lines (SKU mode) from the verified quote.
     *
     * A line that cannot be priced (protection off, cart not quotable) is
     * removed rather than left at the product's stored price. Quantity is
     * held at one: the premium covers the whole shipment.
     *
     * @param WC_Cart|mixed $cart Cart from the hook.
     * @return void
     */
    public function stamp_sp_lines($cart = null)
    {
        if (!$cart instanceof WC_Cart) {
            $cart = (function_exists('WC') && WC()->cart instanceof WC_Cart) ? WC()->cart : null;
        }
        if (!$cart) {
            return;
        }

        $contents = $cart->get_cart_contents();
        $sp_keys  = array();
        foreach ($contents as $key => $item) {
            if (isset($item['data']) && HelloExtend_Protection_SP_Pricing::is_sp_product($item['data'])) {
                $sp_keys[] = $key;
            }
        }
        if (!$sp_keys) {
            return;
        }

        $premium = HelloExtend_Protection_SP_Pricing::current_premium();
        $changed = false;

        foreach ($sp_keys as $i => $key) {
            if ($premium === null || $i > 0) {
                unset($contents[$key]);
                $changed = true;
                continue;
            }
            if ((int) $contents[$key]['quantity'] !== 1) {
                $contents[$key]['quantity'] = 1;
                $changed = true;
            }
            self::stamp_product($contents[$key]['data'], $premium);
        }

        if ($changed) {
            // set_cart_contents() fires no cart hooks, so this is safe inside
            // a totals calculation.
            $cart->set_cart_contents($contents);
        }
    }

    /**
     * Price the SP line as it is restored from the session.
     *
     * @param array $cart_item Cart item being rebuilt.
     * @param array $values    Session values.
     * @return array
     */
    public function stamp_sp_line_from_session($cart_item, $values)
    {
        if (isset($cart_item['data']) && HelloExtend_Protection_SP_Pricing::is_sp_product($cart_item['data'])) {
            $verified = HelloExtend_Protection_SP_Pricing::verified();
            if ($verified && WC()->session && WC()->session->get('shipping_fee')) {
                self::stamp_product($cart_item['data'], $verified['premium']);
            }
        }

        return $cart_item;
    }

    /**
     * Set a product object's price from a premium in cents.
     *
     * @param WC_Product $product Product on the cart line.
     * @param int        $premium Premium in cents.
     * @return void
     */
    private static function stamp_product($product, $premium)
    {
        $price = round($premium / 100, 2);
        $product->set_regular_price($price);
        $product->set_sale_price('');
        $product->set_price($price);
    }

    /**
     * Re-check shipping protection on cart and checkout validation.
     *
     * On a checkout submission Extend is asked afresh, so a retry that reuses
     * an order still gets a current price. A changed premium is applied and
     * stops the checkout once, so the shopper sees it before paying. On other
     * views Extend is only asked if the cart's items changed since the quote.
     *
     * @return void
     */
    public function revalidate_sp()
    {
        if (!function_exists('WC') || !WC()->session || !WC()->session->get('shipping_fee')) {
            return;
        }

        $before  = HelloExtend_Protection_SP_Pricing::verified();
        $premium = HelloExtend_Protection_SP_Pricing::current_premium(HelloExtend_Protection_Global::is_checkout_submission());

        if ($premium === null) {
            WC()->cart->calculate_totals();
            wc_add_notice(__('Shipping protection is no longer available for your cart and was removed. Please review your order.', 'helloextend-protection'), 'error');
            return;
        }

        if (!$before || $before['premium'] !== $premium) {
            WC()->cart->calculate_totals();
            wc_add_notice(__('The price of shipping protection has changed. Please review your order.', 'helloextend-protection'), 'error');
        }
    }

    /**
     * Check the shipping protection fee as the order is built.
     *
     * @param WC_Order_Item_Fee $item    Order fee item.
     * @param string            $fee_key Fee key.
     * @param object            $fee     Cart fee.
     * @param WC_Order          $order   Order.
     * @return void
     * @throws Exception When the fee is not the verified premium.
     */
    public function verify_sp_fee_item($item, $fee_key, $fee, $order)
    {
        if (!HelloExtend_Protection_SP_Pricing::is_sp_fee($fee)) {
            return;
        }

        $verified = $this->verified_for_order();
        if (!$verified || abs((float) $fee->amount - $verified['premium'] / 100) > 0.005) {
            HelloExtend_Protection_Logger::helloextend_log_error('Order blocked: shipping protection fee does not match the verified quote.');
            HelloExtend_Protection_SP_Pricing::clear();
            throw new Exception(esc_html__('Shipping protection could not be verified. Please review your order.', 'helloextend-protection'));
        }

        $order->update_meta_data('_shipping_protection_quote_id', $verified['quote_id']);
    }

    /**
     * Check the shipping protection line (SKU mode) as the order is built.
     *
     * @param WC_Order_Item_Product $item          Order line item.
     * @param string                $cart_item_key Cart item key.
     * @param array                 $values        Cart item.
     * @param WC_Order              $order         Order.
     * @return void
     * @throws Exception When the line cannot be priced from a verified quote.
     */
    public function verify_sp_line_item($item, $cart_item_key, $values, $order)
    {
        if (!isset($values['data']) || !HelloExtend_Protection_SP_Pricing::is_sp_product($values['data'])) {
            return;
        }

        $verified = $this->verified_for_order();
        if (!$verified) {
            HelloExtend_Protection_Logger::helloextend_log_error('Order blocked: shipping protection line has no verified quote.');
            HelloExtend_Protection_SP_Pricing::clear();
            throw new Exception(esc_html__('Shipping protection could not be verified. Please review your order.', 'helloextend-protection'));
        }

        $amount = round($verified['premium'] / 100, 2);
        $item->set_quantity(1);
        $item->set_subtotal($amount);
        $item->set_total($amount);
        $order->update_meta_data('_shipping_protection_quote_id', $verified['quote_id']);
    }

    /**
     * The verified quote, if shipping protection is on and the quote still
     * prices the current cart.
     *
     * @return array|null
     */
    private function verified_for_order()
    {
        if (!WC()->session || !WC()->session->get('shipping_fee')) {
            return null;
        }

        $verified = HelloExtend_Protection_SP_Pricing::verified();
        if (!$verified || $verified['fingerprint'] !== HelloExtend_Protection_SP_Pricing::fingerprint(HelloExtend_Protection_SP_Pricing::build_items())) {
            return null;
        }

        return $verified;
    }

    /**
     * Store API remove SP
     * 
     * @since 1.3
     */
    public function remove_sp_from_cart()
    {
        WC()->session->set('shipping_fee_remove', true);
        WC()->session->set('shipping_fee', false);
        WC()->session->set('shipping_fee_value', null);
        WC()->session->set('shipping_quote_id', null);

        if (helloextend_sp_add_as_sku()) {
            helloextend_remove_shipping_protection_product_from_cart();
        }
        WC()->cart->calculate_totals();
    }

    /**
     * Set Shipping Protection fee amount
     * 
     * @since 1.3
     */
    public function set_sp_fee()
    {
        $shipping_fee = WC()->session->get('shipping_fee', false);
        $premium = WC()->session->get('shipping_fee_value', null);
        $remove_fee = WC()->session->get('shipping_fee_remove');

        $add_as_sku = helloextend_sp_add_as_sku();

        if ($remove_fee) {
            if (helloextend_sp_add_as_sku()) {
                helloextend_remove_shipping_protection_product_from_cart();
            } else {
                $fees = WC()->cart->get_fees();
                foreach ($fees as $key => $fee) {
                    if ($fee->name == HelloExtend_Protection_Shipping::HELLOEXTEND_SP_LABEL) {
                        unset($fees[$key]);
                    }
                }
                WC()->cart->fees_api()->set_fees($fees);
            }

            WC()->session->set('shipping_fee_remove', false);
        } else if ($shipping_fee == 1) {
            if (!helloextend_sp_add_as_sku()) {
                // The verified premium for this cart, never the session's
                // raw value: it re-quotes if the cart changed since.
                $premium = HelloExtend_Protection_SP_Pricing::current_premium();
                if ($premium !== null) {
                    WC()->cart->add_fee(__('Extend Shipping Protection', 'helloextend-protection'), round($premium / 100, 2));
                }
            }
        }
    }
}
