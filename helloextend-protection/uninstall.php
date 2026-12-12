<?php

/**
 * Fired when the plugin is uninstalled.
 *
 * When populating this file, consider the following flow
 * of control:
 *
 * - This method should be static
 * - Check if the $_REQUEST content actually is the plugin name
 * - Run an admin referrer check to make sure it goes through authentication
 * - Verify the output of $_GET makes sense
 * - Repeat with other user roles. Best directly by using the links/query string parameters.
 * - Repeat things for multisite. Once for a single site in the network, once sitewide.
 *
 * This file may be updated more in future version of the Boilerplate; however, this is the
 * general skeleton and outline for how the file should work.
 *
 * For more information, see the following discussion:
 * https://github.com/tommcfarlin/WordPress-Plugin-Boilerplate/pull/123#issuecomment-28541913
 *
 * @link  http://example.com
 * @since 1.0.0
 *
 * @package Plugin_Name
 */

// Prevent direct access to the file
if (! defined('ABSPATH') ) {
    exit;
}

// If uninstall not called from WordPress, then exit.
if (! defined('WP_UNINSTALL_PLUGIN') ) {
    exit;
}

/**
 * Delete everything the plugin stored for the current site.
 *
 * Above all this removes the Extend API client IDs/secrets (in the general
 * settings) and the cached OAuth access tokens, so no live credentials are left
 * behind in the database or its backups.
 *
 * @return void
 */
function helloextend_uninstall_site()
{
    /*
     * The plugin constants are not loaded during uninstall, so option names are
     * referenced literally here. helloextend_product_protection_id must stay in
     * sync with HELLOEXTEND_PRODUCT_PROTECTION_ID_OPTION in
     * helloextend-protection.php.
     */
    $options = array(
        'helloextend_product_protection_id',
        'helloextend_protection_for_woocommerce_general_settings',
        'helloextend_protection_for_woocommerce_product_protection_settings',
        'helloextend_protection_for_woocommerce_shipping_protection_settings',
        'helloextend_protection_for_woocommerce_catalog_sync_settings',
        'helloextend_protection_for_woocommerce_ignored_categories',
        'helloextend_live_token',
        'helloextend_live_token_date',
        'helloextend_sandbox_token',
        'helloextend_sandbox_token_date',
        'helloextend_error_log',
        'helloextend_notice_log',
        'helloextend_debug_log',
        'helloextend_logger_new_logs',
        'helloextend_logger_ab_show',
        'helloextend_db_version',
    );

    foreach ($options as $option) {
        delete_option($option);
    }

    delete_transient('helloextend_blocks_wp_version_notice');
}

/*
 * On multisite every site keeps its own settings (and so its own Extend
 * credentials) in its own options table, but uninstall.php runs only once, in
 * the main site's context. Clean up each site in turn.
 */
if (is_multisite()) {
    $helloextend_site_ids = get_sites(
        array(
            'fields' => 'ids',
            'number' => 0,
        )
    );

    foreach ($helloextend_site_ids as $helloextend_site_id) {
        switch_to_blog($helloextend_site_id);
        helloextend_uninstall_site();
        restore_current_blog();
    }
} else {
    helloextend_uninstall_site();
}
