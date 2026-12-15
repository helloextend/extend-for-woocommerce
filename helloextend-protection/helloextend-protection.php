<?php

/**
 * The plugin bootstrap file
 *
 * This file is read by WordPress to generate the plugin information in the plugin
 * admin area. This file also includes all of the dependencies used by the plugin,
 * registers the activation and deactivation functions, and defines a function
 * that starts the plugin.
 *
 * @link    http://extend.com
 * @since   1.0.0
 * @package HelloExtend_Protection
 *
 * @wordpress-plugin
 * Plugin Name:       Extend Protection For WooCommerce
 * Plugin URI:        https://docs.extend.com/docs/extend-protection-plugin-for-woocommerce
 * Description:       Extend Protection for Woocommerce. Allows WooCommerce merchants to offer product and shipping protection to their customers.
 * Version:           1.3.3
 * Author:            Extend, Inc.
 * Author URI:        https://extend.com/
 * License:           GPL-2.0+
 * License URI:       http://www.gnu.org/licenses/gpl-2.0.txt
 * Text Domain:       helloextend-protection
 * Domain Path:       /languages
 */


// If this file is accessed directly, exit.
if (!defined('ABSPATH')) {
    exit;
}


// If this file is called directly, abort.
if (!defined('WPINC')) {
    die;
}



/**
 * Currently plugin version.
 * Start at version 1.0.0 and use SemVer - https://semver.org
 * Rename this for your plugin and update it as you release new versions.
 */
define('HELLOEXTEND_PROTECTION_VERSION', '1.3.3');
define('HELLOEXTEND_PRODUCT_PROTECTION_SKU', 'helloextend-product-protection');
define('HELLOEXTEND_SHIPPING_PROTECTION_SKU', 'helloextend-shipping-protection');

/*
 * Option used to cache the resolved Extend Product Protection product ID.
 * Resolving the ID from the SKU is an unindexed scan of wp_postmeta.meta_value;
 * caching it in an autoloaded option turns the repeated lookups made throughout
 * the plugin into an in-memory read. See helloextend_product_protection_id().
 */
define('HELLOEXTEND_PRODUCT_PROTECTION_ID_OPTION', 'helloextend_product_protection_id');


define( 'HELLOEXTEND_PLUGIN_FILE', __FILE__ );
define( 'HELLOEXTEND_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'HELLOEXTEND_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * The code that runs during plugin activation.
 * This action is documented in includes/class-helloextend-protection-activator.php
 */
function helloextend_activate()
{
	// The activator logs via HelloExtend_Protection_Logger, which in turn resolves
	// settings through HelloExtend_Protection_Global. These classes are normally
	// loaded as dependencies of helloextend_run(), which now runs on plugins_loaded
	// and has already fired by the time activate_plugin() calls this hook — so load
	// the activation dependencies explicitly here rather than relying on bootstrap.
	include_once HELLOEXTEND_PLUGIN_DIR . 'includes/class-helloextend-global.php';
	include_once HELLOEXTEND_PLUGIN_DIR . 'includes/class-helloextend-protection-logger.php';
	include_once HELLOEXTEND_PLUGIN_DIR . 'includes/class-helloextend-protection-activator.php';
    HelloExtend_Protection_Activator::activate();
}

/**
 * The code that runs during plugin deactivation.
 * This action is documented in includes/class-helloextend-protection-deactivator.php
 */
function helloextend_deactivate()
{
    include_once HELLOEXTEND_PLUGIN_DIR . 'includes/class-helloextend-protection-deactivator.php';
    HelloExtend_Protection_Deactivator::deactivate();
}

register_activation_hook(__FILE__, 'helloextend_activate');
register_deactivation_hook(__FILE__, 'helloextend_deactivate');

/**
 * Run one-time data migrations after the plugin is updated.
 *
 * Plugin updates from the WordPress marketplace replace the plugin files but do
 * NOT run the activation hook and never delete existing rows in wp_options. So
 * when a setting is moved or renamed between versions, the old value still lives
 * in the database under its previous key — the new code just stops reading it,
 * which looks like the setting was wiped. This routine copies those values into
 * their new location once per version bump.
 *
 * Gated by the stored `helloextend_db_version` option so it only does work after
 * an update. Every migration below must be idempotent (safe to run twice).
 *
 * @since 1.2.4
 */
function helloextend_maybe_upgrade()
{
    $stored_version = get_option('helloextend_db_version', '0');

    // Already migrated for this code version — nothing to do.
    if (version_compare($stored_version, HELLOEXTEND_PROTECTION_VERSION, '>=')) {
        return;
    }

    /*
     * Migration: `enable_helloextend` moved from the Product Protection settings
     * group into the General settings group. Copy it forward only if the new
     * location has not been set yet, so we never clobber a newer admin choice.
     */
    $general_settings = (array) get_option('helloextend_protection_for_woocommerce_general_settings', array());
    $pp_settings      = (array) get_option('helloextend_protection_for_woocommerce_product_protection_settings', array());

    if (!array_key_exists('enable_helloextend', $general_settings)
        && array_key_exists('enable_helloextend', $pp_settings)
    ) {
        $general_settings['enable_helloextend'] = $pp_settings['enable_helloextend'];
        update_option('helloextend_protection_for_woocommerce_general_settings', $general_settings);
        // Old key is left in place intentionally (non-destructive) — the new code
        // ignores it, and keeping it allows a safe rollback to a prior version.
    }

    /*
     * Prime the product-protection ID cache after an update. Plugin updates replace
     * files without running the activation hook, so existing installs would not have
     * the cache option populated until the getter's cold path fired on a live request.
     * Resolving it here means that first post-update request already hits the fast
     * path. Safe to call this early on plugins_loaded: the getter uses $wpdb only. If
     * the product doesn't exist yet this is a harmless no-op — the activation/init
     * creation routines populate the cache when they create it.
     */
    helloextend_product_protection_id();

    /*
     * Migration (1.3.3): encrypt client secrets saved as plaintext by earlier
     * versions, each with a key derived from its own environment's Store ID.
     * encrypt() skips values that are already encrypted, so this is idempotent.
     * Cached tokens are simply dropped; the next API call fetches a new one and
     * stores it encrypted.
     */
    include_once HELLOEXTEND_PLUGIN_DIR . 'includes/class-helloextend-protection-crypto.php';
    $general_settings = (array) get_option('helloextend_protection_for_woocommerce_general_settings', array());
    $secrets_changed  = false;

    foreach (array('live', 'sandbox') as $env) {
        $secret_key = 'helloextend_' . $env . '_client_secret';
        if (empty($general_settings[$secret_key]) || HelloExtend_Protection_Crypto::is_encrypted($general_settings[$secret_key])) {
            continue;
        }
        $store_id = isset($general_settings['helloextend_' . $env . '_store_id']) ? $general_settings['helloextend_' . $env . '_store_id'] : '';
        $general_settings[$secret_key] = HelloExtend_Protection_Crypto::encrypt($general_settings[$secret_key], $store_id);
        $secrets_changed               = true;
    }

    if ($secrets_changed) {
        update_option('helloextend_protection_for_woocommerce_general_settings', $general_settings);
    }

    foreach (array('live', 'sandbox') as $env) {
        if (! HelloExtend_Protection_Crypto::is_encrypted(get_option('helloextend_' . $env . '_token', ''))) {
            delete_option('helloextend_' . $env . '_token');
            delete_option('helloextend_' . $env . '_token_date');
        }
    }

    // Record that migrations through the current code version have run.
    update_option('helloextend_db_version', HELLOEXTEND_PROTECTION_VERSION);
}

/* Actions */

/* run data migrations after a plugin update */
add_action('plugins_loaded', 'helloextend_maybe_upgrade');

/* extend logger */
add_action('plugins_loaded', 'helloextend_logger_constants');
add_action('plugins_loaded', 'helloextend_logger_includes');

/* item create */
add_action('init', 'helloextend_product_protection_create');

/* shipping protection fee management */
add_action('wp_ajax_add_shipping_protection_fee', 'helloextend_add_shipping_protection_fee');
add_action('wp_ajax_nopriv_add_shipping_protection_fee', 'helloextend_add_shipping_protection_fee');
add_action('wp_ajax_remove_shipping_protection_fee', 'helloextend_remove_shipping_protection_fee');
add_action('wp_ajax_nopriv_remove_shipping_protection_fee', 'helloextend_remove_shipping_protection_fee');
add_action('woocommerce_cart_calculate_fees', 'helloextend_set_shipping_fee');
/* drop shipping protection when the shopper navigates away from checkout */
add_action('template_redirect', 'helloextend_clear_shipping_protection_off_checkout');
add_action('woocommerce_checkout_order_processed', 'helloextend_save_shipping_protection_quote_id', 5, 2);
add_filter('wc_gateway_affirm_initiate_checkout_data', 'helloextend_fix_affirm_fee_unit_price');

// Hook into WooCommerce order details display on admin screen
add_action('woocommerce_after_order_itemmeta', 'helloextend_add_protection_contract', 10, 2);

// Hook into new category page
add_action('product_cat_add_form_fields', 'helloextend_add_ignore_product_category_field', 10);
// Hook into edit category page
add_action('product_cat_edit_form_fields', 'helloextend_edit_ignore_product_category_field', 10);

// Save when category is saved
add_action('created_term', 'helloextend_save_category', 10, 1);
add_action('edited_term', 'helloextend_save_category', 10, 1);

//add email paragraph for SP
add_action('woocommerce_email_before_order_table', 'helloextend_add_protection_message_to_email', 10, 4);

// Add text to the order received (thank you) page
add_action('woocommerce_thankyou', 'helloextend_add_protection_message_to_thankyou_page', 20);

/* end add_action */


/**
 * The core plugin class that is used to define internationalization,
 * admin-specific hooks, and public-facing site hooks.
 */
require HELLOEXTEND_PLUGIN_DIR . 'includes/class-helloextend-protection.php';

/**
 * Begins execution of the plugin.
 *
 * Since everything within the plugin is registered via hooks,
 * then kicking off the plugin from this point in the file does
 * not affect the page life cycle.
 *
 * @since 1.0.0
 */
function helloextend_run()
{
    $plugin = new HelloExtend_Protection();
    $plugin->run();
}

function helloextend_render_settings_page()
{
    if (!helloextend_is_woocommerce_activated()) {
        $allowedtags = array(
	        'a' => array(
		        'href' => true,
		        'target' => true
            )
        );

        HelloExtend_Protection_Logger::helloextend_log_error('Extend Protection requires the WooCommerce plugin to be installed and active');
	    /* translators: woocommerce download link. */
        echo '<div class="error"><p><strong>' . wp_kses(sprintf('Extend Protection requires the WooCommerce plugin to be installed and active. You can download %s here.' , '<a href="https://wordpress.org/plugins/woocommerce/" target="_blank">WooCommerce</a>'), $allowedtags) . '</strong></p></div>';
    }

    echo '<div style="padding-top:30px">';
    echo ' <img src="' . esc_url(HELLOEXTEND_PLUGIN_URL . '/images/Extend_logo_slogan.svg') . '" alt="Extend Logo with Slogan" style="width: 170px;">
			<p>Extend generates new revenue for your store, increases overall purchase conversions, and provides customers with streamlined product protection and peace of mind. <a href="https://extend.com/merchants">Learn more</a><br/>
            <a href="https://merchants.extend.com" class="button button-primary action action-extend-external" target="_blank">Set up my Extend account</a> or <a href="https://merchants.extend.com" class="helloextend-account-link" target="_blank"> I already have an Extend account, I\'m ready to edit my settings</a> </p>';
    echo '</div>';

    settings_errors(); ?>
	<!-- begin tabs -->

	<div class="wrap">
		<h2>Extend Protection Settings</h2>
		<h2 class="nav-tab-wrapper">
			<a href="?page=helloextend-protection-settings&tab=general" class="nav-tab <?php echo (empty($_GET['tab']) || sanitize_text_field(wp_unslash($_GET['tab'])) === 'general') ? 'nav-tab-active' : ''; ?>">General Settings</a>
			<a href="?page=helloextend-protection-settings&tab=product_protection" class="nav-tab <?php echo (isset($_GET['tab']) && sanitize_text_field(wp_unslash($_GET['tab'])) === 'product_protection') ? 'nav-tab-active' : ''; ?>">Product Protection</a>
			<a href="?page=helloextend-protection-settings&tab=shipping_protection" class="nav-tab <?php echo (isset($_GET['tab']) && sanitize_text_field(wp_unslash($_GET['tab'])) === 'shipping_protection') ? 'nav-tab-active' : ''; ?>">Shipping Protection</a>
		</h2>
		<div class="tab-content">
            <?php
            $current_tab = isset($_GET['tab']) ? sanitize_text_field(wp_unslash($_GET['tab'])): 'general';

            switch ($current_tab) {
                case 'product_protection':
                    include_once 'tabs/product-protection.php';
                    break;
                case 'shipping_protection':
                    include_once 'tabs/shipping-protection.php';
                    break;

                default:
                    include_once 'tabs/general-settings.php';
            }
            ?>
		</div>
	</div>

	<!-- end tabs -->
    <?php

}

function helloextend_render_about_page()
{
}

function helloextend_render_documentation_page()
{
    echo '<h2>Extend Purchase Protection Documentation</h2>';
    echo '<br/>';
    echo '<h3>Product Protection</h3>';

    wp_enqueue_script('jquery-ui-accordion');

    echo '
    <div class="accordion">
        <div>
            <h3><a href="#" id="offer_placement">1 - Understanding Offer Placement on PDP</a></h3>
            <div>
               <img src="' . esc_url(HELLOEXTEND_PLUGIN_URL . '/images/woocommerce_hooks.jpg') . '" >
            </div>
        </div>
        <div>
            <h3><a href="#" id="shopper_location_proxy">2 - Shopper Location Behind a Proxy or CDN</a></h3>
            <div>
                <p>Extend uses the shopper\'s IP address to show the offers and prices for their location. The plugin sends Extend the address the connection came from, because forwarded-IP headers such as <code>X-Forwarded-For</code> can be set by anyone unless a proxy in front of your site replaces them.</p>
                <p>If your site is behind a proxy or CDN, every connection comes from the proxy, so Extend sees the proxy\'s location instead of the shopper\'s.</p>
                <p>If your proxy or CDN puts the shopper\'s IP in <code>X-Real-IP</code> or <code>X-Forwarded-For</code> and removes any value the visitor sent, add this to a small plugin or your theme\'s <code>functions.php</code>:</p>
                <pre><code>' . esc_html("add_filter( 'helloextend_trust_proxy_ip_headers', '__return_true' );") . '</code></pre>
                <p><strong>Only enable it when those headers come from your own proxy.</strong> Otherwise a shopper could choose which location\'s offers they get.</p>
            </div>
        </div>
    </div>';
}

function helloextend_protection_style()
{
    // Register stylesheets
    $css_path = HELLOEXTEND_PLUGIN_DIR . 'css/helloextend.css';
	$lastmodtime= file_exists($css_path) ? filemtime($css_path) : HELLOEXTEND_PROTECTION_VERSION;
    wp_register_style('helloextend_protection_style',  HELLOEXTEND_PLUGIN_URL.'css/helloextend.css', array(), $lastmodtime);
    wp_enqueue_style('helloextend_protection_style');
}

/**
 * Check if WooCommerce is activated
 */
if (!function_exists('helloextend_is_woocommerce_activated')) {

    function helloextend_is_woocommerce_activated()
    {
        if (class_exists('woocommerce')) {
            return true;
        } else {
            return false;
        }
    }
}

/* links on the plugin definition */
if (!function_exists('helloextend_protection_links')) {

    function helloextend_protection_links($links, $file)
    {
        if (strpos($file, basename(__FILE__))) {
            $links[] = '<a href="https://www.extend.com/get-help" class="helloextend_support" title="Get Help"></a>';
            $links[] = '<a href="https://www.linkedin.com/company/helloextend" class="helloextend_linkedin" title="Follow us on LinkedIn"></a>';
        }
        return $links;
    }
}
add_filter('plugin_row_meta', 'helloextend_protection_links', 10, 2);


/*extend_logger */

if (!function_exists('helloextend_write_log')) {

    function helloextend_write_log($log)
    {
	    // phpcs:disable WordPress.PHP.DevelopmentFunctions
	    if (is_array($log) || is_object($log)) {
	        error_log(print_r($log, true));
        } else {
            error_log($log);
        }
	    // phpcs:enable
    }
}


function helloextend_product_protection_create()
{
    if (isset($_POST['helloextend-product-protection-create'])) {

        // delete if sku exists first
        $deleteProduct = wc_get_product(helloextend_product_protection_id());
        if (empty($deleteProduct)) {
            HelloExtend_Protection_Logger::helloextend_log_notice('Create Extend product protection item product function was called, and product with sku ' . HELLOEXTEND_PRODUCT_PROTECTION_SKU . ' did not exist prior');
        } else {
            HelloExtend_Protection_Logger::helloextend_log_notice('Create Extend product protection item function was called, and product with sku ' . HELLOEXTEND_PRODUCT_PROTECTION_SKU . ' existed prior');
            $deleteProduct->delete();
        }

        try {
            // create new
            $product = new WC_Product_Simple();
            $product->set_name('Extend Product Protection');
            $product->set_status('publish');
            $product->set_sku(HELLOEXTEND_PRODUCT_PROTECTION_SKU);
            $product->set_catalog_visibility('hidden');
            $product->set_price(1.00);
            $product->set_regular_price(1.00);
            $product->set_virtual(true);
            $product->save();

            // Prime the cached ID so subsequent lookups skip the SKU resolution.
            helloextend_set_product_protection_id_cache($product->get_id());
        } catch (\Exception $e) {
            HelloExtend_Protection_Logger::helloextend_log_error($e->getMessage());
        }

        try {
            $product_id = $product->get_id();
            $image_path = HELLOEXTEND_PLUGIN_DIR . 'images/Extend_icon.png';
            $image_url  = HELLOEXTEND_PLUGIN_URL . 'images/Extend_icon.png';

            if (file_exists($image_path)) {
                $upload = wc_rest_upload_image_from_url($image_url);

                if (is_wp_error($upload)) {
                    HelloExtend_Protection_Logger::helloextend_log_error('Could not upload Extend logo from ' . $image_url . ' : ' . $upload->get_error_message());
                    return false;
                }

                $product_img_id = wc_rest_set_uploaded_image_as_attachment($upload, $product_id);
                if (is_wp_error($product_img_id)) {
                    HelloExtend_Protection_Logger::helloextend_log_error('Could not retrieve product image ID.');
                    return false;
                }

                set_post_thumbnail($product_id, $product_img_id);
            } else {
                HelloExtend_Protection_Logger::helloextend_log_error('Extend_icon file path incorrect: ' . $image_path);
            }
        } catch (\Exception $e) {
            HelloExtend_Protection_Logger::helloextend_log_error($e->getMessage());
        }
    }
}

/**
 * Get or create the shared shipping protection product (SKU mode).
 *
 * The product's stored price is not the charge: it is shared by every cart
 * in the store, so writing one shopper's premium onto it would reprice every
 * other cart. Each cart line is priced from its own server-verified quote by
 * HelloExtend_Protection_Shipping::stamp_sp_lines(), and a line without one
 * is removed. The stored price stays at 0.
 *
 * @return int|false Product id.
 */
function helloextend_get_or_create_shipping_protection_product() {
    $query = new WP_Query([
        'post_type'  => 'product',
        'meta_key'   => '_helloextend_shipping_protection_product',
        'meta_value' => '1',
        'post_status'=> 'any',
        'numberposts'=> 1
    ]);

    if (!empty($query->posts)) {
        return $query->posts[0]->ID;
    }

    $product_id = wp_insert_post([
        'post_title'   => 'Extend Shipping Protection',
        'post_content' => 'Optional shipping protection offered at checkout.',
        'post_status'  => 'publish',
        'post_type'    => 'product',
    ]);

    if (!is_wp_error($product_id)) {
        update_post_meta($product_id, '_virtual', 'yes');
        update_post_meta($product_id, '_price', 0);
        update_post_meta($product_id, '_regular_price', 0);
        update_post_meta($product_id, '_visibility', 'hidden');
        update_post_meta($product_id, '_catalog_visibility', 'hidden');
        update_post_meta($product_id, '_helloextend_shipping_protection_product', 1);
        update_post_meta($product_id, '_sku', HELLOEXTEND_SHIPPING_PROTECTION_SKU);
        wp_set_object_terms($product_id, 'simple', 'product_type');

        // Upload image and associate to product
        $image_path = HELLOEXTEND_PLUGIN_DIR . 'images/Extend_shipping_icon.png';
        $image_url  = HELLOEXTEND_PLUGIN_URL . 'images/Extend_shipping_icon.png';

        if (file_exists($image_path)) {
            $upload         = wc_rest_upload_image_from_url($image_url);
            if (is_wp_error($upload)) {
                HelloExtend_Protection_Logger::helloextend_log_error('Could not upload extend logo from ' . $image_url . $upload->get_error_message());
                return false;
            }

            $product_img_id = wc_rest_set_uploaded_image_as_attachment($upload, $product_id);
            if (is_wp_error($product_img_id)) {
                HelloExtend_Protection_Logger::helloextend_log_error('Could not retrieve product image id : ');
                return false;
            }

            //set the product image
            set_post_thumbnail($product_id, $product_img_id);
        } else {
            HelloExtend_Protection_Logger::helloextend_log_error('Extend_icon file path incorrect: ' . $image_path);
        }

        return $product_id;
    }

    return false;
}

/* extend logger */
function helloextend_logger_constants()
{
    /* Set constant path to the plugin directory. */
    define('HELLOEXTEND_LOGGER_DIR', trailingslashit(HELLOEXTEND_PLUGIN_DIR));

    /* Set constant path to the plugin URL. */
    define('HELLOEXTEND_LOGGER_URI', trailingslashit(HELLOEXTEND_PLUGIN_URL));
}

function helloextend_logger_includes()
{
    /* Include main admin file, this sets up the plugin's admin area */
    include_once HELLOEXTEND_LOGGER_DIR . 'admin/helloextend_logger_admin.php';
}

function helloextend_product_protection_id(): ?int
{
    global $wpdb;

    // Fast path: return the cached ID if it still points to a live product with
    // the expected SKU. The option is autoloaded (in-memory) and the validation
    // query is fully indexed (posts primary key + postmeta post_id index), so it
    // avoids the unindexed meta_value scan the resolution below performs. This
    // uses $wpdb rather than WooCommerce helpers because the function runs during
    // plugin bootstrap, before WooCommerce's functions are defined.
    $cached_id = (int) get_option(HELLOEXTEND_PRODUCT_PROTECTION_ID_OPTION);
    if ($cached_id) {
        // phpcs:disable WordPress.DB.DirectDatabaseQuery
        $is_valid = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT p.ID FROM $wpdb->posts p
                 INNER JOIN $wpdb->postmeta pm ON pm.post_id = p.ID
                 WHERE p.ID = %d AND p.post_status != 'trash'
                 AND pm.meta_key = '_sku' AND pm.meta_value = %s
                 LIMIT 1",
                $cached_id,
                HELLOEXTEND_PRODUCT_PROTECTION_SKU
            )
        );
        // phpcs:enable
        if ($is_valid) {
            return $cached_id;
        }
    }

    // Cold/stale cache: resolve the ID from the SKU. This runs only when the cache
    // is empty or invalid (e.g. right after the product is created or trashed)
    // rather than on every call, and the result is cached so the fast path serves
    // every subsequent call this request and beyond.
    $product_id = helloextend_resolve_product_protection_id_by_sku();

    if ($product_id) {
        helloextend_set_product_protection_id_cache($product_id);
        return $product_id;
    }

    // No product with this SKU exists (yet); drop any stale cache.
    delete_option(HELLOEXTEND_PRODUCT_PROTECTION_ID_OPTION);

    return null;
}

/**
 * Resolve the Extend Product Protection product ID from its SKU (the cold path).
 *
 * Prefers WooCommerce's wc_product_meta_lookup table: it holds one row per product
 * (versus ~dozens per product in wp_postmeta), so even though `sku` is not indexed
 * there, the scan is far cheaper than the equivalent postmeta scan. The join to
 * wp_posts excludes trashed products. Falls back to wp_postmeta when the lookup
 * table is absent (older WooCommerce, or lookup tables not yet regenerated).
 *
 * Uses $wpdb only — no WooCommerce functions — so it is safe during bootstrap.
 *
 * @return int Product ID, or 0 if no matching live product exists.
 */
function helloextend_resolve_product_protection_id_by_sku(): int
{
    global $wpdb;

    $lookup_table = $wpdb->prefix . 'wc_product_meta_lookup';

    // phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL
    $has_lookup = $wpdb->get_var(
        $wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($lookup_table))
    ) === $lookup_table;

    if ($has_lookup) {
        $product_id = (int) $wpdb->get_var(
            $wpdb->prepare(
                "SELECT l.product_id FROM {$lookup_table} l
                 INNER JOIN $wpdb->posts p ON p.ID = l.product_id
                 WHERE l.sku = %s AND p.post_status != 'trash'
                 ORDER BY l.product_id DESC LIMIT 1",
                HELLOEXTEND_PRODUCT_PROTECTION_SKU
            )
        );
        if ($product_id > 0) {
            return $product_id;
        }
    }

    return (int) $wpdb->get_var(
        $wpdb->prepare(
            "SELECT pm.post_id FROM $wpdb->postmeta pm
             INNER JOIN $wpdb->posts p ON p.ID = pm.post_id
             WHERE pm.meta_key = '_sku' AND pm.meta_value = %s AND p.post_status != 'trash'
             ORDER BY pm.meta_id DESC LIMIT 1",
            HELLOEXTEND_PRODUCT_PROTECTION_SKU
        )
    );
    // phpcs:enable
}

/**
 * Cache the resolved Extend Product Protection product ID in an autoloaded option.
 *
 * Called after the product is (re)created so the fast path in
 * helloextend_product_protection_id() is primed immediately.
 *
 * @param int $product_id
 */
function helloextend_set_product_protection_id_cache($product_id)
{
    $product_id = (int) $product_id;
    if ($product_id > 0) {
        update_option(HELLOEXTEND_PRODUCT_PROTECTION_ID_OPTION, $product_id, true);
    }
}

function helloextend_sp_add_as_sku()
{
    $options = get_option('helloextend_protection_for_woocommerce_shipping_protection_settings');
    return isset($options['helloextend_sp_add_sku']) && $options['helloextend_sp_add_sku'];
}

function helloextend_remove_shipping_protection_product_from_cart()
{
    foreach (WC()->cart->get_cart() as $cart_item_key => $values) {
        $product = $values['data'];
        if ($product && get_post_meta($product->get_id(), '_helloextend_shipping_protection_product', true)) {
            WC()->cart->remove_cart_item($cart_item_key);
        }
    }
}

function helloextend_add_shipping_protection_fee()
{
    if (!defined('DOING_AJAX') || !$_POST) {
        return;
    }

    // fee_amount and shipping_quote_id from the browser are ignored: they are
    // shopper-controlled. The server quotes the cart it holds and charges that.
    $quote = HelloExtend_Protection_SP_Pricing::enable();

    if (is_wp_error($quote)) {
        HelloExtend_Protection_Logger::helloextend_log_error('SP not added: ' . $quote->get_error_message());
        if (helloextend_sp_add_as_sku()) {
            helloextend_remove_shipping_protection_product_from_cart();
        }
        WC()->cart->calculate_totals();
        wp_send_json_error('Shipping protection could not be added.', HelloExtend_Protection_Plan_Pricing::is_definitive($quote) ? 422 : 503);
    }

    // Add the SP product here rather than in woocommerce_cart_calculate_fees: adding a cart item
    // mid-calculation left the totals stale until a second update_checkout.
    if (helloextend_sp_add_as_sku() && !HelloExtend_Protection_Shipping::add_sp_product()) {
        HelloExtend_Protection_SP_Pricing::clear();
        WC()->cart->calculate_totals();
        wp_send_json_error('Shipping protection could not be added.', 500);
    }

    WC()->cart->calculate_totals();
    wp_die();
}

function helloextend_remove_shipping_protection_fee()
{
    if (!defined('DOING_AJAX') || !$_POST) {
        return;
    }

    WC()->session->set('shipping_fee_remove', true);
    WC()->session->set('shipping_fee', false);
    WC()->session->set('shipping_fee_value', null);
    WC()->session->set('shipping_quote_id', null);

    if (helloextend_sp_add_as_sku()) {
        helloextend_remove_shipping_protection_product_from_cart();
        WC()->cart->calculate_totals();
    }

    wp_die();
}

/**
 * Clear shipping protection once the shopper leaves checkout.
 *
 * set_sp_fee() runs on woocommerce_cart_calculate_fees and decides purely from
 * the session flags, with no notion of which page it is on — by design, because
 * the block checkout renders through the Store API where page conditionals are
 * meaningless. The consequence is that protection stays applied on the cart and
 * everywhere else until something clears the flags. This is that something.
 *
 * Hooked to template_redirect specifically because it does NOT fire for Store
 * API, admin-ajax, or wc-ajax requests. is_checkout() is false in all of those,
 * so a check that ran there would wipe protection during the very background
 * request the block checkout uses to render it. Restricting the check to real
 * front-end page views is what makes the conditional trustworthy.
 *
 * Clearing is left to set_sp_fee() via the shipping_fee_remove flag rather than
 * stripping the fee here, so fee mode and SKU mode keep following one path.
 *
 * @since 1.3
 *
 * Generated with assistance from Claude Code.
 */
function helloextend_clear_shipping_protection_off_checkout()
{
    /*
     * This callback is registered at file scope, so it stays hooked even when
     * helloextend_bootstrap() skips startup because WooCommerce is inactive.
     * function_exists() has to come first: WC() is WooCommerce's own function,
     * and calling it without WooCommerce fatals the front end.
     */
    if (!function_exists('WC') || is_admin() || wp_doing_ajax()) {
        return;
    }

    if (is_null(WC()->cart) || is_null(WC()->session)) {
        return;
    }

    // has_block() covers a block checkout living on a page that is_checkout()
    // does not recognise — stripping protection on the real checkout would be
    // far worse than leaving it applied a page too long.
    if (is_checkout() || has_block('woocommerce/checkout')) {
        return;
    }

    // Nothing applied, nothing to undo. Also keeps this off the hot path for
    // the overwhelming majority of page views.
    if (!WC()->session->get('shipping_fee')) {
        return;
    }

    WC()->session->set('shipping_fee_remove', true);
    WC()->session->set('shipping_fee', false);
    WC()->session->set('shipping_fee_value', null);
    WC()->session->set('shipping_quote_id', null);

    // Runs set_sp_fee(), which consumes shipping_fee_remove and drops either the
    // fee or the SP line item depending on the mode.
    WC()->cart->calculate_totals();
}

function helloextend_set_shipping_fee()
{
    if ((is_admin() && !defined('DOING_AJAX')) || !is_checkout()) {
        return;
    }

    $fee_label = __('Extend Shipping Protection', 'helloextend-protection');
    $shipping_fee = WC()->session->get('shipping_fee');
    $remove_fee = WC()->session->get('shipping_fee_remove');

    $add_as_sku = helloextend_sp_add_as_sku();

    // In SKU mode the SP product is added by helloextend_add_shipping_protection_fee()
    if ($shipping_fee == 1) {
        if (!$add_as_sku) {
            // The server-verified premium for this cart (cents), re-quoted if
            // the cart changed. HelloExtend_Protection_Shipping::set_sp_fee()
            // adds the same fee from the same value; whichever runs first wins.
            $premium = HelloExtend_Protection_SP_Pricing::current_premium();
            if ($premium !== null) {
                WC()->cart->add_fee($fee_label, round($premium / 100, 2));
            }
        }
    } elseif ($remove_fee == 1) {
        if ($add_as_sku) {
            // Fallback for removals flagged outside the AJAX handler (SP disabled, order placed)
            helloextend_remove_shipping_protection_product_from_cart();
        } else {
            $fees = WC()->cart->get_fees();
            foreach ($fees as $key => $fee) {
                if ($fee->name == $fee_label) {
                    unset($fees[$key]);
                }
            }
            WC()->cart->fees_api()->set_fees($fees);
        }

        WC()->session->set('shipping_fee_remove', false);
    }
}

/**
 * Send fee line items to Affirm in cents.
 *
 * WC_Gateway_Affirm::getItemsFormattedForAffirm() scales product line items to
 * cents but passes fee line items through in dollars, so a $6.00 shipping
 * protection fee reaches Affirm as 6 cents. Re-scale any fee item so the Affirm
 * itemisation matches the order total it is sent alongside, and give fee items
 * their own SKU instead of another product's ID.
 *
 * @param array $affirm_data Checkout payload localised for the Affirm script.
 *
 * @return array
 */
function helloextend_fix_affirm_fee_unit_price($affirm_data)
{
    if (empty($affirm_data['order_id']) || empty($affirm_data['items']) || !is_array($affirm_data['items'])) {
        return $affirm_data;
    }

    $order = wc_get_order($affirm_data['order_id']);
    if (!$order) {
        return $affirm_data;
    }

    // Fee name => amount in cents, as Affirm should have received it.
    $fee_totals = array();
    foreach ($order->get_items('fee') as $fee) {
        $fee_totals[$fee->get_name()] = (int) round(100 * (float) $fee->get_total());
    }

    if (!$fee_totals) {
        return $affirm_data;
    }

    foreach ($affirm_data['items'] as $key => $item) {
        $name = isset($item['display_name']) ? $item['display_name'] : '';

        if (!isset($fee_totals[$name]) || !isset($item['unit_price'])) {
            continue;
        }

        // Skip the rescale if it is already in cents (gateway bug fixed upstream).
        if ((int) $item['unit_price'] !== $fee_totals[$name]) {
            $affirm_data['items'][$key]['unit_price'] = $fee_totals[$name];
        }

        // The gateway falls back to a product ID left over from a previous loop
        // iteration for fee SKUs, so give each fee a stable SKU of its own.
        $affirm_data['items'][$key]['sku'] = sanitize_title($name);
    }

    return $affirm_data;
}

function helloextend_save_shipping_protection_quote_id($order_id)
{
    $settings = get_option('helloextend_protection_for_woocommerce_general_settings');

    if ($settings['enable_helloextend_debug'] == 1) {
        HelloExtend_Protection_Logger::helloextend_log_debug('Adding metadata for order id ' . $order_id . ' -> shipping_quote_id : ' . WC()->session->get('shipping_quote_id'));
    }

    if (WC()->session->get('shipping_quote_id') !== null) {
        update_post_meta($order_id, '_shipping_protection_quote_id', sanitize_text_field(WC()->session->get('shipping_quote_id')));
    }
}

/*
 *  display the contract information for relevant items in the admin order
*/

function helloextend_add_protection_contract($item_id, $item)
{
    // Get the order object && the contracts meta if any
    $order            = $item->get_order();
    $contracts        = get_post_meta($order->get_id(), '_product_protection_contracts', true);
    $helloextend_meta_data = (array) $item->get_meta('_helloextend_data');

    if (is_array($contracts)) {
        $settings = get_option('helloextend_protection_for_woocommerce_general_settings');
        $env      = $settings['helloextend_environment'] ?? 'sandbox';

        if ($env == 'sandbox') {
            $url         = 'https://customers.demo.extend.com/en-US/warranty_terms';
        } else {
            $url         = 'https://customers.extend.com/en-US/warranty_terms';
        }

        // Get product object
        if (method_exists($item, 'get_product')) {
            $product = $item->get_product();
            if ( $product && $product instanceof WC_Product ) {
                // Check if the product SKU matches product protection
                if ($product->get_sku() === HELLOEXTEND_PRODUCT_PROTECTION_SKU) {
                  echo '<table cellspacing="0" class="display_meta"><tbody><tr><th>Extend Product Protection contracts : </th><th></th></tr>';

                    foreach ($contracts as $product_covered => $contract_id) {
                        if ( isset( $helloextend_meta_data['covered_product_id'] ) && $helloextend_meta_data['covered_product_id'] == $product_covered ) {
                            // Never put the store's API access token in this link: it would
                            // leak through browser history, Referer headers and copied URLs.
                            $link = add_query_arg(
                                array(
                                    'contractId' => rawurlencode( $contract_id ),
                                    ),
                                $url
                                );
                            echo '<tr><td><a href="' . esc_url( $link ) . '">' . esc_html( $contract_id ) . '</a></td></tr>';
                        }
                    }
                    echo '</tbody></table>';
                }
            }
        }
    }
}

/**
 * Adds "Ignore Category in Extend" field to the category create form
 * @return void
 */
function helloextend_add_ignore_product_category_field( ) {

    echo '
    <div class="form-field term-helloextend-category-ignore-wrap">
        <label for="helloextend-ignore-display">Ignore Category in Extend</label>
        <input id="helloextend-ignore-display" type="checkbox"/>
        <input hidden="true" name="helloextend-ignore-value" value="0"/>
        <p id="helloextend-ignore-description">When enabled, this category will not be used to retrieve offers from Extend</p>
    </div>
    ';

}

/**
 * Adds "Ignore Category in Extend" field to category edit form
 * @return void
 */
function helloextend_edit_ignore_product_category_field( ) {
    $term_id        = isset($_GET['tag_ID']) ? wp_unslash(sanitize_key($_GET['tag_ID'])) : null;
    $ignored_categories = get_option('helloextend_protection_for_woocommerce_ignored_categories');
    $is_ignored = 0;

    if ($ignored_categories && array_search($term_id, $ignored_categories) > -1) {
        $is_ignored = 1;
    }
    
    echo '
    <tr class="form-field form-required term-helloextend-ignore-wrap">
        <th scope="row">
            <label for="helloextend-ignore-display">Ignore Category in Extend</label>
        </th>
        <td>
            <input id="helloextend-ignore-display" type="checkbox"/>
            <input hidden="true" name="helloextend-ignore-value" value="' . (int) $is_ignored . '"/>
            <p class="description" id="helloextend-ignore-description">When enabled, this category will not be used to retrieve offers from Extend</p>
        </td>
    </tr>
    ';
    $js_path = HELLOEXTEND_PLUGIN_DIR . 'admin/js/helloextend-protection-ignore-categories.js';
    $js_file_version = file_exists($js_path) ? filemtime($js_path) : HELLOEXTEND_PROTECTION_VERSION;
    wp_enqueue_script('helloextend_set_ignore_value_script', plugin_dir_url(__FILE__) . 'admin/js/helloextend-protection-ignore-categories.js' , array('jquery'), $js_file_version, true);

}

/**
 * Save the ignored category to DB
 * @param int $term_id ID of the ignored category
 * @return void
 */
function helloextend_save_category($term_id) {

    $helloextend_ignore = isset($_POST['helloextend-ignore-value']) ? (bool) $_POST['helloextend-ignore-value'] : null;
    
    $ignored_categories = get_option('helloextend_protection_for_woocommerce_ignored_categories');
    if (!$ignored_categories) {
        $ignored_categories = array();
    }

    $category_in_array = in_array($term_id, $ignored_categories);

    if (($helloextend_ignore && $category_in_array) || (!$helloextend_ignore && !$category_in_array)) {
        return;
    } else if (!$helloextend_ignore && $category_in_array) {
        $new_ignored_categories = array();
        foreach ($ignored_categories as $category_id) { 
            if ($category_id !== $term_id) {
                array_push($new_ignored_categories, $category_id);
            }
        }
        HelloExtend_Protection_Logger::helloextend_log_notice(sprintf("Category ID %d was removed from ignore list", $term_id));
        
        $ignored_categories = $new_ignored_categories;
    } else if ($helloextend_ignore && !$category_in_array) {
        
        HelloExtend_Protection_Logger::helloextend_log_notice(sprintf("Category ID %d was added to ignore list", $term_id));

        array_push($ignored_categories, $term_id);
    }

    update_option('helloextend_protection_for_woocommerce_ignored_categories', $ignored_categories);
}

/**
 * Add a paragraph to the email receipt when a SP protection is added to the order
 * @return void
 */
function helloextend_add_protection_message_to_email($order, $sent_to_admin, $plain_text, $email) {
	foreach ($order->get_fees() as $fee_id => $fee){
		if ($fee->get_name() == "Extend Shipping Protection"){
			echo '<div style="display: inline-flex; margin: 20px 0px;">';
			echo '<img src="'.esc_url(HELLOEXTEND_PLUGIN_URL . '/images/Extend_icon_shipping_protection_160x160.png').'" alt="Extend logo" width="60" height="60" style="margin-right: 10px;" />';
            echo '<p>Your order includes Extend shipping protection. If your package is lost, damaged, or stolen, we’ll replace it for free.</p></div>';
			break;
		}
	}
}

/**
 * Add text to the order received (thank you) page when SP is purchased
 * @return void
 */
function helloextend_add_protection_message_to_thankyou_page($order_id) {
    if (!$order_id) {
        return;
    }
    $order = wc_get_order($order_id);

        foreach ($order->get_fees() as $fee_id => $fee){
            if ($fee->get_name() == "Extend Shipping Protection"){
	            echo '<div style="display: inline-flex; margin: 20px 0px;">';
                echo '<img src="'.esc_url(HELLOEXTEND_PLUGIN_URL . '/images/Extend_icon_shipping_protection_160x160.png').'" alt="Extend logo" width="60" height="60" style="margin-right: 10px;" />';
	            echo '<p>Your order includes Extend shipping protection. If your package is lost, damaged, or stolen, we’ll replace it for free.</p></div>';
	            break;
            }
        }
}


/**
 * Bootstrap the plugin on plugins_loaded rather than at file-include time.
 *
 * Active plugin files are included alphabetically, so this plugin loads before
 * WooCommerce; kicking off at include time meant our runtime code could run before
 * WooCommerce's functions/classes existed. By plugins_loaded every plugin file has
 * been included, so WooCommerce is guaranteed available. Priority 11 keeps this
 * after helloextend_maybe_upgrade() (priority 10).
 *
 * If WooCommerce is not active we skip bootstrapping entirely and surface an admin
 * notice instead of fataling on the first WooCommerce call.
 */
function helloextend_bootstrap()
{
    if (!helloextend_is_woocommerce_activated()) {
        add_action('admin_notices', 'helloextend_woocommerce_missing_notice');
        return;
    }

    helloextend_run();
}
add_action('plugins_loaded', 'helloextend_bootstrap', 11);

function helloextend_woocommerce_missing_notice()
{
    echo '<div class="error"><p><strong>'
        . esc_html__('Extend Protection requires the WooCommerce plugin to be installed and active.', 'helloextend-protection')
        . '</strong></p></div>';
}
