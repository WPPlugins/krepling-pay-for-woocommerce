/**
 * Kora Voice Widget v2 — part 4 of 10: product cards and the suggestions under Kora's answer (Step 2 of
 * the December 2026 design). The relay sends { type: 'product' } once Kora has said a product's name, and
 * { type: 'followups' } when her answer to the shopper is over (relay: gemini/product-cards.mjs). Both
 * are kept on her reply in the transcript, so they come back on the next page.
 * See aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    KreplingKora.CARD_RISE_MS       = 200;    // a card slides up and fades in once its name is said (the design)
    KreplingKora.MAX_FOLLOW_UPS     = 3;      // the relay's suggestions, as a guard: it sends at most two
    KreplingKora.ADD_PRODUCT_LINE   = 'Add it to my cart.';   // the shopper's line for the card's button (the design)
    KreplingKora.CHECK_OUT_SUGGESTION = 'Check out';
    KreplingKora.FROM_PRICE         = 'From ';   // a product whose options differ in price, at its lowest (user decision)

    /** A product Kora named: its card goes under her reply. */
    KreplingKora.onProduct = function (msg) {
        var K = KreplingKora, reply = K.state.turnAria, p = msg.product;
        if (!reply || !p || !p.id || !p.name) return;
        (reply.products = reply.products || []).push({
            id: String(p.id), name: String(p.name), price: String(p.price || ''), currency: String(p.currency || ''),
            from: p.from === true, image: K.webUrl(p.image), url: K.storeUrl(p.url), shownAt: Date.now(),
        });
        K.renderTranscripts();
    };

    /** Kora's answer is over: the suggestions appear under it once she has finished speaking. */
    KreplingKora.onFollowups = function (msg) {
        var K = KreplingKora, reply = K.state.turnAria;
        if (!reply || !Array.isArray(msg.suggestions)) return;
        var suggestions = msg.suggestions.filter(function (s) { return typeof s === 'string' && s.trim(); })
            .slice(0, K.MAX_FOLLOW_UPS);
        K.whenAudioDone(function () {
            reply.followups = suggestions;
            reply.followupsAt = Date.now();
            K.renderTranscripts();
        });
    };

    /** An http(s) address from the relay, or nothing: a card never gets a script or data link. */
    KreplingKora.webUrl = function (url) {
        return /^https?:\/\//i.test(String(url || '')) ? String(url) : '';
    };

    /** "$5.00" in the shopper's language; the amount alone when the currency is unknown. */
    KreplingKora.formatPrice = function (amount, currency) {
        var n = parseFloat(amount);
        if (!isFinite(n)) return '';
        if (!/^[A-Z]{3}$/.test(currency)) return n.toFixed(2);
        try {
            return new Intl.NumberFormat(document.documentElement.lang || undefined,
                { style: 'currency', currency: currency, currencyDisplay: 'narrowSymbol' }).format(n);
        } catch (e) {
            return currency + ' ' + n.toFixed(2);   // an engine without narrowSymbol
        }
    };

    /**
     * Kora's reply `t` gets its product cards in its text column, each with View product, and Add to cart
     * while it is her latest reply: once she has answered again, an older card's Add to cart goes (user
     * decision, 4 Dec).
     */
    KreplingKora.appendProducts = function (d, t) {
        var K = KreplingKora, canAdd = t === K.latestReply();
        (t.products || []).forEach(function (p) {
            d.appendChild(K.continueRise(K.productCardEl(p), p.shownAt));
            var actions = K.productActionsEl(p, canAdd);
            if (actions.children.length) d.appendChild(actions);
        });
    };

    /** Kora's last reply in the chat. */
    KreplingKora.latestReply = function () {
        var transcripts = KreplingKora.state.transcripts;
        for (var i = transcripts.length - 1; i >= 0; i--) if (transcripts[i].role === 'aria') return transcripts[i];
        return null;
    };

    KreplingKora.productCardEl = function (p) {
        var K = KreplingKora, card = K.node('div', 'kora-product');
        var tile = card.appendChild(K.node('span', 'kora-product__tile'));
        var img = p.image && K.productImage(p);
        if (img) tile.appendChild(img);
        else tile.innerHTML = K.icon('box', 20);   // no photo, or it didn't load: the design's box
        var body = card.appendChild(K.node('div', 'kora-product__body'));
        body.appendChild(K.node('p', 'kora-product__name', p.name));
        var price = K.formatPrice(p.price, p.currency);
        if (price) body.appendChild(K.node('p', 'kora-product__price', (p.from ? K.FROM_PRICE : '') + price));
        return card;
    };

    /**
     * Card `p`'s photo element, kept for the card (the chat is redrawn often, and a new element would load
     * it again), or null once it has failed to load. One per card, not per address: an element can be in
     * one place only, and two cards for one product were left with one photo between them (QA, 4 Dec).
     */
    KreplingKora.productImage = function (p) {
        var K = KreplingKora, images = K.state.productImages, img = images.get(p);
        if (!img) {
            img = document.createElement('img');
            img.alt = '';
            img.onerror = function () { if (img.parentNode) img.parentNode.innerHTML = K.icon('box', 20); };
            img.src = p.image;
            images.set(p, img);
        }
        return img.complete && !img.naturalWidth ? null : img;
    };

    KreplingKora.productActionsEl = function (p, canAdd) {
        var K = KreplingKora, row = K.node('div', 'kora-product__actions');
        if (canAdd) row.appendChild(K.productButton('kora-product__add', 'Add to cart', 'add-product', p));
        if (p.url) row.appendChild(K.productButton('kora-product__view', 'View product', 'view-product', p));
        return row;
    };

    KreplingKora.productButton = function (className, label, action, p) {
        var b = KreplingKora.node('button', className, label);
        b.type = 'button';
        b.setAttribute('data-kora-action', action);
        b.setAttribute('data-kora-product', p.id);
        return b;
    };

    /** A card's button: Add to cart asks Kora to add it (she names it, adds it and answers); View product goes there. */
    KreplingKora.onProductAction = function (button) {
        var K = KreplingKora, p = button && K.findProduct(button.getAttribute('data-kora-product'));
        if (!p) return;
        if (button.getAttribute('data-kora-action') === 'add-product') {
            K.sendTextMessage(K.ADD_PRODUCT_LINE, 'Add the ' + p.name + ' to my cart.');
        } else if (p.url) {
            K.doNavigate(p.url);
        }
    };

    /** The latest card for product `id` in the chat. */
    KreplingKora.findProduct = function (id) {
        var found = null;
        KreplingKora.state.transcripts.forEach(function (t) {
            (t.products || []).forEach(function (p) { if (p.id === id) found = p; });
        });
        return found;
    };

    /** The suggestions under Kora's last answer, at the chat's edge; "Check out" shows while the cart has something. */
    KreplingKora.followupsEl = function (t) {
        var K = KreplingKora;
        var chips = K.node('div', 'kora-chips kora-followups' + (t.followups.length ? '' : ' kora-followups--checkout-only'));
        var labels = t.followups.slice();
        if (!K.state.isCheckoutPage) labels.push(K.CHECK_OUT_SUGGESTION);
        labels.forEach(function (label, i) {
            var chip = K.node('button', 'kora-chip' + (label === K.CHECK_OUT_SUGGESTION ? ' kora-chip--checkout' : ''), label);
            chip.type = 'button';
            chips.appendChild(K.continueRise(chip, t.followupsAt + i * K.CHIP_STAGGER_MS));
        });
        return chips;
    };

    /**
     * Gives `el` the rise-in that started at `since`, as far as it has got: the chat is redrawn with every
     * piece of Kora's words, and a new element would otherwise start it over, or never finish it.
     */
    KreplingKora.continueRise = function (el, since) {
        var elapsed = Date.now() - (since || 0);
        if (elapsed < KreplingKora.CARD_RISE_MS) {
            el.classList.add('kora-rise');
            el.style.animationDelay = -elapsed + 'ms';
        }
        return el;
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('products');
})();
