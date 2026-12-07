define([
    'uiComponent',
    'Magento_Checkout/js/model/payment/renderer-list'
], function (Component, rendererList) {
    'use strict';

    rendererList.push({
        type: 'yu_liqpay',
        component: 'Yu_LiqPay/js/view/payment/method-renderer/yu-liqpay'
    });

    return Component.extend({});
});
