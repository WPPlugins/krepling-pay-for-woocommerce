/*
 * Hosted fields protocol check (KRPL-559), shared by block checkout, the classic /
 * full-page / drawer checkout, subscription change-payment and My account → Add
 * payment method.
 *
 * Only protocol 2 is accepted: there the card is tokenized inside the Krepling
 * iframe origin and this page receives only the token. An older (v1) SDK, where
 * the page reads the field values, is treated as "card payment unavailable".
 */
(function (window) {
    var REQUIRED_PROTOCOL = 2;

    window.KreplingHostedFieldsProtocol = window.KreplingHostedFieldsProtocol || {
        REQUIRED_PROTOCOL: REQUIRED_PROTOCOL,
        UNAVAILABLE_MESSAGE: 'Card payment could not load. Check your connection or turn off content blockers for this page, then refresh.',
        isSupported: function (sdk) {
            return !!(sdk && typeof sdk.create === 'function' && Number(sdk.protocol) === REQUIRED_PROTOCOL);
        },
    };
})(window);
