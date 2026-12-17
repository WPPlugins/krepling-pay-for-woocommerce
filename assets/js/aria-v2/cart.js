/**
 * Kora Voice Widget v2 — part 8 of 12: the cart tools Kora calls (WooCommerce Store API), keeping
 * the store page's cart up to date after she changes it.
 * See aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    // Checkout reloads after Kora's reply to a cart change; this is the latest it waits for that reply.
    KreplingKora.CART_RELOAD_FALLBACK_MS = 12000;
    KreplingKora.CLASSIC_CART            = '.woocommerce-cart-form, .wc-empty-cart-message, .cart-empty';
    KreplingKora.BADGE_MAX               = 99;     // past this the badge says "99+"

    // ── Cart helpers ───────────────────────────────────────────────────────────
    /** The badge on the header's bag: none when the cart is empty; it pops in with the first item. */
    KreplingKora.updateCartCount = function (count) {
        var K = KreplingKora, badge = K.el.cartCountEl;
        var n = parseInt(count, 10) || 0;
        var appearing = n > 0 && badge.style.display === 'none';
        badge.textContent = n > K.BADGE_MAX ? K.BADGE_MAX + '+' : String(n);
        badge.style.display = n > 0 ? '' : 'none';
        // "Check out" under Kora's answer only while the cart has something in it (products.js).
        K.el.panel.classList.toggle('kora-has-cart', n > 0);
        K.el.cartBtn.setAttribute('aria-label', n > 0 ? 'Cart, ' + n + (n === 1 ? ' item' : ' items') : 'Cart');
        if (appearing) K.playOnce(badge, 'kora-pop');
    };

    /** The store's cart page (the header's bag, and View cart in the toast). */
    KreplingKora.openCart = function () {
        window.location.href = KreplingKora.state.storeBase + '/cart/';
    };

    /** Text from a Store API field, which can hold HTML entities (a product name's ’ comes as &#8217;).
     *  Names shown to the shopper or sent to Kora go through it, so Kora never reads "&amp;" out. */
    KreplingKora.plainText = function (html) {
        return new DOMParser().parseFromString(String(html || ''), 'text/html').body.textContent;
    };

    // After Kora changes the cart, bring the store page up to date so the shopper never sees
    // (or pays) a stale total, without cutting Kora off (KRPL-496/498: a reload 1.5 s after the
    // change ended the conversation mid-sentence).
    // - Classic cart page: swap in the cart from a fresh copy of the page, like WooCommerce's own
    //   "Update cart" does. Block cart: the cart store refetches.
    // - Checkout: totals come from the server, so the page reloads once Kora has finished her reply
    //   (turn_reset), as a Kora navigation so the session carries on.
    // - Other pages refresh the header/mini cart in place, and hear the change announced the way
    //   WooCommerce's own buttons announce theirs (announceCartChange). `added`: an add, else a removal.
    KreplingKora.syncStoreCart = function (added) {
        var K = KreplingKora, body = document.body.classList;
        if (body.contains('woocommerce-checkout') && !body.contains('woocommerce-order-received')) {
            K.state.reloadAfterTurn = true;
            setTimeout(function () { if (K.state.reloadAfterTurn) K.reloadForCart(); }, K.CART_RELOAD_FALLBACK_MS);
            return;
        }
        if (window.jQuery) window.jQuery(document.body).trigger('wc_fragment_refresh');
        // The block cart's data store may be missing or differ by WooCommerce version; the
        // fragment refresh above has already updated what it can.
        try {
            var store = window.wp && window.wp.data && window.wp.data.dispatch('wc/store/cart');
            if (store && store.invalidateResolutionForStore) store.invalidateResolutionForStore();
        } catch (e) {}
        K.announceCartChange(added);
        if (body.contains('woocommerce-cart')) K.refreshClassicCart();
    };

    // ── The store's cart and Kora's, kept in step ────────────────────────────────
    // The theme's cart icon (WooCommerce's Mini-Cart block) redraws when it hears one of these on the
    // page, which WooCommerce's own Add to cart buttons send; Kora sends the same for her changes. And
    // the shopper changes the cart without Kora too (a product's button, the mini cart, the cart page):
    // on any of these, and when Kora's panel opens, her badge is read again from the store's cart.
    KreplingKora.STORE_CART_EVENTS = { added: 'wc-blocks_added_to_cart', removed: 'wc-blocks_removed_from_cart' };
    // The classic (jQuery) ones: an AJAX add or a mini-cart removal, and the cart page's Update cart.
    KreplingKora.STORE_CART_JQUERY_EVENTS = 'added_to_cart removed_from_cart updated_cart_totals';
    // Events come in bursts (WooCommerce turns its jQuery ones into the block ones): one read after the last.
    KreplingKora.CART_COUNT_WAIT_MS = 300;

    /** Tells the theme's cart that Kora changed the cart, as a WooCommerce button would. */
    KreplingKora.announceCartChange = function (added) {
        var K = KreplingKora, S = K.state;
        var name = added ? K.STORE_CART_EVENTS.added : K.STORE_CART_EVENTS.removed;
        S.announcingCart = true;   // Kora's own announcement: her badge is already up to date
        try {
            document.body.dispatchEvent(new CustomEvent(name, { bubbles: true, cancelable: true, detail: { preserveCartData: false } }));
        } finally {
            S.announcingCart = false;
        }
    };

    /** From start: the store's cart events re-read Kora's badge, and withdraw a waiting code (checkout.js). */
    KreplingKora.watchStoreCart = function () {
        var K = KreplingKora;
        var onStoreChange = function () {
            if (K.state.announcingCart) return;
            K.withdrawQr();   // the shopper changed the cart: a waiting code no longer pays for it
            K.refreshCartCount();
        };
        document.body.addEventListener(K.STORE_CART_EVENTS.added, onStoreChange);
        document.body.addEventListener(K.STORE_CART_EVENTS.removed, onStoreChange);
        if (window.jQuery) window.jQuery(document.body).on(K.STORE_CART_JQUERY_EVENTS, onStoreChange);
    };

    /** Reads the store's cart a moment from now (once for a burst) and shows its count on Kora's badge. */
    KreplingKora.refreshCartCount = function () {
        var K = KreplingKora, S = K.state;
        clearTimeout(S.cartCountTimer);
        S.cartCountTimer = setTimeout(function () {
            K.readCart().then(function (cart) {
                if (cart) K.updateCartCount(cart.items_count);
            }).catch(function (err) {
                console.warn('[Kora] the cart count was not read (the badge keeps its last value): ' + err);
            });
        }, K.CART_COUNT_WAIT_MS);
    };

    KreplingKora.refreshClassicCart = function () {
        var K = KreplingKora;
        var current = document.querySelector(K.CLASSIC_CART);
        var wrap = current && current.closest('.woocommerce');
        if (!wrap) return;
        // A failed refresh leaves the cart as it was; the shopper can still reload it themselves.
        fetch(window.location.href, { credentials: 'same-origin', cache: 'no-store' })
            .then(function (res) { return res.ok ? res.text() : null; })
            .then(function (html) { K.swapClassicCart(wrap, html); })
            .catch(function () {});
    };

    /** Puts the cart from a fresh copy of the page (`html`) into `wrap`. */
    KreplingKora.swapClassicCart = function (wrap, html) {
        if (!html) return;
        var doc = new DOMParser().parseFromString(html, 'text/html');
        var fresh = doc.querySelector(KreplingKora.CLASSIC_CART);
        var freshWrap = fresh && fresh.closest('.woocommerce');
        if (!freshWrap) return;
        wrap.innerHTML = freshWrap.innerHTML;
        if (window.jQuery) window.jQuery(document.body).trigger('updated_wc_div');
    };

    KreplingKora.reloadForCart = function () {
        var K = KreplingKora;
        K.state.reloadAfterTurn = false;
        K.setSessionFlag(K.SK_SUPPRESS_CUE);
        K.doNavigate(window.location.href);
    };

    // The Store API cart URL, from cartEndpoint (rest_url): every cart call goes here, so a store
    // in a subdirectory or on plain permalinks (?rest_route=) works.
    KreplingKora.storeApiBase = function () {
        return (KreplingKora.cfg.cartEndpoint || '').replace(/\/add-item$/, '');
    };

    KreplingKora.readCart = function () {
        return fetch(KreplingKora.storeApiBase(), { credentials: 'same-origin', cache: 'no-store' })
            .then(function (res) { return res.ok ? res.json() : null; });
    };

    /** Request options for a Store API cart write. */
    KreplingKora.storeApiPost = function (body) {
        return {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json', 'Nonce': KreplingKora.cfg.nonce },
            body: JSON.stringify(body),
        };
    };

    // Store API amounts are whole numbers in the currency's minor unit, which `totals` names:
    // 2 for cents, 0 for JPY, 3 for KWD. Without it, cents.
    KreplingKora.minorUnit = function (totals) {
        return totals && totals.currency_minor_unit !== undefined ? parseInt(totals.currency_minor_unit, 10) : 2;
    };

    KreplingKora.formatMoney = function (value, minor) {
        return (parseInt(value || '0', 10) / Math.pow(10, minor)).toFixed(minor);
    };

    KreplingKora.cartSummary = function (cart) {
        if (!cart || !Array.isArray(cart.items)) return null;
        var K = KreplingKora, minor = K.minorUnit(cart.totals);
        var money = function (v) { return K.formatMoney(v, minor); };
        return {
            items: cart.items.map(function (i) {
                return {
                    product_id: i.id, name: K.plainText(i.name), quantity: i.quantity,
                    price: i.prices ? money(i.prices.price) : '',
                };
            }),
            items_count: cart.items_count || 0,
            total: cart.totals ? money(cart.totals.total_price) : '',
            currency: cart.totals ? cart.totals.currency_code : '',
        };
    };

    KreplingKora.describeCart = function (summary) {
        if (!summary || summary.items.length === 0) return 'The cart is empty.';
        return 'The cart has ' + summary.items.map(function (i) {
            return i.quantity + ' × ' + i.name + ' (product_id ' + i.product_id + ')';
        }).join(', ') + '; total ' + summary.total + ' ' + summary.currency + '.';
    };

    // ── Cart tools ─────────────────────────────────────────────────────────────
    KreplingKora.handleGetCart = function () {
        var K = KreplingKora;
        return K.readCart().then(function (cart) {
            var summary = K.cartSummary(cart);
            if (!summary) return { success: false, message: "Couldn't read the cart. Try again." };
            K.updateCartCount(summary.items_count);
            return { success: true, message: K.describeCart(summary), cart: summary };
        }).catch(function () {
            return { success: false, message: "Couldn't read the cart. Try again." };
        });
    };

    KreplingKora.handleAddToCart = function (args) {
        var K = KreplingKora;
        var productId = args.product_id;
        var quantity  = args.quantity || 1;
        if (!productId) return Promise.resolve({ success: false, message: 'No product ID' });

        return fetch(K.cfg.cartEndpoint, K.storeApiPost({ id: productId, quantity: quantity }))
            .then(function (res) { return res.ok ? K.addedToCart(res, productId) : K.addToCartFailed(res); })
            .catch(function () {
                K.showFeedback('Network error adding to cart.');
                return { success: false, message: 'Network error' };
            });
    };

    // Added: the bag is pinched and springs back, the badge counts up, and the toast names the product.
    KreplingKora.addedToCart = function (res, productId) {
        var K = KreplingKora;
        return res.clone().json().catch(function () { return null; }).then(function (data) {
            if (data && data.items_count) K.updateCartCount(data.items_count);
            K.playOnce(K.el.cartBtn.querySelector('svg'), 'kora-pinch');
            K.showAdded(K.addedName(data, productId));
            K.withdrawQr();   // a code shown before the add no longer pays for this cart
            K.syncStoreCart(true);
            return { success: true };
        });
    };

    /** The added product's name from the cart the Store API sent back, or '' when it isn't there. */
    KreplingKora.addedName = function (cart, productId) {
        var id = parseInt(productId, 10);
        var item = cart && Array.isArray(cart.items) && cart.items.find(function (i) { return i.id === id; });
        return item ? KreplingKora.plainText(item.name) : '';
    };

    KreplingKora.addToCartFailed = function (res) {
        return res.json().catch(function () { return {}; }).then(function (err) {
            var msg = err.message || res.statusText;
            KreplingKora.showFeedback('Could not add: ' + msg);
            return { success: false, message: msg };
        });
    };

    // Removes a product, or `quantity` of it (KRPL-498). With more than one in the cart and no
    // quantity, nothing is removed: Kora is told to ask the shopper how many first.
    KreplingKora.handleRemoveFromCart = function (args) {
        var K = KreplingKora;
        var productId = parseInt(args.product_id, 10);
        if (!productId) return Promise.resolve({ success: false, message: 'No product ID' });
        var wanted = parseInt(args.quantity, 10) || 0;

        return K.readCart().then(function (cart) {
            return K.removeCartItem(cart, productId, wanted);
        }).catch(function () {
            K.showFeedback('Network error removing from cart.');
            return { success: false, message: 'Network error' };
        });
    };

    /** Removes `wanted` (0: all, when there is only one) of `productId` from the `cart` just read. */
    KreplingKora.removeCartItem = function (cart, productId, wanted) {
        var K = KreplingKora;
        var items = (cart && cart.items) || [];
        var item = items.find(function (i) { return i.id === productId; });
        if (!item) {
            return { success: false, message: 'That product is not in the cart. ' + K.describeCart(K.cartSummary(cart)), cart: K.cartSummary(cart) };
        }
        if (!wanted && item.quantity > 1) {
            return {
                success: false, needs_quantity: true, cart: K.cartSummary(cart),
                message: 'The cart has ' + item.quantity + ' × ' + K.plainText(item.name) + '. Nothing was removed: ask the shopper whether to remove all ' +
                    item.quantity + ' or how many, then call remove_from_cart again with quantity.',
            };
        }
        var removeAll = !wanted || wanted >= item.quantity;
        var request = removeAll
            ? { path: '/remove-item', body: { key: item.key } }
            : { path: '/update-item', body: { key: item.key, quantity: item.quantity - wanted } };
        var removal = { item: item, count: removeAll ? item.quantity : wanted };
        return fetch(K.storeApiBase() + request.path, K.storeApiPost(request.body)).then(function (res) {
            return res.json().catch(function () { return null; }).then(function (data) {
                return K.removalResult(res, data, removal);
            });
        });
    };

    /** The tool result for a remove request's response (`data`: its JSON body, or null). */
    KreplingKora.removalResult = function (res, data, removal) {
        var K = KreplingKora;
        if (!res.ok) {
            var msg = (data && data.message) || res.statusText;
            K.showFeedback('Could not remove: ' + msg);
            return { success: false, message: msg };
        }
        var summary = K.cartSummary(data);
        if (summary) K.updateCartCount(summary.items_count);
        K.showFeedback('Removed from cart!');
        K.withdrawQr();
        K.syncStoreCart(false);
        return {
            success: true, cart: summary,
            message: 'Removed ' + removal.count + ' × ' + K.plainText(removal.item.name) + '. ' + K.describeCart(summary),
        };
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('cart');
})();
