<?php

/**
 * Server-side render callback for the helloextend/buttons block.
 *
 * Referenced from block.json via the `render` field, so WordPress includes this
 * file on every front-end render of the block. Three variables are in scope:
 *
 * @var array    $attributes Block attributes.
 * @var string   $content    Inner block content.
 * @var WP_Block $block      The block instance.
 *
 * @since   1.2.11
 * @package HelloExtend_Protection
 *
 * Generated with assistance from Claude Code.
 */

// If this file is accessed directly, exit.
if (!defined('ABSPATH')) {
    exit;
}

if (is_admin() || ( defined( 'REST_REQUEST' ) && REST_REQUEST )) {
    return $content;
}

if ( ! function_exists( 'WC' ) || WC()->cart == null ) {
    return $content;
}

// add offer element
$cart_items = WC()->cart->get_cart();

if ( ! isset( $cart_items ) || $cart_items == null ) {
    return $content;
}

// Same builder the server quotes with (HelloExtend_Protection_SP_Pricing),
// so the offer shown is priced from the items the server charges for.
$items = HelloExtend_Protection_SP_Pricing::build_items(WC()->cart);

?>
<div <?php echo get_block_wrapper_attributes(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Core escapes the attribute string it returns. ?>
data-block-name="helloextend/shipping-protection">
<div id="helloextend-block-shipping-offer" style="max-height: 100px; padding-right: 1rem;" data-items="<?php echo esc_attr(wp_json_encode($items, JSON_HEX_AMP)); ?>"></div>
</div>
