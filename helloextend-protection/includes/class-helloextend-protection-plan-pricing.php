<?php

/**
 * Extend for WooCommerce server-side plan pricing.
 *
 * Resolves the price of an Extend protection plan from Extend's own APIs so the
 * storefront never decides what a plan costs. The browser only says which plan
 * (planId), for which product (covered_product_id) and, for post-purchase, which
 * lead (leadToken). Everything that ends up in the cart or the order (price,
 * term, title) comes back from Extend here.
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

class HelloExtend_Protection_Plan_Pricing
{
    /**
     * Cart item key holding the server-resolved plan. Only this plugin writes
     * it, and only after Extend confirmed the plan; cart items live in the
     * server-side WooCommerce session, so the browser cannot set it.
     */
    const VERIFIED_KEY = 'helloextend_verified';

    /**
     * How long a successful Extend response is reused across requests, in
     * seconds. Only used with a persistent object cache (Redis, Memcached):
     * without one, transients are rows in wp_options, and the plugin does not
     * write a database row per shopper or per add-to-cart. Checkout always
     * asks Extend again.
     */
    const CACHE_TTL = 600;

    /**
     * Error codes for answers Extend gave (the plan is not valid). Any other
     * failure means Extend could not be reached and the answer is unknown.
     */
    const DEFINITIVE_ERRORS = array(
        'helloextend_invalid_request',
        'helloextend_plan_not_offered',
        'helloextend_invalid_price',
        'helloextend_offer_plan_mismatch',
        'helloextend_lead_not_live',
        'helloextend_lead_quantity',
    );

    /**
     * Per-request memo of Extend answers, keyed by URL. Each entry is the
     * result (decoded body or WP_Error) and whether it came from Extend in
     * this request, so a fresh check asked twice in one request (checkout
     * validation, then order line creation) calls Extend once.
     *
     * @var array
     */
    private static $memo = array();

    /**
     * Resolve a plan for a covered product from Extend.
     *
     * @param array $request  Untrusted identifiers from the browser: planId,
     *                        covered_product_id, and optionally offerPlanId,
     *                        leadToken. Any price in it is ignored.
     * @param int   $quantity Requested plan quantity.
     * @param bool  $fresh    Skip the response cache and ask Extend again.
     * @return array|WP_Error The verified plan: price (int cents), planId,
     *                        covered_product_id, term, title, offerPlanId,
     *                        leadToken, leadQuantity.
     */
    public static function resolve($request, $quantity = 1, $fresh = false)
    {
        $plan_id     = isset($request['planId']) ? (string) $request['planId'] : '';
        $covered_raw = isset($request['covered_product_id']) ? (string) $request['covered_product_id'] : '';
        $lead_token  = isset($request['leadToken']) ? (string) $request['leadToken'] : '';
        $offer_plan  = isset($request['offerPlanId']) ? (string) $request['offerPlanId'] : '';
        $quantity    = (int) $quantity;

        if (!preg_match('/^[A-Za-z0-9._:\-]{1,128}$/', $plan_id)) {
            return new WP_Error('helloextend_invalid_request', 'Invalid plan id.');
        }

        if (!ctype_digit($covered_raw) || (int) $covered_raw <= 0) {
            return new WP_Error('helloextend_invalid_request', 'Invalid covered product id.');
        }

        if ($quantity < 1) {
            return new WP_Error('helloextend_invalid_request', 'Invalid quantity.');
        }

        if ($lead_token !== '' && !preg_match('/^[A-Za-z0-9\-]{1,64}$/', $lead_token)) {
            return new WP_Error('helloextend_invalid_request', 'Invalid lead token.');
        }

        if ($offer_plan !== '' && !preg_match('/^ERN:OFP:[A-Za-z0-9\-]{1,64}$/', $offer_plan)) {
            return new WP_Error('helloextend_invalid_request', 'Invalid offer plan id.');
        }

        $covered_id = (int) $covered_raw;
        $covered    = wc_get_product($covered_id);
        $warranty   = helloextend_product_protection_id();

        if (!$covered || ($warranty && $covered_id === (int) $warranty)) {
            return new WP_Error('helloextend_invalid_request', 'Covered product not found.');
        }

        $settings = HelloExtend_Protection_Global::helloextend_get_settings();
        if (empty($settings['store_id'])) {
            return new WP_Error('helloextend_api_unavailable', 'Extend store id is not configured.');
        }

        $lead_quantity = null;

        if ($lead_token !== '') {
            $offer = self::not_found_as_not_offered(self::fetch_lead_offer($settings, $lead_token, $fresh));
            if (is_wp_error($offer)) {
                return $offer;
            }

            $lead = isset($offer['lead']) && is_array($offer['lead']) ? $offer['lead'] : array();

            // The lead must be for this product, still live, and have units left.
            if (!isset($lead['referenceId']) || (string) $lead['referenceId'] !== (string) $covered_id) {
                return new WP_Error('helloextend_plan_not_offered', 'Lead does not belong to the covered product.');
            }

            if (isset($lead['status']) && $lead['status'] !== 'live') {
                return new WP_Error('helloextend_lead_not_live', 'Lead is no longer eligible.');
            }

            if (isset($lead['quantity']) && is_numeric($lead['quantity'])) {
                $consumed      = isset($lead['quantityConsumed']) && is_numeric($lead['quantityConsumed']) ? (int) $lead['quantityConsumed'] : 0;
                $lead_quantity = max(0, (int) $lead['quantity'] - $consumed);
                if ($quantity > $lead_quantity) {
                    return new WP_Error('helloextend_lead_quantity', 'Quantity exceeds what the lead allows.');
                }
            }
        } else {
            $offer = self::not_found_as_not_offered(self::fetch_product_offer($settings, $covered, $fresh));
            if (is_wp_error($offer)) {
                return $offer;
            }
        }

        $plan = self::find_plan($offer, $plan_id);
        if (!$plan) {
            return new WP_Error('helloextend_plan_not_offered', 'Plan is not offered for the covered product.');
        }

        $price = self::to_valid_cents(isset($plan['price']) ? $plan['price'] : null);
        if ($price === null) {
            return new WP_Error('helloextend_invalid_price', 'Extend returned an invalid plan price.');
        }

        $verified_offer_plan = self::verify_offer_plan_id($settings, $offer_plan, $covered_id, $plan_id, $plan);
        if (is_wp_error($verified_offer_plan)) {
            return $verified_offer_plan;
        }

        $term = isset($plan['contract']['termLength']) && is_numeric($plan['contract']['termLength'])
            ? (int) $plan['contract']['termLength'] : null;

        return array(
            'planId'             => $plan_id,
            'covered_product_id' => (string) $covered_id,
            'price'              => $price,
            'term'               => $term,
            'title'              => isset($plan['title']) ? sanitize_text_field((string) $plan['title']) : '',
            'offerPlanId'        => $verified_offer_plan,
            'leadToken'          => $lead_token !== '' ? $lead_token : null,
            'leadQuantity'       => $lead_quantity,
        );
    }

    /**
     * Whether an error means the plan is definitely invalid (as opposed to
     * Extend being unreachable).
     *
     * @param WP_Error $error The error from resolve().
     * @return bool
     */
    public static function is_definitive($error)
    {
        return is_wp_error($error) && in_array($error->get_error_code(), self::DEFINITIVE_ERRORS, true);
    }

    /**
     * Identifiers to re-check a cart line with, taken from its verified record.
     *
     * The offerPlanId is left out: it was checked when the plan was added and
     * does not affect the price.
     *
     * @param array $cart_item A WooCommerce cart item.
     * @return array
     */
    public static function recheck_request($cart_item)
    {
        $verified = isset($cart_item[self::VERIFIED_KEY]) && is_array($cart_item[self::VERIFIED_KEY]) ? $cart_item[self::VERIFIED_KEY] : array();

        return array(
            'planId'             => isset($verified['planId']) ? $verified['planId'] : '',
            'covered_product_id' => isset($verified['covered_product_id']) ? $verified['covered_product_id'] : '',
            'leadToken'          => isset($verified['leadToken']) ? (string) $verified['leadToken'] : '',
        );
    }

    /**
     * Validate a cart item's verified plan record and return its price.
     *
     * Checks the record the plugin stored at add-to-cart time (never the
     * browser-supplied extendData) and that it still matches the line.
     *
     * @param array $cart_item A WooCommerce cart item.
     * @return int|null Price in cents, or null when the line is not verified.
     */
    public static function get_verified_price($cart_item)
    {
        if (empty($cart_item[self::VERIFIED_KEY]) || !is_array($cart_item[self::VERIFIED_KEY])) {
            return null;
        }

        $verified = $cart_item[self::VERIFIED_KEY];
        $data     = isset($cart_item['extendData']) && is_array($cart_item['extendData']) ? $cart_item['extendData'] : array();

        // extendData must describe the same plan and product that was verified.
        if (!isset($verified['planId'], $verified['covered_product_id'], $data['planId'], $data['covered_product_id'])
            || (string) $verified['planId'] !== (string) $data['planId']
            || (string) $verified['covered_product_id'] !== (string) $data['covered_product_id']
        ) {
            return null;
        }

        return self::to_valid_cents(isset($verified['price']) ? $verified['price'] : null);
    }

    /**
     * Accept only a positive whole number of cents.
     *
     * @param mixed $value Candidate price.
     * @return int|null
     */
    public static function to_valid_cents($value)
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        // JSON numbers like 2999.0 decode as floats; accept only whole values.
        if (is_float($value) && is_finite($value) && floor($value) === $value && $value > 0 && $value < PHP_INT_MAX) {
            return (int) $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            // Casting an over-range digit string clamps it to PHP_INT_MAX,
            // which would turn garbage into a "valid" price. Compare first.
            $digits = ltrim($value, '0');
            $max    = (string) PHP_INT_MAX;
            if ($digits === '' || strlen($digits) > strlen($max)
                || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)
            ) {
                return null;
            }
            return (int) $digits;
        }

        return null;
    }

    /**
     * A missing product or lead means there is no such plan to sell.
     *
     * @param array|WP_Error $result Fetch result.
     * @return array|WP_Error
     */
    private static function not_found_as_not_offered($result)
    {
        if (is_wp_error($result) && $result->get_error_code() === 'helloextend_not_found') {
            return new WP_Error('helloextend_plan_not_offered', 'Extend has no offer for this product or lead.');
        }

        return $result;
    }

    /**
     * Get offers for a product the way the storefront SDK does: by reference
     * id, with the store's own price and category for the product.
     *
     * @param array      $settings Plugin settings.
     * @param WC_Product $product  Covered product.
     * @param bool       $fresh    Skip the cache.
     * @return array|WP_Error Decoded offer.
     */
    private static function fetch_product_offer($settings, $product, $fresh)
    {
        $parent_id = $product->get_type() === 'variation' ? $product->get_parent_id() : $product->get_id();
        $category  = HelloExtend_Protection_Global::helloextend_get_first_valid_category(get_the_terms($parent_id, 'product_cat'));

        $url = add_query_arg(
            array(
                'storeId'   => rawurlencode($settings['store_id']),
                'productId' => rawurlencode((string) $product->get_id()),
                'price'     => (int) round((float) $product->get_price() * 100),
                'category'  => rawurlencode($category),
            ),
            $settings['api_host'] . '/offers'
        );

        return self::get_json($url, array(), $fresh);
    }

    /**
     * Get the offer for a post-purchase lead.
     *
     * @param array  $settings   Plugin settings.
     * @param string $lead_token Lead token (already format-checked).
     * @param bool   $fresh      Skip the cache.
     * @return array|WP_Error Decoded lead offer.
     */
    private static function fetch_lead_offer($settings, $lead_token, $fresh)
    {
        $url   = $settings['api_host'] . '/leads/' . rawurlencode($lead_token) . '/offers';
        $token = HelloExtend_Protection_Global::helloextend_get_token();

        return self::get_json($url, $token ? array('X-Extend-Access-Token' => $token) : array(), $fresh);
    }

    /**
     * Check a browser-supplied offerPlanId against Extend's offer plan record.
     *
     * offerPlanIds are minted per offers call, so a fresh offers call cannot
     * confirm one; the offer record can. Reading records needs the
     * offers:records:view scope, which not every merchant API client has.
     * When the record is for another product or plan, the add is rejected.
     * When the record cannot be found or read, the browser's id is dropped and
     * the id from the server's own offer is used instead, so an unverified id
     * never reaches the cart.
     *
     * @param array  $settings   Plugin settings.
     * @param string $offer_plan Browser-supplied offerPlanId, may be empty.
     * @param int    $covered_id Covered product id.
     * @param string $plan_id    Plan id.
     * @param array  $plan       Plan from the server's offer.
     * @return string|null|WP_Error The offerPlanId to store.
     */
    private static function verify_offer_plan_id($settings, $offer_plan, $covered_id, $plan_id, $plan)
    {
        $server_offer_plan = isset($plan['offerPlanId']) && is_string($plan['offerPlanId']) ? $plan['offerPlanId'] : null;

        if ($offer_plan === '') {
            return $server_offer_plan;
        }

        $token = HelloExtend_Protection_Global::helloextend_get_token();
        if (!$token) {
            return $server_offer_plan;
        }

        $url = add_query_arg(
            array(
                'recordType' => 'offerplanrecord',
                'storeId'    => rawurlencode($settings['store_id']),
            ),
            $settings['api_host'] . '/offers/records/' . rawurlencode($offer_plan)
        );

        $record = self::get_json($url, array('X-Extend-Access-Token' => $token), false);

        if (is_wp_error($record)) {
            // Unknown, unauthorized or unreachable: the browser's id is not
            // stored. It never affects the price, so the add goes ahead with
            // the id from the server's own offer.
            return $server_offer_plan;
        }

        $product_ids = array();
        $plan_ids    = array();
        self::collect_record_ids($record, $product_ids, $plan_ids);

        if ($product_ids && !in_array((string) $covered_id, $product_ids, true)) {
            return new WP_Error('helloextend_offer_plan_mismatch', 'Offer plan id belongs to another product.');
        }

        if ($plan_ids && !in_array($plan_id, $plan_ids, true)) {
            return new WP_Error('helloextend_offer_plan_mismatch', 'Offer plan id belongs to another plan.');
        }

        return $offer_plan;
    }

    /**
     * Gather product and plan ids from an offer record of any shape.
     *
     * @param mixed $node        Record or part of it.
     * @param array $product_ids Collected product ids.
     * @param array $plan_ids    Collected plan ids.
     * @param int   $depth       Recursion guard.
     * @return void
     */
    private static function collect_record_ids($node, &$product_ids, &$plan_ids, $depth = 0)
    {
        if (!is_array($node) || $depth > 6) {
            return;
        }

        foreach ($node as $key => $value) {
            if (is_string($key) && in_array($key, array('productId', 'referenceId'), true) && is_scalar($value)) {
                $product_ids[] = (string) $value;
            } elseif ($key === 'planId' && is_scalar($value)) {
                $plan_ids[] = (string) $value;
            } elseif (is_string($key) && in_array($key, array('plans', 'modifiedPlans', 'plan'), true)) {
                self::collect_plan_ids($value, $plan_ids);
                self::collect_record_ids($value, $product_ids, $plan_ids, $depth + 1);
            } elseif (is_array($value)) {
                self::collect_record_ids($value, $product_ids, $plan_ids, $depth + 1);
            }
        }
    }

    /**
     * Gather plan "id" values under a plans node.
     *
     * @param mixed $node     Plans node.
     * @param array $plan_ids Collected plan ids.
     * @return void
     */
    private static function collect_plan_ids($node, &$plan_ids)
    {
        if (!is_array($node)) {
            return;
        }

        if (isset($node['id']) && is_scalar($node['id'])) {
            $plan_ids[] = (string) $node['id'];
        }

        foreach ($node as $value) {
            if (is_array($value)) {
                self::collect_plan_ids($value, $plan_ids);
            }
        }
    }

    /**
     * Find a plan by id in an offer's plans, across every coverage type.
     *
     * @param array  $offer   Decoded offer.
     * @param string $plan_id Plan id.
     * @return array|null
     */
    private static function find_plan($offer, $plan_id)
    {
        if (empty($offer['plans']) || !is_array($offer['plans'])) {
            return null;
        }

        foreach ($offer['plans'] as $coverage => $plans) {
            if ($coverage === 'recommended' || !is_array($plans)) {
                continue;
            }
            foreach ($plans as $plan) {
                if (is_array($plan) && isset($plan['id']) && (string) $plan['id'] === $plan_id) {
                    return $plan;
                }
            }
        }

        return null;
    }

    /**
     * GET a JSON document from Extend, with a short cache for successes.
     *
     * A definite "no" from Extend (400 or 404) evicts any cached "yes" for the
     * same URL, so a plan Extend just withdrew cannot be approved again from
     * the cache. A timeout or 5xx leaves the cache alone: it says nothing about
     * whether the offer still stands.
     *
     * @param string $url     Request URL.
     * @param array  $headers Extra headers.
     * @param bool   $fresh   Skip the transient cache; reuse only an answer
     *                        Extend gave earlier in this same request.
     * @return array|WP_Error
     */
    private static function get_json($url, $headers, $fresh)
    {
        return self::fetch_json($url, $headers, $fresh);
    }

    /**
     * GET, or POST when a body is given, a JSON document from Extend through
     * the same cache rules as get_json().
     *
     * Two cache layers:
     * - an in-memory memo for the current request, always on;
     * - a transient across requests, only with a persistent object cache, so
     *   no Extend response is ever written to wp_options.
     *
     * The shopper's IP is sent as X-Extend-Client-IP (see shopper_ip()), so
     * Extend applies the shopper's location and A/B group, not the store
     * server's. Answers can differ by IP, so the cross-request key includes a
     * hash of it.
     *
     * @param string     $url     Request URL.
     * @param array      $headers Extra headers.
     * @param bool       $fresh   Skip the cross-request cache.
     * @param array|null $body    JSON body for a POST.
     * @return array|WP_Error
     */
    public static function fetch_json($url, $headers, $fresh, $body = null)
    {
        $ip = self::shopper_ip();
        if ($ip !== null) {
            $headers['X-Extend-Client-IP'] = $ip;
        }

        $memo_key  = $body === null ? $url : $url . '|' . wp_json_encode($body);
        $cache_key = 'helloextend_offer_' . md5($memo_key . '|' . (string) $ip);
        $use_cache = function_exists('wp_using_ext_object_cache') && wp_using_ext_object_cache();

        if (isset(self::$memo[$memo_key]) && (!$fresh || self::$memo[$memo_key]['fresh'])) {
            return self::$memo[$memo_key]['result'];
        }

        if (!$fresh && $use_cache) {
            $cached = get_transient($cache_key);
            if (is_array($cached)) {
                self::$memo[$memo_key] = array('result' => $cached, 'fresh' => false);
                return $cached;
            }
        }

        $result = self::request_json($url, $headers, $body);

        if ($use_cache) {
            if (is_array($result)) {
                // Extend echoes the client IP on quotes; don't keep it.
                $stored = $result;
                unset($stored['requestSource']);
                set_transient($cache_key, $stored, self::CACHE_TTL);
            } elseif (in_array($result->get_error_code(), array('helloextend_not_found', 'helloextend_plan_not_offered'), true)) {
                delete_transient($cache_key);
            }
        }

        self::$memo[$memo_key] = array('result' => $result, 'fresh' => true);

        return $result;
    }

    /**
     * The shopper's public IP address, or null when there isn't a usable one.
     *
     * Uses REMOTE_ADDR, the address the connection actually came from. The
     * X-Real-IP / X-Forwarded-For headers are set by the client unless a proxy
     * in front of the site replaces them, so a shopper could pick their
     * location (and with it their offers or A/B group). Sites behind a trusted
     * proxy or CDN can opt in to WooCommerce's header-aware lookup with the
     * helloextend_trust_proxy_ip_headers filter.
     *
     * Private, loopback and reserved addresses (local and staging setups) are
     * not sent, so Extend falls back to its default location.
     *
     * @return string|null
     */
    public static function shopper_ip()
    {
        $trust_proxy = function_exists('apply_filters') ? apply_filters('helloextend_trust_proxy_ip_headers', false) : false;

        if ($trust_proxy && class_exists('WC_Geolocation')) {
            $ip = WC_Geolocation::get_ip_address();
        } else {
            $ip = isset($_SERVER['REMOTE_ADDR']) ? trim(sanitize_text_field(wp_unslash($_SERVER['REMOTE_ADDR']))) : '';
        }

        // FILTER_FLAG_GLOBAL_RANGE (PHP 8.2+) also excludes documentation and
        // other non-global ranges; PHP 7.4-8.1 fall back to private/reserved.
        $flags = defined('FILTER_FLAG_GLOBAL_RANGE') ? FILTER_FLAG_GLOBAL_RANGE : (FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
        $valid = filter_var($ip, FILTER_VALIDATE_IP, $flags);

        return $valid === false ? null : $valid;
    }

    /**
     * Perform the GET and classify the answer.
     *
     * @param string     $url     Request URL.
     * @param array      $headers Extra headers.
     * @param array|null $body    JSON body; when given the request is a POST.
     * @return array|WP_Error
     */
    private static function request_json($url, $headers, $body = null)
    {
        $args = array(
            'headers' => array_merge(
                array(
                    'Content-Type' => 'application/json',
                    'Accept'       => 'application/json; version=latest',
                ),
                $headers
            ),
            'timeout' => 10,
        );

        if ($body === null) {
            $response = wp_remote_get($url, $args);
        } else {
            $args['body'] = wp_json_encode($body);
            $response     = wp_remote_post($url, $args);
        }

        if (is_wp_error($response)) {
            HelloExtend_Protection_Logger::helloextend_log_error('Plan pricing: Extend request failed: ' . $response->get_error_message());
            return new WP_Error('helloextend_api_unavailable', 'Extend could not be reached.');
        }

        $code = (int) wp_remote_retrieve_response_code($response);

        if ($code === 404) {
            return new WP_Error('helloextend_not_found', 'Extend has no such record.');
        }

        if ($code === 400) {
            return new WP_Error('helloextend_plan_not_offered', 'Extend rejected the offer request.');
        }

        if ($code < 200 || $code >= 300) {
            HelloExtend_Protection_Logger::helloextend_log_error('Plan pricing: Extend responded with status ' . $code);
            return new WP_Error('helloextend_api_unavailable', 'Extend responded with status ' . $code . '.');
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($body)) {
            return new WP_Error('helloextend_api_unavailable', 'Extend returned an unreadable response.');
        }

        return $body;
    }
}
