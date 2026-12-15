(function ( $ ) {
    'use strict';
    $(document).ready(function ($) {
        if(!ExtendWooCommerce) { return;
        }

        const { store_id: storeId, ajaxurl, environment, debug_log_enabled: debugLogEnabled, log_enabled: logEnabled } = ExtendWooCommerce;

        Extend.config({
            storeId,
            environment
        });

        async function addPlanToCart(opts)
        {
            const plan = opts.plan || {};

            /*
             * Only identifiers are sent. The server looks the plan up with
             * Extend and prices it there; any price sent from here is ignored.
             * term and title are display fallbacks for when Extend omits them.
             */
            return await $.post(
                ajaxurl, {
                    action: "add_to_cart_helloextend",
                    nonce: ExtendWooCommerce.nonce,
                    quantity: opts.quantity,
                    extendData: {
                        planId: plan.planId,
                        covered_product_id: plan.covered_product_id,
                        offerPlanId: plan.offerPlanId,
                        term: plan.term,
                        title: plan.title,
                        leadToken: opts.leadToken
                    }
                }
            ).promise()
        }

        async function getCart()
        {
            return JSON.parse(
                await $.post(
                    ajaxurl, {
                        action: "get_cart_helloextend",
                        nonce: ExtendWooCommerce.nonce
                    }
                ).promise()
            );
        }

        function warrantyAlreadyInCart(variantId, cart)
        {
            /*
             * The cart passed by the caller wins. Failing that, fall back to
             * whatever the page localized: the cart page puts the items on
             * ExtendCartIntegration.cart, the mini cart puts them on
             * .cart_contents, and on every other page the object is not there
             * at all. An empty cart is the right answer in that last case —
             * reading straight through used to throw and take down whichever
             * script called in.
             */
            const integration = window.ExtendCartIntegration || {};
            const cartContents = cart || integration.cart || integration.cart_contents || {};
            const cartItems = Object.values(cartContents);
            const extendWarranties = cartItems.filter(
                function (lineItem) {
                    //filter through the customAttributes and grab the referenceId
                    let extendData = lineItem.extendData;
                    if (extendData && extendData['covered_product_id']) {
                        let referenceId = extendData['covered_product_id'];
                        return (
                            extendData &&
                            !extendData.leadToken &&
                            referenceId &&
                            referenceId.toString() === variantId.toString()
                        );
                    }
                }
            );
            return extendWarranties.length > 0;
        }

        function extendAjaxLog(method, ...message) {

            message = message.join(' ');
            /* Now use an ajax call to write logs from js files... */
            $.ajax(
                {
                    type: 'POST',
                    url: ajaxurl,

                    data: {
                        action: 'helloextend_logger_ajax_call',
                        nonce: ExtendWooCommerce.nonce,
                        message: message,
                        method: method,
                    },
                    success: function (xhr, x, checkStatus) {
                        return null;
                    },
                    error: function (e) {
                        console.error("helloextendAjaxLog error: ", e.statusText)
                    }
                }
            );
        }

        window.ExtendWooCommerce = {
            ...ExtendWooCommerce,
            addPlanToCart,
            getCart,
            warrantyAlreadyInCart,
            extendAjaxLog,
            debugLogEnabled,
            logEnabled
        }

        $(document).trigger('integration.extend');
    });
})(jQuery);