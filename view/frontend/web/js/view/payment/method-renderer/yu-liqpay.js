define([
    'Magento_Checkout/js/view/payment/default',
    'Magento_Checkout/js/model/full-screen-loader',
    'mage/translate'
], function (Component, fullScreenLoader, $t) {
    'use strict';

    return Component.extend({
        defaults: {
            template: 'Yu_LiqPay/payment/yu-liqpay'
        },

        // the order is placed first, then the customer pays on the LiqPay page
        redirectAfterPlaceOrder: false,

        /**
         * @returns {Object}
         */
        getMethodConfig: function () {
            return window.checkoutConfig.payment[this.getCode()] || {};
        },

        /**
         * @returns {String}
         */
        getTitle: function () {
            var title = this._super();

            return this.getMethodConfig().sandbox ? title + ' ' + $t('(Sandbox)') : title;
        },

        /**
         * Go to the page that forwards the customer to LiqPay.
         */
        afterPlaceOrder: function () {
            fullScreenLoader.startLoader();
            window.location.replace(this.getMethodConfig().redirectUrl);
        }
    });
});
