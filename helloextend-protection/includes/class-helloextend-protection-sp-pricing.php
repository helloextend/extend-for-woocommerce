<?php

/**
 * Extend for WooCommerce server-side shipping protection pricing.
 *
 * Shipping protection is priced by an Extend quote for the items in the cart.
 * The storefront SDK fetches a quote to display the offer, but the browser's
 * copy (its premium and id) is never used: when the shopper opts in, the
 * server asks Extend for a quote for the cart it actually holds and charges
 * that premium. The verified quote lives in the server-side WooCommerce
 * session, alongside a fingerprint of the items it priced, so a cart change
 * gets a new quote before anything is charged.
 *
 * AI-assisted: written with Claude Code.
 *
 * @since      1.4.0
 * @package    HelloExtend_Protection
 * @author     Extend, Inc.
 * @subpackage HelloExtend_Protection/includes
 * @link       https://extend.com
 */

// Prevent direct access to the file
if (! defined('ABSPATH') ) {
    exit;
}

require_once __DIR__ . '/class-helloextend-protection-plan-pricing.php';

class HelloExtend_Protection_SP_Pricing
{
    /**
     * Session key holding the server-verified quote: quote_id, premium (int
     * cents) and fingerprint of the items it priced. Only this class writes it.
     */
    const SESSION_KEY = 'helloextend_sp_verified';

    /**
     * Labels the shipping protection fee has been added under.
     */
    const FEE_LABELS = array('Extend Shipping Protection');

    /**
     * Items to quote, built from the cart exactly as the storefront builds
     * them for the SDK (render() and the block render.php use this too), so
     * the server's quote matches the offer the shopper saw.
     *
     * @param WC_Cart|null $cart Cart, defaults to the current one.
     * @return array
     */
    public static function build_items($cart = null)
    {
        if (!$cart) {
            $cart = (function_exists('WC') && WC()->cart) ? WC()->cart : null;
        }
        if (!$cart) {
            return array();
        }

        $items = array();
        foreach ($cart->get_cart() as $cart_item) {
            $product = isset($cart_item['data']) ? $cart_item['data'] : null;
            if (!$product || $product->is_virtual()) {
                continue;
            }

            $categories = get_the_terms($cart_item['product_id'], 'product_cat');
            $items[]    = array(
                'referenceId'   => $product->get_id(),
                'quantity'      => $cart_item['quantity'],
                'category'      => HelloExtend_Protection_Global::helloextend_get_first_valid_category(is_wp_error($categories) ? [] : (array) $categories),
                'purchasePrice' => (int) floatval($product->get_price() * 100),
                'productName'   => $product->get_name(),
            );
        }

        return $items;
    }

    /**
     * Fingerprint of what a quote priced. A different fingerprint means the
     * cart changed and the stored premium no longer applies.
     *
     * @param array $items Quote items.
     * @return string
     */
    public static function fingerprint($items)
    {
        $settings = HelloExtend_Protection_Global::helloextend_get_settings();
        $currency = function_exists('get_woocommerce_currency') ? get_woocommerce_currency() : '';

        return md5(wp_json_encode(array($settings['store_id'], $currency, $items)));
    }

    /**
     * Ask Extend for a shipping protection quote for the given items.
     *
     * @param array $items Quote items from build_items().
     * @param bool  $fresh Skip the response cache.
     * @return array|WP_Error quote_id, premium (int cents), fingerprint.
     */
    public static function quote($items, $fresh = false)
    {
        if (empty($items)) {
            return new WP_Error('helloextend_plan_not_offered', 'No items need shipping protection.');
        }

        $settings = HelloExtend_Protection_Global::helloextend_get_settings();
        if (empty($settings['store_id'])) {
            return new WP_Error('helloextend_api_unavailable', 'Extend store id is not configured.');
        }

        $body = array(
            'storeId' => $settings['store_id'],
            'items'   => $items,
        );
        if (function_exists('get_woocommerce_currency')) {
            $body['currency'] = get_woocommerce_currency();
        }

        $quote = HelloExtend_Protection_Plan_Pricing::fetch_json($settings['api_host'] . '/shipping-offers/quotes', array(), $fresh, $body);
        if (is_wp_error($quote)) {
            if ($quote->get_error_code() === 'helloextend_not_found') {
                return new WP_Error('helloextend_plan_not_offered', 'Extend has no shipping protection for this cart.');
            }
            return $quote;
        }

        $quote_id = isset($quote['id']) && is_string($quote['id']) ? $quote['id'] : '';
        if (!preg_match('/^[A-Za-z0-9\-]{1,128}$/', $quote_id)) {
            return new WP_Error('helloextend_plan_not_offered', 'Extend returned no usable quote id.');
        }

        // A null or zero premium (with a note such as below_coverage_min or
        // not_eligible) means the cart is not eligible, not that it is free.
        $premium = HelloExtend_Protection_Plan_Pricing::to_valid_cents(isset($quote['premium']) ? $quote['premium'] : null);
        if ($premium === null) {
            return new WP_Error('helloextend_invalid_price', 'Extend returned no valid shipping protection premium.');
        }

        return array(
            'quote_id'    => $quote_id,
            'premium'     => $premium,
            'fingerprint' => self::fingerprint($items),
        );
    }

    /**
     * Opt the shopper in: quote the current cart and store the result.
     *
     * @return array|WP_Error The verified quote.
     */
    public static function enable()
    {
        $quote = self::quote(self::build_items());

        if (is_wp_error($quote)) {
            self::clear();
            return $quote;
        }

        self::store($quote);

        return $quote;
    }

    /**
     * The premium to charge for the current cart, in cents, or null when
     * shipping protection is off or cannot be priced.
     *
     * Reuses the stored quote while the cart is unchanged. When the cart
     * changed, or $fresh is set, Extend is asked again. If Extend rejects the
     * cart, or the cart changed while Extend is unreachable, shipping
     * protection is switched off rather than charged at a stale price.
     *
     * @param bool $fresh Ask Extend again without the cache.
     * @return int|null
     */
    public static function current_premium($fresh = false)
    {
        if (!self::session() || !self::session()->get('shipping_fee')) {
            return null;
        }

        $verified = self::verified();
        $items    = self::build_items();
        $matches  = $verified && $verified['fingerprint'] === self::fingerprint($items);

        if ($matches && !$fresh) {
            return $verified['premium'];
        }

        $quote = self::quote($items, $fresh);

        if (is_wp_error($quote)) {
            if (!HelloExtend_Protection_Plan_Pricing::is_definitive($quote) && $matches) {
                // Extend unreachable but the cart is what it priced: keep it.
                return $verified['premium'];
            }
            self::clear();
            return null;
        }

        self::store($quote);

        return $quote['premium'];
    }

    /**
     * The verified quote from the session, if well formed.
     *
     * @return array|null
     */
    public static function verified()
    {
        $session = self::session();
        $value   = $session ? $session->get(self::SESSION_KEY) : null;

        if (!is_array($value) || empty($value['quote_id']) || empty($value['fingerprint'])) {
            return null;
        }

        $premium = HelloExtend_Protection_Plan_Pricing::to_valid_cents(isset($value['premium']) ? $value['premium'] : null);
        if ($premium === null) {
            return null;
        }

        $value['premium'] = $premium;

        return $value;
    }

    /**
     * Whether a fee is the shipping protection fee.
     *
     * @param object $fee Cart fee.
     * @return bool
     */
    public static function is_sp_fee($fee)
    {
        return is_object($fee) && isset($fee->name) && in_array($fee->name, self::FEE_LABELS, true);
    }

    /**
     * Whether a product is the shipping protection product (SKU mode).
     *
     * @param WC_Product|int|null $product Product or id.
     * @return bool
     */
    public static function is_sp_product($product)
    {
        $id = is_object($product) ? $product->get_id() : (int) $product;

        return $id > 0 && (bool) get_post_meta($id, '_helloextend_shipping_protection_product', true);
    }

    /**
     * Turn shipping protection off in the session.
     *
     * @return void
     */
    public static function clear()
    {
        $session = self::session();
        if (!$session) {
            return;
        }

        $was_on = (bool) $session->get('shipping_fee');

        $session->set(self::SESSION_KEY, null);
        $session->set('shipping_fee', false);
        $session->set('shipping_fee_value', null);
        $session->set('shipping_quote_id', null);
        if ($was_on) {
            $session->set('shipping_fee_remove', true);
        }
    }

    /**
     * Store a verified quote and the legacy session keys other code reads.
     *
     * shipping_fee_value is kept in cents, the unit Extend quotes in.
     *
     * @param array $quote Verified quote.
     * @return void
     */
    private static function store($quote)
    {
        $session = self::session();
        if (!$session) {
            return;
        }

        $session->set(self::SESSION_KEY, $quote);
        $session->set('shipping_fee', true);
        $session->set('shipping_fee_remove', false);
        $session->set('shipping_fee_value', $quote['premium']);
        $session->set('shipping_quote_id', $quote['quote_id']);
    }

    /**
     * The WooCommerce session, when there is one.
     *
     * @return WC_Session|null
     */
    private static function session()
    {
        return (function_exists('WC') && WC()->session) ? WC()->session : null;
    }
}
