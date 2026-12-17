/**
 * Kora Voice Widget v2 — part 5 of 12: checking out in the chat (Step 2 of the December 2026 design, frames
 * 12–14). Kora's show_checkout puts the order under her reply, read from the store's cart, with "Pay $5.00"
 * (the store's checkout page) and, when the relay offers it, "Pay on my phone"; initiate_payment puts the QR code there, counting down
 * to its expiry, with the cart read again (what the phone pays for); payment_confirmed brings the Paid card,
 * confetti and "Anything else?". All three are kept on Kora's replies in the transcript, so they come back on the
 * next page. See aria-v2/core.js for the layout.
 */
(function () {
    'use strict';

    window.KreplingKora = window.KreplingKora || {};

    // A quiet zone of 2 modules inside the code's white frame: a phone camera needs one to find the code.
    KreplingKora.QR_IMAGE_URL   = 'https://api.qrserver.com/v1/create-qr-code/?size=236x236&margin=0&qzone=2&color=0e0e17&data=';
    KreplingKora.CHECKOUT_PATH  = '/checkout/';
    KreplingKora.PAY_PHONE_LINE = 'Pay on my phone.';                    // the shopper's line (the design)
    KreplingKora.PAID_FOLLOW_UP = 'Anything else? I’ll be right here.';
    KreplingKora.QR_SHIPPING_ON_PHONE = 'shipping added on your phone';
    KreplingKora.CARD_WAIT_MS   = 4000;    // a card waits this long for Kora's words before it stands on its own
    KreplingKora.QR_TICK_MS     = 1000;    // the countdown's step
    KreplingKora.CONFETTI_PIECES = 20;
    KreplingKora.CONFETTI_MS    = 1200;    // a short burst from the orb (about 1s), then gone
    KreplingKora.CONFETTI_COLOURS = ['#3BC184', '#6BD0A2', '#F480AA', '#F59FBF', '#FED375', '#8E00E9', '#A02BEC', '#D5B1FC'];

    // ── Where a card goes: under Kora's reply ───────────────────────────────────
    /**
     * Puts `value` on Kora's reply as `key`. The command usually comes before her words (she calls the tool,
     * then speaks, often in the next turn), so with no reply under way it waits for hers (chat.js addMsg).
     */
    KreplingKora.attachToReply = function (key, value) {
        var K = KreplingKora, S = K.state;
        S.pendingCards.push({ key: key, value: value });
        if (S.turnAria) { K.placePendingCards(); return; }
        clearTimeout(S.pendingCardsTimer);
        S.pendingCardsTimer = setTimeout(K.placePendingCards, K.CARD_WAIT_MS);
    };

    /** Her reply has begun, or she said nothing in time: the waiting cards go on it (a reply of their own). */
    KreplingKora.placePendingCards = function () {
        var K = KreplingKora, S = K.state;
        clearTimeout(S.pendingCardsTimer);
        if (!S.pendingCards.length) return;
        if (!S.turnAria) {
            S.turnAria = { role: 'aria', text: '' };
            S.transcripts.push(S.turnAria);
        }
        var placed = S.pendingCards.splice(0);
        placed.forEach(function (c) { S.turnAria[c.key] = c.value; });
        K.renderTranscripts();
        K.saveTranscript();
        // A code waits to be paid once it is on her reply: only now can the header say "Waiting for payment".
        if (placed.some(function (c) { return c.key === 'qr'; })) K.setVoiceState(S.voiceState);
    };

    // ── The order (show_checkout) ───────────────────────────────────────────────
    /** Reads the store's cart, shows the order under Kora's reply, and tells her what was shown. */
    KreplingKora.handleShowCheckout = function (msg) {
        var K = KreplingKora, payOnPhone = !!(msg.args && msg.args.pay_on_phone === true);
        K.closeOtp();   // the order again, as after a verified code for a cart that changed (relay's VERIFIED_SHOW_ORDER_AGAIN)
        K.readCart().then(function (cart) {
            var order = K.orderFrom(cart);
            if (!order) return { success: false, message: 'The cart is empty: there is nothing to check out, and nothing was shown.' };
            order.payOnPhone = payOnPhone;
            K.attachToReply('order', order);
            return { success: true, message: K.describeOrder(order), cart: { total: order.total, currency: order.currency, items_count: order.count } };
        }).catch(function (err) {
            console.warn('[Kora] the cart could not be read for the order: ' + err);
            return { success: false, message: 'The cart could not be read, so the order was not shown.' };
        }).then(function (result) {
            var frame = K.toolResultFrame(msg, result);
            if (result.cart) frame.cart = result.cart;
            K.sendToolResult(msg, frame);
        });
    };

    /** The order from a Store API cart: its lines, shipping (null until the store can work it out) and total. */
    KreplingKora.orderFrom = function (cart) {
        if (!cart || !Array.isArray(cart.items) || !cart.items.length) return null;
        var K = KreplingKora, totals = cart.totals || {}, minor = K.minorUnit(totals);
        var money = function (v) { return K.formatMoney(v, minor); };
        return {
            lines: cart.items.map(function (i) {
                // The line's own total; from its price when a store's API leaves the totals out.
                var line = i.totals ? i.totals.line_total : (i.prices ? i.prices.price * i.quantity : 0);
                return { key: i.key, name: K.plainText(i.name), qty: i.quantity, total: money(line) };
            }),
            shipping: totals.total_shipping === null || totals.total_shipping === undefined ? null : money(totals.total_shipping),
            total: money(totals.total_price), currency: totals.currency_code || '',
            count: cart.items_count || 0, shownAt: Date.now(),
        };
    };

    /** What Kora is told was shown. */
    KreplingKora.describeOrder = function (order) {
        var lines = order.lines.map(function (l) { return l.qty + ' × ' + l.name + ' (' + l.total + ')'; }).join(', ');
        var shipping = order.shipping === null ? 'shipping worked out at checkout'
            : parseFloat(order.shipping) === 0 ? 'free shipping' : 'shipping ' + order.shipping;
        return 'Shown to the shopper: ' + lines + '; ' + shipping + '; total ' + order.total + ' ' + order.currency + '.';
    };

    // ── The QR code (initiate_payment) ──────────────────────────────────────────
    /**
     * The QR code goes under Kora's reply with the amount and a countdown, and the relay gets the cart the phone pays
     * for. The amount is the relay's (args.amount), the same figure its $300 verification check uses: the goods at
     * catalogue prices, with no shipping. The store's checkout on the phone adds shipping once the shopper enters the
     * address, so when the cart's total is higher the card says so rather than contradict the order card above it.
     * The cart is read now, as it may have changed since the order was shown (Kora added something, or the shopper
     * used the store's own button); its total stands in only when the relay sends no amount. The code keeps that
     * order (it is saved with the chat, so it is there after a page move) for Paid and for taking the paid lines out
     * of this cart.
     */
    KreplingKora.handleInitiatePayment = function (args) {
        var K = KreplingKora, S = K.state;
        K.closeOtp();   // verified: the code takes the verification card's place
        if (!args.paymentUrl) return;
        if (!S.panelOpen) K.openPanel();
        K.readCart().catch(function (err) {
            console.warn('[Kora] the cart could not be read for the payment code: ' + err);
            return null;
        }).then(function (cart) {
            var order = K.orderFrom(cart);
            var qr = {
                url: String(args.paymentUrl), uuid: String(args.uuid || ''), expiresAt: Number(args.expiresAt) || 0,
                sessionId: K.getSessionCookie(),   // the relay session that made it (withdrawEarlierQr)
                total: String(args.amount || (order ? order.total : '')),
                currency: String(args.currency || (order ? order.currency : '')),
                shippingOnPhone: !!(order && args.amount && parseFloat(order.total) > parseFloat(args.amount)),
                order: order,
            };
            // A code the relay shows again (asked for after it was withdrawn here) is valid there: a cancel kept for it
            // (withdraw.js) must not take it away on the next page.
            K.forgetCancel(qr.uuid);
            K.attachToReply('qr', qr);   // with her words, the header says "Waiting for payment" (placePendingCards)
            K.watchQr();
            K.sendCartSnapshot(qr.uuid, cart);
        });
    };

    // The QR opens this store's checkout on another device with the cart rebuilt from the relay.
    // Kora only knows what it added itself, so send the real WooCommerce cart (ids + quantities;
    // WooCommerce prices it again on the other device). Without a snapshot the relay keeps the cart
    // Kora built, so a cart that couldn't be read is not reported.
    KreplingKora.sendCartSnapshot = function (uuid, cart) {
        var K = KreplingKora;
        if (!uuid || !cart || !Array.isArray(cart.items) || !K.relayOpen()) return;
        var items = cart.items.map(function (item) { return { product_id: item.id, qty: item.quantity }; });
        if (items.length) K.sendJSON({ type: 'cart_snapshot', uuid: uuid, items: items });
    };

    /** The QR code shown last: only it is drawn (a code shown again comes in her newer reply). */
    KreplingKora.latestQr = function () {
        var transcripts = KreplingKora.state.transcripts;
        for (var i = transcripts.length - 1; i >= 0; i--) if (transcripts[i].qr) return transcripts[i].qr;
        return null;
    };

    KreplingKora.qrExpired = function (qr) {
        return !!qr.expiresAt && Date.now() >= qr.expiresAt;
    };

    /** A code waiting to be paid: the header says "Waiting for payment". */
    KreplingKora.paymentWaiting = function () {
        var qr = KreplingKora.latestQr();
        return !!qr && !qr.paid && !qr.withdrawn && !KreplingKora.qrExpired(qr);
    };

    /**
     * "Total $5.00 · Code expires in 9:41", or the total alone once it has expired (or with no expiry). When the
     * phone's checkout adds shipping, the figure is the items': "Items $18.00 · shipping added on your phone · …".
     */
    KreplingKora.qrMeta = function (qr) {
        var K = KreplingKora, price = K.formatPrice(qr.total, qr.currency);
        var total = qr.shippingOnPhone ? 'Items ' + price + ' · ' + K.QR_SHIPPING_ON_PHONE : 'Total ' + price;
        if (!qr.expiresAt || K.qrExpired(qr)) return total;
        var left = Math.ceil((qr.expiresAt - Date.now()) / 1000);
        var seconds = left % 60;
        return total + ' · Code expires in ' + Math.floor(left / 60) + ':' + (seconds < 10 ? '0' : '') + seconds;
    };

    /** Counts the code down, every second, while one is waiting; at 0:00 the block turns to "Code expired". */
    KreplingKora.watchQr = function () {
        var S = KreplingKora.state;
        if (!S.qrTimer) S.qrTimer = setInterval(KreplingKora.tickQr, KreplingKora.QR_TICK_MS);
    };

    KreplingKora.tickQr = function () {
        var K = KreplingKora, S = K.state, qr = K.latestQr();
        if (K.paymentWaiting()) {
            var meta = K.el.chatEl.querySelector('.kora-qr__meta');
            if (meta) meta.textContent = K.qrMeta(qr);
            return;
        }
        clearInterval(S.qrTimer);
        S.qrTimer = 0;
        K.renderTranscripts();
        K.setVoiceState(S.voiceState);
    };

    // ── Paid (payment_confirmed) ────────────────────────────────────────────────
    /**
     * Paid on the phone: "You're all set!" with the order and View order, confetti from the orb, then "Anything
     * else?". No page move (user decision, 4 Dec): View order goes to the order confirmation. The lines the code
     * sent the relay leave the cart here too, so the badge clears.
     *
     * Then the relay session ends; the chat stays, and the shopper's next message opens a new one. staging's relay
     * opens one code per session and never resets it (paymentInitiated), so in the same session a second purchase
     * got "already open" and no code (Benny's review, 8 Dec). The page move this replaced ended the session too.
     * Ending it also sets the header ("Ready to help").
     */
    KreplingKora.handlePaymentConfirmed = function (args) {
        var K = KreplingKora, S = K.state, qr = K.latestQr();
        if (qr) qr.paid = true;
        if (qr && qr.uuid) K.forgetCancel(qr.uuid);   // paid: nothing left to cancel
        var paid = K.paidOrder(args, qr);
        K.startNewTurn();
        S.transcripts.push({ role: 'aria', text: K.paidLine(paid.orderId), paid: paid });
        S.transcripts.push({ role: 'aria', text: K.PAID_FOLLOW_UP });
        K.renderTranscripts();
        K.saveTranscript();
        K.playConfetti();
        K.clearPaidLines(qr && qr.order ? qr.order.lines : []);
        K.endSession();
    };

    /**
     * What Paid shows: what the relay says it charged, when it says (lines and total); else the cart the code sent
     * the relay (handleInitiatePayment), with its total, since the phone's checkout added any shipping; else the
     * code's amount. Never the order shown before the code: the cart may have changed since.
     */
    KreplingKora.paidOrder = function (args, qr) {
        var K = KreplingKora, sent = (qr && qr.order) || null, fallback = sent || qr || { total: '', currency: '' };
        var charged = Array.isArray(args.lines) && args.total !== undefined && args.total !== null;
        return {
            orderId: String(args.orderId || ''),
            lines: charged ? args.lines.map(K.chargedLine) : (sent ? sent.lines : []),
            total: charged ? String(args.total) : fallback.total,
            currency: charged ? String(args.currency || '') : fallback.currency,
            viewUrl: K.webUrl(args.redirectUrl),
        };
    };

    /** A line of the relay's confirmation, as Paid lists it. */
    KreplingKora.chargedLine = function (line) {
        return { name: String(line.name || ''), qty: Number(line.qty) || 1, total: String(line.total || '') };
    };

    KreplingKora.paidLine = function (orderId) {
        return 'You’re all set! ' + (orderId ? 'Order #' + orderId : 'Your order') + ' is paid and on its way.';
    };

    /**
     * The paid lines leave this browser's cart (the order was placed on the phone), one at a time: a line goes, or
     * only the paid quantity when more of it was added since. Then the theme's cart catches up, and Kora's badge is
     * read again from the store's cart: syncStoreCart leaves her badge alone, since after her own adds she has
     * already set it (QA, 4 Dec: it stayed at 2 once paid).
     */
    KreplingKora.clearPaidLines = function (lines) {
        var K = KreplingKora;
        K.readCart().then(function (cart) {
            var inCart = {};
            ((cart && cart.items) || []).forEach(function (i) { inCart[i.key] = i.quantity; });
            return lines.reduce(function (done, line) {
                return done.then(function () { return K.takeOutPaid(line, inCart[line.key] || 0); });
            }, Promise.resolve());
        }).catch(function (err) {
            console.warn('[Kora] a paid line could not be taken out of the cart: ' + err);
        }).then(function () {
            K.syncStoreCart(false);
            K.refreshCartCount();
        });
    };

    /** One paid line out of the cart, which holds `inCart` of it now (0: already gone). */
    KreplingKora.takeOutPaid = function (line, inCart) {
        var K = KreplingKora;
        if (!inCart) return null;
        if (inCart > line.qty) {
            return fetch(K.storeApiBase() + '/update-item', K.storeApiPost({ key: line.key, quantity: inCart - line.qty }));
        }
        return fetch(K.storeApiBase() + '/remove-item', K.storeApiPost({ key: line.key }));
    };

    /** About 20 pieces burst from Kora's orb and fade (the design: only on a successful payment). */
    KreplingKora.playConfetti = function () {
        var K = KreplingKora, burst = K.node('div', 'kora-confetti');
        burst.setAttribute('aria-hidden', 'true');
        for (var i = 0; i < K.CONFETTI_PIECES; i++) {
            var piece = burst.appendChild(K.node('i', 'kora-confetti__piece' + (i % 3 === 0 ? ' kora-confetti__piece--dot' : '')));
            var angle = (i / K.CONFETTI_PIECES) * Math.PI - Math.PI / 6;   // out to the right and down, like the design
            piece.style.setProperty('--kora-dx', Math.round(Math.cos(angle) * (40 + (i % 4) * 18)) + 'px');
            piece.style.setProperty('--kora-dy', Math.round(Math.sin(angle) * (24 + (i % 5) * 7)) + 'px');
            piece.style.setProperty('--kora-turn', (i * 47) % 360 + 'deg');
            piece.style.background = K.CONFETTI_COLOURS[i % K.CONFETTI_COLOURS.length];
        }
        K.el.panel.appendChild(burst);
        setTimeout(function () { if (burst.parentNode) burst.parentNode.removeChild(burst); }, K.CONFETTI_MS);
    };

    // ── Drawing ────────────────────────────────────────────────────────────────
    /** Kora's reply `t`: its order, its QR code (the latest only, until paid or withdrawn) and its Paid card, in her text column. */
    KreplingKora.appendCheckout = function (d, t) {
        var K = KreplingKora;
        if (t.order) {
            d.appendChild(K.rowsEl(K.orderRows(t.order)));
            // Not while the verification card is open: Benny's "close any order or QR card that's in the way".
            if (t === K.latestOrderReply() && !K.state.otp) d.appendChild(K.buttonsEl(K.orderButtons(t.order)));
        }
        // An earlier code (expired, as only an expired one leads to a new payment) is out of the verification card's way.
        if (t.qr && t.qr === K.latestQr() && !t.qr.paid && !t.qr.withdrawn && !K.state.otp) d.appendChild(K.qrEl(t.qr));
        if (t.paid) {
            d.appendChild(K.rowsEl(K.paidRows(t.paid)));
            if (t.paid.viewUrl) d.appendChild(K.buttonsEl([['primary', 'View order', 'view-order']]));
        }
    };

    /**
     * The reply whose order has the pay buttons: the newest order, unless a QR code or Paid came after it. A later
     * reply with neither leaves them there (QA, 10 Dec: Kora's reply to the checkout cue, after the order, took them),
     * except while the verification card is open (appendCheckout).
     */
    KreplingKora.latestOrderReply = function () {
        var transcripts = KreplingKora.state.transcripts;
        for (var i = transcripts.length - 1; i >= 0; i--) {
            if (transcripts[i].order) return transcripts[i];
            if (transcripts[i].qr || transcripts[i].paid) return null;
        }
        return null;
    };

    /**
     * "Pay $5.00", and "Pay on my phone" only when the relay offers it (show_checkout's pay_on_phone): paying on the
     * phone stays off until a phone payment is proven on staging (user decision, 7 Dec).
     */
    KreplingKora.orderButtons = function (order) {
        var K = KreplingKora, buttons = [['primary', 'Pay ' + K.formatPrice(order.total, order.currency), 'pay-here']];
        if (order.payOnPhone) buttons.push(['secondary', 'Pay on my phone', 'pay-phone']);
        return buttons;
    };

    KreplingKora.orderRows = function (order) {
        var K = KreplingKora, price = function (v) { return K.formatPrice(v, order.currency); };
        var rows = order.lines.map(function (l) { return [l.name + ' × ' + l.qty, price(l.total)]; });
        if (order.shipping !== null) rows.push(['Shipping', parseFloat(order.shipping) === 0 ? 'Free' : price(order.shipping)]);
        rows.push(['Total', price(order.total), 'total']);
        return rows;
    };

    KreplingKora.paidRows = function (paid) {
        var K = KreplingKora, price = function (v) { return K.formatPrice(v, paid.currency); };
        var rows = paid.orderId ? [['Order', '#' + paid.orderId]] : [];
        paid.lines.forEach(function (l) { rows.push([l.name + ' × ' + l.qty, price(l.total)]); });
        rows.push(['Total paid', price(paid.total), 'total']);
        return rows;
    };

    /** Plain rows, label left and value right ([label, value, 'total'?]), in Kora's text column. */
    KreplingKora.rowsEl = function (rows) {
        var K = KreplingKora, list = K.node('div', 'kora-rows');
        rows.forEach(function (r) {
            var row = list.appendChild(K.node('div', 'kora-row' + (r[2] ? ' kora-row--' + r[2] : '')));
            row.appendChild(K.node('span', 'kora-row__label', r[0]));
            row.appendChild(K.node('span', 'kora-row__value', r[1]));
        });
        return list;
    };

    /** A row of buttons: [look ('primary' | 'secondary'), label, action]. */
    KreplingKora.buttonsEl = function (buttons) {
        var K = KreplingKora, row = K.node('div', 'kora-pay-actions');
        buttons.forEach(function (b) {
            var button = row.appendChild(K.node('button', 'kora-pay-btn kora-pay-btn--' + b[0], b[1]));
            button.type = 'button';
            button.setAttribute('data-kora-action', b[2]);
        });
        return row;
    };

    /** The QR block: the code, its status, what to do and the total with the countdown; then its button. */
    KreplingKora.qrEl = function (qr) {
        var K = KreplingKora, expired = K.qrExpired(qr), wrap = K.node('div', 'kora-qr-wrap');
        var block = wrap.appendChild(K.node('div', 'kora-qr' + (expired ? ' kora-qr--expired' : '')));
        block.appendChild(K.node('span', 'kora-qr__code')).appendChild(K.qrImage(qr));
        var info = block.appendChild(K.node('div', 'kora-qr__info'));
        info.appendChild(K.node('p', 'kora-qr__status', expired ? 'Code expired' : 'Waiting for payment…'));
        if (!expired) info.appendChild(K.node('p', 'kora-qr__text', 'Scan with your phone camera to enter shipping and pay.'));
        info.appendChild(K.node('p', 'kora-qr__meta', K.qrMeta(qr)));
        wrap.appendChild(K.buttonsEl([expired ? ['secondary', 'Get a new code', 'new-code'] : ['secondary', 'Pay here instead', 'pay-here']]));
        if (!expired) K.watchQr();
        return wrap;
    };

    /** The code's picture, one element per code (the chat is redrawn often, and a new one would load again). */
    KreplingKora.qrImage = function (qr) {
        var K = KreplingKora, images = K.state.qrImages, img = images.get(qr);
        if (!img) {
            img = document.createElement('img');
            img.alt = 'Payment QR code';
            img.src = K.QR_IMAGE_URL + encodeURIComponent(qr.url);
            images.set(qr, img);
        }
        return img;
    };

    // ── The buttons ────────────────────────────────────────────────────────────
    /** A checkout button in the chat; other buttons (a product card's, a problem card's) are left to theirs. */
    KreplingKora.onCheckoutAction = function (button) {
        var K = KreplingKora, action = button && button.getAttribute('data-kora-action');
        if (action === 'pay-here') K.payHere(button.textContent);
        else if (action === 'pay-phone' || action === 'new-code') K.sendTextMessage(K.PAY_PHONE_LINE);
        else if (action === 'view-order') K.viewOrder();
    };

    /**
     * "Pay $5.00" / "Pay here instead": the shopper's line in the chat, then the store's checkout page, the chat with
     * them. Already on it (where the code shows on staging's relay), the panel closes instead: a move would reload the
     * page and draw the same code again from the saved chat (Benny's review, 8 Dec). A code still waiting is cancelled
     * first: paying here, the shopper mustn't be able to pay it on the phone too (KAI-177).
     */
    KreplingKora.payHere = function (label) {
        var K = KreplingKora, S = K.state, checkout = S.storeBase + K.CHECKOUT_PATH;
        K.withdrawQr();
        K.startNewTurn();
        S.prevHadUser = true;
        S.turnUser = null;
        K.addMsg(label, 'user');
        if (K.isThisPage(checkout)) {
            K.closePanel();
            return;
        }
        // Kora stays quiet on arrival: the shopper chose to pay there.
        K.setSessionFlag(K.SK_SUPPRESS_CUE);
        K.doNavigate(checkout);
    };

    /**
     * View order: the order confirmation, as a paid QR payment used to open by itself — the panel opens there
     * and Kora is told of the payment (resumeOnLoad).
     */
    KreplingKora.viewOrder = function () {
        var K = KreplingKora, paid = null;
        K.state.transcripts.forEach(function (t) { if (t.paid) paid = t.paid; });
        if (!paid || !paid.viewUrl) return;
        K.saveTranscript();
        K.clearSessionCookie();
        // Guarded: with storage blocked the shopper must still reach the order confirmation.
        K.setSessionFlag(K.SK_PAYMENT_CONFIRMED);
        window.location.href = paid.viewUrl;
    };

    KreplingKora.partsLoaded = (KreplingKora.partsLoaded || []).concat('checkout');
})();
